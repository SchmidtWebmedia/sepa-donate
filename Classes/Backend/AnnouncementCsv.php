<?php

declare(strict_types=1);

namespace Schmidtwebmedia\SepaDonate\Backend;

use Schmidtwebmedia\SepaDonate\Service\Amount;
use TYPO3\CMS\Core\Localization\LanguageService;

final class AnnouncementCsv
{
    public static function write($stream, iterable $rows, LanguageService $language): void
    {
        $label = static fn(string $key): string => $language->sL(AnnouncementsController::LABELS . $key);
        $columns = ['created', 'site', 'purpose', 'amount', 'currency', 'email', 'firstname', 'lastname', 'street',
            'postalcode', 'city', 'payment', 'received', 'receipt', 'receiptDate', 'operatorMail', 'donorMail'];
        fwrite($stream, "\xEF\xBB\xBF");
        self::line($stream, array_map(static fn(string $key): string => $label('backend.field.' . $key), $columns));
        foreach ($rows as $row) {
            self::line($stream, [
                gmdate('Y-m-d\TH:i:s\Z', (int)$row['crdate']),
                $row['site_identifier'],
                $row['purpose'],
                Amount::decimal((int)$row['amount_cents']),
                $row['currency'],
                $row['email'],
                $row['firstname'],
                $row['lastname'],
                $row['street'],
                $row['postalcode'],
                $row['location'],
                $label('backend.payment.' . $row['payment_status']),
                $row['received_at'] ? gmdate('Y-m-d', (int)$row['received_at']) : '',
                $label('backend.receipt.' . (!$row['with_receipt'] ? 'none' : ($row['receipt_sent_at'] ? 'sent' : 'open'))),
                $row['receipt_sent_at'] ? gmdate('Y-m-d', (int)$row['receipt_sent_at']) : '',
                $label('backend.mail.' . $row['operator_mail_status']),
                $label('backend.mail.' . $row['donor_mail_status']),
            ]);
        }
    }

    public static function line($stream, array $values): void
    {
        $escaped = array_map(
            static fn(string $value): string => preg_match('/^(?:[\t\r\n]|[\p{Z}\p{C}]*[=+\-@＝＋－＠])/u', $value)
                ? "'" . $value : $value,
            $values,
        );
        if (fputcsv($stream, $escaped, ',', '"', '', "\r\n") === false) {
            throw new \RuntimeException('Could not write the donation CSV.');
        }
    }
}
