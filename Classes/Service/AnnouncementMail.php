<?php

declare(strict_types=1);

namespace Schmidtwebmedia\SepaDonate\Service;

use Psr\Log\LoggerInterface;
use Schmidtwebmedia\SepaDonate\Persistence\AnnouncementRepository;
use TYPO3\CMS\Core\Cache\CacheManager;
use TYPO3\CMS\Core\Locking\LockFactory;

final class AnnouncementMail
{
    public const CHANNELS = ['operator', 'donor'];

    public function __construct(
        private readonly MailService $mail,
        private readonly AnnouncementRepository $announcements,
        private readonly CacheManager $cacheManager,
        private readonly LockFactory $locks,
        private readonly LoggerInterface $logger,
    ) {}

    public static function initialStates(array $configuration, string $email): array
    {
        return [
            'operator_mail_status' => $configuration['operatorMailEnabled'] && $configuration['mailTo'] !== ''
                ? 'pending' : 'disabled',
            'donor_mail_status' => $configuration['donorMailEnabled'] && $email !== '' ? 'pending' : 'disabled',
        ];
    }

    public function sendInitial(array $row, array $configuration): void
    {
        foreach (self::CHANNELS as $channel) {
            if ($row[$channel . '_mail_status'] === 'pending') {
                $this->deliver($channel, $row, $configuration, $configuration['storageEnabled'], 'pending');
            }
        }
    }

    public function retry(string $channel, array $row, array $configuration): bool
    {
        if (!in_array($channel, self::CHANNELS, true)
            || self::initialStates($configuration, $row['email'])[$channel . '_mail_status'] !== 'pending'
        ) {
            return false;
        }

        return $this->deliver($channel, $row, $configuration, true, 'failed');
    }

    private function deliver(string $channel, array $row, array $configuration, bool $stored, string $previous): bool
    {
        $column = $channel . '_mail_status';
        $condition = [
            'operation_id' => $row['operation_id'],
            'site_identifier' => $row['site_identifier'],
            'pid' => $row['pid'],
            'deleted' => 0,
        ];
        try {
            if ($stored && $this->update($column, 'sending', $condition + [$column => $previous]) !== 1) {
                return false;
            }

            $to = $channel === 'operator' ? $configuration['mailTo'] : $row['email'];
            $status = 'failed';
            try {
                if ($channel === 'donor' && $previous === 'pending' && !$this->reserveRecipient($to)) {
                    $status = 'limited';
                } else {
                    $this->mail->send($channel, $to, $row, $configuration);
                    $status = 'sent';
                }
            } catch (\Throwable $error) {
                $this->logFailure($channel, $row, $error);
            }

            if ($stored) {
                $this->update($column, $status, $condition + [$column => 'sending']);
            }
            return $status === 'sent';
        } catch (\Throwable $error) {
            $this->logFailure($channel, $row, $error);
            return false;
        }
    }

    private function update(string $column, string $state, array $condition): int
    {
        return $this->announcements->connection()->update(
            AnnouncementRepository::TABLE,
            [$column => $state, 'tstamp' => time()],
            $condition,
        );
    }

    private function reserveRecipient(string $email): bool
    {
        $key = 'sepa_mail_' . hash_hmac('sha256', strtolower($email),
            (string)($GLOBALS['TYPO3_CONF_VARS']['SYS']['encryptionKey'] ?? ''));
        $cache = $this->cacheManager->getCache('hash');
        $lock = $this->locks->createLocker($key);
        $lock->acquire();
        try {
            if ($cache->has($key)) {
                return false;
            }
            $cache->set($key, true, [], 3600);
            return true;
        } finally {
            $lock->release();
        }
    }

    private function logFailure(string $channel, array $row, \Throwable $error): void
    {
        $this->logger->warning('SEPA Donate mail processing failed.', [
            'channel' => $channel,
            'site' => $row['site_identifier'],
            'type' => $error::class,
        ]);
    }
}
