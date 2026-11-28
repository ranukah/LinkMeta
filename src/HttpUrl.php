<?php
declare(strict_types=1);

namespace LinkMeta;

final readonly class HttpUrl
{
    private function __construct(
        public string $scheme,
        public string $host,
        private ?int $explicitPort,
        private string $path,
        private ?string $query,
        private ?string $fragment,
    ) {
    }

    public static function parse(string $url): self
    {
        if (strlen($url) > 8192 || str_contains($url, '\\') || preg_match('/[\x00-\x20\x7f]/', $url)) {
            throw self::invalidUrl();
        }

        $parts = parse_url($url);
        $scheme = strtolower($parts['scheme'] ?? '');
        if (!in_array($scheme, ['http', 'https'], true) || !isset($parts['host'])
            || isset($parts['user']) || isset($parts['pass']) || ($parts['port'] ?? 1) < 1) {
            throw self::invalidUrl();
        }

        $host = strtolower($parts['host']);
        if (str_starts_with($host, '[')) {
            if (!str_ends_with($host, ']')) {
                throw self::invalidUrl();
            }
            $host = substr($host, 1, -1);
            if (!filter_var($host, FILTER_VALIDATE_IP, FILTER_FLAG_IPV6)) {
                throw self::invalidUrl();
            }
        } else {
            // Accept DNS names and canonical IP literals. Reject ambiguous numeric hostnames.
            $host = rtrim($host, '.');
            if (!filter_var($host, FILTER_VALIDATE_IP, FILTER_FLAG_IPV4)
                && (!filter_var($host, FILTER_VALIDATE_DOMAIN, FILTER_FLAG_HOSTNAME)
                    || preg_match('/(?:^|\.)(?:[0-9]+|0x[0-9a-f]+)\z/', $host))) {
                throw self::invalidUrl();
            }
        }

        return new self(
            $scheme,
            $host,
            $parts['port'] ?? null,
            self::normalizePath($parts['path'] ?? '/'),
            $parts['query'] ?? null,
            $parts['fragment'] ?? null,
        );
    }

    public function resolve(string $reference): self
    {
        if (preg_match('/\A[a-z][a-z\d+.-]*:/i', $reference)) {
            return self::parse($reference);
        }
        if (str_starts_with($reference, '//')) {
            return self::parse($this->scheme . ':' . $reference);
        }

        $parts = parse_url($reference);
        // Validate the raw reference too because parse_url can replace control characters.
        if ($parts === false || str_contains($reference, '\\') || preg_match('/[\x00-\x20\x7f]/', $reference)) {
            throw self::invalidUrl();
        }

        $path = $parts['path'] ?? '';
        $query = $parts['query'] ?? ($path === '' ? $this->query : null);
        if ($path === '') {
            $path = $this->path;
        } elseif (!str_starts_with($path, '/')) {
            $path = substr($this->path, 0, strrpos($this->path, '/') + 1) . $path;
        }

        return self::parse(
            $this->origin() . $path . ($query !== null ? '?' . $query : '')
            . (isset($parts['fragment']) ? '#' . $parts['fragment'] : ''),
        );
    }

    public function port(): int
    {
        return $this->explicitPort ?? ($this->scheme === 'https' ? 443 : 80);
    }

    public function toString(bool $includeFragment = true): string
    {
        return $this->origin() . $this->path . ($this->query !== null ? '?' . $this->query : '')
            . ($includeFragment && $this->fragment !== null ? '#' . $this->fragment : '');
    }

    private function origin(): string
    {
        $host = str_contains($this->host, ':') ? '[' . $this->host . ']' : $this->host;

        return $this->scheme . '://' . $host . ($this->explicitPort !== null ? ':' . $this->explicitPort : '');
    }

    private static function normalizePath(string $path): string
    {
        $segments = explode('/', substr($path, 1));
        $lastIndex = count($segments) - 1;
        $normalized = [];

        foreach ($segments as $index => $segment) {
            if ($segment === '..') {
                array_pop($normalized);
            } elseif ($segment !== '.') {
                $normalized[] = $segment;
                continue;
            }

            if ($index === $lastIndex) {
                $normalized[] = '';
            }
        }

        return '/' . implode('/', $normalized);
    }

    private static function invalidUrl(): ApiError
    {
        return new ApiError(400, 'invalid_url', 'Provide a valid HTTP or HTTPS URL without credentials.');
    }
}
