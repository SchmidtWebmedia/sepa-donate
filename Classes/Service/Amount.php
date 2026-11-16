<?php

declare(strict_types=1);

namespace Schmidtwebmedia\SepaDonate\Service;

final class Amount
{
    public static function parse(mixed $value): ?int
    {
        if (!is_string($value) || !preg_match('/^([0-9]{1,9})(?:\.([0-9]{1,2}))?$/D', $value, $parts)) {
            return null;
        }

        $cents = (int)$parts[1] * 100 + (int)str_pad($parts[2] ?? '', 2, '0');
        return $cents > 0 ? $cents : null;
    }

    public static function decimal(int $cents): string
    {
        return sprintf('%d.%02d', intdiv($cents, 100), $cents % 100);
    }
}
