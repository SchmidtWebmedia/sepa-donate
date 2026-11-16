<?php

declare(strict_types=1);

namespace Schmidtwebmedia\SepaDonate\Service;

use TYPO3\CMS\Core\Site\Entity\Site;

final class SepaConfigurationProvider
{
    private const DEFAULT_AMOUNTS = [10, 25, 50, 100];

    public function forSite(Site $site): array
    {
        $settings = $site->getSettings();

        $emailMode = $settings->get('sepaDonate.form.emailMode', 'receipt');
        $storageEnabled = self::boolean($site, 'storage.enabled', false);
        $storagePid = self::nonNegativeInteger($settings->get('sepaDonate.storage.pid', 0));
        $retentionDays = self::nonNegativeInteger($settings->get('sepaDonate.storage.retentionDays', 0));
        if (!in_array($emailMode, ['receipt', 'optional', 'required'], true)
            || $storagePid === null || $retentionDays === null
            || (($storageEnabled || $retentionDays > 0) && $storagePid === 0)
        ) {
            throw new \DomainException('Invalid SEPA Donate site settings.');
        }

        return [
            'iban' => trim((string)$settings->get('sepaDonate.iban')),
            'bic' => trim((string)$settings->get('sepaDonate.bic')),
            'recipient' => trim((string)$settings->get('sepaDonate.recipient')),
            'buttonBarAmounts' => $this->parseAmounts(
                (string)$settings->get('sepaDonate.buttonBarAmounts')
            ),
            'emailMode' => $emailMode,
            'receiptEnabled' => self::boolean($site, 'form.receiptEnabled', true),
            'privacyLink' => trim((string)$settings->get('sepaDonate.form.privacyLink', '')),
            'operatorMailEnabled' => self::boolean($site, 'mail.operatorEnabled', true),
            'donorMailEnabled' => self::boolean($site, 'mail.donorEnabled', false),
            'mailFromAddress' => trim((string)$settings->get('sepaDonate.mail.fromAddress', '')),
            'mailFromName' => trim((string)$settings->get('sepaDonate.mail.fromName', '')),
            'mailReplyTo' => trim((string)$settings->get('sepaDonate.mail.replyTo', '')),
            'storageEnabled' => $storageEnabled,
            'storagePid' => $storagePid,
            'retentionDays' => $retentionDays,
            'mailTo' => trim((string)$settings->get('sepaDonate.mail.to')),
        ];
    }

    private static function nonNegativeInteger(mixed $value): ?int
    {
        if (!is_int($value) && (!is_string($value) || !preg_match('/^(?:0|[1-9][0-9]*)$/D', $value))) {
            return null;
        }

        $parsed = filter_var($value, FILTER_VALIDATE_INT, ['options' => ['min_range' => 0]]);
        return $parsed === false ? null : $parsed;
    }

    private static function boolean(Site $site, string $key, bool $default): bool
    {
        $value = $site->getSettings()->get('sepaDonate.' . $key, $default);
        if (is_bool($value) || in_array($value, [0, 1, '0', '1', 'false', 'true'], true)) {
            return filter_var($value, FILTER_VALIDATE_BOOL);
        }

        throw new \DomainException('Invalid SEPA Donate boolean setting: ' . $key);
    }

    /**
     * @return list<int>
     */
    private function parseAmounts(string $configuredAmounts): array
    {
        $amounts = [];

        foreach (explode(',', $configuredAmounts) as $configuredAmount) {
            $amount = filter_var(
                trim($configuredAmount),
                FILTER_VALIDATE_INT,
                ['options' => ['min_range' => 1, 'max_range' => 999999999]]
            );

            if ($amount !== false) {
                $amounts[] = $amount;
            }
        }

        return $amounts !== []
            ? array_values(array_unique($amounts))
            : self::DEFAULT_AMOUNTS;
    }
}
