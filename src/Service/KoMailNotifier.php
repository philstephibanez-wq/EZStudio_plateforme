<?php

declare(strict_types=1);

namespace App\Service;

use Symfony\Component\Mailer\MailerInterface;
use Symfony\Component\Mime\Email;

/**
 * Notification par mail à chaque job FIFO terminé en erreur (KO).
 * Depuis v5.0a14, un KO ne bloque PLUS la file (elle passe au job suivant) :
 * on notifie par mail à la place. DSN via MAILER_DSN (dev: null://null, prod: resend/smtp).
 */
final class KoMailNotifier
{
    public function __construct(
        private readonly MailerInterface $mailer,
    ) {
    }

    public function notifyKo(int $globalJobId, string $reason): void
    {
        $to = trim((string) (getenv('EZS_QUEUE_KO_MAIL_TO') ?: 'xpertdev@hotmail.com'));
        $from = trim((string) (getenv('EZS_QUEUE_KO_MAIL_FROM') ?: 'ezs-queue@ezstudio.local'));
        if ($to === '') {
            return;
        }
        $email = (new Email())
            ->from($from)
            ->to($to)
            ->subject("[EZS] Job FIFO #{$globalJobId} terminé en erreur ({$reason})")
            ->text(
                "Le job FIFO #{$globalJobId} s'est terminé en erreur.\n"
                . "Raison : {$reason}\n"
                . "La file poursuit avec le job suivant (aucun blocage sur KO).\n"
                . "Détail : https://ezstudio.local:8000/jobs\n"
            );
        // Dev (MAILER_DSN=null://null) : aucun envoi SMTP, mais on dépose le .eml dans
        // var/mail/ (outbox lisible) + trace, pour vérifier la notif sans serveur mail.
        $dsn = trim((string) ($_ENV['MAILER_DSN'] ?? $_SERVER['MAILER_DSN'] ?? getenv('MAILER_DSN') ?: ''));
        if ($dsn === '' || $dsn === 'null://null') {
            $dir = dirname(__DIR__, 2) . '/var/mail';
            if (!is_dir($dir)) { @mkdir($dir, 0777, true); }
            @file_put_contents(
                $dir . '/' . gmdate('Ymd_His') . '_ko_job_' . $globalJobId . '.eml',
                $email->toString()
            );
            EzsFifoTrace::log('EZS_KO_MAIL_OUTBOX', ['global_job_id' => $globalJobId, 'reason' => $reason, 'to' => $to]);
            return;
        }
        $this->mailer->send($email);
        EzsFifoTrace::log('EZS_KO_MAIL_SENT', ['global_job_id' => $globalJobId, 'reason' => $reason, 'to' => $to]);
    }
}
