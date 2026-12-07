<?php

declare(strict_types=1);

namespace Totoglu\Navigation\Resolution;

use ProcessWire\Language;
use ProcessWire\Page;
use ProcessWire\PageArray;
use ProcessWire\Pagefile;
use ProcessWire\Pagefiles;
use ProcessWire\Wire;
use ProcessWire\Entries;
use Totoglu\Entries\Entity\EntryArray;
use Totoglu\Entries\Entity\EntryItem;
use Totoglu\Entries\Entity\Uuid;
use Totoglu\Entries\Language\EntryLanguageValue;
use Totoglu\Entries\Schema\Blueprint;
use Totoglu\Entries\Schema\FieldSensitivityPolicy;
use Totoglu\Navigation\Contracts\NodeTargetResolverInterface;
use Totoglu\Navigation\Entity\MenuDefinition;
use Totoglu\Navigation\Entity\NavigationNode;
use Totoglu\Navigation\Entity\NavigationTree;
use Totoglu\Navigation\Schema\NavigationBlueprints;
use Totoglu\Navigation\Security\NavigationSelectorGuard;

/**
 * Assembles hierarchical `NavigationTree` instances from `Entries` node records,
 * delegating target resolution to `NodeTargetResolverInterface` adapters and computing active trails.
 */
final class TreeBuilder extends Wire
{
	/** @var list<NodeTargetResolverInterface> */
	private array $adapters = [];

	public function __construct(
		private readonly Entries $entries,
	) {
		parent::__construct();
		if (!$this->wire()) {
			$this->entries->wire($this);
		}

		$this->adapters = [
			new PageTargetAdapter(),
			new UrlTargetAdapter(),
			new EntryTargetAdapter(),
			new PassiveTargetAdapter(),
			new PageChildrenTargetAdapter(),
		];
	}

	/**
	 * Register a custom `NodeTargetResolverInterface` adapter (prepended so custom adapters can override defaults).
	 */
	public function registerAdapter(NodeTargetResolverInterface $adapter): self
	{
		array_unshift($this->adapters, $adapter);
		return $this;
	}

	/**
	 * Check whether any registered target adapter supports `$nodeType`.
	 */
	public function supportsNodeType(string $nodeType): bool
	{
		$clean = strtolower(trim($nodeType));
		if ($clean === '') {
			return false;
		}
		foreach ($this->adapters as $adapter) {
			if ($adapter->supports($clean)) {
				return true;
			}
		}

		return false;
	}

