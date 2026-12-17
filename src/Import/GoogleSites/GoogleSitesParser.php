<?php

declare(strict_types=1);

namespace App\Import\GoogleSites;

/**
 * Reads the content of one page of a (new) Google Sites website.
 *
 * Google Sites puts the page body in <section> elements; the shared footer
 * (contact e-mail, Discord, the list of LARP pages) is a section with the class
 * "lQAHbd" and is left out, as is the menu, which lives outside the sections.
 * The HTML that comes out is rebuilt from the text, never copied: only <p>,
 * <ul>/<ol>/<li>, <strong>, <em>, <br> and <a href> with http(s) or mailto
 * links, because block content is printed without escaping.
 *
 * @phpstan-import-type Item from SitePage
 */
final class GoogleSitesParser
{
    private const FOOTER_CLASS = 'lQAHbd';
    /** Small icons Google adds next to links (Drive, Docs, social media), not content. */
    private const ICON_HOSTS = ['ssl.gstatic.com', 'www.gstatic.com'];

    /** @var list<Item> */
    private array $items = [];

    public function parse(string $html, string $url, string $path): SitePage
    {
        $doc = new \DOMDocument();
        $previous = libxml_use_internal_errors(true);
        $doc->loadHTML('<?xml encoding="UTF-8">'.$html, \LIBXML_NONET | \LIBXML_COMPACT);
        libxml_clear_errors();
        libxml_use_internal_errors($previous);

        $xpath = new \DOMXPath($doc);
        $this->items = [];
        $sections = $xpath->query('//section[not(ancestor::section)]');
        foreach ($sections ?: [] as $section) {
            if ($section instanceof \DOMElement && !self::hasClass($section, self::FOOTER_CLASS)) {
                $this->walk($section);
            }
        }

        $titleText = $xpath->evaluate('string(//title)');
        $title = self::pageTitle(\is_string($titleText) ? $titleText : '');
        $items = self::dedupeLinks($this->items);
        $items = self::dropTitleHeading($items, $title);
        $items = self::nameIconLinks($items);
        $items = self::joinShortParagraphs($items);

        return new SitePage($path, $url, $title, $items);
    }

    /** "Las Tajemnic - Kontakt" → "Kontakt"; the front page is just "Las Tajemnic". */
    public static function pageTitle(string $title): string
    {
        $title = self::clean($title);
        $dash = strpos($title, ' - ');

        return false === $dash ? $title : trim(substr($title, $dash + 3));
    }

    /**
     * The real target of a link: Google ("google.com/url?q=") and Facebook
     * ("l.facebook.com/l.php?u=") redirect wrappers are removed. Null for
     * anything that isn't http(s) or mailto.
     */
    public static function unwrapUrl(string $url): ?string
    {
        $url = trim(html_entity_decode($url, \ENT_QUOTES | \ENT_HTML5, 'UTF-8'));
        for ($i = 0; $i < 3; ++$i) {
            $parts = parse_url($url);
            if (false === $parts) {
                return null;
            }
            $host = strtolower($parts['host'] ?? '');
            parse_str($parts['query'] ?? '', $query);
            $target = match (true) {
                \in_array($host, ['www.google.com', 'google.com'], true) && '/url' === ($parts['path'] ?? '') => $query['q'] ?? null,
                \in_array($host, ['l.facebook.com', 'lm.facebook.com'], true) && '/l.php' === ($parts['path'] ?? '') => $query['u'] ?? null,
                default => null,
            };
            if (!\is_string($target) || '' === $target) {
                break;
            }
            $url = $target;
        }

        if (preg_match('#^mailto:[^\s<>"]+$#i', $url)) {
            return $url;
        }
        if (!preg_match('#^https?://[^\s<>"]+$#i', $url)) {
            return null;
        }
        // Facebook's click-tracking parameter is noise.
        $url = (string) preg_replace('/([?&])fbclid=[^&]*(&|$)/', '$1', $url);

        return rtrim($url, '?&');
    }

