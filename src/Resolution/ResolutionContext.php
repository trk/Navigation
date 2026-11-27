<?php

declare(strict_types=1);

namespace Totoglu\Navigation\Resolution;

use ProcessWire\Language;
use ProcessWire\Page;
use ProcessWire\Pages;
use ProcessWire\ProcessWire;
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
	 * @param array<int, true> $queriedPageIds
	 * @param array<string, true> $queriedEntryKeys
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
		public array $queriedPageIds = [],
		public array $queriedEntryKeys = [],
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
			queriedPageIds: $this->queriedPageIds,
			queriedEntryKeys: $this->queriedEntryKeys,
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
	 * Resolve a canonical ProcessWire `Language` object from `$explicitLang`, falling back to
	 * `$fallbackUserLang` and finally `$languages->getDefault()` when `LanguageSupport` is active.
	 */
	public static function resolveLanguage(ProcessWire $wire, mixed $explicitLang, mixed $fallbackUserLang = null): ?Language
	{
		$languages = $wire->languages;
		if ($languages === null) {
			return null;
		}

		$resolveCandidate = static function (mixed $raw) use ($languages, $wire): ?Language {
			if ($raw instanceof Language && $raw->id > 0) {
				return $raw;
			}
			if ($raw instanceof Page && $raw->id > 0) {
				$found = $languages->get((int) $raw->id);
				return $found instanceof Language && $found->id > 0 ? $found : null;
			}
			if (is_int($raw) && $raw > 0) {
				$found = $languages->get($raw);
				return $found instanceof Language && $found->id > 0 ? $found : null;
			}
			if (is_string($raw) && trim($raw) !== '') {
				$trimmed = trim($raw);
				if (ctype_digit($trimmed) && (int) $trimmed > 0) {
					$found = $languages->get((int) $trimmed);
					return $found instanceof Language && $found->id > 0 ? $found : null;
				}
				$langKey = $wire->sanitizer->pageName($trimmed);
				if ($langKey === 'default') {
					$found = $languages->getDefault();
					return $found instanceof Language && $found->id > 0 ? $found : null;
				}
				if ($langKey !== '') {
					$found = $languages->get($langKey);
					return $found instanceof Language && $found->id > 0 ? $found : null;
				}
			}

			return null;
		};

		$hasExplicit = $explicitLang !== null && $explicitLang !== '' && $explicitLang !== 0;
		if ($hasExplicit) {
			return $resolveCandidate($explicitLang);
		}

		$fallback = $resolveCandidate($fallbackUserLang);
		if ($fallback !== null) {
			return $fallback;
		}

		$defaultLang = $languages->getDefault();

		return $defaultLang instanceof Language && $defaultLang->id > 0 ? $defaultLang : null;
	}

	/**
	 * Resolve a `Page` URL in `$this->language` when `LanguageSupportPageNames` (`localUrl`) is hooked.
	 */
	public function pageUrl(Page $page): string
	{
		return self::resolvePageUrl($page, $this->language);
	}
}
