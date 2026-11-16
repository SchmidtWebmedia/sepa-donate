<?php

declare(strict_types=1);

namespace Schmidtwebmedia\SepaDonate\Persistence;

use Doctrine\DBAL\Exception\UniqueConstraintViolationException;
use TYPO3\CMS\Core\Database\Connection;
use TYPO3\CMS\Core\Database\ConnectionPool;

final class AnnouncementRepository
{
    public const TABLE = 'tx_sepadonate_announcement';

    public function __construct(private readonly ConnectionPool $pool) {}

    public function connection(): Connection
    {
        return $this->pool->getConnectionForTable(self::TABLE);
    }

    public function findOperation(string $site, string $operationId): ?array
    {
        $query = $this->connection()->createQueryBuilder();
        $query->getRestrictions()->removeAll();
        $row = $query->select('*')->from(self::TABLE)->where(
            $query->expr()->eq('site_identifier', $query->createNamedParameter($site)),
            $query->expr()->eq('operation_id', $query->createNamedParameter($operationId)),
        )->executeQuery()->fetchAssociative();

        return $row === false ? null : $row;
    }

    /** @return array{array, bool} The stored row and whether this request created it. */
    public function insertOrFind(array $announcement): array
    {
        try {
            $this->connection()->insert(self::TABLE, $announcement);
            return [$announcement, true];
        } catch (UniqueConstraintViolationException $exception) {
            $existing = $this->findOperation($announcement['site_identifier'], $announcement['operation_id']);
            if ($existing === null) {
                throw $exception;
            }
            return [$existing, false];
        }
    }
}
