<?php

declare(strict_types=1);

namespace App\Import\GoogleSites;

use App\Entity\Larp;
use App\Entity\Page;
use App\Entity\PageBlock;
use App\Repository\LarpRepository;
use App\Repository\PageRepository;
use Doctrine\ORM\EntityManagerInterface;
use Symfony\Component\String\Slugger\AsciiSlugger;

/**
 * Puts the text of Google Sites pages on the new site, without overwriting anything
 * written here by hand:
 *  - a page whose last address segment matches a LARP's slug fills that LARP's
 *    description, if it is empty (or came from an earlier import);
 *  - any other page becomes a page with text and video blocks; an existing page is
 *    filled only if it has no blocks of its own.
 * Imported blocks carry the admin label "Google Sites", and an imported description
 * starts with an HTML comment, so a second run replaces them instead of duplicating.
 *
 * @phpstan-import-type Item from SitePage
 */
final class GoogleSitesImporter
{
    public const BLOCK_LABEL = 'Google Sites';
    public const LARP_MARKER = '<!-- google-sites-import -->';

    public function __construct(
        private readonly EntityManagerInterface $em,
        private readonly PageRepository $pages,
        private readonly LarpRepository $larps,
    ) {
    }

    /**
     * @param list<SitePage>        $sources
     * @param array<string, string> $map     site path → "page:slug", "larp:slug" or "skip"
     *
     * @return list<ImportAction>
     */
    public function plan(array $sources, array $map = [], bool $force = false): array
    {
        $actions = [];
        $fingerprints = [];
        foreach ($sources as $source) {
            $fingerprint = $source->fingerprint();
            $duplicateOf = $fingerprints[$fingerprint] ?? null;
            $fingerprints[$fingerprint] ??= $source->path;

            $mapped = $map[$source->path] ?? null;
            if ('skip' === $mapped) {
                $actions[] = new ImportAction($source, ImportAction::SKIP, reason: 'skipped (--map)');
                continue;
            }
            if (null === $mapped) {
                $reason = match (true) {
                    '' === $source->path => 'front page (it is built from the LARP list here)',
                    !$source->hasContent() => 'no text',
                    null !== $duplicateOf => \sprintf('same content as "%s"', '' === $duplicateOf ? '(front page)' : $duplicateOf),
                    default => null,
                };
                if (null !== $reason) {
                    $actions[] = new ImportAction($source, ImportAction::SKIP, reason: $reason);
                    continue;
                }
            }

            [$type, $slug] = null !== $mapped ? self::parseTarget($mapped) : $this->autoTarget($source);
            $actions[] = 'larp' === $type ? $this->planLarp($source, $slug, $force) : $this->planPage($source, $slug, $force);
        }

        return $actions;
    }

    /** @param list<ImportAction> $actions */
    public function apply(array $actions, bool $publish = false): void
    {
        foreach ($actions as $action) {
            if (!$action->writes()) {
                continue;
            }
            if ('larp' === $action->targetType) {
                $this->applyLarp($action);
            } else {
                $this->applyPage($action, $publish);
            }
        }
        $this->em->flush();
    }

    /**
     * Page blocks for a Google page: each big heading starts a text block (it becomes
     * the block's title), videos become video blocks.
     *
     * @return list<array{type: string, settings: array<string, string>}>
     */
    public static function blocks(SitePage $source): array
    {
        $blocks = [];
        $title = null;
        $parts = [];
        foreach ($source->contentItems() as $item) {
            if ('heading' === $item['type'] && 2 === $item['level'] && (null === $title || [] !== $parts)) {
                array_push($blocks, ...self::textBlock($title, $parts));
                $title = $item['text'];
                $parts = [];
                continue;
            }
            if ('video' === $item['type']) {
                // The heading right above a film becomes the film's title.
                $videoTitle = [] === $parts ? ($title ?? '') : '';
                array_push($blocks, ...self::textBlock($title, $parts));
                $blocks[] = ['type' => 'embed', 'settings' => ['title' => $videoTitle, 'url' => $item['url'], 'caption' => '']];
                $title = null;
                $parts = [];
                continue;
            }
            $parts[] = self::itemHtml($item, 3);
        }
        array_push($blocks, ...self::textBlock($title, $parts));

        return $blocks;
    }

    /**
     * @param list<string> $parts
     *
     * @return list<array{type: string, settings: array<string, string>}>
     */
    private static function textBlock(?string $title, array $parts): array
    {
        return [] === $parts ? [] : [['type' => 'rich_text', 'settings' => ['title' => $title ?? '', 'content' => implode("\n", $parts), 'width' => 'narrow']]];
    }

