<?php

declare(strict_types=1);

use Psr\Http\Message\ResponseInterface;
use Psr\Http\Message\ServerRequestInterface;
use Psr\Http\Server\RequestHandlerInterface;
use Psr\Log\NullLogger;
use Schmidtwebmedia\SepaDonate\Backend\AnnouncementAccess;
use Schmidtwebmedia\SepaDonate\Backend\AnnouncementCsv;
use Schmidtwebmedia\SepaDonate\Backend\AnnouncementList;
use Schmidtwebmedia\SepaDonate\Backend\AnnouncementsController;
use Schmidtwebmedia\SepaDonate\Middleware\QrCodeEndpoint;
use Schmidtwebmedia\SepaDonate\Persistence\AnnouncementCleanup;
use Schmidtwebmedia\SepaDonate\Persistence\AnnouncementRepository;
use Schmidtwebmedia\SepaDonate\Persistence\SiteStorage;
use Schmidtwebmedia\SepaDonate\Service\AnnouncementMail;
use Schmidtwebmedia\SepaDonate\Service\FormMessages;
use Schmidtwebmedia\SepaDonate\Service\FormTokenService;
use Schmidtwebmedia\SepaDonate\Service\MailService;
use Schmidtwebmedia\SepaDonate\Service\SepaConfigurationProvider;
use TYPO3\CMS\Core\Authentication\BackendUserAuthentication;
use TYPO3\CMS\Core\Cache\CacheManager;
use TYPO3\CMS\Core\Core\Bootstrap;
use TYPO3\CMS\Core\Core\SystemEnvironmentBuilder;
use TYPO3\CMS\Core\Database\ConnectionPool;
use TYPO3\CMS\Core\FormProtection\FormProtectionFactory;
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
use TYPO3\CMS\Core\Page\AssetCollector;
use TYPO3\CMS\Core\Page\AssetRenderer;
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
    echo json_encode(submit($endpoint, $site, ['formToken' => $argv[2], 'amount' => '8.31',
        'email' => 'donor@example.org'], '192.0.2.2'), JSON_THROW_ON_ERROR);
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
$input = [
    'formToken' => $first,
    'amount' => '100.01',
    'email' => 'donor@example.org',
    'withReceipt' => '1',
    'address' => ['firstname' => 'Élodie', 'lastname' => 'Marin', 'street' => '5 rue de Rome',
        'postalcode' => 'H2X 1Y4', 'location' => 'Montréal'],
];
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
$image = $mail['attachments'][0] ?? [];
check(count($mail['attachments']) === 1 && $image['type'] === 'image/png'
    && $image['disposition'] === 'inline' && $image['png'] && $image['dimensions'] === [400, 400]
    && str_contains($mail['html'], 'cid:' . $image['cid'])
    && str_contains($mail['html'], $row['purpose'])
    && str_contains($mail['html'], 'Example &amp; &lt;Association&gt;')
    && !str_contains($mail['html'], '<Association>')
    && str_contains($mail['mime'], 'multipart/alternative')
    && str_contains($mail['mime'], 'multipart/related'),
    'Donor email does not contain matching HTML, plain text and inline PNG MIME parts.');

touch('var/accept-operator');
$mailFlow = new AnnouncementMail(new MailService($container->get(Mailer::class), $languages, new \Schmidtwebmedia\SepaDonate\Service\QrCodeService()), $repository,
    $cache, $container->get(LockFactory::class), new NullLogger());
check($mailFlow->retry('operator', $row, $configuration->forSite($site)), 'Operator retry failed.');
check(!$mailFlow->retry('donor', $row, $configuration->forSite($site)), 'A sent donor message was retried.');
check(!$mailFlow->retry('operator', $row, $configuration->forSite($site)), 'Operator message was sent twice.');
$sent = file('var/mail.jsonl', FILE_IGNORE_NEW_LINES);
$mail = json_decode($sent[1], true, flags: JSON_THROW_ON_ERROR);
check(count($sent) === 2 && str_contains($mail['subject'], 'Donation announcement'), 'English operator retry failed.');
check($mail['html'] === null && $mail['attachments'] === [], 'Operator mail unexpectedly contains HTML or a QR image.');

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
$concurrent = $connection->select(['*'], $table, ['purpose' => $results[0][1]['purpose']])->fetchAssociative();
check($concurrent['donor_mail_status'] === 'limited' && $concurrent['operator_mail_status'] === 'sent',
    'Recipient rate limit did not isolate the mail channels.');

