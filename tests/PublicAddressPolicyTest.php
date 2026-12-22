<?php

declare(strict_types=1);

namespace EmailValidator\Tests;

use EmailValidator\Service\PublicAddressPolicy;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

final class PublicAddressPolicyTest extends TestCase
{
    #[DataProvider('addresses')]
    public function testClassifiesAddress(string $address, bool $expected): void
    {
        $this->assertSame($expected, (new PublicAddressPolicy())->isPublic($address));
    }

    /**
     * @return iterable<string, array{string, bool}>
     */
    public static function addresses(): iterable
    {
        yield 'public IPv4' => ['8.8.8.8', true];
        yield 'public IPv6' => ['2a00:1450:4001::1', true];
        yield 'loopback' => ['127.0.0.1', false];
        yield 'cloud metadata' => ['169.254.169.254', false];
        yield 'IPv4 multicast' => ['224.0.0.1', false];
        yield 'IPv6 loopback' => ['::1', false];
        yield 'IPv4-mapped loopback' => ['::ffff:127.0.0.1', false];
        yield 'IPv6 multicast' => ['ff02::1', false];
        yield 'site-local' => ['fec0::1', false];
        yield 'NAT64 of a public IPv4' => ['64:ff9b::808:808', true];
        yield 'NAT64 of cloud metadata' => ['64:ff9b::a9fe:a9fe', false];
        yield 'not an IP' => ['mx.example.com', false];
    }

    public function testAnEmptyListIsNotPublic(): void
    {
        $this->assertFalse((new PublicAddressPolicy())->areAllPublic([]));
    }

    public function testOnePrivateAddressIsEnoughToRejectTheList(): void
    {
        $this->assertFalse((new PublicAddressPolicy())->areAllPublic(['8.8.8.8', '10.0.0.1']));
    }
}
