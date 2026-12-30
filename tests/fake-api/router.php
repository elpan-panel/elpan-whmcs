<?php

/*
 * This file is part of Elpan software.
 *
 * (c) PT Elpan Solusi Digital <https://elpan.io>
 *
 * For the full copyright and license information, please view the LICENSE file
 * that was distributed with this source code.
 */

/*
 * The fake Elpan server, run by `php -S` (tests/bootstrap.php). Each
 * request is appended to <dir>/requests.jsonl; the reply is the route's in
 * <dir>/routes.json ("METHOD /api/v1/path" => {status, body}), else 404
 * as the server answers an account or a reseller it does not have.
 * <dir> is FAKE_API_DIR.
 */

declare(strict_types=1);

$dir = (string) getenv('FAKE_API_DIR');
$path = (string) parse_url((string) $_SERVER['REQUEST_URI'], PHP_URL_PATH);
$key = $_SERVER['REQUEST_METHOD'] . ' ' . $path;

file_put_contents($dir . '/requests.jsonl', json_encode([
    'method' => $_SERVER['REQUEST_METHOD'],
    'path' => $path,
    'query' => (string) ($_SERVER['QUERY_STRING'] ?? ''),
    'authorization' => (string) ($_SERVER['HTTP_AUTHORIZATION'] ?? ''),
    'contentType' => (string) ($_SERVER['CONTENT_TYPE'] ?? ''),
    'body' => file_get_contents('php://input'),
]) . "\n", FILE_APPEND);

$routes = is_file($dir . '/routes.json') ? json_decode((string) file_get_contents($dir . '/routes.json'), true) : [];
$route = $routes[$key] ?? ['status' => 404, 'body' => ['error' => str_starts_with($path, '/api/v1/providers') ? 'Provider not found.' : 'Account not found.']];

http_response_code((int) $route['status']);
header('Content-Type: ' . ($route['contentType'] ?? 'application/json'));

if (array_key_exists('body', $route) && $route['body'] !== null) {
    echo is_string($route['body']) ? $route['body'] : json_encode($route['body']);
}
