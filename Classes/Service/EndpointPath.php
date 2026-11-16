<?php

declare(strict_types=1);

namespace Schmidtwebmedia\SepaDonate\Service;

use TYPO3\CMS\Core\Site\Entity\Site;
use TYPO3\CMS\Core\Site\Entity\SiteLanguage;

final class EndpointPath
{
    public const SUFFIX = '/api/sepa-donate/qr-code';

    public static function forSite(Site $site, mixed $language): string
    {
        $base = $language instanceof SiteLanguage ? $language->getBase() : $site->getBase();
        return rtrim($base->getPath(), '/') . self::SUFFIX;
    }
}
