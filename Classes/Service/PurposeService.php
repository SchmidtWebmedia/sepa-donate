<?php

declare(strict_types=1);

namespace Schmidtwebmedia\SepaDonate\Service;

class PurposeService
{
    public static function generate(string $operationId): string
    {
        return 'SPENDE-' . strtoupper(substr($operationId, 0, 32));
    }
}
