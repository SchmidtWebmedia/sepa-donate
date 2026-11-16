<?php

declare(strict_types=1);

use Psr\Http\Message\ResponseInterface;
use Psr\Http\Message\ServerRequestInterface;
use Psr\Http\Server\RequestHandlerInterface;
use Psr\Log\NullLogger;
use Schmidtwebmedia\SepaDonate\Backend\AnnouncementAccess;
use Schmidtwebmedia\SepaDonate\Backend\AnnouncementCsv;
use Schmidtwebmedia\SepaDonate\Backend\AnnouncementList;
use Schmidtwebmedia\SepaDonate\Middleware\QrCodeEndpoint;
use Schmidtwebmedia\SepaDonate\Persistence\AnnouncementCleanup;
use Schmidtwebmedia\SepaDonate\Persistence\AnnouncementRepository;
use Schmidtwebmedia\SepaDonate\Persistence\SiteStorage;
use Schmidtwebmedia\SepaDonate\Service\AnnouncementMail;
use Schmidtwebmedia\SepaDonate\Service\FormTokenService;
use Schmidtwebmedia\SepaDonate\Service\MailService;
use Schmidtwebmedia\SepaDonate\Service\SepaConfigurationProvider;
use TYPO3\CMS\Core\Authentication\BackendUserAuthentication;
use TYPO3\CMS\Core\Cache\CacheManager;
use TYPO3\CMS\Core\Core\Bootstrap;
use TYPO3\CMS\Core\Core\SystemEnvironmentBuilder;
use TYPO3\CMS\Core\Database\ConnectionPool;
use TYPO3\CMS\Core\Http\ApplicationType;
use TYPO3\CMS\Core\Http\ServerRequest;
use TYPO3\CMS\Core\Routing\SiteMatcher;
use TYPO3\CMS\Extbase\Mvc\ExtbaseRequestParameters;
use TYPO3\CMS\Extbase\Mvc\Request;
use TYPO3\CMS\Fluid\Core\Rendering\RenderingContextFactory;
use TYPO3Fluid\Fluid\View\TemplateView;
use TYPO3\CMS\Core\Information\Typo3Version;
use TYPO3\CMS\Core\Localization\LanguageServiceFactory;
use TYPO3\CMS\Core\Locking\LockFactory;
use TYPO3\CMS\Core\Mail\Mailer;
use TYPO3\CMS\Core\Site\Entity\Site;
use TYPO3\CMS\Core\Site\SiteFinder;

$loader = require getcwd() . '/vendor/autoload.php';
SystemEnvironmentBuilder::run(0, SystemEnvironmentBuilder::REQUESTTYPE_CLI);
$container = Bootstrap::init($loader);
$GLOBALS['testContainer'] = $container;
$pool = $container->get(ConnectionPool::class);
$sites = $container->get(SiteFinder::class);
$site = $sites->getSiteByIdentifier('annual');
$endpoint = $container->get(QrCodeEndpoint::class);
$cache = $container->get(CacheManager::class);
$tokens = new FormTokenService($cache);
$repository = new AnnouncementRepository($pool);
$connection = $repository->connection();
$table = AnnouncementRepository::TABLE;
$languages = $container->get(LanguageServiceFactory::class);
$storage = new SiteStorage($pool, $sites);
$configuration = new SepaConfigurationProvider();

function check(bool $condition, string $message): void
{
    if (!$condition) {
        throw new RuntimeException($message);
    }
}

function submit(QrCodeEndpoint $endpoint, Site $site, array $params, string $ip = '192.0.2.1', int $lang = 1): array
{
    $language = $site->getLanguageById($lang);
    $url = rtrim((string)$language->getBase(), '/') . '/api/sepa-donate/qr-code';
    $request = new ServerRequest($url, 'POST', 'php://temp', ['Origin' => 'https://' . parse_url($url, PHP_URL_HOST)],
        ['REMOTE_ADDR' => $ip]);
    $route = $GLOBALS['testContainer']->get(SiteMatcher::class)->matchRequest($request);
    check($route->getSite()->getIdentifier() === $site->getIdentifier() && $route->getLanguage()->getLanguageId() === $lang,
        'TYPO3 SiteMatcher did not resolve the endpoint language and site for ' . $url);
    $request = $request->withAttribute('site', $site)
        ->withAttribute('language', $language)->withParsedBody($params);
    $response = $endpoint->process($request, new class implements RequestHandlerInterface {
        public function handle(ServerRequestInterface $request): ResponseInterface
        {
            throw new RuntimeException('Endpoint did not handle the request.');
        }
    });

    return [$response->getStatusCode(), json_decode((string)$response->getBody(), true, flags: JSON_THROW_ON_ERROR)];
}

if (($argv[1] ?? '') === 'worker') {
    echo json_encode(submit($endpoint, $site, ['formToken' => $argv[2], 'amount' => '8.31'], '192.0.2.2'), JSON_THROW_ON_ERROR);
    exit;
}

