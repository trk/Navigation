<?php

declare(strict_types=1);

namespace Totoglu\Navigation\Cache;

use ProcessWire\Page;
use ProcessWire\Wire;
use ProcessWire\WireCache;
use ProcessWire\Entries;
use ProcessWire\Navigation;
use Totoglu\Entries\Entity\EntryItem;
use Totoglu\Navigation\Entity\MenuDefinition;
use Totoglu\Navigation\Entity\NavigationTree;
use Totoglu\Navigation\Resolution\ResolutionContext;
use Totoglu\Navigation\Resolution\TreeBuilder;
use Totoglu\Navigation\Schema\NavigationBlueprints;

/**
 * Manages L1 in-memory and L2 role-scoped `WireCache` storage for resolved `NavigationTree`
 * instances, along with reverse dependency indexes for targeted page and entry invalidation.
 */
final class NavigationTreeCache extends Wire
{
	private const int MAX_L1_TREES = 500;

	/**
	 * L1 in-memory resolved `NavigationTree` cache scoped by menu, page, language, role signature, flags, and URL.
	 *
	 * @var array<string, NavigationTree>
	 */
	private array $resolvedTreeCache = [];

	/**
	 * Tracked ProcessWire Page IDs per cached menu handle for targeted page-save invalidation.
	 *
	 * @var array<string, list<int>>
	 */
	private array $cachedMenuPageIds = [];

	/**
	 * Tracked Entries reference keys per cached menu handle for targeted entry-save invalidation.
	 *
	 * @var array<string, list<string>>
	 */
	private array $cachedMenuEntryKeys = [];

	/**
	 * Tracked parent Page IDs per cached menu handle for `Page Children` invalidation.
	 *
	 * @var array<string, list<int>>
	 */
	private array $cachedMenuChildrenParentIds = [];

	private bool $pendingWireCacheClearAll = false;

	/**
	 * @var array<string, bool>
	 */
	private array $pendingWireCacheHandles = [];

	private bool $memoryInvalidatedAll = false;

	/**
	 * @var array<string, true>
	 */
	private array $memoryInvalidatedHandles = [];

	/**
	 * @var array<string, true>
	 */
	private array $memoryInvalidatedEntryKeys = [];

	/**
	 * @var array<string, true>
	 */
	private array $pendingWireCacheEntryKeys = [];

