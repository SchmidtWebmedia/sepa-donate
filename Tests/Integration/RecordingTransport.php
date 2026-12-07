<?php

declare(strict_types=1);

use Symfony\Component\Mailer\Envelope;
use Symfony\Component\Mailer\Exception\TransportException;
use Symfony\Component\Mailer\SentMessage;
use Symfony\Component\Mailer\Transport\TransportInterface;
use Symfony\Component\Mime\Email;
use Symfony\Component\Mime\RawMessage;

final class RecordingTransport implements TransportInterface
{
    public function __construct(array $settings) {}

    public function send(RawMessage $message, ?Envelope $envelope = null): ?SentMessage
    {
        if (!$message instanceof Email) {
            throw new RuntimeException('Expected a Fluid email.');
        }
        $to = $message->getTo()[0]->getAddress();
        if ($to === 'test-operator@example.org' && !is_file('var/accept-operator')) {
            throw new TransportException('Simulated operator transport failure');
        }
        $sent = new SentMessage($message, $envelope ?? Envelope::create($message));
        file_put_contents('var/mail.jsonl', json_encode([
            'to' => $to,
            'subject' => $message->getSubject(),
            'text' => $message->getTextBody(),
            'html' => $message->getHtmlBody(),
            'attachments' => array_map(static fn($part): array => [
                'type' => $part->getMediaType() . '/' . $part->getMediaSubtype(),
                'disposition' => $part->getDisposition(),
                'cid' => $part->getContentId(),
                'dimensions' => $part->getMediaType() === 'image' ? array_slice(getimagesizefromstring($part->getBody()), 0, 2) : null,
                'png' => str_starts_with($part->getBody(), "\x89PNG\r\n\x1a\n"),
            ], $message->getAttachments()),
            'mime' => $message->toString(),
        ], JSON_THROW_ON_ERROR) . "\n", FILE_APPEND | LOCK_EX);
        return $sent;
    }

    public function __toString(): string
    {
        return 'recording-test';
    }
}
