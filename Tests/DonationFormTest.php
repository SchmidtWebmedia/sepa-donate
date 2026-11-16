<?php

declare(strict_types=1);

require_once __DIR__ . '/../Classes/Service/DonationForm.php';

use Schmidtwebmedia\SepaDonate\Service\DonationForm;

$address = ['firstname' => '李', 'lastname' => 'O’Connor', 'street' => '12 B Rue de l’Église',
    'postalcode' => 'SW1A 1AA', 'location' => 'Montréal'];
$receipt = ['withReceipt' => '1', 'address' => $address];
foreach (['receipt', 'optional', 'required'] as $mode) {
    foreach ([true, false] as $enabled) {
        foreach ([[], $receipt] as $request) {
            foreach (['', 'invalid', 'donor@example.org'] as $email) {
                $wantsReceipt = $enabled && $request === $receipt;
                $showsEmail = $wantsReceipt || $mode !== 'receipt';
                $expected = match (true) {
                    $showsEmail && $email === 'invalid' => 'email_invalid',
                    $email === '' && ($wantsReceipt || $mode === 'required') => 'email_required',
                    default => ['email' => $showsEmail ? $email : '', 'address' => $wantsReceipt ? $address : [],
                        'withReceipt' => $wantsReceipt],
                };
                try {
                    $actual = DonationForm::contact($request + ['email' => $email],
                        ['emailMode' => $mode, 'receiptEnabled' => $enabled]);
                } catch (InvalidArgumentException $e) {
                    $actual = $e->getMessage();
                }
                if ($expected !== $actual) {
                    throw new RuntimeException("Contact validation differs for mode: $mode");
                }
            }
        }
    }
}
$oldRequest = $receipt;
$oldRequest['address']['email'] = 'old@example.org';
if (DonationForm::contact($oldRequest, ['emailMode' => 'receipt', 'receiptEnabled' => true])['email'] !== 'old@example.org'
    || DonationForm::privacyLink('javascript:alert(1)') !== ''
    || DonationForm::privacyLink('t3://page?uid=21') !== 't3://page?uid=21'
) {
    throw new RuntimeException('Unexpected legacy email or privacy link handling');
}
echo "Donation form checks passed\n";
