<?php

declare(strict_types=1);

namespace Schmidtwebmedia\SepaDonate\Persistence;

use TYPO3\CMS\Core\Database\Connection;
use TYPO3\CMS\Core\Site\Entity\Site;

final class AnnouncementCleanup
{
    public function __construct(
        private readonly AnnouncementRepository $repository,
        private readonly SiteStorage $storage,
    ) {}

    public function run(Site $site, int $configuredPid, int $retentionDays, bool $dryRun): int
    {
        if ($retentionDays === 0) {
            return 0;
        }
        if ($this->storage->page($site, $configuredPid) === null) {
            throw new \DomainException('Invalid storage folder for cleanup.');
        }
        $now = time();
        // A retention period before the Unix epoch cannot match any row.
        if ($retentionDays >= intdiv($now, 86400) + 1) {
            return 0;
        }

        $cutoff = $now - $retentionDays * 86400;
        $connection = $this->repository->connection();
        $folderQuery = $connection->createQueryBuilder();
        $folderQuery->getRestrictions()->removeAll();
        $siteId = $site->getIdentifier();
        $folders = $folderQuery->select('pid')->distinct()->from(AnnouncementRepository::TABLE)
            ->where($folderQuery->expr()->eq('site_identifier', $folderQuery->createNamedParameter($siteId)))
            ->executeQuery()->fetchFirstColumn();

        $total = 0;
        foreach ($folders as $pid) {
            if ($this->storage->page($site, (int)$pid) === null) {
                continue;
            }

            // Soft-deleted records remain in scope. The same predicates are applied atomically at deletion.
            $query = $connection->createQueryBuilder();
            $query->getRestrictions()->removeAll();
            $expr = $query->expr();
            if ($dryRun) {
                $query->count('uid')->from(AnnouncementRepository::TABLE);
            } else {
                $query->delete(AnnouncementRepository::TABLE);
            }
            $query->where(
                $expr->eq('site_identifier', $query->createNamedParameter($siteId)),
                $expr->eq('pid', $query->createNamedParameter((int)$pid, Connection::PARAM_INT)),
                $expr->eq('payment_status', $query->createNamedParameter('pending')),
                $expr->eq('received_at', 0),
                $expr->eq('receipt_sent_at', 0),
                $expr->lt('crdate', $query->createNamedParameter($cutoff, Connection::PARAM_INT)),
            );
            $total += $dryRun ? (int)$query->executeQuery()->fetchOne() : $query->executeStatement();
        }
        return $total;
    }
}
