<?php

declare(strict_types=1);

namespace Schmidtwebmedia\SepaDonate\Middleware;

use Psr\Http\Message\ResponseInterface;
use Psr\Http\Message\ServerRequestInterface;
use Psr\Http\Server\MiddlewareInterface;
use Psr\Http\Server\RequestHandlerInterface;
use Schmidtwebmedia\SepaDonate\Persistence\AnnouncementRepository;
use Schmidtwebmedia\SepaDonate\Persistence\SiteStorage;
use Schmidtwebmedia\SepaDonate\Service\Amount;
use Schmidtwebmedia\SepaDonate\Service\AnnouncementMail;
use Schmidtwebmedia\SepaDonate\Service\DonationForm;
use Schmidtwebmedia\SepaDonate\Service\FormTokenService;
use Schmidtwebmedia\SepaDonate\Service\EndpointPath;
use Schmidtwebmedia\SepaDonate\Service\PurposeService;
use Schmidtwebmedia\SepaDonate\Service\QrCodeService;
use Schmidtwebmedia\SepaDonate\Service\SepaConfigurationProvider;
use TYPO3\CMS\Core\Cache\CacheManager;
use TYPO3\CMS\Core\Http\JsonResponse;
use TYPO3\CMS\Core\Locking\LockFactory;
use TYPO3\CMS\Core\Site\Entity\Site;
use TYPO3\CMS\Core\Site\Entity\SiteLanguage;
use Psr\Log\LoggerInterface;

final class QrCodeEndpoint implements MiddlewareInterface
{
    private const RATE_LIMIT_SECONDS = 60;

    public function __construct(
        private readonly QrCodeService $qrCodeService,
        private readonly AnnouncementMail $mail,
        private readonly FormTokenService $formTokenService,
        private readonly SepaConfigurationProvider $configurationProvider,
        private readonly CacheManager $cacheManager,
        private readonly AnnouncementRepository $announcements,
        private readonly SiteStorage $storage,
        private readonly LockFactory $lockFactory,
        private readonly LoggerInterface $logger,
    ) {}

    public function process(
        ServerRequestInterface $request,
        RequestHandlerInterface $handler,
    ): ResponseInterface {
        if (!str_ends_with($request->getUri()->getPath(), EndpointPath::SUFFIX)) {
            return $handler->handle($request);
        }

        $site = $request->getAttribute('site');
        if (!$site instanceof Site) {
            return new JsonResponse(['error' => 'site_missing'], 404);
        }

        $language = $request->getAttribute('language');
        $expectedPath = EndpointPath::forSite($site, $language);
        if ($request->getUri()->getPath() !== $expectedPath) {
            return $handler->handle($request);
        }

        if ($request->getMethod() !== 'POST') {
            return new JsonResponse(['error' => 'method_invalid'], 405, ['Allow' => 'POST']);
        }

        if (!$this->hasValidOrigin($request)) {
            return new JsonResponse(['error' => 'origin_invalid'], 403);
        }

        $params = $request->getParsedBody();
        if (!is_array($params)) {
            return new JsonResponse(['error' => 'request_invalid'], 400);
        }

        if (($params['company'] ?? '') !== '') {
            return new JsonResponse(['error' => 'request_invalid'], 400);
        }

        $formToken = $params['formToken'] ?? '';
        if (!is_string($formToken) || !preg_match('/^[a-f0-9]{64}$/D', $formToken)) {
            return new JsonResponse(['error' => 'token_invalid'], 403);
        }

        $cents = Amount::parse($params['amount'] ?? null);
        if ($cents === null) {
            return new JsonResponse(['error' => 'amount_invalid'], 400);
        }

        try {
            $configuration = $this->configurationProvider->forSite($site);
        } catch (\DomainException) {
            return new JsonResponse(['error' => 'invalid_configuration'], 500);
        }
        if ($configuration['iban'] === '' || $configuration['recipient'] === '') {
            return new JsonResponse(['error' => 'invalid_configuration'], 500);
        }

        try {
            $contact = DonationForm::contact($params, $configuration);
        } catch (\InvalidArgumentException $exception) {
            return new JsonResponse(['error' => $exception->getMessage()], 400);
        }

        $siteId = $site->getIdentifier();
        $operationId = hash('sha256', $siteId . ':' . $formToken);
        $payloadHash = hash_hmac('sha256', json_encode([$cents, $contact], JSON_THROW_ON_ERROR), $formToken);
        $size = filter_var($params['size'] ?? 200, FILTER_VALIDATE_INT);
        $size = $size === false ? 200 : min(1024, max(64, $size));
        $cache = $this->cacheManager->getCache('hash');
        $replayKey = 'sepa_completed_' . $operationId;
        $locker = $this->lockFactory->createLocker($replayKey);
        $locker->acquire();

        try {
            $existing = $configuration['storageEnabled'] ? $this->announcements->findOperation($siteId, $operationId) : null;
            $existing ??= $cache->get($replayKey) ?: null;
            if ($existing !== null) {
                return $this->replay($existing, $payloadHash, $size);
            }

            if (!$this->formTokenService->isValid($formToken, $site)) {
                return new JsonResponse(['error' => 'token_invalid'], 403);
            }

            if ($configuration['storageEnabled'] && $this->storage->page($site, $configuration['storagePid']) === null) {
                $this->logger->error('SEPA Donate storage page is invalid for its site.', ['site' => $siteId]);
                return new JsonResponse(['error' => 'invalid_configuration'], 500);
            }

            if ($this->isRateLimitExceeded($request, $site)) {
                return new JsonResponse(['error' => 'rate_limited'], 429, ['Retry-After' => (string)self::RATE_LIMIT_SECONDS]);
            }

            $transfer = [
                'iban' => $configuration['iban'],
                'bic' => $configuration['bic'],
                'recipient' => $configuration['recipient'],
                'amount_cents' => $cents,
                'purpose' => PurposeService::generate($operationId),
                'payload_hash' => $payloadHash,
                'crdate' => time(),
            ];
            $response = $this->transferResponse($transfer, $size);

            $operatorLocale = (string)$site->getDefaultLanguage()->getLocale();
            $announcement = $transfer + [
                'operation_id' => $operationId,
                'site_identifier' => $siteId,
                'pid' => $configuration['storagePid'],
                'tstamp' => $transfer['crdate'],
                'with_receipt' => (int)$contact['withReceipt'],
                'email' => $contact['email'],
                'operator_locale' => $operatorLocale,
                'donor_locale' => $language instanceof SiteLanguage ? (string)$language->getLocale() : $operatorLocale,
            ] + $contact['address'] + AnnouncementMail::initialStates($configuration, $contact['email']);
            if ($configuration['storageEnabled']) {
                [$saved, $created] = $this->announcements->insertOrFind($announcement);
                if (!$created) {
                    return $this->replay($saved, $payloadHash, $size);
                }
            }
            try {
                $this->formTokenService->consume($formToken);
                if (!$configuration['storageEnabled']) {
                    $cache->set($replayKey, $transfer, [], 1800);
                }
            } catch (\Exception $exception) {
                if (!$configuration['storageEnabled']) {
                    throw $exception;
                }
                $this->logger->warning('SEPA Donate could not consume a stored form token.', ['site' => $siteId]);
            }
            $this->mail->sendInitial($announcement, $configuration);

            return $response;
        } catch (\Exception $exception) {
            $this->logger->error('SEPA Donate could not complete the request.', [
                'site' => $siteId,
                'type' => $exception::class,
            ]);
            return new JsonResponse(['error' => 'processing_failed'], 503);
        } finally {
            $locker->release();
        }
    }

