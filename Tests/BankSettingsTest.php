<?php

declare(strict_types=1);

$project = getenv('SEPA_TEST_PROJECT');
if (!$project) {
    // Requires an installed TYPO3 Composer project, like the integration tests.
    echo "Bank settings checks require SEPA_TEST_PROJECT\n";
    exit(0);
}
require $project . '/vendor/autoload.php';
require_once __DIR__ . '/../Classes/Service/SepaConfigurationProvider.php';

use Schmidtwebmedia\SepaDonate\Service\SepaConfigurationProvider;
use TYPO3\CMS\Core\Site\Entity\Site;

function settings(string $iban, string $bic): array
{
    return (new SepaConfigurationProvider())->forSite(new Site('test', 1, [
        'base' => 'https://example.org/',
        'settings' => ['sepaDonate' => ['iban' => $iban, 'bic' => $bic]],
    ]));
}
$valid = settings("de89 3704 0044 0532 0130 00", 'cobadeffxxx');
if ($valid['iban'] !== 'DE89370400440532013000' || $valid['bic'] !== 'COBADEFFXXX'
    || settings('GB82WEST12345698765432', '')['bic'] !== ''
) {
    throw new RuntimeException('Bank normalization failed.');
}
foreach ([
    ['NOT-AN-IBAN', 'COBADEFFXXX'],
    ['DE00370400440532013000', 'COBADEFFXXX'],
    ['DE8937040044053201300', 'COBADEFFXXX'],
    ['XX89370400440532013000', 'COBADEFFXXX'],
    ['DE89370400440532013000', 'NOT-A-BIC'],
] as [$iban, $bic]) {
    try {
        settings($iban, $bic);
    } catch (DomainException) {
        continue;
    }
    throw new RuntimeException('Invalid bank settings accepted.');
}
echo "Bank validation and normalization checks passed\n";
