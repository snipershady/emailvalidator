<?php

declare(strict_types=1);

namespace EmailValidator\Smtp;

/**
 * Connessione a righe verso un server SMTP non fidato.
 */
interface SmtpConnection
{
    /** Riga successiva senza terminatore; null su timeout, chiusura o riga troppo lunga */
    public function readLine(): ?string;

    /** Invia $line aggiungendo CRLF; false se l'invio non riesce */
    public function writeLine(string $line): bool;

    public function close(): void;
}