    private function walk(\DOMNode $node): void
    {
        foreach ($node->childNodes as $child) {
            if (!$child instanceof \DOMElement) {
                continue;
            }
            match (strtolower($child->tagName)) {
                'h1', 'h2' => $this->heading($child, 2),
                'h3', 'h4', 'h5', 'h6' => $this->heading($child, 3),
                'p' => $this->paragraph($child),
                'ul', 'ol' => $this->list($child),
                'a' => $this->link($child),
                'iframe' => $this->iframe($child),
                'img' => $this->image($child),
                'script', 'style', 'svg', 'noscript', 'button' => null,
                default => $this->walk($child),
            };
        }
    }

    private function heading(\DOMElement $el, int $level): void
    {
        $text = self::clean($el->textContent);
        if ('' !== $text) {
            $this->items[] = ['type' => 'heading', 'level' => $level, 'text' => $text];
        }
    }

    private function paragraph(\DOMElement $el): void
    {
        $html = self::inline($el);
        if ('' !== $html) {
            $this->items[] = ['type' => 'html', 'html' => '<p>'.$html.'</p>'];
        }
    }

    private function list(\DOMElement $el): void
    {
        $tag = 'ol' === strtolower($el->tagName) ? 'ol' : 'ul';
        $rows = [];
        foreach ($el->childNodes as $li) {
            if ($li instanceof \DOMElement && 'li' === strtolower($li->tagName)) {
                $html = self::inline($li);
                if ('' !== $html) {
                    $rows[] = '<li>'.$html.'</li>';
                }
            }
        }
        if ([] !== $rows) {
            $this->items[] = ['type' => 'html', 'html' => "<$tag>".implode('', $rows)."</$tag>"];
        }
    }

    /** A link on its own: a Google Sites button, a linked image or a link card. */
    private function link(\DOMElement $el): void
    {
        $url = self::unwrapUrl($el->getAttribute('href'));
        // The first piece of text: a button's caption, a link card's title (its
        // description follows in other elements).
        $label = '';
        foreach ((new \DOMXPath($el->ownerDocument ?? new \DOMDocument()))->query('.//text()', $el) ?: [] as $text) {
            $label = self::clean($text->textContent);
            if ('' !== $label) {
                break;
            }
        }
        if ('' === $label) {
            foreach ($el->getElementsByTagName('img') as $img) {
                $label = self::clean($img->getAttribute('alt'));
                break;
            }
        }
        if (null !== $url) {
            $this->items[] = ['type' => 'link', 'label' => '' !== $label ? mb_strimwidth($label, 0, 120, '…') : self::host($url), 'url' => $url];
        }
        // Images inside the link are part of it; text inside isn't read twice.
    }

    private function iframe(\DOMElement $el): void
    {
        $src = $el->getAttribute('src') ?: $el->getAttribute('data-src');
        if (preg_match('#youtube(?:-nocookie)?\.com/embed/([A-Za-z0-9_-]{6,20})#', $src, $m)) {
            $this->items[] = ['type' => 'video', 'url' => 'https://www.youtube.com/watch?v='.$m[1]];

            return;
        }
        // Embedded Google Docs / Drive files become links to the file.
        $url = self::unwrapUrl((string) preg_replace('#/preview(\?.*)?$#', '/view', $src));
        if (null !== $url) {
            $label = self::clean($el->getAttribute('title') ?: $el->getAttribute('aria-label'));
            $this->items[] = ['type' => 'link', 'label' => '' !== $label ? $label : self::host($url), 'url' => $url];
        }
    }

    private function image(\DOMElement $el): void
    {
        $src = $el->getAttribute('src') ?: $el->getAttribute('data-src');
        if ('' === $src || \in_array(parse_url($src, \PHP_URL_HOST), self::ICON_HOSTS, true)) {
            return;
        }
        $this->items[] = ['type' => 'image', 'src' => $src, 'alt' => self::clean($el->getAttribute('alt'))];
    }

    /** Text with bold, italic, line breaks and links; everything else is dropped. */
    private static function inline(\DOMNode $node): string
    {
        $out = self::runs($node);
        // Neighbouring runs with the same formatting become one; spaces are tidied.
        $out = str_replace(['</strong><strong>', '</em><em>'], '', $out);
        $out = (string) preg_replace('/[ \t\r\n]+/u', ' ', $out);
        $out = (string) preg_replace('#^(\s|<br>)+|(\s|<br>)+$#u', '', $out);
        // Formatting starts at the word, not at the space before it.
        $out = (string) preg_replace('#<(strong|em)> #', ' <$1>', $out);
        $out = (string) preg_replace('# </(strong|em)>#', '</$1> ', $out);

        return '' === trim(strip_tags($out)) ? '' : trim($out);
    }

