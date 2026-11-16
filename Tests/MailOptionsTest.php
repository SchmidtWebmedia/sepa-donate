<?php

declare(strict_types=1);

require_once __DIR__ . '/../Classes/Service/AnnouncementMail.php';

use Schmidtwebmedia\SepaDonate\Service\AnnouncementMail;

foreach ([true, false] as $operator) {
    foreach ([true, false] as $donor) {
        foreach (['', 'operator@example.org'] as $to) {
            foreach (['', 'donor@example.org'] as $email) {
                $states = AnnouncementMail::initialStates([
                    'operatorMailEnabled' => $operator,
                    'donorMailEnabled' => $donor,
                    'mailTo' => $to,
                ], $email);
                if ($states !== [
                    'operator_mail_status' => $operator && $to !== '' ? 'pending' : 'disabled',
                    'donor_mail_status' => $donor && $email !== '' ? 'pending' : 'disabled',
                ]) {
                    throw new RuntimeException('Mail channel states differ from the configured options.');
                }
            }
        }
    }
}
echo "Mail options checks passed\n";