	/**
	 * Build a resolved `NavigationTree` for `$menu`.
	 *
	 * @param array{currentPage?: ?Page, currentUrl?: string, includeHiddenPages?: bool, includeHiddenNodes?: bool, language?: Page|int|string|null} $options
	 */
	public function build(MenuDefinition $menu, array $options = []): NavigationTree
	{
		NavigationBlueprints::registerMenuNodeBlueprint($this->entries, $menu);

		$pages = $this->wire()->pages;
		$sanitizer = $this->wire()->sanitizer;
		$config = $this->wire()->config;
		$input = $this->wire()->input;
		$user = $this->wire()->user;

		$currentPage = $options['currentPage'] ?? $this->wire()->page;
		if (!$currentPage instanceof Page || !$currentPage->id) {
			$currentPage = null;
		}

		$rawLang = $options['language'] ?? $user->language ?? null;
		$language = ($rawLang instanceof Page || is_int($rawLang) || is_string($rawLang)) ? $rawLang : null;
		$targetLangObj = ResolutionContext::resolveLanguage($this->wire(), $options['language'] ?? null, $user->language ?? null);
		$urlLang = $targetLangObj ?? $language;

		if ($currentPage instanceof Page) {
			$defaultCurrentUrl = ResolutionContext::resolvePageUrl($currentPage, $urlLang);
		} else {
			$defaultCurrentUrl = (string) $input->url();
		}

		$currentUrl = array_key_exists('currentUrl', $options) && is_string($options['currentUrl'])
			? $options['currentUrl']
			: $defaultCurrentUrl;

		$includeHiddenPages = isset($options['includeHiddenPages'])
			? (bool) $options['includeHiddenPages']
			: $menu->includeHiddenPages;

		$includeHiddenNodes = (bool) ($options['includeHiddenNodes'] ?? false);

		$rawItems = $this->loadRawNodes($menu, true);
		if ($rawItems === []) {
			return new NavigationTree($menu, []);
		}

		/** @var array<string, EntryItem> $byId */
		$byId = [];
		foreach ($rawItems as $item) {
			$byId[strtolower($item->id)] = $item;
		}

		/** @var array<string, list<EntryItem>> $byParent */
		$byParent = [];
		foreach ($rawItems as $item) {
			$parentId = strtolower(trim((string) $item->getUnformatted('parent_node_id')));
			if ($parentId !== '' && !isset($byId[$parentId])) {
				$parentId = '';
			}
			$byParent[$parentId][] = $item;
		}

		foreach ($byParent as &$group) {
			usort($group, static fn (EntryItem $a, EntryItem $b): int => $a->sort <=> $b->sort);
		}
		unset($group);

		// When hidden nodes are excluded, prune entire subtrees below unpublished parents before preloading targets.
		if ($includeHiddenNodes) {
			$activeRawItems = $rawItems;
		} else {
			$activeRawItems = [];
			$queue = [''];
			$seenParents = ['' => true];
			while ($queue !== []) {
				$currParentId = array_shift($queue);
				foreach ($byParent[$currParentId] ?? [] as $childItem) {
					$childId = strtolower($childItem->id);
					if (!$childItem->isPublished() || $childItem->isTrash() || isset($seenParents[$childId])) {
						continue;
					}
					$seenParents[$childId] = true;
					$activeRawItems[] = $childItem;
					$queue[] = $childId;
				}
			}
			if ($activeRawItems === []) {
				return new NavigationTree($menu, []);
			}
		}

		// Batch-preload target ProcessWire Pages and Entries items in single queries to avoid N+1 lookups
		$pageIdsToPreload = [];
		$entryIdsToPreload = [];
		/** @var array<string, array<string, string>> $entrySlugsToPreload */
		$entrySlugsToPreload = [];
		$referencedEntryKeys = [];
		$childrenParentIds = [];
		foreach ($activeRawItems as $rawItem) {
			$nodeType = strtolower(trim((string) ($rawItem->getUnformatted('node_type') ?: 'page')));
			if (in_array($nodeType, ['page', 'children'], true)) {
				$pid = PageTargetAdapter::extractPageId($rawItem);
				if ($pid > 0) {
					$pageIdsToPreload[$pid] = $pid;
					if ($nodeType === 'children') {
						$childrenParentIds[$pid] = $pid;
					}
				}
			} elseif ($nodeType === 'entry') {
				$eidRaw = trim((string) $rawItem->getUnformatted('target_entry_id'));
				$eid = strtolower($eidRaw);
				$etype = strtolower(trim((string) $rawItem->getUnformatted('target_entry_type')));
				if ($eid !== '' && !NavigationBlueprints::isInternalSystemType($this->entries, $etype)) {
					$referencedEntryKeys[$eid] = $eid;
					if ($etype !== '') {
						$referencedEntryKeys[$etype . ':' . $eid] = $etype . ':' . $eid;
					}
					if (Uuid::isValid($eid)) {
						$entryIdsToPreload[$eid] = $eid;
					} elseif ($etype !== '' && strpbrk($eidRaw, '=<>%*^$~|,') === false) {
						$cleanType = $sanitizer->name($etype);
						if ($cleanType !== '' && !NavigationBlueprints::isInternalSystemType($this->entries, $cleanType)) {
							$entrySlugsToPreload[$cleanType][$eidRaw] = $eidRaw;
						}
					}
				}
			}
		}

		/** @var array<int, Page> $preloadedPages */
		$preloadedPages = [];
		/** @var array<int, true> $queriedPageIds */
		$queriedPageIds = [];
		if ($pageIdsToPreload !== []) {
			foreach (array_chunk(array_values($pageIdsToPreload), 200) as $pageChunk) {
				foreach ($pageChunk as $chunkPid) {
					$queriedPageIds[$chunkPid] = true;
				}
				foreach ($pages->getById($pageChunk) as $loadedPage) {
					if ($loadedPage instanceof Page && $loadedPage->id > 0) {
						$preloadedPages[(int) $loadedPage->id] = $loadedPage;
					}
				}
			}
		}

		/** @var array<string, EntryItem> $preloadedEntries */
		$preloadedEntries = [];
		/** @var array<string, true> $queriedEntryKeys */
		$queriedEntryKeys = [];
		if ($entryIdsToPreload !== []) {
			foreach (array_chunk(array_values($entryIdsToPreload), 250) as $entryChunk) {
				foreach ($entryChunk as $chunkEid) {
					$queriedEntryKeys[$chunkEid] = true;
				}
				$foundEntries = $this->entries->getMany($entryChunk);
				foreach ($foundEntries as $loadedEntry) {
					if (
						$loadedEntry instanceof EntryItem
						&& !$loadedEntry->isNull()
						&& !NavigationBlueprints::isInternalSystemType($this->entries, $loadedEntry->type)
					) {
						$preloadedEntries[strtolower($loadedEntry->id)] = $loadedEntry;
						$loadedTypeIdKey = strtolower($loadedEntry->type) . ':' . strtolower($loadedEntry->id);
						$referencedEntryKeys[$loadedTypeIdKey] = $loadedTypeIdKey;
						if (!$loadedEntry->hasStatus(EntryItem::STATUS_TRASH)) {
							$loadedSlug = strtolower(trim((string) $loadedEntry->name));
							if ($loadedSlug !== '') {
								$pair = strtolower($loadedEntry->type) . ':' . $loadedSlug;
								if (
									!isset($preloadedEntries[$pair])
									|| $this->entryPreloadPriority($loadedEntry) > $this->entryPreloadPriority($preloadedEntries[$pair])
								) {
									$preloadedEntries[$pair] = $loadedEntry;
								}
								$referencedEntryKeys[$pair] = $pair;
							}
						}
					}
				}
			}
		}

		foreach ($entrySlugsToPreload as $cleanType => $slugMap) {
			$safeType = $sanitizer->selectorValue($cleanType);
			$typeLower = strtolower($cleanType);
			foreach (array_keys($slugMap) as $slugVal) {
				$queriedEntryKeys[$typeLower . ':' . strtolower($slugVal)] = true;
			}
			foreach (array_chunk(array_values($slugMap), 100) as $slugChunk) {
				$safeSlugs = implode('|', array_map(
					static fn (string $s): string => $sanitizer->selectorValue($s),
					$slugChunk
				));
				$foundSlugEntries = $this->entries->find("type={$safeType}, name={$safeSlugs}, status!=trash, include=all, limit=250");
				foreach ($foundSlugEntries as $loadedEntry) {
					if (
						$loadedEntry instanceof EntryItem
						&& !$loadedEntry->isNull()
						&& !$loadedEntry->hasStatus(EntryItem::STATUS_TRASH)
						&& !NavigationBlueprints::isInternalSystemType($this->entries, $loadedEntry->type)
					) {
						$preloadedEntries[strtolower($loadedEntry->id)] = $loadedEntry;
						$loadedTypeIdKey = strtolower($loadedEntry->type) . ':' . strtolower($loadedEntry->id);
						$referencedEntryKeys[$loadedTypeIdKey] = $loadedTypeIdKey;
						$loadedSlug = strtolower(trim((string) $loadedEntry->name));
						if ($loadedSlug !== '') {
							$pair = strtolower($loadedEntry->type) . ':' . $loadedSlug;
							if (
								!isset($preloadedEntries[$pair])
								|| $this->entryPreloadPriority($loadedEntry) > $this->entryPreloadPriority($preloadedEntries[$pair])
							) {
								$preloadedEntries[$pair] = $loadedEntry;
							}
							$referencedEntryKeys[$pair] = $pair;
						}
					}
				}
			}
		}

		/** @var array<string, bool> $sensitiveLookup */
		$sensitiveLookup = [];
		if ($menu->fields !== []) {
			$bpName = NavigationBlueprints::registerMenuNodeBlueprint($this->entries, $menu);
			$blueprint = $this->entries->registry()->get($bpName);
			if ($blueprint instanceof Blueprint) {
				foreach ($blueprint->fields as $bpFieldName => $bpFieldDef) {
					if (FieldSensitivityPolicy::isSensitive($bpFieldDef) || !$bpFieldDef->isViewableBy($user)) {
						$sensitiveLookup[$bpFieldName] = true;
					}
				}
			}
		}

		$context = new ResolutionContext(
			menu: $menu,
			entries: $this->entries,
			pages: $pages,
			sanitizer: $sanitizer,
			currentPage: $currentPage,
			currentUrl: $currentUrl,
			httpHost: (string) ($config->httpHost ?? ''),
			includeHiddenPages: $includeHiddenPages,
			includeHiddenNodes: $includeHiddenNodes,
			preloadedPages: $preloadedPages,
			preloadedEntries: $preloadedEntries,
			depth: 0,
			language: $urlLang,
			queriedPageIds: $queriedPageIds,
			queriedEntryKeys: $queriedEntryKeys,
		);

		$visited = [];
		$prevUserLang = $user->language ?? null;
		$shouldRestoreLang = $targetLangObj !== null
			&& (!$prevUserLang instanceof Language || (int) $prevUserLang->id !== (int) $targetLangObj->id);
		if ($shouldRestoreLang) {
			$user->language = $targetLangObj;
		}
		try {
			$rootNodes = $this->buildBranch('', 0, $byParent, $context, $visited, $sensitiveLookup);
		} finally {
			if ($shouldRestoreLang && $prevUserLang instanceof Language) {
				$user->language = $prevUserLang;
			}
		}

		$tree = new NavigationTree(
			$menu,
			$rootNodes,
			array_values($pageIdsToPreload),
			array_values($referencedEntryKeys),
			array_values($childrenParentIds),
		);
		return $this->applyActiveContext($tree, $currentPage, $currentUrl);
	}

