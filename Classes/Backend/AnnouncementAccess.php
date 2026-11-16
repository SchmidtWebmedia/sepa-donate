<?php

declare(strict_types=1);

namespace Schmidtwebmedia\SepaDonate\Backend;

use Schmidtwebmedia\SepaDonate\Persistence\AnnouncementRepository;
use Schmidtwebmedia\SepaDonate\Persistence\SiteStorage;
use TYPO3\CMS\Core\Authentication\BackendUserAuthentication;
use TYPO3\CMS\Core\Site\SiteFinder;
use TYPO3\CMS\Core\Type\Bitmask\Permission;

final class AnnouncementAccess
{
    public function __construct(
        private readonly SiteFinder $sites,
        private readonly SiteStorage $storage,
    ) {}

    public function allowed(BackendUserAuthentication $user, array $row, bool $write = false): bool
    {
        if ($user->workspace !== 0
            || (!$user->isAdmin() && (!$user->check('tables_select', AnnouncementRepository::TABLE)
                || ($write && !$user->check('tables_modify', AnnouncementRepository::TABLE))))
        ) {
            return false;
        }

        $site = $this->sites->getAllSites()[$row['site_identifier']] ?? null;
        $page = $site === null ? null : $this->storage->page($site, (int)$row['pid']);
        if ($page === null) {
            return false;
        }

        return $user->isAdmin() || ($user->isInWebMount($page)
            && $user->doesUserHaveAccess($page, Permission::PAGE_SHOW | ($write ? Permission::CONTENT_EDIT : 0)));
    }
}
