<?php

declare(strict_types=1);

namespace Schmidtwebmedia\SepaDonate\Backend;

use Schmidtwebmedia\SepaDonate\Persistence\AnnouncementRepository;
use TYPO3\CMS\Core\Authentication\BackendUserAuthentication;

final class AnnouncementList
{
    public function __construct(
        private readonly AnnouncementRepository $repository,
        private readonly AnnouncementAccess $access,
    ) {}

    public function find(int $id, BackendUserAuthentication $user, bool $write = false): ?array
    {
        $row = $this->repository->connection()->select(['*'], AnnouncementRepository::TABLE, [
            'uid' => $id,
            'deleted' => 0,
        ])->fetchAssociative();

        return $row !== false && $this->access->allowed($user, $row, $write) ? $row : null;
    }

    public function scope(BackendUserAuthentication $user): array
    {
        $query = $this->repository->connection()->createQueryBuilder()
            ->select('pid', 'site_identifier')->distinct()->from(AnnouncementRepository::TABLE);
        $query->getRestrictions()->removeAll();
        $options = [];
        foreach ($query->where($query->expr()->eq('deleted', 0))->executeQuery()->iterateAssociative() as $pair) {
            if ($this->access->allowed($user, $pair)) {
                $options[$pair['site_identifier']][] = (int)$pair['pid'];
            }
        }
        ksort($options);
        return $options;
    }

    public function filtered(array $scope, array $filters): iterable
    {
        $query = $this->repository->connection()->createQueryBuilder()->select('*')
            ->from(AnnouncementRepository::TABLE);
        $query->getRestrictions()->removeAll();
        $expr = $query->expr();
        $allowed = [];
        foreach ($scope as $site => $pids) {
            if ($filters['site'] === '' || $filters['site'] === (string)$site) {
                $allowed[] = $expr->and(
                    $expr->eq('site_identifier', $query->createNamedParameter((string)$site)),
                    $expr->in('pid', $pids),
                );
            }
        }
        if ($allowed === []) {
            return;
        }
        $query->where($expr->eq('deleted', 0), $expr->or(...$allowed));
        if ($filters['search'] !== '') {
            $text = $query->createNamedParameter('%' . $query->escapeLikeWildcards($filters['search']) . '%');
            $name = $expr->concat($query->quoteIdentifier('firstname'), $query->quote(' '), $query->quoteIdentifier('lastname'));
            $query->andWhere($expr->or(
                $expr->like('purpose', $text),
                $expr->like('email', $text),
                $expr->like('firstname', $text),
                $expr->like('lastname', $text),
                $name . ' LIKE ' . $text,
            ));
        }
        if ($filters['payment'] !== '') {
            $query->andWhere($expr->eq('payment_status', $query->createNamedParameter($filters['payment'])));
        }
        if ($filters['receipt'] !== '') {
            $query->andWhere($expr->eq('with_receipt', $filters['receipt'] === 'none' ? 0 : 1));
            if ($filters['receipt'] === 'open') {
                $query->andWhere($expr->eq('receipt_sent_at', 0));
            } elseif ($filters['receipt'] === 'sent') {
                $query->andWhere($expr->gt('receipt_sent_at', 0));
            }
        }
        if ($filters['from'] !== '') {
            $query->andWhere($expr->gte('crdate', self::day($filters['from'])));
        }
        if ($filters['until'] !== '') {
            $query->andWhere($expr->lt('crdate', self::day($filters['until']) + 86400));
        }

        $result = $query->orderBy('crdate', 'DESC')->addOrderBy('uid', 'DESC')->executeQuery();
        foreach ($result->iterateAssociative() as $row) {
            if (in_array((int)$row['pid'], $scope[$row['site_identifier']] ?? [], true)) {
                yield $row;
            }
        }
    }

    public static function filters(array $input): array
    {
        $filters = [];
        foreach (['site', 'search', 'payment', 'receipt', 'from', 'until'] as $key) {
            $filters[$key] = is_string($input[$key] ?? null) ? mb_substr(trim($input[$key]), 0, 255) : '';
        }
        foreach (['from', 'until'] as $key) {
            if (self::day($filters[$key]) === null) {
                $filters[$key] = '';
            }
        }
        return $filters;
    }

    public static function day(mixed $value): ?int
    {
        if (!is_string($value) || !preg_match('/^\d{4}-\d{2}-\d{2}$/D', $value)) {
            return null;
        }
        $date = \DateTimeImmutable::createFromFormat('!Y-m-d', $value, new \DateTimeZone('UTC'));
        return $date !== false && $date->format('Y-m-d') === $value && (int)$date->format('Y') <= 2100
            ? $date->getTimestamp() : null;
    }
}