	/**
	 * Apply active and active-trail flags onto `$tree` for the given `$currentPage` and `$currentUrl`.
	 */
	public function applyActiveContext(NavigationTree $tree, ?Page $currentPage, string $currentUrl): NavigationTree
	{
		$ancestorPageIds = [];
		if ($currentPage instanceof Page && $currentPage->id) {
			foreach ($currentPage->parents() as $parentPage) {
				if ($parentPage instanceof Page && $parentPage->id > 1) {
					$ancestorPageIds[(int) $parentPage->id] = true;
				}
			}
		}

		$normalizedCurrentPath = $this->normalizePath($currentUrl);
		$currentPageId = $currentPage instanceof Page ? (int) $currentPage->id : 0;

		foreach ($tree->nodes() as $rootNode) {
			$this->markActiveStates($rootNode, $currentPageId, $normalizedCurrentPath, $ancestorPageIds);
		}

		return $tree;
	}

	/**
	 * Count persisted navigation nodes belonging to `$menu` via `Entries::count()`.
	 */
	public function countRawNodes(MenuDefinition $menu, bool $includeUnpublished = true): int
	{
		NavigationBlueprints::registerMenuNodeBlueprint($this->entries, $menu);
		$safeHandle = $this->wire()->sanitizer->selectorValue($menu->handle);

		$total = 0;
		foreach (NavigationBlueprints::registeredNodeTypes($this->entries, $menu) as $nodeType) {
			$selector = $includeUnpublished
				? sprintf('type=%s, menu_handle=%s, status!=trash, include=all', $nodeType, $safeHandle)
				: sprintf('type=%s, menu_handle=%s, status=published', $nodeType, $safeHandle);

			$total += $this->entries->count($selector);
		}

		return $total;
	}