    /** The page as one piece of HTML, for a LARP description. */
    public static function descriptionHtml(SitePage $source): string
    {
        $html = [];
        $videos = 0;
        foreach ($source->contentItems() as $item) {
            $html[] = 'video' === $item['type']
                ? \sprintf('<p><a href="%s">▶ Film na YouTube #%d</a></p>', htmlspecialchars($item['url']), ++$videos)
                : self::itemHtml($item, 2);
        }

        return self::LARP_MARKER."\n".implode("\n", $html);
    }

    /** @param Item $item */
    private static function itemHtml(array $item, int $topLevel): string
    {
        return match ($item['type']) {
            'heading' => \sprintf('<h%1$d>%2$s</h%1$d>', max($topLevel, $item['level']), htmlspecialchars($item['text'])),
            'html' => $item['html'],
            'link' => \sprintf('<p><a href="%s">%s</a></p>', htmlspecialchars($item['url']), htmlspecialchars($item['label'])),
            'video' => \sprintf('<p><a href="%s">Film na YouTube</a></p>', htmlspecialchars($item['url'])),
            'image' => '',
        };
    }

    /** @return array{0: string, 1: string} */
    public static function parseTarget(string $target): array
    {
        if (!preg_match('~^(page|larp):([a-z0-9][a-z0-9-]*)$~', $target, $m)) {
            throw new \InvalidArgumentException(\sprintf('Unknown target "%s": use page:<slug>, larp:<slug> or skip.', $target));
        }

        return [$m[1], $m[2]];
    }

    /** @return array{0: string, 1: string} */
    private function autoTarget(SitePage $source): array
    {
        $segments = explode('/', $source->path);
        $slug = (new AsciiSlugger('pl'))->slug(end($segments))->lower()->toString();

        return null !== $this->larps->findOneBy(['slug' => $slug]) ? ['larp', $slug] : ['page', $slug];
    }

    private function planLarp(SitePage $source, string $slug, bool $force): ImportAction
    {
        $larp = $this->larps->findOneBy(['slug' => $slug]);
        if (null === $larp) {
            return new ImportAction($source, ImportAction::SKIP, 'larp', $slug, reason: 'no LARP with this address');
        }
        $current = trim((string) $larp->getDescription());
        $hasOwn = '' !== trim(strip_tags($current)) && !str_starts_with($current, self::LARP_MARKER);
        if ($hasOwn && !$force) {
            return new ImportAction($source, ImportAction::SKIP, 'larp', $slug, larp: $larp, reason: 'the LARP has its own description (--force replaces it)');
        }

        return new ImportAction($source, '' === $current ? ImportAction::SET : ImportAction::REPLACE, 'larp', $slug, larp: $larp);
    }

    private function planPage(SitePage $source, string $slug, bool $force): ImportAction
    {
        if ('' === $slug || \in_array($slug, Page::RESERVED_SLUGS, true)) {
            return new ImportAction($source, ImportAction::SKIP, 'page', $slug, reason: 'this address is reserved by the site, choose another with --map');
        }
        $page = $this->pages->findOneBy(['slug' => $slug]);
        if (null === $page) {
            return new ImportAction($source, ImportAction::CREATE, 'page', $slug);
        }
        $own = $page->getBlocks()->filter(static fn (PageBlock $block): bool => !self::isImported($block))->count();
        if (0 === $own) {
            return new ImportAction($source, 0 === $page->getBlockCount() ? ImportAction::SET : ImportAction::REPLACE, 'page', $slug, page: $page);
        }
        if (!$force) {
            return new ImportAction($source, ImportAction::SKIP, 'page', $slug, page: $page, reason: 'the page has its own blocks (--force adds below them)');
        }

        return new ImportAction($source, ImportAction::APPEND, 'page', $slug, page: $page);
    }

    private function applyLarp(ImportAction $action): void
    {
        $action->larp?->setDescription(self::descriptionHtml($action->source));
    }

    private function applyPage(ImportAction $action, bool $publish): void
    {
        $page = $action->page;
        if (null === $page) {
            $page = (new Page())
                ->setTitle(mb_substr($action->source->title ?: $action->slug, 0, 160))
                ->setSlug($action->slug)
                ->setPublished($publish);
            $this->em->persist($page);
        }
        $position = 0;
        foreach ($page->getBlocks()->toArray() as $block) {
            if (self::isImported($block)) {
                $page->removeBlock($block);
            } else {
                $position = max($position, $block->getPosition() + 1);
            }
        }
        foreach (self::blocks($action->source) as $data) {
            $label = $data['settings']['title'] ?: mb_substr(strip_tags($data['settings']['content'] ?? ''), 0, 40);
            $page->addBlock(
                (new PageBlock($data['type'], $data['settings']))
                    ->setAdminLabel(mb_substr(self::BLOCK_LABEL.': '.$label, 0, 120))
                    ->setPosition($position++),
            );
        }
    }

    private static function isImported(PageBlock $block): bool
    {
        return str_starts_with((string) $block->getAdminLabel(), self::BLOCK_LABEL);
    }
}
