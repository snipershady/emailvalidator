<?php

declare(strict_types=1);

namespace EmailValidator\Smtp;

/**
 * Connessione su stream con scadenza assoluta: un server che invia un byte
 * alla volta non può prolungarla, come farebbe con stream_set_timeout().
 *
 * @internal
 */
final class StreamSmtpConnection implements SmtpConnection
{
    // RFC 5321 §4.5.3.1.5 fissa 512 byte: margine per i server non conformi
    private const int MAX_LINE_LENGTH = 2048;

    private string $buffer = '';

    /**
     * @param resource $stream
     * @param int      $deadline istante di scadenza, in nanosecondi di hrtime()
     */
    public function __construct(private $stream, private readonly int $deadline)
    {
        stream_set_blocking($this->stream, enable: false);
    }

    #[\Override]
    public function readLine(): ?string
    {
        while (false === ($end = strpos($this->buffer, "\n"))) {
            if (strlen($this->buffer) > self::MAX_LINE_LENGTH || !$this->fillBuffer()) {
                return null;
            }
        }

        $line = substr($this->buffer, 0, $end);
        $this->buffer = substr($this->buffer, $end + 1);

        return rtrim($line, "\r");
    }

    #[\Override]
    public function writeLine(string $line): bool
    {
        $data = $line . "\r\n";

        // I comandi sono brevi e il protocollo è a turni: il buffer del kernel
        // li contiene sempre, quindi una scrittura parziale è un guasto.
        return strlen($data) === $this->quietly(fn (): int|false => fwrite($this->stream, $data));
    }

    #[\Override]
    public function close(): void
    {
        if (is_resource($this->stream)) {
            fclose($this->stream);
        }
    }

    private function fillBuffer(): bool
    {
        $remaining = intdiv($this->deadline - hrtime(as_number: true), 1000);
        if ($remaining <= 0) {
            return false;
        }

        $read = [$this->stream];
        $write = null;
        $except = null;

        $ready = $this->quietly(static function () use ($read, $write, $except, $remaining): int|false {
            return stream_select($read, $write, $except, intdiv($remaining, 1_000_000), $remaining % 1_000_000);
        });

        if (1 !== $ready) {
            return false;
        }

        $chunk = $this->quietly(fn (): string|false => fread($this->stream, 4096));

        // Stream leggibile ma senza dati: il server ha chiuso la connessione
        if (!is_string($chunk) || '' === $chunk) {
            return false;
        }

        $this->buffer .= $chunk;

        return true;
    }

    /**
     * Esegue $operation intercettando i warning di rete senza '@'.
     *
     * @template T
     *
     * @param callable(): T $operation
     *
     * @return T
     */
    private function quietly(callable $operation): mixed
    {
        set_error_handler(static fn (int $errno, string $errstr): bool => true);

        try {
            return $operation();
        } finally {
            restore_error_handler();
        }
    }
}