	/**
	 * Resolve `$menu` from L1/L2 cache when eligible, or build via `$treeBuilder` and index dependencies.
	 *
	 * @param array{currentPage?: ?Page, currentUrl?: string, includeHiddenPages?: bool, includeHiddenNodes?: bool, noCache?: bool, language?: Page|int|string|null} $options
	 */
	public function resolve(MenuDefinition $menu, array $options, TreeBuilder $treeBuilder): NavigationTree
	{
		$noCache = (bool) ($options['noCache'] ?? false);
		$includeHiddenNodes = (bool) ($options['includeHiddenNodes'] ?? false);
		$includeHiddenPages = isset($options['includeHiddenPages'])
			? (bool) $options['includeHiddenPages']
			: $menu->includeHiddenPages;
		$currentPage = $options['currentPage'] ?? $this->wire()->page;
		if (!$currentPage instanceof Page || !$currentPage->id) {
			$currentPage = null;
		}
		$pageId = $currentPage instanceof Page ? (int) $currentPage->id : 0;
		$user = $this->wire()->user;
		$explicitLang = $options['language'] ?? null;
		$hasExplicitLang = $explicitLang !== null && $explicitLang !== '' && $explicitLang !== 0;
		$langPage = ResolutionContext::resolveLanguage($this->wire(), $explicitLang, $user->language ?? null);
		$unresolvedExplicit = $hasExplicitLang && $langPage === null;

		if ($langPage instanceof Page && $langPage->id > 0) {
			$langKey = (string) ((int) $langPage->id);
		} elseif ($unresolvedExplicit) {
			$ambientLang = ResolutionContext::resolveLanguage($this->wire(), null, $user->language ?? null);
			$ambientId = $ambientLang instanceof Page && $ambientLang->id > 0 ? (string) ((int) $ambientLang->id) : '0';
			$rawExplicitKey = $explicitLang instanceof Page
				? ('page:' . (int) $explicitLang->id . ':' . (string) $explicitLang->name)
				: (is_scalar($explicitLang) ? strtolower(trim((string) $explicitLang)) : get_debug_type($explicitLang));
			$langKey = $ambientId . ':raw:' . md5($rawExplicitKey);
		} else {
			$langKey = '0';
		}

		$activeLang = $langPage ?? (($explicitLang instanceof Page || is_int($explicitLang) || is_string($explicitLang))
			? $explicitLang
			: ($user->language ?? null));
		$defaultCurrentUrl = $currentPage instanceof Page
			? ResolutionContext::resolvePageUrl($currentPage, $activeLang)
			: (string) $this->wire()->input->url();
		$currentUrl = array_key_exists('currentUrl', $options) && is_string($options['currentUrl'])
			? $options['currentUrl']
			: $defaultCurrentUrl;

		$roleIds = [];
		if ($user->roles) {
			foreach ($user->roles as $role) {
				$roleIds[] = (int) $role->id;
			}
			sort($roleIds);
		}
		$roleKey = implode('-', $roleIds);
		$isAuthenticatedMember = $user->isLoggedin() && !$user->isGuest();
		$authState = $isAuthenticatedMember ? ('u' . (int) $user->id) : 'guest';
		$authScope = $isAuthenticatedMember ? 'auth' : 'guest';

		$cacheKey = implode(':', [
			$menu->handle,
			$pageId,
			$langKey,
			$authState,
			$roleKey,
			$includeHiddenNodes ? '1' : '0',
			$includeHiddenPages ? '1' : '0',
			md5($currentUrl),
		]);

		$inTransaction = $this->wire()->database->inTransaction();
		if (!$noCache && !$inTransaction && isset($this->resolvedTreeCache[$cacheKey])) {
			return $this->resolvedTreeCache[$cacheKey];
		}

		if (!$inTransaction) {
			$this->flushPendingWireCache();
		}

		$cache = $this->wire()->cache;
		$canUseWireCache = !$noCache
			&& !$includeHiddenNodes
			&& $menu->cacheTtl > 0
			&& !$inTransaction
			&& !$unresolvedExplicit
			&& !$this->memoryInvalidatedAll
			&& !isset($this->memoryInvalidatedHandles[$menu->handle]);
		$wireCacheKey = '';
		$bypassedStaleEntryL2 = false;

		if ($canUseWireCache) {
			$wireCacheKey = implode(':', [
				$menu->handle,
				$langKey,
				$includeHiddenPages ? '1' : '0',
				$authScope,
				$roleKey,
			]);

			$cachedPayload = $cache->getFor(Navigation::CACHE_NAMESPACE, $wireCacheKey);
			if (is_array($cachedPayload)) {
				if ($this->memoryInvalidatedEntryKeys !== []) {
					$payloadEntryKeys = isset($cachedPayload['entryKeys']) && is_array($cachedPayload['entryKeys'])
						? $cachedPayload['entryKeys']
						: [];
					foreach ($payloadEntryKeys as $pek) {
						if (is_string($pek) && isset($this->memoryInvalidatedEntryKeys[strtolower($pek)])) {
							$bypassedStaleEntryL2 = true;
							break;
						}
					}
				}
				if (!$bypassedStaleEntryL2) {
					$hydratedTree = NavigationTree::fromCachePayload($menu, $cachedPayload);
					$treeBuilder->applyActiveContext($hydratedTree, $currentPage, $currentUrl);
					$this->storeL1Tree($cacheKey, $hydratedTree);
					$this->recordDependencies($menu->handle, $hydratedTree, false);
					return $hydratedTree;
				}
			}
		}

		$tree = $treeBuilder->build($menu, $options);
		$persistedWireCache = false;
		if ($canUseWireCache && !$bypassedStaleEntryL2 && $wireCacheKey !== '' && !(bool) $this->wire()->config->demo) {
			$cache->saveFor(Navigation::CACHE_NAMESPACE, $wireCacheKey, $tree->toCachePayload(), $menu->cacheTtl);
			$persistedWireCache = true;
		}
		if (!$noCache && !$inTransaction) {
			$this->storeL1Tree($cacheKey, $tree);
			$this->recordDependencies($menu->handle, $tree, $persistedWireCache);
		} elseif ($persistedWireCache) {
			$this->recordDependencies($menu->handle, $tree, true);
		}

		return $tree;
	}