$pages = $pool->getConnectionForTable('pages');
foreach ([[1, 0, 1], [2, 1, 254], [3, 0, 1], [4, 3, 254]] as [$uid, $pid, $type]) {
    $pages->insert('pages', ['uid' => $uid, 'pid' => $pid, 'doktype' => $type, 'is_siteroot' => (int)($pid === 0),
        'perms_everybody' => 17, 'title' => 'Fixture ' . $uid]);
}
$first = $tokens->generate($site);
$second = $tokens->generate($site);
check($first !== $second, 'Two forms require distinct tokens.');
sleep(2);
$input = ['formToken' => $first, 'amount' => '100.01', 'email' => 'donor@example.org'];
[$code, $invalid] = submit($endpoint, $site, ['email' => 'invalid'] + $input);
check($code === 400 && $invalid['error'] === 'email_invalid', 'Expected stable validation error.');
check((int)$connection->count('*', $table, []) === 0, 'An invalid form inserted an announcement.');
[$code, $transfer] = submit($endpoint, $site, $input);
check($code === 200, 'The valid submission failed. ' . json_encode($transfer));
check($transfer['amount'] === '100.01', 'Wrong amount in response.');
check(submit($endpoint, $site, $input) === [200, $transfer], 'Replay changed transfer details.');
check(submit($endpoint, $site, ['amount' => '10'] + $input)[0] === 409, 'Changed replay payload accepted.');
$row = $connection->select(['*'], $table, ['purpose' => $transfer['purpose']])->fetchAssociative();
check($row !== false && (int)$row['amount_cents'] === 10001 && (int)$row['pid'] === 2, 'Wrong stored announcement.');
check($row['donor_mail_status'] === 'sent' && $row['operator_mail_status'] === 'failed', 'Mail channels were not isolated.'
    . json_encode([$row['donor_mail_status'], $row['operator_mail_status']]));
$mail = json_decode(file('var/mail.jsonl', FILE_IGNORE_NEW_LINES)[0], true, flags: JSON_THROW_ON_ERROR);
check($mail['subject'] === 'Überweisungsinformationen zu Ihrer Spende'
    && str_contains($mail['text'], 'Führen Sie die Überweisung bei Ihrer Bank aus.')
    && str_contains($mail['text'], $row['purpose']), 'German donor email failed.');

touch('var/accept-operator');
$mailFlow = new AnnouncementMail(new MailService($container->get(Mailer::class), $languages), $repository,
    $cache, $container->get(LockFactory::class), new NullLogger());
check($mailFlow->retry('operator', $row, $configuration->forSite($site)), 'Operator retry failed.');
check(!$mailFlow->retry('donor', $row, $configuration->forSite($site)), 'A sent donor message was retried.');
check(!$mailFlow->retry('operator', $row, $configuration->forSite($site)), 'Operator message was sent twice.');
$sent = file('var/mail.jsonl', FILE_IGNORE_NEW_LINES);
$mail = json_decode($sent[1], true, flags: JSON_THROW_ON_ERROR);
check(count($sent) === 2 && str_contains($mail['subject'], 'Donation announcement'), 'English operator retry failed.');

$commands = [];
for ($i = 0; $i < 2; ++$i) {
    $process = proc_open([PHP_BINARY, __FILE__, 'worker', $second], [1 => ['pipe', 'w'], 2 => STDERR], $pipes);
    $commands[] = [$process, $pipes[1]];
}
$results = [];
foreach ($commands as [$process, $stdout]) {
    $results[] = json_decode(stream_get_contents($stdout), true, flags: JSON_THROW_ON_ERROR);
    fclose($stdout);
    check(proc_close($process) === 0, 'Concurrent worker failed.');
}
check($results[0] === $results[1] && $results[0][0] === 200, 'Concurrent responses differ.');
check((int)$connection->count('*', $table, []) === 2, 'Concurrent requests created duplicate rows.');

$settings = $site->getConfiguration();
$settings['settings']['sepaDonate']['storage']['enabled'] = false;
$settings['settings']['sepaDonate']['mail']['to'] = '';
$settings['settings']['sepaDonate']['mail']['donorEnabled'] = false;
$noStorage = new Site('annual', 1, $settings);
$testToken = $tokens->generate($noStorage);
sleep(2);
$temporaryInput = ['formToken' => $testToken, 'amount' => '0.01'];
$temporary = submit($endpoint, $noStorage, $temporaryInput, '192.0.2.3');
check($temporary[0] === 200 && $temporary === submit($endpoint, $noStorage, $temporaryInput, '192.0.2.3'),
    'No-storage flow or replay failed.');
check((int)$connection->count('*', $table, []) === 2, 'The disabled-storage mode wrote a record.');

