<?php

declare(strict_types=1);

namespace Schmidtwebmedia\SepaDonate\Service;

final class DonationForm
{
    public const ADDRESS_FIELDS = ['firstname', 'lastname', 'street', 'postalcode', 'location'];

    /** @return array{email: string, address: array, withReceipt: bool} */
    public static function contact(array $params, array $configuration): array
    {
        $withReceipt = $configuration['receiptEnabled'] && ($params['withReceipt'] ?? null) === '1';
        $input = $params['address'] ?? [];
        $address = [];
        if ($withReceipt) {
            foreach (self::ADDRESS_FIELDS as $field) {
                $value = is_array($input) ? ($input[$field] ?? '') : '';
                if (!is_string($value) || trim($value) === '' || mb_strlen($value) > 255
                    || !mb_check_encoding($value, 'UTF-8') || preg_match('/[\x00-\x1f\x7f]/', $value)
                ) {
                    throw new \InvalidArgumentException('address_invalid');
                }
                $address[$field] = trim($value);
            }
        }

        $email = '';
        if ($withReceipt || $configuration['emailMode'] !== 'receipt') {
            // Older overrides submit the same input under address[email].
            $value = $params['email'] ?? ($withReceipt && is_array($input) ? ($input['email'] ?? '') : '');
            if (!is_string($value)) {
                throw new \InvalidArgumentException('email_invalid');
            }
            $email = trim($value);
            if ($email === '' && ($withReceipt || $configuration['emailMode'] === 'required')) {
                throw new \InvalidArgumentException('email_required');
            }
            if ($email !== '' && (strlen($email) > 254 || !filter_var($email, FILTER_VALIDATE_EMAIL))) {
                throw new \InvalidArgumentException('email_invalid');
            }
        }

        return compact('email', 'address', 'withReceipt');
    }

    public static function privacyLink(string $link): string
    {
        if (preg_match('~^(?:[1-9][0-9]*|t3://page\?uid=[1-9][0-9]*)(?:#[A-Za-z0-9_.:-]+)?$~D', $link)) {
            return $link;
        }
        if (preg_match('~^https?://~i', $link) && filter_var($link, FILTER_VALIDATE_URL)) {
            return $link;
        }
        return '';
    }
}