	/**
	 * Count persisted navigation nodes across `$menus` in a single grouped `Entries::groupBy()` query.
	 *
	 * @param array<int|string, MenuDefinition> $menus
	 * @return array<string, int>
	 */
	public function countRawNodesByMenus(array $menus, bool $includeUnpublished = true): array
	{
		if ($menus === []) {
			return [];
		}

		/** @var array<string, int> $counts */
		$counts = [];
		/** @var array<string, MenuDefinition> $normalizedMenus */
		$normalizedMenus = [];
		foreach ($menus as $key => $menu) {
			$handle = $menu->handle !== '' ? $menu->handle : MenuDefinition::normalizeHandle((string) $key);
			if ($handle === '') {
				continue;
			}
			$counts[$handle] = 0;
			$normalizedMenus[$handle] = $menu;
			NavigationBlueprints::registerMenuNodeBlueprint($this->entries, $menu);
		}

		if ($normalizedMenus === []) {
			return [];
		}

		$nodeTypes = NavigationBlueprints::registeredNodeTypes($this->entries, null, $normalizedMenus);
		if ($nodeTypes === []) {
			return $counts;
		}

		$sanitizer = $this->wire()->sanitizer;
		$typesSpec = implode('|', array_map(
			static fn (string $type): string => $sanitizer->selectorValue($type),
			$nodeTypes
		));
		$selector = $includeUnpublished
			? "type={$typesSpec}, status!=trash, include=all"
			: "type={$typesSpec}, status=published";

		$grouped = $this->entries->groupBy($selector, 'menu_handle', 'COUNT');
		foreach ($grouped as $rawHandle => $cnt) {
			$normalized = MenuDefinition::normalizeHandle((string) $rawHandle);
			if ($normalized !== '' && array_key_exists($normalized, $counts)) {
				$counts[$normalized] += max(0, (int) $cnt);
			}
		}

		return $counts;
	}

