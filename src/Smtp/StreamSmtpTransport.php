<?php

declare(strict_types=1);

namespace EmailValidator\Smtp;

/**
 * Trasporto SMTP sugli stream nativi di PHP.
 */
final readonly class StreamSmtpTransport implements SmtpTransport
{
    #[\Override]
    public function connect(string $ip, int $port, float $timeoutSeconds): ?SmtpConnection
    {
        $deadline = hrtime(as_number: true) + (int) ($timeoutSeconds * 1_000_000_000);
        $host = str_contains($ip, ':') ? '[' . $ip . ']' : $ip;

        set_error_handler(static fn (int $errno, string $errstr): bool => true);

        try {
            $stream = stream_socket_client(
                sprintf('tcp://%s:%d', $host, $port),
                timeout: $timeoutSeconds,
            );
        } finally {
            restore_error_handler();
        }

        return false === $stream ? null : new StreamSmtpConnection($stream, $deadline);
    }
}
