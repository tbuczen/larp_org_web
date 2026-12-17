<?php

declare(strict_types=1);

namespace App\Import\GoogleSites;

use Symfony\Contracts\HttpClient\HttpClientInterface;

/**
 * Downloads every page of a published Google Site, starting from its front page and
 * following the links that stay under the site's address.
 */
final class GoogleSitesCrawler
{
    public function __construct(
        private readonly HttpClientInterface $httpClient,
        private readonly GoogleSitesParser $parser,
    ) {
    }

    /**
     * @param (callable(string): void)|null $onFetch called with each URL before it is downloaded
     *
     * @return list<SitePage>
     */
    public function crawl(string $rootUrl, int $limit = 100, ?callable $onFetch = null): array
    {
        $root = parse_url($rootUrl);
        if (false === $root || !isset($root['scheme'], $root['host'])) {
            throw new \InvalidArgumentException(\sprintf('"%s" is not a valid URL.', $rootUrl));
        }
        $origin = $root['scheme'].'://'.$root['host'];
        $rootPath = rtrim(rawurldecode($root['path'] ?? ''), '/');

        $queue = [''];
        $seen = ['' => true];
        $pages = [];
        while ([] !== $queue && \count($pages) < $limit) {
            $path = array_shift($queue);
            $url = $origin.self::encodePath($rootPath.('' === $path ? '' : '/'.$path));
            if (null !== $onFetch) {
                $onFetch($url);
            }
            $response = $this->httpClient->request('GET', $url, ['headers' => ['Accept-Language' => 'pl,en;q=0.5']]);
            if (200 !== $response->getStatusCode()) {
                continue;
            }
            $html = $response->getContent();
            $pages[] = $this->parser->parse($html, $url, $path);

            foreach (self::linkedPaths($html, $root['host'], $rootPath) as $found) {
                if (!isset($seen[$found])) {
                    $seen[$found] = true;
                    $queue[] = $found;
                }
            }
        }

        return $pages;
    }

    /**
     * Paths (relative to the site, decoded) of the site's own pages linked from the HTML.
     *
     * @return list<string>
     */
    public static function linkedPaths(string $html, string $host, string $rootPath): array
    {
        preg_match_all('~(?:href|data-url)="([^"]+)"~', $html, $matches);
        $paths = [];
        foreach ($matches[1] as $link) {
            $link = html_entity_decode($link, \ENT_QUOTES | \ENT_HTML5, 'UTF-8');
            $parts = parse_url($link);
            if (false === $parts || (isset($parts['host']) && $parts['host'] !== $host) || !isset($parts['path'])) {
                continue;
            }
            $path = rawurldecode($parts['path']);
            if ($path !== $rootPath && !str_starts_with($path, $rootPath.'/')) {
                continue;
            }
            $path = trim(substr($path, \strlen($rootPath)), '/');
            // Skip files and Google's own endpoints served under the site path.
            if (preg_match('~(^|/)(_|\.)|\.[a-z0-9]{2,4}$~i', $path)) {
                continue;
            }
            $paths[$path] = true;
        }

        return array_map('strval', array_keys($paths));
    }

    private static function encodePath(string $path): string
    {
        return implode('/', array_map('rawurlencode', explode('/', $path)));
    }
}
