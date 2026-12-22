<?php

declare(strict_types=1);

namespace EmailValidator\Dto;

use EmailValidator\Enum\MailboxStatus;

/**
 * Esito immutabile della verifica di una casella.
 */
final readonly class MailboxProbeResult
{
    public function __construct(
        private MailboxStatus $mailboxStatus,
        private ?string $mxHost = null,
        private ?int $smtpCode = null,
        private string $smtpMessage = '',
    ) {
    }

    public function getStatus(): MailboxStatus
    {
        return $this->mailboxStatus;
    }

    /** Host MX che ha determinato l'esito; null se nessuno è stato contattato */
    public function getMxHost(): ?string
    {
        return $this->mxHost;
    }

    /** Codice della risposta SMTP decisiva; null se il server non ha risposto */
    public function getSmtpCode(): ?int
    {
        return $this->smtpCode;
    }

    /**
     * Testo della risposta SMTP decisiva, utile per la diagnosi.
     *
     * ATTENZIONE: è scelto dal server remoto, quindi NON è fidato. I caratteri
     * di controllo sono già rimossi, ma in HTML va applicato l'escaping.
     */
    public function getSmtpMessage(): string
    {
        return $this->smtpMessage;
    }

    /**
     * True se il server ha risposto con un errore temporaneo (4xx, tipicamente
     * greylisting): conviene ripetere la verifica dopo qualche minuto.
     */
    public function isTemporaryFailure(): bool
    {
        return MailboxStatus::UNKNOWN === $this->mailboxStatus
            && null !== $this->smtpCode
            && $this->smtpCode >= 400
            && $this->smtpCode < 500;
    }
}
