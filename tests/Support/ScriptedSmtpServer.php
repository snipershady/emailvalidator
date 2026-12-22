<?php

declare(strict_types=1);

namespace EmailValidator\Tests\Support;

use EmailValidator\Smtp\SmtpConnection;
use EmailValidator\Smtp\SmtpTransport;

/**
 * Trasporto e server SMTP finti: registra i comandi ricevuti e risponde, nell'ordine,
 * con le righe programmate. Esaurito il copione la connessione risulta caduta.
 */
final class ScriptedSmtpServer implements SmtpTransport, SmtpConnection
{
    /** @var list<string> */
    public array $connections = [];

    /** @var list<string> */
    public array $commands = [];

    public int $closed = 0;

    /** @var list<string> */
    private array $lines = [];

    /**
     * @param list<list<string>|null> $sessions righe di ogni connessione; null = connessione rifiutata
     */
    public function __construct(private array $sessions, private readonly bool $writable = true)
    {
    }

    #[\Override]
    public function connect(string $ip, int $port, float $timeoutSeconds): ?SmtpConnection
    {
        $this->connections[] = sprintf('%s|%d|%.1f', $ip, $port, $timeoutSeconds);
        $lines = array_shift($this->sessions);
        $this->lines = $lines ?? [];

        return null === $lines ? null : $this;
    }

    #[\Override]
    public function readLine(): ?string
    {
        return array_shift($this->lines);
    }

    #[\Override]
    public function writeLine(string $line): bool
    {
        $this->commands[] = $line;

        return $this->writable;
    }

    #[\Override]
    public function close(): void
    {
        ++$this->closed;
    }
}
