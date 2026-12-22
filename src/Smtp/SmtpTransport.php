<?php

declare(strict_types=1);

namespace EmailValidator\Smtp;

/**
 * Apre connessioni TCP verso server SMTP.
 */
interface SmtpTransport
{
    /**
     * @param string $ip             indirizzo IP già verificato, mai un nome host
     * @param float  $timeoutSeconds durata massima dell'intera connessione, non della singola lettura
     *
     * @return SmtpConnection|null null se la connessione non riesce
     */
    public function connect(string $ip, int $port, float $timeoutSeconds): ?SmtpConnection;
}
