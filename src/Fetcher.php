<?php
declare(strict_types=1);

namespace LinkMeta;

const MAX_BODY_BYTES = 2 * 1024 * 1024;
const MAX_REDIRECTS = 5;
const FETCH_TIMEOUT_MS = 10_000;

/**
 * @return array{html: string, contentType: string, url: HttpUrl}
 */
function fetchPage(HttpUrl $url, ?callable $lookup = null, ?callable $download = null): array
{
    $lookup ??= lookupAddresses(...);
    $download ??= downloadResponse(...);
    $deadline = (hrtime(true) / 1_000_000) + FETCH_TIMEOUT_MS;

    for ($hop = 0; ; $hop++) {
        remainingTime($deadline);
        try {
            $address = resolvePublicAddress($url->host, $lookup);
        } catch (ApiError $error) {
            if ($hop > 0 && $error->errorCode === 'url_not_public') {
                throw invalidRedirect();
            }
            throw $error;
        }
        $response = $download($url, $address, remainingTime($deadline));

        if (!in_array($response['status'], [301, 302, 303, 307, 308], true)) {
            break;
        }
        if ($hop === MAX_REDIRECTS) {
            throw new ApiError(502, 'too_many_redirects', 'The upstream page redirected too many times.');
        }
        if ($response['location'] === '') {
            throw invalidRedirect();
        }
        try {
            $url = $url->resolve($response['location']);
        } catch (ApiError) {
            throw invalidRedirect();
        }
    }

    if ($response['status'] < 200 || $response['status'] >= 300) {
        throw new ApiError(502, 'upstream_http_error', 'The upstream server returned HTTP ' . $response['status'] . '.');
    }

    $contentType = strtolower(trim(explode(';', $response['contentType'], 2)[0]));
    if (!in_array($contentType, ['text/html', 'application/xhtml+xml'], true)) {
        throw new ApiError(502, 'unsupported_content_type', 'The upstream response was not an HTML page.');
    }
    if (trim($response['body']) === '') {
        throw new ApiError(502, 'empty_response', 'The upstream HTML response was empty.');
    }

    return ['html' => $response['body'], 'contentType' => $response['contentType'], 'url' => $url];
}

function invalidRedirect(): ApiError
{
    return new ApiError(502, 'invalid_redirect', 'The upstream server redirected to an invalid or disallowed URL.');
}

function remainingTime(float $deadline): int
{
    $milliseconds = (int) ($deadline - hrtime(true) / 1_000_000);
    if ($milliseconds <= 0) {
        throw new ApiError(504, 'upstream_timeout', 'The upstream request timed out.');
    }

    return $milliseconds;
}

/** @return list<string> */
function lookupAddresses(string $host): array
{
    // Use a fully qualified name so the system search domains cannot affect resolution.
    $records = @dns_get_record($host . '.', DNS_A | DNS_AAAA);
    $ipv4 = array_column($records ?: [], 'ip');
    $ipv6 = array_column($records ?: [], 'ipv6');

    return array_merge($ipv4, $ipv6);
}

function resolvePublicAddress(string $host, callable $lookup): string
{
    $addresses = filter_var($host, FILTER_VALIDATE_IP) !== false ? [$host] : $lookup($host);
    if ($addresses === []) {
        throw new ApiError(502, 'dns_failed', 'The upstream hostname could not be resolved.');
    }

    foreach ($addresses as $address) {
        if (!isPublicAddress($address)) {
            throw new ApiError(400, 'url_not_public', 'Only publicly routable destinations are allowed.');
        }
    }

    return $addresses[0];
}

function isPublicAddress(string $address): bool
{
    if (filter_var($address, FILTER_VALIDATE_IP, FILTER_FLAG_GLOBAL_RANGE) === false) {
        return false;
    }

    $packed = inet_pton($address);
    if (strlen($packed) === 4) {
        return ord($packed[0]) < 224;
    }

    // Restrict IPv6 to global unicast. Exclude the 6to4 and documentation prefixes.
    return (ord($packed[0]) & 0xe0) === 0x20
        && !str_starts_with($packed, "\x20\x02")
        && !(str_starts_with($packed, "\x3f\xff") && ord($packed[2]) < 16);
}

/** @return array{status: int, location: string, contentType: string, body: string} */
function downloadResponse(HttpUrl $url, string $address, int $timeoutMs): array
{
    $handle = curl_init();
    if ($handle === false) {
        throw new ApiError(500, 'internal_error', 'The HTTP client could not be initialized.');
    }

    $body = '';
    $location = '';
    $tooLarge = false;
    $connectHost = str_contains($address, ':') ? '[' . $address . ']' : $address;
    $protocols = defined('CURLOPT_PROTOCOLS_STR')
        ? [CURLOPT_PROTOCOLS_STR => 'http,https']
        : [CURLOPT_PROTOCOLS => CURLPROTO_HTTP | CURLPROTO_HTTPS];
    $options = [
        CURLOPT_URL => $url->toString(includeFragment: false),
        // Use only the validated address, retaining the original Host header and TLS identity.
        CURLOPT_CONNECT_TO => ['::' . $connectHost . ':' . $url->port()],
        CURLOPT_PROXY => '',
        CURLOPT_FOLLOWLOCATION => false,
        CURLOPT_CONNECTTIMEOUT_MS => min(3500, $timeoutMs),
        CURLOPT_TIMEOUT_MS => $timeoutMs,
        CURLOPT_ENCODING => '',
        CURLOPT_SSL_VERIFYPEER => true,
        CURLOPT_SSL_VERIFYHOST => 2,
        CURLOPT_USERAGENT => 'LinkMeta/1.0',
        CURLOPT_HTTPHEADER => ['Accept: text/html, application/xhtml+xml'],
        CURLOPT_HEADERFUNCTION => static function (\CurlHandle $handle, string $line) use (&$location): int {
            if (str_starts_with($line, 'HTTP/')) {
                $location = '';
            } elseif (strncasecmp($line, 'Location:', 9) === 0) {
                $location = trim(substr($line, 9));
            }

            return strlen($line);
        },
        CURLOPT_WRITEFUNCTION => static function (\CurlHandle $handle, string $chunk) use (&$body, &$tooLarge): int {
            $length = strlen($chunk);
            if (strlen($body) + $length > MAX_BODY_BYTES) {
                $tooLarge = true;
                return 0;
            }
            $body .= $chunk;

            return $length;
        },
    ];

    if (!curl_setopt_array($handle, $options + $protocols)) {
        throw new ApiError(500, 'internal_error', 'The HTTP client could not be configured.');
    }
    if (curl_exec($handle) === false) {
        if ($tooLarge) {
            throw new ApiError(502, 'response_too_large', 'The upstream response exceeded the 2 MiB limit.');
        }
        if (curl_errno($handle) === CURLE_OPERATION_TIMEDOUT) {
            throw new ApiError(504, 'upstream_timeout', 'The upstream request timed out.');
        }
        throw new ApiError(502, 'fetch_failed', 'The upstream server could not be reached.');
    }

    return [
        'status' => curl_getinfo($handle, CURLINFO_RESPONSE_CODE),
        'location' => $location,
        'contentType' => (string) curl_getinfo($handle, CURLINFO_CONTENT_TYPE),
        'body' => $body,
    ];
}
