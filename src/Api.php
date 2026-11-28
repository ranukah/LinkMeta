<?php
declare(strict_types=1);

namespace LinkMeta;

require_once __DIR__ . '/ApiError.php';
require_once __DIR__ . '/HttpUrl.php';
require_once __DIR__ . '/Fetcher.php';
require_once __DIR__ . '/Metadata.php';

/** @return array{title: string, url: string, description: string, image: string} */
function handleRequest(array $server, array $query, string $configuredKeys, ?callable $fetch = null): array
{
    if (($server['REQUEST_METHOD'] ?? 'GET') !== 'GET') {
        throw new ApiError(405, 'method_not_allowed', 'Use GET to request metadata.');
    }

    $keys = array_filter(array_map('trim', explode(',', $configuredKeys)), static fn (string $key): bool => $key !== '');
    if ($keys === []) {
        throw new ApiError(503, 'service_unavailable', 'API authentication has not been configured.');
    }
    $authorization = $server['HTTP_AUTHORIZATION'] ?? '';
    if (!hasValidApiKey($authorization, $keys)) {
        throw new ApiError(401, 'unauthorized', 'Provide a valid API key in the Authorization header.');
    }

    $requestedUrl = $query['url'] ?? '';
    if (!is_string($requestedUrl)) {
        throw new ApiError(400, 'invalid_url', 'Provide a single HTTP or HTTPS URL.');
    }
    $requestedUrl = trim($requestedUrl);
    if ($requestedUrl === '') {
        throw new ApiError(400, 'missing_url', 'No URL provided.');
    }

    $fetch ??= fetchPage(...);
    $page = $fetch(HttpUrl::parse($requestedUrl));
    $metadata = extractMetadata($page['html'], $page['contentType'], $page['url']);

    return [
        'title' => $metadata['title'],
        'url' => $requestedUrl,
        'description' => $metadata['description'],
        'image' => $metadata['image'],
    ];
}

/** @param array<string> $keys */
function hasValidApiKey(string $authorization, array $keys): bool
{
    if (!preg_match('/\ABearer +([A-Za-z0-9._~+\/-]+=*)\z/i', $authorization, $matches)) {
        return false;
    }

    foreach ($keys as $key) {
        if (hash_equals($key, $matches[1])) {
            return true;
        }
    }

    return false;
}

function sendJsonResponse(array $payload, int $status = 200): void
{
    $json = json_encode($payload, JSON_UNESCAPED_UNICODE | JSON_INVALID_UTF8_SUBSTITUTE | JSON_THROW_ON_ERROR);
    http_response_code($status);
    header('Content-Type: application/json; charset=utf-8');
    header('Cache-Control: no-store');
    header('X-Content-Type-Options: nosniff');
    echo $json;
}
