<?php
declare(strict_types=1);

use LinkMeta\ApiError;
use LinkMeta\HttpUrl;
use function LinkMeta\extractMetadata;
use function LinkMeta\fetchPage;
use function LinkMeta\handleRequest;
use function LinkMeta\isPublicAddress;

if (PHP_SAPI !== 'cli') {
    http_response_code(404);
    exit;
}

require_once __DIR__ . '/../src/Api.php';

set_error_handler(static function (int $severity, string $message, string $file, int $line): bool {
    if (error_reporting() & $severity) {
        throw new ErrorException($message, 0, $severity, $file, $line);
    }

    return false;
});

$assertions = 0;

function expectSame(mixed $expected, mixed $actual, string $label): void
{
    global $assertions;
    $assertions++;
    if ($actual !== $expected) {
        throw new RuntimeException($label . PHP_EOL . 'Expected ' . var_export($expected, true)
            . PHP_EOL . 'Received ' . var_export($actual, true));
    }
}

function expectError(int $status, string $code, callable $operation): void
{
    try {
        $operation();
    } catch (ApiError $error) {
        expectSame([$status, $code], [$error->status, $error->errorCode], $code);
        return;
    }

    throw new RuntimeException('Expected API error ' . $code);
}

function fixture(string $name): string
{
    return file_get_contents(__DIR__ . '/fixtures/' . $name . '.html');
}

function response(int $status = 200, string $type = 'text/html', string $body = '<title>Test</title>', string $location = ''): array
{
    return ['status' => $status, 'location' => $location, 'contentType' => $type, 'body' => $body];
}

$requested = HttpUrl::parse('https://example.org/start');
$final = HttpUrl::parse('https://example.com/articles/2026/story?ref=home');
$metadataCases = [
    'open-graph' => ['Café ☕ & 東京', 'Open Graph description', 'https://example.com/articles/photos/card%20image.jpg'],
    'twitter-card' => ['Twitter title', 'Twitter description', 'https://img.example.com/card.jpg'],
    'standard-html' => ['HTML & metadata', 'A standard description.', 'https://example.com/static/card.png'],
    'missing-metadata' => ['', '', ''],
];
foreach ($metadataCases as $fixture => $expected) {
    expectSame($expected, array_values(extractMetadata(fixture($fixture), 'text/html', $final)), $fixture);
}
expectSame('Café', extractMetadata('<title>Caf' . chr(233) . '</title>', 'text/html; charset="windows-1252"', $final)['title'], 'HTTP charset');
expectSame('Café', extractMetadata('<meta charset="windows-1252"><title>Caf' . chr(233) . '</title>', 'text/html', $final)['title'], 'HTML charset');
expectSame('Café', extractMetadata('<title>Café</title>', 'text/html; charset=unknown', $final)['title'], 'Unknown charset fallback');
expectSame('HTML description', extractMetadata('<meta name="description" content="HTML description"><title>T</title>', 'text/html', $final)['description'], 'Per-field fallback');

$references = [
    '../card.jpg' => 'https://example.com/articles/card.jpg',
    '/card.jpg' => 'https://example.com/card.jpg',
    '//cdn.example.org/card.jpg' => 'https://cdn.example.org/card.jpg',
    '?next=1' => 'https://example.com/articles/2026/story?next=1',
    '#top' => 'https://example.com/articles/2026/story?ref=home#top',
    './a//b/../' => 'https://example.com/articles/2026/a//',
];
foreach ($references as $reference => $expected) {
    expectSame($expected, $final->resolve($reference)->toString(), 'URL reference ' . $reference);
}
expectSame('https://[2606:4700::1]:8443/', HttpUrl::parse('https://[2606:4700::1]:8443')->toString(), 'IPv6 URL');
foreach (['//example.com', 'ftp://example.com', 'https://user@example.com', 'https://[2606:4700::1', 'https://example.com:0'] as $url) {
    expectError(400, 'invalid_url', static fn () => HttpUrl::parse($url));
}

foreach (['127.0.0.1', '10.0.0.5', '169.254.10.10', '100.64.0.1', '224.1.2.3',
    '::1', 'fc00::1', 'fe80::1', '::ffff:127.0.0.1', '64:ff9b::1', 'ff02::1', '3fff::1'] as $address) {
    expectSame(false, isPublicAddress($address), 'Non-public address ' . $address);
}
foreach (['1.1.1.1', '8.8.8.8', '2606:4700::1'] as $address) {
    expectSame(true, isPublicAddress($address), 'Public address ' . $address);
}