	/**
	 * Clear L1 in-memory and L2 `WireCache` tree entries for a single menu handle or all menus.
	 */
	public function clear(?string $menuHandle = null): void
	{
		$inTransaction = $this->wire()->database->inTransaction();
		if ($menuHandle !== null && trim($menuHandle) !== '') {
			$normalized = MenuDefinition::normalizeHandle($menuHandle);
			$this->clearMenu($normalized);
			if (!$inTransaction) {
				$this->flushPendingWireCache();
			}
			return;
		}

		$this->resolvedTreeCache = [];
		$this->cachedMenuPageIds = [];
		$this->cachedMenuEntryKeys = [];
		$this->cachedMenuChildrenParentIds = [];
		if ($inTransaction) {
			$this->pendingWireCacheClearAll = true;
			$this->pendingWireCacheHandles = [];
			return;
		}

		$this->pendingWireCacheClearAll = false;
		$this->pendingWireCacheHandles = [];
		$this->memoryInvalidatedAll = false;
		$this->memoryInvalidatedHandles = [];
		$this->memoryInvalidatedEntryKeys = [];
		$this->pendingWireCacheEntryKeys = [];
		if (!(bool) $this->wire()->config->demo) {
			$this->wire()->cache->deleteFor(Navigation::CACHE_NAMESPACE);
		}
	}

	/**
	 * Clear in-memory L1 caches only (without issuing L2 `WireCache` deletes), keeping batched L2 invalidation deferred.
	 */
	public function invalidateMemoryOnly(?string $menuHandle = null): void
	{
		if ($menuHandle !== null && trim($menuHandle) !== '') {
			$normalized = MenuDefinition::normalizeHandle($menuHandle);
			if ($normalized === '') {
				return;
			}
			$this->memoryInvalidatedHandles[$normalized] = true;
			$prefix = $normalized . ':';
			foreach (array_keys($this->resolvedTreeCache) as $key) {
				if (str_starts_with($key, $prefix)) {
					unset($this->resolvedTreeCache[$key]);
				}
			}
			unset(
				$this->cachedMenuPageIds[$normalized],
				$this->cachedMenuEntryKeys[$normalized],
				$this->cachedMenuChildrenParentIds[$normalized]
			);
			return;
		}

		$this->memoryInvalidatedAll = true;
		$this->resolvedTreeCache = [];
		$this->cachedMenuPageIds = [];
		$this->cachedMenuEntryKeys = [];
		$this->cachedMenuChildrenParentIds = [];
	}

	/**
	 * Clear in-memory L1 caches for menus currently known to reference any key in `$entryKeys`,
	 * recording memory-invalidated entry keys to prevent cold-L1 stale L2 reads and returning matched handles.
	 *
	 * @param list<string> $entryKeys
	 * @return list<string>
	 */
	public function invalidateEntryMemoryOnly(array $entryKeys): array
	{
		if ($entryKeys === []) {
			return [];
		}

		$normalizedLookup = [];
		foreach ($entryKeys as $entryKey) {
			$clean = strtolower(trim($entryKey));
			if ($clean !== '') {
				$this->memoryInvalidatedEntryKeys[$clean] = true;
				$normalizedLookup[] = $clean;
			}
		}

		if ($normalizedLookup === []) {
			return [];
		}

		$matchedHandles = [];
		foreach ($this->cachedMenuEntryKeys as $handle => $trackedKeys) {
			if (array_intersect($normalizedLookup, $trackedKeys) !== []) {
				$cleanHandle = (string) $handle;
				$this->invalidateMemoryOnly($cleanHandle);
				$matchedHandles[] = $cleanHandle;
			}
		}

		return $matchedHandles;
	}