$admin = new BackendUserAuthentication();
$admin->workspace = 0;
$admin->user = ['uid' => 1, 'admin' => 1];
$editor = new BackendUserAuthentication();
$editor->workspace = 0;
$editor->user = ['uid' => 2, 'admin' => 0];
$access = new AnnouncementAccess($sites, $storage);
$list = new AnnouncementList($repository, $access);
check($access->allowed($admin, $row, true), 'Administrator unexpectedly denied for the correct site.');
check(!$access->allowed($editor, $row), 'Editor without table access could read a record.');
check(!$access->allowed($admin, ['site_identifier' => 'other'] + $row), 'Mismatched site was accepted.');
$filters = AnnouncementList::filters(['search' => 'donor@example.org', 'site' => 'annual']);
$rows = iterator_to_array($list->filtered($list->scope($admin), $filters));
check(count($rows) === 1 && $rows[0]['purpose'] === $row['purpose'], 'List filters do not return the expected row.');
$csv = fopen('php://temp', 'w+b');
AnnouncementCsv::write($csv, $rows, $languages->create('de_DE'));
rewind($csv);
check(str_contains(stream_get_contents($csv), 'Verwendungszweck'), 'CSV headings were not localized.');

$connection->update($table, ['crdate' => time() - 172800, 'deleted' => 1], ['uid' => $row['uid']]);
$connection->update($table, ['crdate' => time() - 172800, 'payment_status' => 'received', 'received_at' => time()],
    ['purpose' => $results[0][1]['purpose']]);
$cleanup = new AnnouncementCleanup($repository, $storage);
check($cleanup->run($site, 2, 0, false) === 0, 'Zero retention deleted records.');
check($cleanup->run($site, 2, 1, true) === 1 && (int)$connection->fetchOne('SELECT COUNT(*) FROM ' . $table) === 2,
    'Dry run did not count the soft-deleted eligible row.');
check($cleanup->run($site, 2, 1, false) === 1 && (int)$connection->count('*', $table, []) === 1,
    'Cleanup failed to preserve confirmed payments or remove the soft-deleted row.');

$renderer = $container->get(RenderingContextFactory::class);
$paths = ['templateRootPaths' => [dirname(__DIR__, 2) . '/Resources/Private/Templates']];
foreach ([0 => 'Prepare bank transfer', 1 => 'Überweisung vorbereiten'] as $languageId => $text) {
    $frontendRequest = (new ServerRequest((string)$site->getLanguageById($languageId)->getBase(), 'GET'))
        ->withAttribute('applicationType', SystemEnvironmentBuilder::REQUESTTYPE_FE)
        ->withAttribute('site', $site)
        ->withAttribute('language', $site->getLanguageById($languageId));
    $extbaseRequest = (new Request($frontendRequest->withAttribute('extbase', new ExtbaseRequestParameters())))->withControllerExtensionName('SepaDonate');
    check(ApplicationType::fromRequest($extbaseRequest)->isFrontend(), 'Expected frontend context.');
    $fluid = new TemplateView($renderer->create($paths, $extbaseRequest));
    $fluid->assignMultiple(['formToken' => $first, 'amounts' => [25], 'emailMode' => 'optional',
        'receiptEnabled' => true, 'endpointPath' => '/support/api/sepa-donate/qr-code',
        'donationSettings' => ['iban' => 'DE89370400440532013000', 'recipient' => 'Test & Partners']]);
    $html = $fluid->render('Donation/Form');
    check(str_contains($html, $text) && str_contains($html, 'data-sepa-email-field="optional"')
        && str_contains($html, 'Test &amp; Partners'), 'Frontend template render, labels or escaping failed.');
}
$admin->user['lang'] = 'de';
$GLOBALS['BE_USER'] = $admin;
$backendRequest = (new ServerRequest('https://example.org/typo3/', 'GET'))
    ->withAttribute('applicationType', SystemEnvironmentBuilder::REQUESTTYPE_BE);
$fluid = new TemplateView($renderer->create($paths, $backendRequest));
$fluid->getRenderingContext()->getTemplatePaths()->setTemplatePathAndFilename(
    dirname(__DIR__, 2) . '/Resources/Private/Templates/Backend/Announcements.html',
);
$html = $fluid->renderSection('Content', [
    'filters' => AnnouncementList::filters([]), 'sites' => ['annual'],
    'paymentOptions' => ['pending'], 'receiptOptions' => ['none'], 'dateFilters' => ['from'],
    'columns' => ['purpose'],
    'rows' => [['payment_status' => 'received', 'receiptStatus' => 'none',
        'operator_mail_status' => 'failed', 'donor_mail_status' => 'sent']],
]);
check(str_contains($html, 'Spendenankündigungen') && str_contains($html, 'Zahlung eingegangen')
    && str_contains($html, 'Gefilterte Spendenankündigungen'), 'Backend template render or labels failed.');

$connection->executeStatement('DROP TABLE ' . $table);
$failure = submit($endpoint, $site, ['formToken' => $tokens->generate($site), 'amount' => '7'], '192.0.2.4');
check($failure === [503, ['error' => 'processing_failed']], 'Storage failure was reported as success.');

echo 'TYPO3 ' . (new Typo3Version())->getVersion() . " workflow checks passed\n";
