<?php

declare(strict_types=1);

namespace EmailValidator\Service;

/**
 * Stabilisce se un IP è un indirizzo unicast pubblico (difesa da SSRF).
 *
 * {@see FILTER_FLAG_GLOBAL_RANGE} da solo accetta il multicast (224.0.0.0/4,
 * ff00::/8), i site-local (fec0::/10) e gli indirizzi NAT64 (64:ff9b::/96), che
 * incapsulano un IPv4 qualsiasi: 64:ff9b::a9fe:a9fe porta a 169.254.169.254.
 *
 * @internal
 */
final readonly class PublicAddressPolicy
{
    private const string NAT64_PREFIX = "\x00\x64\xff\x9b\x00\x00\x00\x00\x00\x00\x00\x00";

    public function isPublic(string $address): bool
    {
        if (false === filter_var($address, FILTER_VALIDATE_IP, FILTER_FLAG_GLOBAL_RANGE)) {
            return false;
        }

        $packed = (string) inet_pton($address);

        if (4 === strlen($packed)) {
            // Multicast 224.0.0.0/4
            return 0xE0 !== (ord($packed[0]) & 0xF0);
        }

        // Con DNS64 il resolver sintetizza questi AAAA anche per host del tutto
        // legittimi: conta l'IPv4 incapsulato, non il prefisso.
        if (str_starts_with($packed, self::NAT64_PREFIX)) {
            return $this->isPublic((string) inet_ntop(substr($packed, 12)));
        }

        // Unicast globale IPv6: 2000::/3
        return 0x20 === (ord($packed[0]) & 0xE0);
    }

    /**
     * @param list<string> $addresses
     */
    public function areAllPublic(array $addresses): bool
    {
        foreach ($addresses as $address) {
            if (!$this->isPublic($address)) {
                return false;
            }
        }

        return [] !== $addresses;
    }
}
