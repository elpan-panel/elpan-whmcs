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

namespace Elpan\Whmcs;

/**
 * The Elpan server API (`/api/v1` on the server's hostname), authenticated
 * with a server API key (`espat_…`).
 *
 * One request per call, JSON in and out. A failure is an {@see ApiError}
 * that carries the status and the server's own message; nothing here turns
 * a refusal into success.
 */
final class ApiClient
{
    private const TIMEOUT = 60;

    private const CONNECT_TIMEOUT = 10;

    /**
     * @param string $baseUrl the API root, `https://<hostname>/api/v1`
     * @param string $token   the server API key, `espat_<id>_<secret>`
     */
    public function __construct(
        private readonly string $baseUrl,
        private readonly string $token,
    ) {}

    /**
     * The client for a WHMCS server: its hostname (and port, when it is
     * not 443) and its Access Hash, which holds the key.
     *
     * @param array<string, mixed> $params the module parameters
     */
    public static function fromParams(array $params): self
    {
        $token = trim(self::string($params, 'serveraccesshash'));

        if ($token === '') {
            throw new ApiError(0, 'The server has no API key: put the Elpan server API key (espat_…) in the server\'s Access Hash.');
        }

        if (\defined('ELPAN_WHMCS_API_BASE')) {
            // The tests' fake server; WHMCS never defines it.
            $base = \constant('ELPAN_WHMCS_API_BASE');

            return new self(\is_string($base) ? $base : '', $token);
        }

        return new self(self::baseUrl($params), $token);
    }

    /**
     * `https://<hostname>[:<port>]/api/v1`: the hostname, or the IP
     * address when there is none; the port when it is not 443. Always
     * HTTPS, whatever the server's "Secure" box says: the key is a bearer
     * token.
     *
     * @param array<string, mixed> $params
     */
    public static function baseUrl(array $params): string
    {
        $host = trim(self::string($params, 'serverhostname'));

        if ($host === '') {
            $host = trim(self::string($params, 'serverip'));
        }

        if ($host === '') {
            throw new ApiError(0, 'The server has no hostname: set the Elpan server\'s hostname in WHMCS.');
        }

        if (filter_var($host, FILTER_VALIDATE_IP, FILTER_FLAG_IPV6) !== false) {
            $host = '[' . $host . ']';
        }

        $port = trim(self::string($params, 'serverport'));

        if ($port !== '' && $port !== '443' && ctype_digit($port)) {
            $host .= ':' . $port;
        }

        return 'https://' . $host . '/api/v1';
    }

    /**
     * @param 'GET'|'POST'|'PUT'|'PATCH'|'DELETE' $method
     * @param array<string, mixed>|null     $body
     * @param array<string, scalar>         $query
     *
     * @return array<string, mixed> the decoded reply; empty for a 204
     *
     * @throws ApiError
     */
    public function request(string $method, string $path, ?array $body = null, array $query = []): array
    {
        $url = rtrim($this->baseUrl, '/') . '/' . ltrim($path, '/');

        if ($query !== []) {
            $url .= '?' . http_build_query($query);
        }

        $curl = curl_init($url);

        if ($curl === false) {
            throw new ApiError(0, 'curl could not be started.');
        }

        $headers = [
            'Authorization: Bearer ' . $this->token,
            'Accept: application/json',
        ];

        if ($body !== null) {
            $headers[] = 'Content-Type: application/json';
            curl_setopt($curl, CURLOPT_POSTFIELDS, json_encode($body, JSON_THROW_ON_ERROR | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE));
        }

        curl_setopt_array($curl, [
            CURLOPT_CUSTOMREQUEST => $method,
            CURLOPT_RETURNTRANSFER => true,
            CURLOPT_HTTPHEADER => $headers,
            CURLOPT_TIMEOUT => self::TIMEOUT,
            CURLOPT_CONNECTTIMEOUT => self::CONNECT_TIMEOUT,
            CURLOPT_FOLLOWLOCATION => false,
            CURLOPT_SSL_VERIFYPEER => true,
            CURLOPT_SSL_VERIFYHOST => 2,
        ]);

        $response = curl_exec($curl);

        if (!\is_string($response)) {
            throw new ApiError(0, \sprintf('%s could not be reached: %s (curl %d).', $url, curl_error($curl), curl_errno($curl)));
        }

        $status = (int) curl_getinfo($curl, CURLINFO_HTTP_CODE);

        $decoded = $response === '' ? [] : json_decode($response, true);

        if ($status >= 400) {
            throw new ApiError($status, self::errorMessage($status, $decoded, $response));
        }

        if (!\is_array($decoded)) {
            throw new ApiError($status, \sprintf('%s %s answered %d with no JSON object.', $method, $url, $status));
        }

        /** @var array<string, mixed> $decoded */
        return $decoded;
    }

    /**
     * The server's message: `error` (the API's own refusals), `detail`
     * (a problem+json document, as for 401 and 422) or `title`.
     */
    private static function errorMessage(int $status, mixed $decoded, string $raw): string
    {
        if (\is_array($decoded)) {
            foreach (['error', 'detail', 'title'] as $key) {
                if (isset($decoded[$key]) && \is_string($decoded[$key]) && $decoded[$key] !== '') {
                    return $decoded[$key];
                }
            }
        }

        $raw = trim(strip_tags($raw));

        return $raw === '' ? \sprintf('HTTP %d with no message.', $status) : substr($raw, 0, 300);
    }

    /**
     * @param array<string, mixed> $params
     */
    private static function string(array $params, string $key): string
    {
        $value = $params[$key] ?? '';

        return \is_scalar($value) ? (string) $value : '';
    }
}