    private function replay(array $transfer, string $payloadHash, int $size): JsonResponse
    {
        if ((int)$transfer['crdate'] < time() - 1800 || !empty($transfer['deleted'])) {
            return new JsonResponse(['error' => 'token_invalid'], 403);
        }
        if (!hash_equals($transfer['payload_hash'], $payloadHash)) {
            return new JsonResponse(['error' => 'operation_conflict'], 409);
        }

        return $this->transferResponse($transfer, $size);
    }

    private function transferResponse(array $transfer, int $size): JsonResponse
    {
        $amount = Amount::decimal((int)$transfer['amount_cents']);
        $svg = $this->qrCodeService->generate(
            iban: $transfer['iban'],
            bic: $transfer['bic'],
            recipient: $transfer['recipient'],
            amount: $amount,
            purpose: $transfer['purpose'],
            size: $size,
        );
        return new JsonResponse([
            'qrCode' => base64_encode($svg),
            'purpose' => $transfer['purpose'],
            'amount' => $amount,
            'iban' => $transfer['iban'],
            'recipient' => $transfer['recipient'],
        ], 200, ['Cache-Control' => 'no-store']);
    }

    private function hasValidOrigin(ServerRequestInterface $request): bool
    {
        $origin = trim($request->getHeaderLine('Origin'));
        if ($origin === '') {
            return true;
        }

        $originParts = parse_url($origin);
        if (!is_array($originParts) || !isset($originParts['scheme'], $originParts['host'])) {
            return false;
        }

        $requestUri = $request->getUri();
        $originPort = $originParts['port'] ?? null;
        $requestPort = $requestUri->getPort();

        return strtolower($originParts['scheme']) === strtolower($requestUri->getScheme())
            && strtolower($originParts['host']) === strtolower($requestUri->getHost())
            && $originPort === $requestPort;
    }

    private function isRateLimitExceeded(ServerRequestInterface $request, Site $site): bool
    {
        $serverParams = $request->getServerParams();
        $remoteAddress = (string)($serverParams['REMOTE_ADDR'] ?? 'unknown');
        $cache = $this->cacheManager->getCache('hash');
        $cacheKey = 'sepa_donate_' . sha1($site->getIdentifier() . '|' . $remoteAddress);

        $lock = $this->lockFactory->createLocker($cacheKey);
        $lock->acquire();
        try {
            if ($cache->has($cacheKey)) {
                return true;
            }
            $cache->set($cacheKey, true, [], self::RATE_LIMIT_SECONDS);
            return false;
        } finally {
            $lock->release();
        }
    }
}