	/**
	 * Invalidate only cached menus whose trees reference `$pageId`
	 * or track `$pageId` / `$parentPageId` via `Page Children` (`children`) branches.
	 */
	public function invalidateForPage(int $pageId, int $parentPageId = 0): void
	{
		if ($pageId <= 0) {
			return;
		}

		$candidateParentIds = [];
		if ($parentPageId > 0) {
			$candidateParentIds[$parentPageId] = $parentPageId;
		} else {
			$pageObj = $this->wire()->pages->get($pageId);
			if ($pageObj->id > 0 && (int) $pageObj->parent_id > 0) {
				$pid = (int) $pageObj->parent_id;
				$candidateParentIds[$pid] = $pid;
			}
		}

		$matchesChildrenParents = static function (array $trackedParentIds) use ($pageId, $candidateParentIds): bool {
			if (in_array($pageId, $trackedParentIds, true)) {
				return true;
			}
			foreach ($candidateParentIds as $cpid) {
				if (in_array($cpid, $trackedParentIds, true)) {
					return true;
				}
			}

			return false;
		};

		$menusToInvalidate = [];

		foreach ($this->cachedMenuPageIds as $handle => $pageIds) {
			if (in_array($pageId, $pageIds, true)) {
				$menusToInvalidate[$handle] = $handle;
			}
		}

		foreach ($this->cachedMenuChildrenParentIds as $handle => $childrenParentIds) {
			if (!isset($menusToInvalidate[$handle]) && $matchesChildrenParents($childrenParentIds)) {
				$menusToInvalidate[$handle] = $handle;
			}
		}

		foreach ($this->resolvedTreeCache as $cacheKey => $tree) {
			$handle = $tree->menu->handle;
			if (in_array($pageId, $tree->referencedPageIds(), true) || $matchesChildrenParents($tree->childrenParentIds())) {
				$menusToInvalidate[$handle] = $handle;
			} elseif (str_starts_with($cacheKey, $handle . ':' . $pageId . ':')) {
				unset($this->resolvedTreeCache[$cacheKey]);
			}
		}

		if (!$this->wire()->database->inTransaction()) {
			$this->flushPendingWireCache();
		}

		$cache = $this->wire()->cache;
		$pageIndexRows = $cache->getFor(Navigation::CACHE_NAMESPACE, '__menu_page_index:*');
		if (is_array($pageIndexRows)) {
			$prefix = Navigation::CACHE_NAMESPACE . '____menu_page_index:';
			foreach ($pageIndexRows as $fullKey => $pageIds) {
				if (is_string($fullKey) && str_starts_with($fullKey, $prefix) && is_array($pageIds) && in_array($pageId, array_map('intval', $pageIds), true)) {
					$handle = substr($fullKey, strlen($prefix));
					if ($handle !== '') {
						$menusToInvalidate[$handle] = $handle;
					}
				}
			}
		}

		$childrenIndexRows = $cache->getFor(Navigation::CACHE_NAMESPACE, '__menu_children_parent_index:*');
		if (is_array($childrenIndexRows)) {
			$prefix = Navigation::CACHE_NAMESPACE . '____menu_children_parent_index:';
			foreach ($childrenIndexRows as $fullKey => $parentIds) {
				if (!is_string($fullKey) || !str_starts_with($fullKey, $prefix) || !is_array($parentIds)) {
					continue;
				}
				$handle = substr($fullKey, strlen($prefix));
				if ($handle !== '' && !isset($menusToInvalidate[$handle]) && $matchesChildrenParents(array_map('intval', $parentIds))) {
					$menusToInvalidate[$handle] = $handle;
				}
			}
		}

		foreach ($menusToInvalidate as $handle) {
			$this->clearMenu($handle);
		}
	}

