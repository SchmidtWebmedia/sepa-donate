<?php

declare(strict_types=1);

require_once __DIR__ . '/../Classes/Service/Amount.php';

use Schmidtwebmedia\SepaDonate\Service\Amount;

foreach ([['0.01', 1, '0.01'], ['1', 100, '1.00'], ['123.4', 12340, '123.40'],
    ['999999999.99', 99999999999, '999999999.99']] as [$input, $cents, $decimal]) {
    if (Amount::parse($input) !== $cents || Amount::decimal($cents) !== $decimal) {
        throw new RuntimeException("Amount conversion failed: $input");
    }
}
foreach (['0', '-1', '0.001', '1e2', '1,23', '1000000000', '1.00' . "\n", [], 12] as $invalid) {
    if (Amount::parse($invalid) !== null) {
        throw new RuntimeException('Accepted an invalid amount');
    }
}
echo "Exact amount checks passed\n";