	/**
	 * Load raw `EntryItem` records belonging to `$menu`.
	 *
	 * @return list<EntryItem>
	 */
	public function loadRawNodes(MenuDefinition $menu, bool $includeUnpublished = false, bool $includeTrash = false): array
	{
		$safeHandle = $this->wire()->sanitizer->selectorValue($menu->handle);

		$itemsById = [];
		foreach (NavigationBlueprints::registeredNodeTypes($this->entries, $menu) as $nodeType) {
			if ($includeTrash) {
				$selector = sprintf('type=%s, menu_handle=%s, sort=sort, limit=5000, include=all', $nodeType, $safeHandle);
			} elseif ($includeUnpublished) {
				$selector = sprintf('type=%s, menu_handle=%s, status!=trash, sort=sort, limit=5000, include=all', $nodeType, $safeHandle);
			} else {
				$selector = sprintf('type=%s, menu_handle=%s, status=published, sort=sort, limit=5000', $nodeType, $safeHandle);
			}

			$found = $this->entries->find($selector);
			foreach ($found as $item) {
				if (!$item instanceof EntryItem) {
					continue;
				}
				if (!$includeTrash && $item->isTrash()) {
					continue;
				}
				if (!$includeUnpublished && !$includeTrash && !$item->isPublished()) {
					continue;
				}
				$item->of(true);
				$itemsById[strtolower($item->id)] = $item;
			}
		}

		$list = array_values($itemsById);
		usort($list, static fn (EntryItem $a, EntryItem $b): int => $a->sort <=> $b->sort);

		return $list;
	}