	/**
	 * Invalidate cached menus whose tracked page IDs or children-parent IDs include any descendant of `$ancestorPageId`.
	 */
	public function invalidateForAncestorPage(int $ancestorPageId): void
	{
		if ($ancestorPageId <= 0) {
			return;
		}

		if (!$this->wire()->database->inTransaction()) {
			$this->flushPendingWireCache();
		}

		/** @var array<string, array<int, true>> $menuTrackedIds */
		$menuTrackedIds = [];
		$addTracked = static function (string $handle, array $ids) use (&$menuTrackedIds): void {
			if ($handle === '') {
				return;
			}
			foreach ($ids as $rawId) {
				$pid = (int) $rawId;
				if ($pid > 0) {
					$menuTrackedIds[$handle][$pid] = true;
				}
			}
		};

		foreach ($this->cachedMenuPageIds as $handle => $pageIds) {
			$addTracked($handle, $pageIds);
		}
		foreach ($this->cachedMenuChildrenParentIds as $handle => $parentIds) {
			$addTracked($handle, $parentIds);
		}
		foreach ($this->resolvedTreeCache as $tree) {
			$handle = $tree->menu->handle;
			$addTracked($handle, $tree->referencedPageIds());
			$addTracked($handle, $tree->childrenParentIds());
		}

		$cache = $this->wire()->cache;
		$pageIndexRows = $cache->getFor(Navigation::CACHE_NAMESPACE, '__menu_page_index:*');
		if (is_array($pageIndexRows)) {
			$prefix = Navigation::CACHE_NAMESPACE . '____menu_page_index:';
			foreach ($pageIndexRows as $fullKey => $pageIds) {
				if (is_string($fullKey) && str_starts_with($fullKey, $prefix) && is_array($pageIds)) {
					$addTracked(substr($fullKey, strlen($prefix)), $pageIds);
				}
			}
		}

		$childrenIndexRows = $cache->getFor(Navigation::CACHE_NAMESPACE, '__menu_children_parent_index:*');
		if (is_array($childrenIndexRows)) {
			$prefix = Navigation::CACHE_NAMESPACE . '____menu_children_parent_index:';
			foreach ($childrenIndexRows as $fullKey => $parentIds) {
				if (is_string($fullKey) && str_starts_with($fullKey, $prefix) && is_array($parentIds)) {
					$addTracked(substr($fullKey, strlen($prefix)), $parentIds);
				}
			}
		}

		if ($menuTrackedIds === []) {
			return;
		}

		if ($ancestorPageId === 1) {
			foreach (array_keys($menuTrackedIds) as $handle) {
				$this->clearMenu($handle);
			}
			return;
		}

		/** @var array<int, true> $allTracked */
		$allTracked = [];
		foreach ($menuTrackedIds as $idsMap) {
			foreach ($idsMap as $pid => $_) {
				$allTracked[$pid] = true;
			}
		}

		/** @var array<int, true> $matchedDescendants */
		$matchedDescendants = [];
		$pagesApi = $this->wire()->pages;
		foreach (array_chunk(array_keys($allTracked), 200) as $chunk) {
			$foundIds = $pagesApi->findIDs("has_parent={$ancestorPageId}, id=" . implode('|', $chunk) . ', include=all, limit=' . count($chunk));
			foreach ($foundIds as $foundId) {
				$matchedDescendants[(int) $foundId] = true;
			}
		}

		if ($matchedDescendants === []) {
			return;
		}

		foreach ($menuTrackedIds as $handle => $idsMap) {
			foreach ($idsMap as $pid => $_) {
				if (isset($matchedDescendants[$pid])) {
					$this->clearMenu($handle);
					break;
				}
			}
		}
	}

