<?php

declare(strict_types=1);

namespace App\Import\GoogleSites;

/**
 * One page of a Google Sites website, reduced to its content: headings,
 * paragraphs and lists (as clean HTML), links, videos and the images it had.
 *
 * Item shapes:
 *   ['type' => 'heading', 'level' => 2|3, 'text' => string]   h1/h2 → 2, smaller → 3
 *   ['type' => 'html', 'html' => string]                       <p>/<ul>/<ol>, only safe tags
 *   ['type' => 'link', 'label' => string, 'url' => string]     a button or a linked image
 *   ['type' => 'video', 'url' => string]                       YouTube watch URL
 *   ['type' => 'image', 'src' => string, 'alt' => string]      not imported, listed in the report
 *
 * @phpstan-type Item array{type: 'heading', level: int, text: string}|array{type: 'html', html: string}|array{type: 'link', label: string, url: string}|array{type: 'video', url: string}|array{type: 'image', src: string, alt: string}
 */
final class SitePage
{
    /**
     * @param string     $path  path under the site root, decoded ("" = front page, "strona-główna/stowarzyszenie")
     * @param list<Item> $items
     */
    public function __construct(
        public readonly string $path,
        public readonly string $url,
        public readonly string $title,
        public readonly array $items,
    ) {
    }

    /** @return list<Item> */
    public function contentItems(): array
    {
        return array_values(array_filter($this->items, static fn (array $item): bool => 'image' !== $item['type']));
    }

    public function hasContent(): bool
    {
        return [] !== $this->contentItems();
    }

    /** @return list<string> */
    public function imageUrls(): array
    {
        $urls = [];
        foreach ($this->items as $item) {
            if ('image' === $item['type']) {
                $urls[] = $item['src'];
            }
        }

        return $urls;
    }

    /** A fingerprint of the content, to spot the same page published under two addresses. */
    public function fingerprint(): string
    {
        return md5(serialize($this->contentItems()));
    }
}