	/**
	 * @param array<string, list<EntryItem>> $byParent
	 * @param array<string, bool> $visited
	 * @param array<string, bool> $sensitiveLookup
	 * @return list<NavigationNode>
	 */
	private function buildBranch(
		string $parentId,
		int $depth,
		array $byParent,
		ResolutionContext $context,
		array &$visited,
		array $sensitiveLookup = [],
	): array {
		if ($depth >= $context->menu->maxDepth || !isset($byParent[$parentId])) {
			return [];
		}

		$branchContext = $context->withDepth($depth);
		$nodes = [];
		foreach ($byParent[$parentId] as $rawItem) {
			$itemId = strtolower($rawItem->id);
			if (isset($visited[$itemId])) {
				continue;
			}
			$visited[$itemId] = true;

			$isNodePublished = $rawItem->isPublished();
			if ((!$isNodePublished || $rawItem->isTrash()) && !$context->includeHiddenNodes) {
				continue;
			}

			$nodeType = strtolower(trim((string) ($rawItem->get('node_type') ?: 'page')));
			$adapter = $this->resolveAdapter($nodeType);
			$resolved = $adapter->resolve($rawItem, $branchContext);

			$isVisible = $isNodePublished && $resolved->visible;

			if (!$isVisible && !$context->includeHiddenNodes) {
				continue;
			}

			// Inline `Page Children` expansion splices child pages directly at the current depth in frontend trees
			if (
				$nodeType === 'children'
				&& $resolved->passiveKind === 'inline'
				&& !$context->includeHiddenNodes
			) {
				foreach ($resolved->dynamicChildren as $dynChild) {
					$nodes[] = $dynChild;
				}
				continue;
			}

			$children = [];
			if ($depth + 1 < $context->menu->maxDepth) {
				$children = $this->buildBranch($itemId, $depth + 1, $byParent, $context, $visited, $sensitiveLookup);
				if ($resolved->dynamicChildren !== []) {
					$children = [...$children, ...$resolved->dynamicChildren];
				}
			}

			$customData = [];
			foreach (array_keys($context->menu->fields) as $fieldKey) {
				if (isset($sensitiveLookup[$fieldKey])) {
					continue;
				}
				$customData[$fieldKey] = $this->normalizeCustomFieldValue($rawItem->get($fieldKey), $rawItem, $fieldKey);
			}

			$rawDescription = $rawItem->get('description');
			$description = is_scalar($rawDescription) || $rawDescription instanceof \Stringable
				? trim((string) $rawDescription)
				: '';
			$panelHandle = $depth === 0
				? NavigationSelectorGuard::sanitizePanelHandle($rawItem->getUnformatted('panel_handle'))
				: '';

			$nodes[] = new NavigationNode(
				id: $rawItem->id,
				menuHandle: $context->menu->handle,
				parentId: $parentId,
				type: $nodeType,
				title: $resolved->title,
				url: $resolved->url,
				depth: $depth,
				sort: $rawItem->sort,
				openNewTab: (bool) $rawItem->get('open_new_tab'),
				isExternal: $resolved->isExternal,
				isPassive: $resolved->isPassive,
				passiveKind: $resolved->passiveKind,
				pageId: $resolved->pageId,
				entryId: $resolved->entryId,
				entryType: $resolved->entryType,
				itemClasses: NavigationSelectorGuard::parseCssClasses($rawItem->get('item_classes')),
				linkClasses: NavigationSelectorGuard::parseCssClasses($rawItem->get('link_classes')),
				attributes: NavigationSelectorGuard::sanitizeAttributes($rawItem->get('custom_attributes')),
				customData: $customData,
				visible: $isVisible,
				targetPublished: $resolved->targetPublished && $isNodePublished,
				entryItem: $rawItem,
				children: $children,
				icon: NavigationSelectorGuard::sanitizeIconName($rawItem->getUnformatted('icon')),
				description: $description,
				panelHandle: $panelHandle,
			);
		}

		return $nodes;
	}