	/**
	 * Invalidate cached menus whose `entry` nodes reference `$entry`.
	 */
	public function invalidateForEntry(EntryItem $entry): void
	{
		$this->invalidateForEntries([$entry]);
	}

	/**
	 * Invalidate cached menus whose `entry` nodes reference any entry in `$entries`, issuing at most one L2 scan.
	 *
	 * @param iterable<EntryItem> $entries
	 */
	public function invalidateForEntries(iterable $entries): void
	{
		$candidateKeys = [];
		foreach ($entries as $entry) {
			if (!$entry instanceof EntryItem || $entry->isNull() || NavigationBlueprints::isNavigationType($entry->type)) {
				continue;
			}
			$entriesApi = Entries::instance($entry);
			if ($entriesApi instanceof Entries && NavigationBlueprints::isInternalSystemType($entriesApi, $entry->type)) {
				continue;
			}
			foreach ($this->extractEntryLookupKeys($entry) as $key) {
				$candidateKeys[$key] = $key;
			}
		}
		if ($candidateKeys === []) {
			return;
		}

		$this->invalidateForEntryKeys(array_values($candidateKeys));
	}

	/**
	 * Invalidate cached menus matching any lowercase `id`, `type:id`, `slug`, or `type:slug` key in `$candidateKeys`.
	 *
	 * @param list<string> $candidateKeys
	 */
	public function invalidateForEntryKeys(array $candidateKeys): void
	{
		$lookup = [];
		foreach ($candidateKeys as $key) {
			$clean = strtolower(trim($key));
			if ($clean !== '') {
				$lookup[$clean] = true;
			}
		}
		if ($lookup === []) {
			return;
		}

		$menusToInvalidate = [];

		foreach ($this->cachedMenuEntryKeys as $handle => $entryKeys) {
			foreach ($entryKeys as $ek) {
				if (isset($lookup[$ek])) {
					$menusToInvalidate[$handle] = $handle;
					break;
				}
			}
		}

		foreach ($this->resolvedTreeCache as $tree) {
			foreach ($tree->referencedEntryKeys() as $ek) {
				if (isset($lookup[$ek])) {
					$menusToInvalidate[$tree->menu->handle] = $tree->menu->handle;
					break;
				}
			}
		}

		if (!$this->wire()->database->inTransaction()) {
			$this->flushPendingWireCache();
		}

		$cache = $this->wire()->cache;
		$entryIndexRows = $cache->getFor(Navigation::CACHE_NAMESPACE, '__menu_entry_index:*');
		if (is_array($entryIndexRows)) {
			$prefix = Navigation::CACHE_NAMESPACE . '____menu_entry_index:';
			foreach ($entryIndexRows as $fullKey => $entryKeys) {
				if (!is_string($fullKey) || !str_starts_with($fullKey, $prefix) || !is_array($entryKeys)) {
					continue;
				}
				$handle = substr($fullKey, strlen($prefix));
				if ($handle === '') {
					continue;
				}
				foreach ($entryKeys as $ek) {
					if (is_string($ek) && isset($lookup[strtolower($ek)])) {
						$menusToInvalidate[$handle] = $handle;
						break;
					}
				}
			}
		}

		foreach ($menusToInvalidate as $handle) {
			$this->clearMenu($handle);
		}

		if ($this->wire()->database->inTransaction()) {
			foreach (array_keys($lookup) as $ek) {
				$this->pendingWireCacheEntryKeys[(string) $ek] = true;
			}
		} else {
			foreach (array_keys($lookup) as $ek) {
				$cleanKey = (string) $ek;
				unset($this->memoryInvalidatedEntryKeys[$cleanKey], $this->pendingWireCacheEntryKeys[$cleanKey]);
			}
		}
	}

