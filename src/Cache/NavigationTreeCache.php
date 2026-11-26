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
		$langPage = $this->resolveCanonicalLanguagePage($explicitLang, $user->language ?? null);
		$langKey = $langPage instanceof Page && $langPage->id > 0
			? (string) ((int) $langPage->id)
			: ((is_int($explicitLang) || (is_string($explicitLang) && trim($explicitLang) !== '')) ? trim((string) $explicitLang) : '0');

		$activeLang = $langPage ?? (($explicitLang instanceof Page || is_int($explicitLang) || is_string($explicitLang))
			? $explicitLang
			: ($user->language ?? null));
		$defaultCurrentUrl = $currentPage instanceof Page
			? ResolutionContext::resolvePageUrl($currentPage, $activeLang)
			: '';
		$currentUrl = (string) ($options['currentUrl'] ?? $defaultCurrentUrl);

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

		if (!$noCache && isset($this->resolvedTreeCache[$cacheKey])) {
			return $this->resolvedTreeCache[$cacheKey];
		}

		$inTransaction = $this->wire()->database->inTransaction();
		if (!$inTransaction) {
			$this->flushPendingWireCache();
		}

		$cache = $this->wire()->cache;
		$canUseWireCache = !$noCache && !$includeHiddenNodes && $menu->cacheTtl > 0 && !$inTransaction;
		$wireCacheKey = '';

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
				$hydratedTree = NavigationTree::fromCachePayload($menu, $cachedPayload);
				$treeBuilder->applyActiveContext($hydratedTree, $currentPage, $currentUrl);
				$this->storeL1Tree($cacheKey, $hydratedTree);
				$this->recordDependencies($menu->handle, $hydratedTree, false);
				return $hydratedTree;
			}
		}

		$tree = $treeBuilder->build($menu, $options);
		if ($canUseWireCache && $wireCacheKey !== '') {
			$cache->saveFor(Navigation::CACHE_NAMESPACE, $wireCacheKey, $tree->toCachePayload(), $menu->cacheTtl);
			$this->recordDependencies($menu->handle, $tree, true);
		}
		if (!$noCache) {
			$this->storeL1Tree($cacheKey, $tree);
			$this->recordDependencies($menu->handle, $tree, false);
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
		$this->wire()->cache->deleteFor(Navigation::CACHE_NAMESPACE);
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
			if ($pageObj instanceof Page && $pageObj->id > 0 && (int) $pageObj->parent_id > 0) {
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
		$index = $cache->getFor(Navigation::CACHE_NAMESPACE, '__menu_page_index');
		if (is_array($index)) {
			foreach ($index as $handle => $pageIds) {
				if (is_string($handle) && is_array($pageIds) && in_array($pageId, array_map('intval', $pageIds), true)) {
					$menusToInvalidate[$handle] = $handle;
				}
			}
		}

		$childrenIndex = $cache->getFor(Navigation::CACHE_NAMESPACE, '__menu_children_parent_index');
		if (is_array($childrenIndex)) {
			foreach ($childrenIndex as $handle => $parentIds) {
				if (
					is_string($handle)
					&& !isset($menusToInvalidate[$handle])
					&& is_array($parentIds)
					&& $matchesChildrenParents(array_map('intval', $parentIds))
				) {
					$menusToInvalidate[$handle] = $handle;
				}
			}
		}

		foreach ($menusToInvalidate as $handle) {
			$this->clearMenu($handle);
		}
	}

	/**
	 * Invalidate cached menus whose `entry` nodes reference `$entry`.
	 */
	public function invalidateForEntry(EntryItem $entry): void
	{
		if ($entry->isNull() || NavigationBlueprints::isNavigationType($entry->type)) {
			return;
		}
		$entries = Entries::instance($entry);
		if ($entries instanceof Entries && NavigationBlueprints::isInternalSystemType($entries, $entry->type)) {
			return;
		}

		$candidateKeys = [];
		$id = strtolower(trim($entry->id));
		$type = strtolower(trim($entry->type));
		$slug = strtolower(trim((string) $entry->name));
		if ($id !== '') {
			$candidateKeys[$id] = true;
			if ($type !== '') {
				$candidateKeys[$type . ':' . $id] = true;
			}
		}
		if ($slug !== '') {
			$candidateKeys[$slug] = true;
			if ($type !== '') {
				$candidateKeys[$type . ':' . $slug] = true;
			}
		}
		if ($candidateKeys === []) {
			return;
		}

		$menusToInvalidate = [];

		foreach ($this->cachedMenuEntryKeys as $handle => $entryKeys) {
			foreach ($entryKeys as $ek) {
				if (isset($candidateKeys[$ek])) {
					$menusToInvalidate[$handle] = $handle;
					break;
				}
			}
		}

		foreach ($this->resolvedTreeCache as $tree) {
			foreach ($tree->referencedEntryKeys() as $ek) {
				if (isset($candidateKeys[$ek])) {
					$menusToInvalidate[$tree->menu->handle] = $tree->menu->handle;
					break;
				}
			}
		}

		if (!$this->wire()->database->inTransaction()) {
			$this->flushPendingWireCache();
		}

		$cache = $this->wire()->cache;
		$entryIndex = $cache->getFor(Navigation::CACHE_NAMESPACE, '__menu_entry_index');
		if (is_array($entryIndex)) {
			foreach ($entryIndex as $handle => $entryKeys) {
				if (!is_string($handle) || !is_array($entryKeys)) {
					continue;
				}
				foreach ($entryKeys as $ek) {
					if (is_string($ek) && isset($candidateKeys[strtolower($ek)])) {
						$menusToInvalidate[$handle] = $handle;
						break;
					}
				}
			}
		}

		foreach ($menusToInvalidate as $handle) {
			$this->clearMenu($handle);
		}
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

		unset($this->pendingWireCacheHandles[$normalizedHandle]);
		$this->deleteMenuWireCache($normalizedHandle);
	}

	private function deleteMenuWireCache(string $normalizedHandle): void
	{
		$cache = $this->wire()->cache;
		$cache->deleteFor(Navigation::CACHE_NAMESPACE, $normalizedHandle . ':*');
		foreach (['__menu_page_index', '__menu_entry_index', '__menu_children_parent_index'] as $indexName) {
			$index = $cache->getFor(Navigation::CACHE_NAMESPACE, $indexName);
			if (is_array($index) && array_key_exists($normalizedHandle, $index)) {
				unset($index[$normalizedHandle]);
				$cache->save(Navigation::CACHE_NAMESPACE . '__' . $indexName, $index, WireCache::expireNever);
			}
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
			$this->wire()->cache->deleteFor(Navigation::CACHE_NAMESPACE);
			return;
		}

		if ($this->pendingWireCacheHandles === []) {
			return;
		}

		$handles = array_keys($this->pendingWireCacheHandles);
		$this->pendingWireCacheHandles = [];
		foreach ($handles as $handle) {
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

		if ($persistWireCache) {
			$cache = $this->wire()->cache;
			$this->persistIndex($cache, '__menu_page_index', $menuHandle, $mergedPages, true);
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
		$index = $cache->getFor(Navigation::CACHE_NAMESPACE, $indexName);
		if (!is_array($index)) {
			$index = [];
		}
		$prev = isset($index[$menuHandle]) && is_array($index[$menuHandle])
			? ($intCast ? array_map('intval', $index[$menuHandle]) : array_map('strval', $index[$menuHandle]))
			: [];
		$combined = array_values(array_unique(array_merge($prev, $values)));
		sort($combined);
		$index[$menuHandle] = $combined;
		$cache->save(Navigation::CACHE_NAMESPACE . '__' . $indexName, $index, WireCache::expireNever);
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

	private function resolveCanonicalLanguagePage(mixed $explicitLang, mixed $userLang): ?Page
	{
		if ($explicitLang instanceof Page && $explicitLang->id > 0) {
			return $explicitLang;
		}

		$languages = $this->wire()->languages;
		if ($languages === null) {
			return null;
		}

		if (is_int($explicitLang) || (is_string($explicitLang) && ctype_digit(trim($explicitLang)))) {
			$candidate = $languages->get((int) trim((string) $explicitLang));
			return $candidate instanceof Page && $candidate->id > 0 ? $candidate : null;
		}

		if (is_string($explicitLang) && trim($explicitLang) !== '') {
			$cleanName = $this->wire()->sanitizer->pageName(trim($explicitLang));
			$candidate = $cleanName !== '' ? $languages->get($cleanName) : null;
			return $candidate instanceof Page && $candidate->id > 0 ? $candidate : null;
		}

		if ($userLang instanceof Page && $userLang->id > 0) {
			return $userLang;
		}

		$defaultLang = $languages->getDefault();

		return $defaultLang instanceof Page && $defaultLang->id > 0 ? $defaultLang : null;
	}
}
