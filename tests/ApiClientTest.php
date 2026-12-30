<?php

declare(strict_types=1);

/*
 * This file is part of Elpan software.
 *
 * (c) PT Elpan Solusi Digital <https://elpan.io>
 *
 * For the full copyright and license information, please view the LICENSE file
 * that was distributed with this source code.
 */

use Elpan\Whmcs\ApiClient;
use Elpan\Whmcs\ApiError;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

final class ApiClientTest extends TestCase
{
    /**
     * @return iterable<string, array{array<string, mixed>, string}>
     */
    public static function servers(): iterable
    {
        yield 'hostname' => [['serverhostname' => 'server.example.net'], 'https://server.example.net/api/v1'];
        yield 'port 443 is not written' => [['serverhostname' => 'server.example.net', 'serverport' => '443'], 'https://server.example.net/api/v1'];
        yield 'another port' => [['serverhostname' => 'server.example.net', 'serverport' => '8443'], 'https://server.example.net:8443/api/v1'];
        yield 'the IP address without a hostname' => [['serverhostname' => '', 'serverip' => '192.0.2.10'], 'https://192.0.2.10/api/v1'];
        yield 'an IPv6 address' => [['serverip' => '2001:db8::10'], 'https://[2001:db8::10]/api/v1'];
        yield 'HTTPS whatever "Secure" says' => [['serverhostname' => 'server.example.net', 'serversecure' => false], 'https://server.example.net/api/v1'];
    }

    /**
     * @param array<string, mixed> $params
     */
    #[DataProvider('servers')]
    public function testBaseUrl(array $params, string $expected): void
    {
        self::assertSame($expected, ApiClient::baseUrl($params));
    }

    public function testNoHostname(): void
    {
        $this->expectException(ApiError::class);
        $this->expectExceptionMessage('The server has no hostname');

        ApiClient::baseUrl([]);
    }

    public function testAnUnreachableServerSaysWhere(): void
    {
        try {
            (new ApiClient('http://127.0.0.1:1/api/v1', 'espat_x'))->request('GET', 'ping');
            self::fail('No error.');
        } catch (ApiError $e) {
            self::assertSame(0, $e->status);
            self::assertStringStartsWith('http://127.0.0.1:1/api/v1/ping could not be reached: ', $e->describe());
        }
    }
}
