<?php

declare(strict_types=1);

namespace Schmidtwebmedia\SepaDonate\Backend;

use Psr\Http\Message\ResponseInterface;
use Psr\Http\Message\ServerRequestInterface;
use Schmidtwebmedia\SepaDonate\Persistence\AnnouncementRepository;
use Schmidtwebmedia\SepaDonate\Service\Amount;
use Schmidtwebmedia\SepaDonate\Service\AnnouncementMail;
use Schmidtwebmedia\SepaDonate\Service\SepaConfigurationProvider;
use TYPO3\CMS\Backend\Attribute\AsController;
use TYPO3\CMS\Backend\Routing\UriBuilder;
use TYPO3\CMS\Backend\Template\ModuleTemplateFactory;
use TYPO3\CMS\Core\Authentication\BackendUserAuthentication;
use TYPO3\CMS\Core\DataHandling\DataHandler;
use TYPO3\CMS\Core\FormProtection\FormProtectionFactory;
use TYPO3\CMS\Core\Http\RedirectResponse;
use TYPO3\CMS\Core\Http\Response;
use TYPO3\CMS\Core\Http\Stream;
use TYPO3\CMS\Core\Localization\LanguageServiceFactory;
use TYPO3\CMS\Core\Site\SiteFinder;
use TYPO3\CMS\Core\Utility\GeneralUtility;

#[AsController]
final class AnnouncementsController
{
    public const LABELS = 'LLL:EXT:sepa_donate/Resources/Private/Language/locallang.xlf:';
    private const MODULE = 'web_sepa_donate';

    public function __construct(
        private readonly ModuleTemplateFactory $templates,
        private readonly UriBuilder $uris,
        private readonly FormProtectionFactory $formProtection,
        private readonly LanguageServiceFactory $languages,
        private readonly AnnouncementList $list,
        private readonly AnnouncementAccess $access,
        private readonly AnnouncementRepository $repository,
        private readonly AnnouncementMail $mail,
        private readonly SepaConfigurationProvider $configuration,
        private readonly SiteFinder $sites,
    ) {}

    public function index(ServerRequestInterface $request): ResponseInterface
    {
        $user = $this->user();
        if ($user === null) {
            return new Response('php://temp', 403);
        }

        if (!$this->repository->hasCompleteSchema()) {
            return $this->schemaNotice($request);
        }

        $query = $request->getQueryParams();
        $filters = AnnouncementList::filters($query);
        $scope = $this->list->scope($user);
        $id = filter_var($query['record'] ?? null, FILTER_VALIDATE_INT);
        $labels = $this->languages->createFromUserPreferences($user);
        $view = $this->templates->create($request);
        $view->setTitle($labels->sL(self::LABELS . 'backend.title'));
        $baseUri = $this->uris->buildUriFromRoute(self::MODULE);
        parse_str($baseUri->getQuery(), $routeFields);
        $data = [
            'baseUri' => (string)$baseUri->withQuery(''),
            'routeFields' => $routeFields,
            'listUri' => (string)$this->uris->buildUriFromRoute(self::MODULE, $filters),
            'exportUri' => (string)$this->uris->buildUriFromRoute(self::MODULE . '.export', $filters),
            'actionUri' => (string)$this->uris->buildUriFromRoute(self::MODULE . '.change'),
            'filters' => $filters,
            'sites' => array_keys($scope),
            'paymentOptions' => ['pending', 'received'],
            'receiptOptions' => ['none', 'open', 'sent'],
            'dateFilters' => ['from', 'until'],
            'columns' => ['created', 'purpose', 'amount', 'contact', 'payment', 'receipt', 'operatorMail', 'donorMail'],
            'today' => gmdate('Y-m-d'),
            'updated' => ($query['notice'] ?? '') === 'updated',
            'failed' => ($query['notice'] ?? '') === 'failed',
        ];
        if ($id !== false) {
            $row = $this->list->find($id, $user);
            if ($row === null) {
                return new Response('php://temp', 404);
            }
            $record = $this->present($row);
            $record['detail'] = [
                'site' => $record['site_identifier'],
                'storage' => $record['pid'],
                'created' => $record['created'],
                'amount' => $record['amount'],
                'recipient' => $record['recipient'],
                'iban' => $record['iban'],
                'email' => $record['email'],
                'contact' => trim($record['firstname'] . ' ' . $record['lastname']),
                'street' => $record['street'],
                'location' => trim($record['postalcode'] . ' ' . $record['location']),
                'payment' => $labels->sL(self::LABELS . 'backend.payment.' . $record['payment_status']),
                'received' => $record['received'],
                'receipt' => $labels->sL(self::LABELS . 'backend.receipt.' . $record['receiptStatus']),
                'receiptDate' => $record['receiptDate'],
                'operatorMail' => $labels->sL(self::LABELS . 'backend.mail.' . $record['operator_mail_status']),
                'donorMail' => $labels->sL(self::LABELS . 'backend.mail.' . $record['donor_mail_status']),
            ];
            $data['record'] = $record;
            $data['writable'] = $this->access->allowed($user, $row, true);
            $data['formToken'] = $this->formProtection->createFromRequest($request)
                ->generateToken(self::MODULE, 'change', (string)$id);
        } else {
            $rows = [];
            foreach ($this->list->filtered($scope, $filters) as $row) {
                $rows[] = $this->present($row) + [
                    'url' => (string)$this->uris->buildUriFromRoute(self::MODULE, $filters + ['record' => $row['uid']]),
                ];
            }
            $data['rows'] = $rows;
        }

        return $view->assignMultiple($data)->renderResponse('Backend/Announcements');
    }

