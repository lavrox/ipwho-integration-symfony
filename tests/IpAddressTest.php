<?php

declare(strict_types=1);

namespace Ipwho\Symfony\Tests;

use Ipwho\Symfony\IpAddress;
use PHPUnit\Framework\TestCase as PhpUnitTestCase;

class IpAddressTest extends PhpUnitTestCase
{
    public function test_ipv4_written_as_ipv6_in_any_spelling_is_that_ipv4_address(): void
    {
        $cases = [
            '::ffff:5b00:1' => '91.0.0.1',
            '::FFFF:5B00:0002' => '91.0.0.2',
            '0:0:0:0:0:ffff:5b00:3' => '91.0.0.3',
            '0000:0000:0000:0000:0000:ffff:91.0.0.4' => '91.0.0.4',
            '[::ffff:91.0.0.5]:443' => '91.0.0.5',
        ];

        foreach ($cases as $sent => $expected) {
            $this->assertSame($expected, IpAddress::publicAddress($sent), $sent);
        }

        $this->assertNull(IpAddress::publicAddress('::ffff:a00:1')); // 10.0.0.1
    }

    public function test_the_edges_of_the_private_and_reserved_ranges(): void
    {
        $private = ['0.1.2.3', '10.255.255.255', '100.64.0.0', '100.127.255.255', '127.0.0.1', '169.254.1.1',
            '172.16.0.1', '172.31.255.255', '192.0.0.1', '198.18.0.1', '198.19.255.255', '224.0.0.1',
            '255.255.255.255', '::', 'fe80::1%eth0', 'febf::1', 'fc00::1', 'ff02::1', '', 'localhost', '01.2.3.4'];

        foreach ($private as $ip) {
            $this->assertNull(IpAddress::publicAddress($ip), $ip);
        }

        foreach (['100.63.255.255', '100.128.0.0', '172.15.0.1', '172.32.0.1', '198.20.0.1', 'fec0::1', '2001:db9::1'] as $ip) {
            $this->assertSame($ip, IpAddress::publicAddress($ip), $ip);
        }
    }
}
