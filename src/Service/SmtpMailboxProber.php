<?php

declare(strict_types=1);

namespace EmailValidator\Service;

use EmailValidator\Dto\EmailValidationResult;
use EmailValidator\Dto\MailboxProbeResult;
use EmailValidator\Enum\MailboxStatus;
use EmailValidator\Smtp\SmtpConnection;
use EmailValidator\Smtp\SmtpReply;
use EmailValidator\Smtp\SmtpTransport;
use EmailValidator\Smtp\StreamSmtpTransport;
use Random\Randomizer;

/**
 * Verifica una casella chiedendo al suo server MX se accetta il destinatario
 * (RCPT TO), senza mai arrivare a DATA: nessun messaggio viene inviato.
 *
 * Se il destinatario è accettato si prova anche un indirizzo casuale dello
 * stesso dominio, per riconoscere i domini catch-all.
 *
 * È lento e consuma la reputazione dell'IP da cui parte: va eseguito in coda,
 * mai durante una richiesta web, e richiede la porta 25 in uscita aperta.
 *
 * Contro SSRF e DNS rebinding ogni host viene risolto una sola volta e la
 * connessione avviene verso l'IP controllato, solo se tutti gli indirizzi
 * dell'host sono pubblici: vale qualunque sia il {@see MxResolver} usato.
 */
