<?php

declare(strict_types=1);

namespace Totoglu\Navigation\Resolution;

use ProcessWire\Page;
use ProcessWire\Pages;
use ProcessWire\Sanitizer;
use ProcessWire\Entries;
use Totoglu\Entries\Entity\EntryItem;
use Totoglu\Navigation\Entity\MenuDefinition;

/**
 * Ambient context passed to `NodeTargetResolverInterface` adapters during tree resolution.
 */
readonly class ResolutionContext
{
	/**
	 * @param array<int, Page> $preloadedPages
	 * @param array<string, EntryItem> $preloadedEntries
	 */
	public function __construct(
		public MenuDefinition $menu,
		public Entries $entries,
		public Pages $pages,
		public Sanitizer $sanitizer,
		public ?Page $currentPage = null,
		public string $currentUrl = '/',
		public string $httpHost = '',
		public bool $includeHiddenPages = false,
		public bool $includeHiddenNodes = false,
		public array $preloadedPages = [],
		public array $preloadedEntries = [],
		public int $depth = 0,
		public Page|int|string|null $language = null,
	) {
	}

	/**
	 * Return a cloned context scoped to the active tree traversal `$depth`.
	 */
	public function withDepth(int $depth): self
	{
		return new self(
			menu: $this->menu,
			entries: $this->entries,
			pages: $this->pages,
			sanitizer: $this->sanitizer,
			currentPage: $this->currentPage,
			currentUrl: $this->currentUrl,
			httpHost: $this->httpHost,
			includeHiddenPages: $this->includeHiddenPages,
			includeHiddenNodes: $this->includeHiddenNodes,
			preloadedPages: $this->preloadedPages,
			preloadedEntries: $this->preloadedEntries,
			depth: max(0, $depth),
			language: $this->language,
		);
	}

	/**
	 * Resolve a `Page` URL in `$language` when `LanguageSupportPageNames` (`localUrl`) is hooked.
	 */
	public static function resolvePageUrl(Page $page, Page|int|string|null $language = null): string
	{
		if (
			$language !== null
			&& $language !== ''
			&& $language !== 0
			&& (!$language instanceof Page || $language->id > 0)
			&& $page->hasHook('localUrl()')
		) {
			$localized = (string) $page->localUrl($language);
			if ($localized !== '') {
				if (!str_starts_with($localized, '/') && preg_match('#^[a-zA-Z][a-zA-Z0-9+.-]*:#', $localized) !== 1) {
					$localized = '/' . $localized;
				}
				return $localized;
			}
		}

		return (string) $page->url;
	}

	/**
	 * Resolve a `Page` URL in `$this->language` when `LanguageSupportPageNames` (`localUrl`) is hooked.
	 */
	public function pageUrl(Page $page): string
	{
		return self::resolvePageUrl($page, $this->language);
	}
}