	/**
	 * Extract lowercase candidate lookup keys (`id`, `type:id`, `slug`, `type:slug`) for `$entry`.
	 *
	 * @return list<string>
	 */
	public static function extractEntryLookupKeys(EntryItem $entry): array
	{
		$keys = [];
		$id = strtolower(trim($entry->id));
		$type = strtolower(trim($entry->type));
		$slug = strtolower(trim((string) $entry->name));
		if ($id !== '') {
			$keys[] = $id;
			if ($type !== '') {
				$keys[] = $type . ':' . $id;
			}
		}
		if ($slug !== '') {
			$keys[] = $slug;
			if ($type !== '') {
				$keys[] = $type . ':' . $slug;
			}
		}

		return array_values(array_unique($keys));
	}

	/**
	 * Clear L1 and L2 `WireCache` state for a single normalized menu handle without wiping unrelated menus.
	 */
	private function clearMenu(string $normalizedHandle): void
	{
		if ($normalizedHandle === '') {
			return;
		}

		foreach (array_keys($this->resolvedTreeCache) as $key) {
			if (str_starts_with($key, $normalizedHandle . ':')) {
				unset($this->resolvedTreeCache[$key]);
			}
		}
		unset(
			$this->cachedMenuPageIds[$normalizedHandle],
			$this->cachedMenuEntryKeys[$normalizedHandle],
			$this->cachedMenuChildrenParentIds[$normalizedHandle],
		);

		if ($this->wire()->database->inTransaction()) {
			if (!$this->pendingWireCacheClearAll) {
				$this->pendingWireCacheHandles[$normalizedHandle] = true;
			}
			return;
		}

		unset($this->pendingWireCacheHandles[$normalizedHandle], $this->memoryInvalidatedHandles[$normalizedHandle]);
		$this->deleteMenuWireCache($normalizedHandle);
	}

	/**
	 * Collect lowercase tracked entry keys across L1 and per-menu L2 reverse indexes for cheap pre-filtering.
	 *
	 * @return array<string, bool>
	 */
	public function trackedEntryKeyMap(): array
	{
		$tracked = [];
		foreach ($this->cachedMenuEntryKeys as $keys) {
			foreach ($keys as $key) {
				$tracked[strtolower($key)] = true;
			}
		}
		$entryIndexRows = $this->wire()->cache->getFor(Navigation::CACHE_NAMESPACE, '__menu_entry_index:*');
		if (is_array($entryIndexRows)) {
			$prefix = Navigation::CACHE_NAMESPACE . '____menu_entry_index:';
			foreach ($entryIndexRows as $fullKey => $keys) {
				if (!is_string($fullKey) || !str_starts_with($fullKey, $prefix) || !is_array($keys)) {
					continue;
				}
				foreach ($keys as $key) {
					if (is_string($key) && $key !== '') {
						$tracked[strtolower($key)] = true;
					}
				}
			}
		}

		return $tracked;
	}

	private function deleteMenuWireCache(string $normalizedHandle): void
	{
		if ((bool) $this->wire()->config->demo) {
			return;
		}
		$cache = $this->wire()->cache;
		$cache->deleteFor(Navigation::CACHE_NAMESPACE, $normalizedHandle . ':*');
		foreach (['__menu_page_index', '__menu_entry_index', '__menu_children_parent_index'] as $indexName) {
			$cache->deleteFor(Navigation::CACHE_NAMESPACE, $indexName . ':' . $normalizedHandle);
		}
	}