	private function normalizeCustomFieldValue(mixed $val, ?EntryItem $entry = null, string $fieldKey = ''): mixed
	{
		if ($val === null || is_scalar($val)) {
			return $val;
		}
		if ($val instanceof EntryLanguageValue) {
			return (string) $val;
		}
		if ($val instanceof Page) {
			return $val->id > 0 ? (int) $val->id : 0;
		}
		if ($val instanceof PageArray) {
			$ids = [];
			foreach ($val as $page) {
				if ($page->id > 0) {
					$ids[] = (int) $page->id;
				}
			}
			return $ids;
		}
		if ($val instanceof Pagefile) {
			return (string) $val->url;
		}
		if ($val instanceof Pagefiles) {
			$urls = [];
			foreach ($val as $file) {
				if ($file instanceof Pagefile) {
					$urls[] = (string) $file->url;
				}
			}
			return $urls;
		}
		if ($val instanceof EntryItem) {
			return $val->id;
		}
		if ($val instanceof EntryArray) {
			$ids = [];
			foreach ($val as $item) {
				if ($item->id !== '') {
					$ids[] = $item->id;
				}
			}
			return $ids;
		}
		if (is_array($val)) {
			$normalized = [];
			foreach ($val as $k => $v) {
				$normalized[$k] = $this->normalizeCustomFieldValue($v);
			}
			return $normalized;
		}
		if ($entry instanceof EntryItem && $fieldKey !== '') {
			$resolvedMedia = $entry->resolveMedia($fieldKey);
			if ($resolvedMedia !== []) {
				$urls = array_values(array_filter(
					array_map(static fn(array $m): string => $m['url'], $resolvedMedia),
					static fn(string $u): bool => $u !== ''
				));
				if ($urls !== []) {
					return is_iterable($val) ? $urls : $urls[0];
				}
			}
		}
		if ($val instanceof \JsonSerializable) {
			return $val->jsonSerialize();
		}
		if ($val instanceof \Stringable) {
			return (string) $val;
		}

		return null;
	}

	private function resolveAdapter(string $nodeType): NodeTargetResolverInterface
	{
		foreach ($this->adapters as $adapter) {
			if ($adapter->supports($nodeType)) {
				return $adapter;
			}
		}

		return new UrlTargetAdapter();
	}

	/**
	 * @param array<int, bool> $ancestorPageIds
	 */
	private function markActiveStates(
		NavigationNode $node,
		int $currentPageId,
		string $normalizedCurrentPath,
		array $ancestorPageIds,
	): bool {
		$node->setActive(false);
		$node->setActiveTrail(false);

		$isExactActive = false;

		if ($currentPageId > 0 && $node->pageId > 0 && $node->pageId === $currentPageId) {
			$isExactActive = true;
		} elseif (!$node->isPassive && !$node->isExternal && $node->url !== '' && $node->url !== '#') {
			$nodePath = $this->normalizePath($node->url);
			if ($nodePath !== '' && $nodePath === $normalizedCurrentPath) {
				$isExactActive = true;
			}
		}

		$hasActiveChild = false;
		foreach ($node->children() as $child) {
			if ($this->markActiveStates($child, $currentPageId, $normalizedCurrentPath, $ancestorPageIds)) {
				$hasActiveChild = true;
			}
		}

		$isAncestorPageMatch = $node->pageId > 1 && isset($ancestorPageIds[$node->pageId]);

		if ($isExactActive) {
			$node->setActive(true);
		}
		if ($isExactActive || $hasActiveChild || $isAncestorPageMatch) {
			$node->setActiveTrail(true);
			return true;
		}

		return false;
	}

	private function entryPreloadPriority(EntryItem $entry): int
	{
		if (!$entry->isLive()) {
			return 1;
		}

		return $entry->isHidden() ? 2 : 3;
	}

	private function normalizePath(string $url): string
	{
		$path = (string) parse_url($url, PHP_URL_PATH);
		if ($path === '') {
			return '';
		}
		if ($path !== '/') {
			$path = '/' . trim($path, '/') . '/';
		}
		return $path;
	}
}
