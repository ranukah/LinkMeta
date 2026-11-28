<?php
declare(strict_types=1);

namespace LinkMeta;

use Dom\HTMLDocument;

/**
 * @return array{title: string, description: string, image: string}
 */
function extractMetadata(string $html, string $contentType, HttpUrl $pageUrl): array
{
    $document = parseHtml($html, $contentType);
    $tags = [];
    foreach ($document->querySelectorAll('head meta[content]') as $meta) {
        $content = trim($meta->getAttribute('content'));
        if ($content === '') {
            continue;
        }
        foreach (['property', 'name'] as $attribute) {
            $key = strtolower(trim($meta->getAttribute($attribute) ?? ''));
            if ($key !== '') {
                $tags[$key][] = $content;
            }
        }
    }

    $title = $tags['og:title'][0]
        ?? $tags['twitter:title'][0]
        ?? trim($document->querySelector('head title')?->textContent ?? '');
    $description = $tags['og:description'][0]
        ?? $tags['twitter:description'][0]
        ?? $tags['description'][0]
        ?? '';

    $base = $document->querySelector('head base[href]')?->getAttribute('href') ?? '';
    $imageBase = resolveMetadataUrl($pageUrl, $base) ?? $pageUrl;
    $images = [];
    foreach (['og:image', 'og:image:url', 'og:image:secure_url', 'twitter:image', 'twitter:image:src'] as $key) {
        $images = array_merge($images, $tags[$key] ?? []);
    }
    foreach ($document->querySelectorAll('head link[rel~="image_src" i][href]') as $link) {
        $images[] = $link->getAttribute('href');
    }

    return ['title' => $title, 'description' => $description, 'image' => firstImageUrl($imageBase, $images)];
}

function parseHtml(string $html, string $contentType): HTMLDocument
{
    if (preg_match('/;\s*charset\s*=\s*(?:"([^"]+)"|([^\s;]+))/i', $contentType, $matches, PREG_UNMATCHED_AS_NULL)) {
        try {
            return HTMLDocument::createFromString($html, LIBXML_NOERROR, $matches[1] ?? $matches[2]);
        } catch (\ValueError) {
            // An unknown HTTP charset can still be recovered from the HTML itself.
        }
    }

    return HTMLDocument::createFromString($html, LIBXML_NOERROR);
}

/** @param list<string> $images */
function firstImageUrl(HttpUrl $base, array $images): string
{
    foreach ($images as $image) {
        $url = resolveMetadataUrl($base, $image);
        if ($url !== null) {
            return $url->toString();
        }
    }

    return '';
}

function resolveMetadataUrl(HttpUrl $base, string $reference): ?HttpUrl
{
    $reference = str_replace(' ', '%20', trim($reference));
    if ($reference === '' || str_starts_with($reference, '#')) {
        return null;
    }
    try {
        return $base->resolve($reference);
    } catch (ApiError) {
        return null;
    }
}