    private static function runs(\DOMNode $node): string
    {
        $out = '';
        foreach ($node->childNodes as $child) {
            if ($child instanceof \DOMText) {
                $out .= htmlspecialchars(str_replace("\u{a0}", ' ', $child->data), \ENT_NOQUOTES | \ENT_HTML5, 'UTF-8');
                continue;
            }
            if (!$child instanceof \DOMElement) {
                continue;
            }
            $tag = strtolower($child->tagName);
            if ('br' === $tag) {
                $out .= '<br>';
                continue;
            }
            if (\in_array($tag, ['script', 'style', 'svg', 'img', 'iframe', 'button'], true)) {
                continue;
            }
            $inner = self::runs($child);
            if ('' === trim(strip_tags($inner))) {
                $out .= '' === $inner ? '' : ' ';
                continue;
            }
            if ('a' === $tag) {
                $url = self::unwrapUrl($child->getAttribute('href'));
                $out .= null === $url ? $inner : '<a href="'.htmlspecialchars($url, \ENT_QUOTES | \ENT_HTML5, 'UTF-8').'">'.$inner.'</a>';
                continue;
            }
            if (\in_array($tag, ['p', 'div', 'li'], true) && '' !== trim($out)) {
                $out .= '<br>';
            }
            $style = strtolower($child->getAttribute('style'));
            $bold = \in_array($tag, ['b', 'strong'], true) || preg_match('/font-weight:\s*(bold|[6-9]00)/', $style);
            $italic = \in_array($tag, ['i', 'em'], true) || preg_match('/font-style:\s*italic/', $style);
            if ($italic) {
                $inner = '<em>'.$inner.'</em>';
            }
            if ($bold) {
                $inner = '<strong>'.$inner.'</strong>';
            }
            $out .= $inner;
        }

        return $out;
    }

    /**
     * Google repeats a button's link in the card next to it; each URL is kept once,
     * and a link already in the text isn't repeated as a button.
     *
     * @param list<Item> $items
     *
     * @return list<Item>
     */
    private static function dedupeLinks(array $items): array
    {
        $key = static function (string $url): string {
            // A Google Docs / Drive file has several addresses (/d/ID/view, open?id=ID…).
            if (preg_match('~^https://(?:docs|drive)\.google\.com/.*?(?:/d/|[?&]id=)([A-Za-z0-9_-]{20,})~', $url, $m)) {
                return 'google-file:'.$m[1];
            }

            return (string) preg_replace('~/(view|edit|preview)([?#].*)?$|[?#].*$~', '', $url);
        };
        $seen = [];
        foreach ($items as $item) {
            if ('html' === $item['type'] && preg_match_all('/href="([^"]+)"/', $item['html'], $m)) {
                foreach ($m[1] as $href) {
                    $seen[$key(html_entity_decode($href, \ENT_QUOTES | \ENT_HTML5, 'UTF-8'))] = true;
                }
            }
        }

        $out = [];
        foreach ($items as $item) {
            if ('link' === $item['type']) {
                $k = $key($item['url']);
                if (isset($seen[$k])) {
                    continue;
                }
                $seen[$k] = true;
            }
            $out[] = $item;
        }

        return $out;
    }

    /**
     * The page's big title ("Larp Vault 47" on the "Vault 47" page) is the page
     * or LARP name on the new site already.
     *
     * @param list<Item> $items
     *
     * @return list<Item>
     */
    private static function dropTitleHeading(array $items, string $title): array
    {
        $first = $items[0] ?? null;
        if (null === $first || 'heading' !== $first['type'] || '' === $title) {
            return $items;
        }
        $a = mb_strtolower($first['text']);
        $b = mb_strtolower($title);

        return str_contains($a, $b) || str_contains($b, $a) ? \array_slice($items, 1) : $items;
    }