$settings = $site->getConfiguration();
$settings['settings']['sepaDonate']['storage']['enabled'] = false;
$settings['settings']['sepaDonate']['mail']['to'] = '';
$settings['settings']['sepaDonate']['mail']['donorEnabled'] = true;
$noStorage = new Site('annual', 1, $settings);
$testToken = $tokens->generate($noStorage);
sleep(2);
$temporaryInput = ['formToken' => $testToken, 'amount' => '0.01', 'email' => 'temporary@example.org'];
$mailCount = count(file('var/mail.jsonl'));
$temporary = submit($endpoint, $noStorage, $temporaryInput, '192.0.2.3', 0);
check($temporary[0] === 200 && $temporary === submit($endpoint, $noStorage, $temporaryInput, '192.0.2.3', 0),
    'No-storage flow or replay failed.');
$temporaryMails = file('var/mail.jsonl', FILE_IGNORE_NEW_LINES);
check(count($temporaryMails) === $mailCount + 1
    && json_decode(end($temporaryMails), true)['subject'] === 'Bank transfer information for your donation',
    'The no-storage replay re-sent mail or did not use English.');
check((int)$connection->count('*', $table, []) === 2, 'The disabled-storage mode wrote a record.');

$admin = new class extends BackendUserAuthentication {
    public function setAndSaveSessionData($key, $data) {}
    public function getModuleData($module, $type = ''): mixed { return null; }

    public function getSessionData($key)
    {
        return $key === 'formProtectionSessionToken' ? 'integration-test-session' : null;
    }
};
$admin->workspace = 0;
$admin->user = ['uid' => 1, 'admin' => 1];
$editor = new BackendUserAuthentication();
$editor->workspace = 0;
$editor->user = ['uid' => 2, 'admin' => 0];
$access = new AnnouncementAccess($sites, $storage);
$list = new AnnouncementList($repository, $access);
check($access->allowed($admin, $row, true), 'Administrator unexpectedly denied for the correct site.');
check(!$access->allowed($editor, $row), 'Editor without table access could read a record.');
$editor->userGroupsUID = [1];
$editor->groupData = ['tables_select' => $table, 'webmounts' => '3'];
check(!$access->allowed($editor, $row), 'Editor outside the site could read a record.');
$editor->setWebmounts([1]);
check($access->allowed($editor, $row) && !$access->allowed($editor, $row, true), 'Read-only grant was not respected.');
$editor->groupData['tables_modify'] = $table;
check($access->allowed($editor, $row, true), 'Correct folder and table permissions did not grant write access.');
check(!$access->allowed($admin, ['site_identifier' => 'other'] + $row), 'Mismatched site was accepted.');
check($storage->page($site, 4) === null, 'Storage accepted a folder from another site.');
$filters = AnnouncementList::filters(['search' => 'Élodie Marin', 'site' => 'annual']);
$rows = iterator_to_array($list->filtered($list->scope($admin), $filters));
check(count($rows) === 1 && $rows[0]['purpose'] === $row['purpose'], 'List filters do not return the expected row.');
$csv = fopen('php://temp', 'w+b');
AnnouncementCsv::write($csv, $rows, $languages->create('de_DE'));
rewind($csv);
check(str_contains(stream_get_contents($csv), 'Verwendungszweck'), 'CSV headings were not localized.');

$GLOBALS['BE_USER'] = $admin;
$controller = $container->get(AnnouncementsController::class);
$actionRequest = (new ServerRequest('https://example.org/typo3/', 'POST'))
    ->withAttribute('applicationType', SystemEnvironmentBuilder::REQUESTTYPE_BE);
$uid = (int)$row['uid'];
$actionParams = ['record' => $uid, 'action' => 'receive', 'receivedDate' => '2026-01-02'];
check($controller->change($actionRequest->withParsedBody($actionParams))->getStatusCode() === 403,
    'Backend change was allowed without form protection.');
$actionParams['formToken'] = $container->get(FormProtectionFactory::class)->createFromRequest($actionRequest)
    ->generateToken('web_sepa_donate', 'change', (string)$uid);
check($controller->change($actionRequest->withParsedBody($actionParams))->getStatusCode() === 303,
    'Backend payment action did not redirect.');
$record = $connection->select(['*'], $table, ['uid' => $uid])->fetchAssociative();
check($record['payment_status'] === 'received' && (int)$record['received_at'] > 0
    && (int)$record['receipt_sent_at'] === 0, 'Backend payment action changed the separate receipt state.');
$controller->change($actionRequest->withParsedBody([
    'action' => 'receipt_sent', 'receiptDate' => '2026-01-03',
] + $actionParams));
$record = $connection->select(['*'], $table, ['uid' => $uid])->fetchAssociative();
check($record['payment_status'] === 'received' && (int)$record['receipt_sent_at'] > 0,
    'The backend did not persist receipt dispatch separately.');
$controller->change($actionRequest->withParsedBody(['action' => 'undo_receipt'] + $actionParams));
$controller->change($actionRequest->withParsedBody(['action' => 'undo_receive'] + $actionParams));
$record = $connection->select(['*'], $table, ['uid' => $uid])->fetchAssociative();
check($record['payment_status'] === 'pending' && (int)$record['received_at'] === 0,
    'Backend payment reversal failed.');