final readonly class SmtpMailboxProber implements MailboxProber
{
    private const int SMTP_PORT = 25;

    // Niente spazi, caratteri di controllo o <>: impedisce di iniettare
    // comandi SMTP anche con un EmailValidationResult costruito a mano
    private const string ADDRESS_REGEX = '/^[^\x00-\x20\x7F-\xFF<>]+@([a-z0-9.-]+)$/Di';

    private const string HOST_REGEX = '/^[a-z0-9-]+(?:\.[a-z0-9-]+)+$/Di';

    private PublicAddressPolicy $publicAddressPolicy;

    /**
     * @throws \InvalidArgumentException se la configurazione non è valida
     */
    public function __construct(
        /** Nome FQDN di questa macchina, coerente con il reverse DNS del suo IP */
        private string $heloHost,
        /** Mittente dichiarato in MAIL FROM; vuoto = null sender "<>" */
        private string $mailFrom = '',
        /** Durata massima di ogni connessione, dall'apertura alla chiusura (DNS escluso) */
        private float $timeoutSeconds = 15.0,
        /** Quanti host MX provare al massimo se i primi non sono utilizzabili */
        private int $maxHosts = 2,
        private SmtpTransport $smtpTransport = new StreamSmtpTransport(),
        private HostAddressResolver $hostAddressResolver = new NativeDnsClient(),
        private Randomizer $randomizer = new Randomizer(),
    ) {
        if (1 !== preg_match(self::HOST_REGEX, $heloHost)) {
            throw new \InvalidArgumentException('heloHost must be a fully qualified domain name.');
        }

        if ('' !== $mailFrom && 1 !== preg_match(self::ADDRESS_REGEX, $mailFrom)) {
            throw new \InvalidArgumentException('mailFrom must be empty or a valid email address.');
        }

        if (!is_finite($timeoutSeconds) || $timeoutSeconds <= 0.0 || $timeoutSeconds > 300.0) {
            throw new \InvalidArgumentException('timeoutSeconds must be between 0 (excluded) and 300.');
        }

        if ($maxHosts < 1) {
            throw new \InvalidArgumentException('maxHosts must be at least 1.');
        }

        $this->publicAddressPolicy = new PublicAddressPolicy();
    }

    #[\Override]
    public function probe(EmailValidationResult $emailValidationResult): MailboxProbeResult
    {
        $email = $emailValidationResult->getSanitizedEmail();

        if (null === $email || 1 !== preg_match(self::ADDRESS_REGEX, $email, $matches)) {
            throw new \InvalidArgumentException('Only a successfully validated address can be probed.');
        }

        $result = new MailboxProbeResult(MailboxStatus::UNKNOWN);

        foreach (array_slice($emailValidationResult->getMxHosts(), 0, $this->maxHosts) as $host) {
            $address = $this->publicAddressOf($host);
            $connection = null === $address
                ? null
                : $this->smtpTransport->connect($address, self::SMTP_PORT, $this->timeoutSeconds);

            if (!$connection instanceof SmtpConnection) {
                continue;
            }

            try {
                $failure = $this->greet($connection) ?? $this->startTransaction($connection);

                if (!$failure instanceof SmtpReply) {
                    return $this->checkRecipient($connection, $host, $email, $matches[1]);
                }

                // Nessuna risposta sul destinatario: si prova l'host successivo
                $result = $this->result(MailboxStatus::UNKNOWN, $host, $failure);
            } finally {
                $connection->writeLine('QUIT');
                $connection->close();
            }
        }

        return $result;
    }

    private function publicAddressOf(string $host): ?string
    {
        $addresses = $this->hostAddressResolver->addressesOf($host);

        if (false === $addresses || !$this->publicAddressPolicy->areAllPublic($addresses)) {
            return null;
        }

        return $addresses[0] ?? null;
    }

    /**
     * @return SmtpReply|null la risposta che ha interrotto il dialogo, null se è andato a buon fine
     */
    private function greet(SmtpConnection $smtpConnection): ?SmtpReply
    {
        $smtpReply = SmtpReply::readFrom($smtpConnection);
        if (220 !== $smtpReply->code) {
            return $smtpReply;
        }

        $smtpReply = $this->command($smtpConnection, 'EHLO ' . $this->heloHost);
        if ($smtpReply->isPermanentFailure()) {
            // Server senza ESMTP (RFC 5321 §3.2)
            $smtpReply = $this->command($smtpConnection, 'HELO ' . $this->heloHost);
        }

        return 250 === $smtpReply->code ? null : $smtpReply;
    }

    /**
     * @return SmtpReply|null la risposta che ha interrotto il dialogo, null se è andato a buon fine
     */
    private function startTransaction(SmtpConnection $smtpConnection): ?SmtpReply
    {
        $smtpReply = $this->command($smtpConnection, sprintf('MAIL FROM:<%s>', $this->mailFrom));

        return 250 === $smtpReply->code ? null : $smtpReply;
    }

    private function checkRecipient(
        SmtpConnection $smtpConnection,
        string $host,
        string $email,
        string $domain,
    ): MailboxProbeResult {
        $smtpReply = $this->command($smtpConnection, sprintf('RCPT TO:<%s>', $email));

        if ($smtpReply->isMailboxFull()) {
            return $this->result(MailboxStatus::EXISTS, $host, $smtpReply);
        }

        if ($smtpReply->isUnknownRecipient()) {
            return $this->result(MailboxStatus::NOT_FOUND, $host, $smtpReply);
        }

        if (!$smtpReply->acceptsRecipient()) {
            return $this->result(MailboxStatus::UNKNOWN, $host, $smtpReply);
        }

        // Transazione nuova: alcuni server rifiutano un secondo destinatario
        // quando il mittente è "<>"
        $reset = $this->command($smtpConnection, 'RSET');
        $failure = 250 === $reset->code ? $this->startTransaction($smtpConnection) : $reset;
        if ($failure instanceof SmtpReply) {
            return $this->result(MailboxStatus::UNKNOWN, $host, $failure);
        }

        $randomLocal = 'x' . bin2hex($this->randomizer->getBytes(10));
        $randomReply = $this->command($smtpConnection, sprintf('RCPT TO:<%s@%s>', $randomLocal, $domain));

        if ($randomReply->acceptsRecipient()) {
            return $this->result(MailboxStatus::CATCH_ALL, $host, $randomReply);
        }

        return $randomReply->isUnknownRecipient()
            ? $this->result(MailboxStatus::EXISTS, $host, $smtpReply)
            : $this->result(MailboxStatus::UNKNOWN, $host, $randomReply);
    }

    private function command(SmtpConnection $smtpConnection, string $line): SmtpReply
    {
        return $smtpConnection->writeLine($line) ? SmtpReply::readFrom($smtpConnection) : new SmtpReply(0);
    }

    private function result(MailboxStatus $mailboxStatus, string $host, SmtpReply $smtpReply): MailboxProbeResult
    {
        return new MailboxProbeResult(
            $mailboxStatus,
            $host,
            0 === $smtpReply->code ? null : $smtpReply->code,
            $smtpReply->text,
        );
    }
}