    /**
     * Links on an icon (a Facebook or Discord logo) have no text of their own:
     * the name next to them becomes the link, or the service's name is used.
     * Before a heading, the link moves under it ("Fanpage Vault 47" → Facebook).
     *
     * @param list<Item> $items
     *
     * @return list<Item>
     */
    private static function nameIconLinks(array $items): array
    {
        $out = [];
        for ($i = 0, $n = \count($items); $i < $n; ++$i) {
            $item = $items[$i];
            if ('link' !== $item['type'] || !self::isGenericLabel($item['label'], $item['url'])) {
                $out[] = $item;
                continue;
            }
            $next = $items[$i + 1] ?? null;
            if (null !== $next && 'html' === $next['type'] && str_starts_with($next['html'], '<p>') && !str_contains($next['html'], '<a ')) {
                $text = trim(html_entity_decode(strip_tags($next['html']), \ENT_QUOTES | \ENT_HTML5, 'UTF-8'));
                if ('' !== $text && mb_strlen($text) <= 60 && !str_ends_with($text, ':')) {
                    $out[] = ['type' => 'link', 'label' => $text, 'url' => $item['url']];
                    ++$i;
                    continue;
                }
            }
            $item['label'] = self::serviceName($item['url']);
            if (null !== $next && 'heading' === $next['type']) {
                $out[] = $next;
                $out[] = $item;
                ++$i;
                continue;
            }
            $out[] = $item;
        }

        return $out;
    }

    /**
     * Google shows short lines as separate paragraphs ("Walcz o New Eden.",
     * "Broń się…", a list of names); a run of them becomes one paragraph with
     * line breaks, which reads the same and doesn't spread over the page.
     *
     * @param list<Item> $items
     *
     * @return list<Item>
     */
    private static function joinShortParagraphs(array $items): array
    {
        $out = [];
        $run = [];
        $images = []; // photos between the lines (member portraits) don't split them
        foreach ($items as $item) {
            if ('image' === $item['type'] && [] !== $run) {
                $images[] = $item;
                continue;
            }
            if ('html' === $item['type'] && self::isShortParagraph($item['html'])) {
                $run[] = $item['html'];
                continue;
            }
            array_push($out, ...self::joinRun($run, $images));
            $run = [];
            $images = [];
            $out[] = $item;
        }
        array_push($out, ...self::joinRun($run, $images));

        return $out;
    }

    private static function isShortParagraph(string $html): bool
    {
        return 1 === preg_match('#^<p>(.*)</p>$#s', $html, $m)
            && !str_contains($m[1], '<p>')
            && mb_strlen(strip_tags($m[1])) <= 140;
    }

    /**
     * @param list<string> $run
     * @param list<Item>   $images
     *
     * @return list<Item>
     */
    private static function joinRun(array $run, array $images): array
    {
        if ([] === $run) {
            return $images;
        }
        $lines = array_map(static fn (string $html): string => substr($html, 3, -4), $run);

        return [['type' => 'html', 'html' => '<p>'.implode('<br>', $lines).'</p>'], ...$images];
    }

    private static function isGenericLabel(string $label, string $url): bool
    {
        $label = mb_strtolower($label);

        return \in_array($label, ['link', 'facebook', 'instagram', 'discord', 'youtube', ''], true) || $label === self::host($url);
    }

    private static function serviceName(string $url): string
    {
        $host = self::host($url);

        return match (true) {
            str_contains($host, 'facebook.com'), 'fb.me' === $host => 'Facebook',
            str_contains($host, 'discord'), => 'Discord',
            str_contains($host, 'instagram.com') => 'Instagram',
            str_contains($host, 'youtube.com'), 'youtu.be' === $host => 'YouTube',
            default => $host,
        };
    }

    private static function clean(string $text): string
    {
        return trim((string) preg_replace('/\s+/u', ' ', str_replace("\u{a0}", ' ', $text)));
    }

    private static function host(string $url): string
    {
        return str_starts_with($url, 'mailto:') ? substr($url, 7) : (string) preg_replace('/^www\./', '', (string) parse_url($url, \PHP_URL_HOST));
    }

    private static function hasClass(\DOMElement $el, string $class): bool
    {
        return \in_array($class, preg_split('/\s+/', $el->getAttribute('class')) ?: [], true);
    }
}