$exportRequest = (new ServerRequest('https://example.org/typo3/', 'GET'))->withQueryParams(['site' => 'annual']);
$export = $controller->export($exportRequest);
check($export->getStatusCode() === 200 && str_contains((string)$export->getBody(), $row['purpose']),
    'Backend CSV export did not contain the permitted row.');
$controller->change($actionRequest->withParsedBody(['action' => 'delete'] + $actionParams));
check((int)$connection->fetchOne('SELECT deleted FROM ' . $table . ' WHERE uid = ?', [$uid]) === 1,
    'Backend delete did not use soft deletion.');
$connection->update($table, ['crdate' => time() - 172800], ['uid' => $uid]);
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
$assets = $container->get(AssetCollector::class);
$messages = new FormMessages($languages, $assets);
$expectedUi = [
    0 => ['Prepare bank transfer', 'Enter a valid email address.'],
    1 => ['Überweisung vorbereiten', 'Geben Sie eine gültige E-Mail-Adresse ein.'],
    2 => ['Prepare bank transfer', 'Enter a valid email address.'],
];
foreach ($expectedUi as $languageId => [$text, $validation]) {
    $messages->register($site->getLanguageById($languageId));
    $bundle = $assets->getInlineJavaScripts()['sepa-donate-messages'];
    check(json_decode($bundle['source'], true, flags: JSON_THROW_ON_ERROR)['email_invalid'] === $validation,
        'The language of JavaScript validation does not match the form.');
    check(str_contains($container->get(AssetRenderer::class)->renderInlineJavaScript(), 'type="application/json"'),
        'The JSON translations were not emitted as an HTML data script.');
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
$GLOBALS['BE_USER'] = $admin;
$backendRequest = (new ServerRequest('https://example.org/typo3/', 'GET'))
    ->withAttribute('applicationType', SystemEnvironmentBuilder::REQUESTTYPE_BE);
foreach ([
    'en' => ['Donation announcements', 'Payment received'],
    'de' => ['Spendenankündigungen', 'Zahlung eingegangen'],
] as $locale => [$title, $payment]) {
    $admin->user['lang'] = $locale;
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
    check(str_contains($html, $title) && str_contains($html, $payment),
        'Backend template render or labels failed.');
}

$labelPrefix = 'LLL:EXT:sepa_donate/Resources/Private/Language/locallang.xlf:';
check($languages->create('de_DE')->sL($labelPrefix . 'settings.storage.pid') === 'UID des Speicherordners',
    'German Site Setting label is missing.');
check($languages->create('fr_FR')->sL($labelPrefix . 'mail.donor.subject') === 'Bank transfer information for your donation',
    'A missing translation did not fall back to English.');

check($repository->hasCompleteSchema(), 'The current schema was not recognized.');
$admin->user['lang'] = 'en';
$GLOBALS['LANG'] = $languages->createFromUserPreferences($admin);
$schemaRequest = $backendRequest->withAttribute('route', new \TYPO3\CMS\Backend\Routing\Route('/', [
    'packageName' => 'schmidtwebmedia/sepa-donate',
    '_identifier' => 'web_sepa_donate',
]));
$schemaRequest = $schemaRequest->withAttribute('normalizedParams',
    \TYPO3\CMS\Core\Http\NormalizedParams::createFromRequest($schemaRequest));
$GLOBALS['TYPO3_REQUEST'] = $schemaRequest;
$connection->executeStatement('ALTER TABLE ' . $table . ' RENAME COLUMN site_identifier TO missing_site');
check(!$repository->hasCompleteSchema(), 'A missing required column was not detected.');
foreach (['index', 'export'] as $method) {
    $notice = $controller->$method($schemaRequest);
    check($notice->getStatusCode() === 503 && str_contains((string)$notice->getBody(), 'database needs an update'),
        'Missing column did not produce the backend update notice.');
}
$connection->executeStatement('ALTER TABLE ' . $table . ' RENAME COLUMN missing_site TO site_identifier');
check($repository->hasCompleteSchema(), 'The updated schema was not detected without a restart.');
$connection->executeStatement('DROP TABLE ' . $table);
check(!$repository->hasCompleteSchema(), 'A missing table was not detected.');
check($controller->index($schemaRequest)->getStatusCode() === 503, 'Missing table did not produce the update notice.');
$failure = submit($endpoint, $site, ['formToken' => $tokens->generate($site), 'amount' => '7'], '192.0.2.4');
check($failure === [503, ['error' => 'processing_failed']], 'Storage failure was reported as success.');

echo 'TYPO3 ' . (new Typo3Version())->getVersion() . " workflow checks passed\n";
