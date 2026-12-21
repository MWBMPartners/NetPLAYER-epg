<?php
/**
 * Tests for IpPolicy: every refused address block, its first and last address, and its neighbours.
 *
 * Made-up data only (B5). PHPUnit docs: https://docs.phpunit.de/
 *
 * Copyright © 2026 MWBM Partners. All rights reserved.
 */

declare(strict_types=1);

namespace NetPlayerEpg\Tests\Collector;

use NetPlayerEpg\Collector\IpPolicy;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

/**
 * Checks the public/not-public decision.
 */
final class IpPolicyTest extends TestCase
{
    /**
     * @return array<string,array{0:string}> First and last address of every refused IPv4 block.
     */
    public static function refusedIpv4(): array
    {
        // Each block: [first, last].
        $blocks = [
            ['0.0.0.0', '0.255.255.255'], ['10.0.0.0', '10.255.255.255'], ['100.64.0.0', '100.127.255.255'],
            ['127.0.0.0', '127.255.255.255'], ['169.254.0.0', '169.254.255.255'], ['172.16.0.0', '172.31.255.255'],
            ['192.0.0.0', '192.0.0.255'], ['192.0.2.0', '192.0.2.255'], ['192.88.99.0', '192.88.99.255'],
            ['192.168.0.0', '192.168.255.255'], ['198.18.0.0', '198.19.255.255'], ['198.51.100.0', '198.51.100.255'],
            ['203.0.113.0', '203.0.113.255'], ['224.0.0.0', '239.255.255.255'], ['240.0.0.0', '255.255.255.255'],
        ];
        // Flatten into one case per address.
        $cases = [];
        // Walk the blocks.
        foreach ($blocks as $block) {
            // The first address.
            $cases['first ' . $block[0]] = [$block[0]];
            // The last address.
            $cases['last ' . $block[1]] = [$block[1]];
        }
        // Give the cases to PHPUnit.
        return $cases;
    }

    /**
     * @return array<string,array{0:string}> Addresses just outside refused blocks, plus ordinary ones.
     */
    public static function allowedIpv4(): array
    {
        // The neighbours are the address just before and just after each refused block.
        $list = [
            '1.0.0.0', '9.255.255.255', '11.0.0.0', '100.63.255.255', '100.128.0.0', '126.255.255.255', '128.0.0.0',
            '169.253.255.255', '169.255.0.0', '172.15.255.255', '172.32.0.0', '192.0.1.0', '192.88.98.255',
            '192.88.100.0', '192.167.255.255', '192.169.0.0', '198.17.255.255', '198.20.0.0', '198.51.99.255',
            '198.51.101.0', '203.0.112.255', '203.0.114.0', '223.255.255.255', '8.8.8.8', '93.184.216.34',
        ];
        // One case per address.
        $cases = [];
        // Walk the list.
        foreach ($list as $ip) {
            $cases[$ip] = [$ip];
        }
        // Give the cases to PHPUnit.
        return $cases;
    }

    /**
     * @return array<string,array{0:string}> IPv6 addresses that must be refused.
     */
    public static function refusedIpv6(): array
    {
        // The list from the design plus the edges of the inner refused blocks.
        $list = [
            '::ffff:127.0.0.1', '::ffff:7f00:1', '::ffff:8.8.8.8', '64:ff9b::a9fe:a9fe', '64:ff9b:1::1',
            '2001:db8::1', '2001:db8:ffff:ffff:ffff:ffff:ffff:ffff', '2001::1', '2001:1ff:ffff::1', '2002::1',
            '2002:ffff::1', '3fff::1', '3fff:fff:ffff::1', '5f00::1', 'fe80::1', 'fec0::1', 'fc00::1', 'fd12::1',
            'ff02::1', '::1', '::', '::1.2.3.4', '100::1', '1fff::1', '4000::1',
        ];
        // One case per address.
        $cases = [];
        // Walk the list.
        foreach ($list as $ip) {
            $cases[$ip] = [$ip];
        }
        // Give the cases to PHPUnit.
        return $cases;
    }

    /**
     * @return array<string,array{0:string}> IPv6 addresses that must be allowed.
     */
    public static function allowedIpv6(): array
    {
        // Ordinary public addresses and the neighbours of the inner refused blocks.
        $list = ['2606:4700::1111', '2a00:1450:4009:81f::200e', '2001:200::1', '2001:4860:4860::8888', '2003::1', '2001:db7::1', '2001:db9::1', '2000::1', '3ffe::1', '3fff:1000::1'];
        // One case per address.
        $cases = [];
        // Walk the list.
        foreach ($list as $ip) {
            $cases[$ip] = [$ip];
        }
        // Give the cases to PHPUnit.
        return $cases;
    }

    /**
     * @return array<string,array{0:string}> Text that is not an address at all.
     */
    public static function notAddresses(): array
    {
        // None of these parse.
        return [
            'empty' => [''], 'name' => ['example.com'], 'octal' => ['0177.0.0.1'], 'hex' => ['0x7f.1'], 'decimal' => ['2130706433'],
            'zone id' => ['fe80::1%eth0'], 'brackets' => ['[::1]'], 'too long' => ['1.2.3.4.5'], 'space' => [' 8.8.8.8'],
        ];
    }

    /**
     * @param string $ip Address that must be refused.
     */
    #[DataProvider('refusedIpv4')]
    public function testRefusesIpv4Blocks(string $ip): void
    {
        // Not public.
        self::assertFalse(IpPolicy::isPublic($ip));
    }

    /**
     * @param string $ip Address that must be allowed.
     */
    #[DataProvider('allowedIpv4')]
    public function testAllowsIpv4Neighbours(string $ip): void
    {
        // Public.
        self::assertTrue(IpPolicy::isPublic($ip));
    }

    /**
     * @param string $ip Address that must be refused.
     */
    #[DataProvider('refusedIpv6')]
    public function testRefusesIpv6(string $ip): void
    {
        // Not public.
        self::assertFalse(IpPolicy::isPublic($ip));
    }

    /**
     * @param string $ip Address that must be allowed.
     */
    #[DataProvider('allowedIpv6')]
    public function testAllowsIpv6(string $ip): void
    {
        // Public.
        self::assertTrue(IpPolicy::isPublic($ip));
    }

    /**
     * @param string $text Text that is not an IP address.
     */
    #[DataProvider('notAddresses')]
    public function testRefusesNonAddresses(string $text): void
    {
        // Never public.
        self::assertFalse(IpPolicy::isPublic($text));
    }
}