$lookup = static fn (string $host): array => match ($host) {
    'example.org' => ['1.1.1.1'],
    'example.com' => ['2606:4700::1'],
    'private.example.org' => ['10.0.0.5'],
    'mixed.example.org' => ['1.1.1.1', 'fc00::1'],
    default => [],
};
$unexpectedDownload = static fn () => throw new RuntimeException('The request should be rejected before connecting.');
expectError(400, 'url_not_public', static fn () => fetchPage(HttpUrl::parse('https://127.0.0.1/'), $lookup, $unexpectedDownload));
expectError(400, 'url_not_public', static fn () => fetchPage(HttpUrl::parse('https://mixed.example.org/'), $lookup, $unexpectedDownload));
expectError(502, 'dns_failed', static fn () => fetchPage(HttpUrl::parse('https://unknown.example.org/'), $lookup, $unexpectedDownload));

$requests = [];
$download = static function (HttpUrl $url, string $address, int $timeout) use (&$requests, $requested, $final): array {
    $requests[] = [$url->toString(), $address];
    expectSame(true, $timeout > 0 && $timeout <= 10_000, 'Fetch has a bounded timeout');

    return $url->toString() === $requested->toString()
        ? response(302, location: $final->toString())
        : response(body: fixture('open-graph'));
};
$page = fetchPage($requested, $lookup, $download);
expectSame([[$requested->toString(), '1.1.1.1'], [$final->toString(), '2606:4700::1']], $requests, 'Validate and pin each hop');
expectSame($final->toString(), $page['url']->toString(), 'Final URL');

foreach (['https://private.example.org/page', 'ftp://example.org/', ''] as $redirect) {
    $connections = 0;
    $download = static function () use ($redirect, &$connections): array {
        $connections++;
        return response(302, location: $redirect);
    };
    expectError(502, 'invalid_redirect', static fn () => fetchPage($requested, $lookup, $download));
    expectSame(1, $connections, 'Rejected redirect never reaches the second host');
}
expectError(502, 'too_many_redirects', static fn () => fetchPage($requested, $lookup, static fn () => response(302, location: '/again')));
expectError(502, 'upstream_http_error', static fn () => fetchPage($requested, $lookup, static fn () => response(404)));
expectError(502, 'unsupported_content_type', static fn () => fetchPage($requested, $lookup, static fn () => response(type: 'application/json')));
expectError(502, 'empty_response', static fn () => fetchPage($requested, $lookup, static fn () => response(body: ' ')));
expectSame('<title>Test</title>', fetchPage($requested, $lookup, static fn () => response(type: 'Application/XHTML+XML; Charset=UTF-8'))['html'], 'XHTML accepted');

$headers = ['REQUEST_METHOD' => 'GET', 'HTTP_AUTHORIZATION' => 'Bearer local-test-key'];
$keys = 'other-test-key, local-test-key';
$query = ['url' => $requested->toString()];
expectError(405, 'method_not_allowed', static fn () => handleRequest(['REQUEST_METHOD' => 'POST'], $query, $keys, $unexpectedDownload));
expectError(503, 'service_unavailable', static fn () => handleRequest($headers, $query, ' ', $unexpectedDownload));
expectError(401, 'unauthorized', static fn () => handleRequest([], $query + ['api_key' => 'local-test-key'], $keys, $unexpectedDownload));
expectError(401, 'unauthorized', static fn () => handleRequest(['HTTP_AUTHORIZATION' => 'Bearer wrong'], $query, $keys, $unexpectedDownload));
expectError(400, 'missing_url', static fn () => handleRequest($headers, [], $keys, $unexpectedDownload));
expectError(400, 'invalid_url', static fn () => handleRequest($headers, ['url' => $query], $keys, $unexpectedDownload));
expectSame(
    ['title' => 'Café ☕ & 東京', 'url' => $requested->toString(),
        'description' => 'Open Graph description', 'image' => 'https://example.com/articles/photos/card%20image.jpg'],
    handleRequest($headers, $query, $keys, static fn () => $page),
    'Public JSON fields and original URL',
);

echo "Passed $assertions assertions." . PHP_EOL;
