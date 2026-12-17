<?php

declare(strict_types=1);

namespace App\Import\GoogleSites;

use App\Entity\Larp;
use App\Entity\Page;

/**
 * What the importer will do with one Google Sites page: where its content goes
 * and whether it is written at all.
 */
final class ImportAction
{
    public const CREATE = 'create';     // new page
    public const REPLACE = 'replace';   // page blocks (or LARP description) from an earlier import are replaced
    public const APPEND = 'append';     // --force: added below the page's own blocks
    public const SET = 'set';           // LARP description written
    public const SKIP = 'skip';

    public function __construct(
        public readonly SitePage $source,
        public readonly string $action,
        public readonly string $targetType = 'page', // page|larp
        public readonly string $slug = '',
        public readonly ?Page $page = null,
        public readonly ?Larp $larp = null,
        public readonly string $reason = '',
    ) {
    }

    public function writes(): bool
    {
        return self::SKIP !== $this->action;
    }

    public function target(): string
    {
        if ('' === $this->slug) {
            return '—';
        }

        return 'larp' === $this->targetType ? '/larp/'.$this->slug : '/'.$this->slug;
    }
}
