<?php

declare(strict_types=1);

namespace Schmidtwebmedia\SepaDonate\Service;

use Symfony\Component\Mime\Address;
use Symfony\Component\Mime\Part\DataPart;
use TYPO3\CMS\Core\Localization\LanguageServiceFactory;
use TYPO3\CMS\Core\Mail\FluidEmail;
use TYPO3\CMS\Core\Mail\Mailer;
use TYPO3\CMS\Core\Utility\MailUtility;

final class MailService
{
    private const LABELS = 'LLL:EXT:sepa_donate/Resources/Private/Language/locallang.xlf:mail.';

    public function __construct(
        private readonly Mailer $mailer,
        private readonly LanguageServiceFactory $languages,
        private readonly QrCodeService $qrCodes,
    ) {}

    public function send(string $channel, string $to, array $announcement, array $configuration): void
    {
        $locale = $announcement[$channel . '_locale'];
        $language = $this->languages->create($locale);
        $label = static fn(string $key): string => $language->sL(self::LABELS . $key);

        $purpose = $announcement['purpose'];
        $amount = Amount::decimal((int)$announcement['amount_cents']) . ' EUR';
        $address = [];
        if ($announcement['with_receipt']) {
            foreach (DonationForm::ADDRESS_FIELDS as $field) {
                $address[$field] = $announcement[$field];
            }
            $address['email'] = $announcement['email'];
        }

        $subject = sprintf($label($channel . '.subject'), $purpose);
        $email = (new FluidEmail())
            ->to($this->address($to))
            ->subject($subject)
            ->format(FluidEmail::FORMAT_PLAIN)
            ->setTemplate($channel === 'donor' ? 'Donor/TransferInformation' : 'Notification/DonationNotification')
            ->assignMultiple([
                'amount' => Amount::decimal((int)$announcement['amount_cents']),
                'purpose' => $purpose,
                'address' => $address,
                'date' => new \DateTimeImmutable('@' . $announcement['crdate']),
                'recipient' => $announcement['recipient'],
                'iban' => $announcement['iban'],
                'locale' => $locale,
                'subject' => $subject,
                'intro' => $label($channel . '.intro'),
                'amountLine' => sprintf($label('amount'), $amount),
                'purposeLine' => sprintf($label('purpose'), $purpose),
                'recipientLine' => sprintf($label('recipient'), $announcement['recipient']),
                'ibanLine' => sprintf($label('iban'), $announcement['iban']),
                'emailLine' => $announcement['email'] === '' ? '' : sprintf($label('email'), $announcement['email']),
                'receiptLine' => $label($address ? 'receipt.requested' : 'receipt.none'),
            ]);

        if ($channel === 'donor') {
            $png = $this->qrCodes->generatePng(
                iban: $announcement['iban'],
                bic: $announcement['bic'],
                recipient: $announcement['recipient'],
                amount: Amount::decimal((int)$announcement['amount_cents']),
                purpose: $purpose,
            );
            $image = (new DataPart($png, 'girocode.png', 'image/png'))->asInline();
            $image->setContentId(bin2hex(random_bytes(16)) . '@sepa-donate');
            $email->addPart($image)
                ->format(FluidEmail::FORMAT_BOTH)
                ->assignMultiple([
                    'qrCodeCid' => 'cid:' . $image->getContentId(),
                    'qrCodeAlt' => $language->sL(
                        'LLL:EXT:sepa_donate/Resources/Private/Language/locallang.xlf:form.result.qr'
                    ),
                ]);
        }

        if ($configuration['mailFromAddress'] !== '' || $configuration['mailFromName'] !== '') {
            $email->from($this->address(
                $configuration['mailFromAddress'] ?: MailUtility::getSystemFromAddress(),
                $configuration['mailFromName'] ?: (MailUtility::getSystemFromName() ?? ''),
            ));
        }
        if ($configuration['mailReplyTo'] !== '') {
            $email->replyTo($this->address($configuration['mailReplyTo']));
        }

        $this->mailer->send($email);
    }

    private function address(string $email, string $name = ''): Address
    {
        if (!filter_var($email, FILTER_VALIDATE_EMAIL) || preg_match('/[\r\n]/', $name)) {
            throw new \InvalidArgumentException('Invalid SEPA Donate mail header configuration.');
        }

        return new Address($email, $name);
    }
}
