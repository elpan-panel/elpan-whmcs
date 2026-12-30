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

/**
 * The fake Elpan server: `php -S` on loopback with tests/fake-api/router.php.
 * A test sets the replies with {@see self::route()} and reads what the
 * module sent with {@see self::requests()}.
 */
final class FakeApi
{
    private static string $dir = '';

    private static int $port = 0;

    /** @var resource|null */
    private static $process;

    public static function start(): void
    {
        $dir = sys_get_temp_dir() . '/elpan-whmcs-fake-' . getmypid();

        if (!is_dir($dir) && !mkdir($dir, 0700)) {
            throw new RuntimeException('Cannot make ' . $dir);
        }

        self::$dir = $dir;

        $socket = stream_socket_server('tcp://127.0.0.1:0');

        if ($socket === false) {
            throw new RuntimeException('No free port on 127.0.0.1.');
        }

        $name = (string) stream_socket_get_name($socket, false);
        self::$port = (int) substr($name, (int) strrpos($name, ':') + 1);
        fclose($socket);

        $process = proc_open(
            [PHP_BINARY, '-S', '127.0.0.1:' . self::$port, __DIR__ . '/fake-api/router.php'],
            [0 => ['file', '/dev/null', 'r'], 1 => ['file', '/dev/null', 'w'], 2 => ['file', '/dev/null', 'w']],
            $pipes,
            null,
            ['FAKE_API_DIR' => $dir] + getenv(),
        );

        if (!\is_resource($process)) {
            throw new RuntimeException('Cannot start the fake server.');
        }

        self::$process = $process;

        register_shutdown_function(static function (): void {
            if (\is_resource(self::$process)) {
                proc_terminate(self::$process);
            }

            array_map('unlink', glob(self::$dir . '/*') ?: []);
            @rmdir(self::$dir);
        });

        for ($i = 0; $i < 100; ++$i) {
            $probe = @fsockopen('127.0.0.1', self::$port);

            if ($probe !== false) {
                fclose($probe);

                return;
            }

            usleep(50_000);
        }

        throw new RuntimeException('The fake server did not start.');
    }

    public static function baseUrl(): string
    {
        return 'http://127.0.0.1:' . self::$port . '/api/v1';
    }

    public static function reset(): void
    {
        array_map('unlink', glob(self::$dir . '/*') ?: []);
    }

    /**
     * @param array<string, mixed>|string|null $body
     */
    public static function route(string $method, string $path, int $status, array|string|null $body = null, string $contentType = 'application/json'): void
    {
        $file = self::$dir . '/routes.json';
        $routes = is_file($file) ? json_decode((string) file_get_contents($file), true) : [];
        $routes[$method . ' /api/v1/' . $path] = ['status' => $status, 'body' => $body, 'contentType' => $contentType];
        file_put_contents($file, json_encode($routes));
    }

    /**
     * @return list<array{method: string, path: string, query: string, authorization: string, contentType: string, body: string}>
     */
    public static function requests(): array
    {
        $file = self::$dir . '/requests.jsonl';

        if (!is_file($file)) {
            return [];
        }

        return array_map(
            static fn (string $line): array => json_decode($line, true),
            file($file, FILE_IGNORE_NEW_LINES | FILE_SKIP_EMPTY_LINES) ?: [],
        );
    }

    /**
     * The JSON body of the n-th request.
     *
     * @return array<string, mixed>
     */
    public static function body(int $n): array
    {
        $body = json_decode(self::requests()[$n]['body'], true);

        return \is_array($body) ? $body : [];
    }
}
