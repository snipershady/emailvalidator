<?php

declare(strict_types=1);

namespace EmailValidator\Service;

/**
 * Query DNS tramite le funzioni native di PHP.
 *
 * @internal
 */
final readonly class NativeDnsClient implements HostAddressResolver
{
    #[\Override]
    public function addressesOf(string $host): array|false
    {
        $fqdn = $host . '.';
        $a = $this->query($fqdn, DNS_A);
        $aaaa = $this->query($fqdn, DNS_AAAA);

        if (false === $a || false === $aaaa) {
            return false;
        }

        $addresses = [];
        foreach ([...$a, ...$aaaa] as $record) {
            $ip = is_array($record) ? ($record['ip'] ?? $record['ipv6'] ?? null) : null;
            if (is_string($ip)) {
                $addresses[] = $ip;
            }
        }

        return $addresses;
    }

    /**
     * dns_get_record() restituisce [] per NXDOMAIN/NODATA e false (con un
     * warning) per SERVFAIL/timeout: il warning viene intercettato senza '@'.
     *
     * @return array<array-key, mixed>|false
     */
    public function query(string $fqdn, int $type): array|false
    {
        set_error_handler(static fn (int $errno, string $errstr): bool => true);

        try {
            return dns_get_record($fqdn, $type);
        } finally {
            restore_error_handler();
        }
    }
}
