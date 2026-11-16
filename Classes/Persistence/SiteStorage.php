<?php

declare(strict_types=1);

namespace Schmidtwebmedia\SepaDonate\Persistence;

use TYPO3\CMS\Core\Database\ConnectionPool;
use TYPO3\CMS\Core\Exception\SiteNotFoundException;
use TYPO3\CMS\Core\Site\Entity\Site;
use TYPO3\CMS\Core\Site\SiteFinder;

final class SiteStorage
{
    public function __construct(
        private readonly ConnectionPool $pool,
        private readonly SiteFinder $siteFinder,
    ) {}

    public function page(Site $site, int $pid): ?array
    {
        if ($pid <= 0) {
            return null;
        }
        $page = $this->pool->getConnectionForTable('pages')->select(['*'], 'pages', [
            'uid' => $pid,
            'deleted' => 0,
            'doktype' => 254,
            'sys_language_uid' => 0,
        ])->fetchAssociative();
        if ($page === false) {
            return null;
        }

        try {
            $owner = $this->siteFinder->getSiteByPageId($pid);
        } catch (SiteNotFoundException) {
            return null;
        }

        return $owner->getIdentifier() === $site->getIdentifier() ? $page : null;
    }
}