    public function export(ServerRequestInterface $request): ResponseInterface
    {
        $user = $this->user();
        if ($user === null) {
            return new Response('php://temp', 403);
        }
        if (!$this->repository->hasCompleteSchema()) {
            return $this->schemaNotice($request);
        }
        $filters = AnnouncementList::filters($request->getQueryParams());
        $rows = $this->list->filtered($this->list->scope($user), $filters);
        $stream = fopen('php://temp', 'w+b');
        AnnouncementCsv::write($stream, $rows, $this->languages->createFromUserPreferences($user));
        rewind($stream);

        return new Response(new Stream($stream), 200, [
            'Content-Type' => 'text/csv; charset=utf-8',
            'Content-Disposition' => 'attachment; filename="donation-announcements-' . gmdate('Y-m-d') . '.csv"',
            'Cache-Control' => 'private, no-store',
            'X-Content-Type-Options' => 'nosniff',
        ]);
    }

    public function change(ServerRequestInterface $request): ResponseInterface
    {
        $user = $this->user();
        $body = $request->getParsedBody();
        $id = filter_var($body['record'] ?? null, FILTER_VALIDATE_INT);
        if ($request->getMethod() !== 'POST' || $user === null || $id === false
            || !is_string($body['formToken'] ?? null)
            || !$this->formProtection->createFromRequest($request)
                ->validateToken($body['formToken'], self::MODULE, 'change', (string)$id)
        ) {
            return new Response('php://temp', 403);
        }
        if (!$this->repository->hasCompleteSchema()) {
            return $this->schemaNotice($request);
        }
        $row = $this->list->find($id, $user, true);
        if ($row === null) {
            return new Response('php://temp', 404);
        }

        $action = $body['action'] ?? '';
        $date = AnnouncementList::day($body[$action === 'receive' ? 'receivedDate' : 'receiptDate'] ?? null);
        $validDate = $date !== null && $date > 0 && $date <= time();
        $filters = AnnouncementList::filters(is_array($body['filters'] ?? null) ? $body['filters'] : []);
        $identifier = ['uid' => $id, 'pid' => (int)$row['pid'], 'site_identifier' => $row['site_identifier'], 'deleted' => 0];
        $success = false;

        if ($action === 'delete') {
            $handler = GeneralUtility::makeInstance(DataHandler::class);
            $handler->start([], [AnnouncementRepository::TABLE => [$id => ['delete' => 1]]], $user);
            $handler->process_cmdmap();
            if ($this->list->find($id, $user) === null) {
                return new RedirectResponse($this->uris->buildUriFromRoute(self::MODULE, $filters + ['notice' => 'updated']), 303);
            }
        } elseif (in_array($action, ['retry_donor', 'retry_operator'], true)) {
            $site = $this->sites->getAllSites()[$row['site_identifier']];
            try {
                $success = $this->mail->retry(substr($action, 6), $row, $this->configuration->forSite($site));
            } catch (\DomainException) {
                $success = false;
            }
        } else {
            $values = match (true) {
                $action === 'receive' && $validDate => ['payment_status' => 'received', 'received_at' => $date],
                $action === 'undo_receive' => ['payment_status' => 'pending', 'received_at' => 0],
                $action === 'receipt_sent' && $validDate => ['receipt_sent_at' => $date],
                $action === 'undo_receipt' => ['receipt_sent_at' => 0],
                default => [],
            };
            if ($values !== []) {
                $state = match ($action) {
                    'receive' => ['payment_status' => 'pending'],
                    'undo_receive' => ['payment_status' => 'received'],
                    'receipt_sent' => ['with_receipt' => 1, 'receipt_sent_at' => 0, 'payment_status' => 'received'],
                    'undo_receipt' => ['with_receipt' => 1, 'receipt_sent_at' => (int)$row['receipt_sent_at']],
                };
                $success = $this->repository->connection()->update(
                    AnnouncementRepository::TABLE,
                    $values + ['tstamp' => time()],
                    $identifier + $state,
                ) === 1;
            }
        }

        return new RedirectResponse($this->uris->buildUriFromRoute(self::MODULE, $filters + [
            'record' => $id,
            'notice' => $success ? 'updated' : 'failed',
        ]), 303);
    }

    private function schemaNotice(ServerRequestInterface $request): ResponseInterface
    {
        $labels = $this->languages->createFromUserPreferences($this->user());
        $view = $this->templates->create($request);
        $view->setTitle($labels->sL(self::LABELS . 'backend.title'));
        return $view->renderResponse('Backend/SchemaNotice')->withStatus(503);
    }

    private function user(): ?BackendUserAuthentication
    {
        $user = $GLOBALS['BE_USER'] ?? null;
        return $user instanceof BackendUserAuthentication && !empty($user->user['uid']) && $user->workspace === 0
            && ($user->isAdmin() || $user->check('tables_select', AnnouncementRepository::TABLE)) ? $user : null;
    }

    private function present(array $row): array
    {
        $row['amount'] = Amount::decimal((int)$row['amount_cents']) . ' ' . $row['currency'];
        $row['created'] = gmdate('Y-m-d H:i', (int)$row['crdate']);
        $row['received'] = $row['received_at'] ? gmdate('Y-m-d', (int)$row['received_at']) : '';
        $row['receiptDate'] = $row['receipt_sent_at'] ? gmdate('Y-m-d', (int)$row['receipt_sent_at']) : '';
        $row['receiptStatus'] = !$row['with_receipt'] ? 'none' : ($row['receipt_sent_at'] ? 'sent' : 'open');
        return $row;
    }
}