	/**
	 * Flush any deferred L2 `WireCache` invalidations once no database transaction is active.
	 */
	public function flushPendingWireCache(): void
	{
		if ($this->wire()->database->inTransaction()) {
			return;
		}

		if ($this->pendingWireCacheClearAll) {
			$this->pendingWireCacheClearAll = false;
			$this->pendingWireCacheHandles = [];
			$this->memoryInvalidatedAll = false;
			$this->memoryInvalidatedHandles = [];
			$this->memoryInvalidatedEntryKeys = [];
			$this->pendingWireCacheEntryKeys = [];
			if (!(bool) $this->wire()->config->demo) {
				$this->wire()->cache->deleteFor(Navigation::CACHE_NAMESPACE);
			}
			return;
		}

		if ($this->pendingWireCacheEntryKeys !== []) {
			foreach (array_keys($this->pendingWireCacheEntryKeys) as $pendingEntryKey) {
				unset($this->memoryInvalidatedEntryKeys[$pendingEntryKey]);
			}
			$this->pendingWireCacheEntryKeys = [];
		}

		if ($this->pendingWireCacheHandles === []) {
			return;
		}

		$handles = array_keys($this->pendingWireCacheHandles);
		$this->pendingWireCacheHandles = [];
		foreach ($handles as $handle) {
			unset($this->memoryInvalidatedHandles[$handle]);
			$this->deleteMenuWireCache($handle);
		}
	}

	/**
	 * Record page, entry, and `Page Children` parent dependencies for a cached `NavigationTree`.
	 */
	private function recordDependencies(string $menuHandle, NavigationTree $tree, bool $persistWireCache): void
	{
		$pageIds = $tree->referencedPageIds();
		$existingPages = $this->cachedMenuPageIds[$menuHandle] ?? [];
		$mergedPages = array_values(array_unique(array_merge($existingPages, $pageIds)));
		sort($mergedPages);
		$this->cachedMenuPageIds[$menuHandle] = $mergedPages;

		$entryKeys = $tree->referencedEntryKeys();
		$existingEntries = $this->cachedMenuEntryKeys[$menuHandle] ?? [];
		$mergedEntries = array_values(array_unique(array_merge($existingEntries, $entryKeys)));
		sort($mergedEntries);
		$this->cachedMenuEntryKeys[$menuHandle] = $mergedEntries;

		$childrenParentIds = $tree->childrenParentIds();
		$existingChildrenParents = $this->cachedMenuChildrenParentIds[$menuHandle] ?? [];
		$mergedChildrenParents = array_values(array_unique(array_merge($existingChildrenParents, $childrenParentIds)));
		sort($mergedChildrenParents);
		$this->cachedMenuChildrenParentIds[$menuHandle] = $mergedChildrenParents;

		if ($persistWireCache && !(bool) $this->wire()->config->demo) {
			$cache = $this->wire()->cache;
			if ($mergedPages !== []) {
				$this->persistIndex($cache, '__menu_page_index', $menuHandle, $mergedPages, true);
			}
			if ($mergedEntries !== []) {
				$this->persistIndex($cache, '__menu_entry_index', $menuHandle, $mergedEntries, false);
			}
			if ($mergedChildrenParents !== []) {
				$this->persistIndex($cache, '__menu_children_parent_index', $menuHandle, $mergedChildrenParents, true);
			}
		}
	}

	/**
	 * @param list<int|string> $values
	 */
	private function persistIndex(WireCache $cache, string $indexName, string $menuHandle, array $values, bool $intCast): void
	{
		$existing = $cache->getFor(Navigation::CACHE_NAMESPACE, $indexName . ':' . $menuHandle);
		$prev = is_array($existing)
			? ($intCast ? array_map('intval', $existing) : array_map('strval', $existing))
			: [];
		$combined = array_values(array_unique(array_merge($prev, $values)));
		sort($combined);
		$cache->save(Navigation::CACHE_NAMESPACE . '__' . $indexName . ':' . $menuHandle, $combined, WireCache::expireNever);
	}

	private function storeL1Tree(string $cacheKey, NavigationTree $tree): void
	{
		if (!isset($this->resolvedTreeCache[$cacheKey]) && count($this->resolvedTreeCache) >= self::MAX_L1_TREES) {
			$oldestKey = array_key_first($this->resolvedTreeCache);
			if ($oldestKey !== null) {
				unset($this->resolvedTreeCache[$oldestKey]);
			}
		}

		$this->resolvedTreeCache[$cacheKey] = $tree;
	}
}
