<?php

declare(strict_types=1);

namespace EmailValidator\Service;

/**
 * Risolve gli indirizzi IP di un host.
 */
interface HostAddressResolver
{
    /**
     * @return list<string>|false indirizzi IPv4, poi IPv6; false se la risoluzione è fallita
     */
    public function addressesOf(string $host): array|false;
}
