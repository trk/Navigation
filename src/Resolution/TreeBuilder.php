<?php

declare(strict_types=1);

namespace Totoglu\Navigation\Resolution;

use ProcessWire\Page;
use ProcessWire\Wire;
use ProcessWire\Entries;
use Totoglu\Entries\Entity\EntryItem;
use Totoglu\Entries\Entity\Uuid;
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
		$languages = $this->wire()->languages;
		$user = $this->wire()->user;

		$currentPage = $options['currentPage'] ?? $this->wire()->page;
		if (!$currentPage instanceof Page || !$currentPage->id) {
			$currentPage = null;
		}

		$rawLang = $options['language'] ?? $user->language ?? null;
		$language = ($rawLang instanceof Page || is_int($rawLang) || is_string($rawLang)) ? $rawLang : null;

		$targetLangObj = null;
		if ($language instanceof \ProcessWire\Language && $language->id > 0) {
			$targetLangObj = $language;
		} elseif ($languages !== null && $language !== null) {
			$candidate = null;
			if ($language instanceof Page && $language->id > 0) {
				$candidate = $languages->get($language->id);
			} elseif (is_int($language) && $language > 0) {
				$candidate = $languages->get($language);
			} elseif (is_string($language) && $language !== '') {
				$langKey = $sanitizer->pageName($language);
				if ($langKey === 'default') {
					$candidate = $languages->getDefault();
				} elseif ($langKey !== '') {
					$candidate = $languages->get($langKey);
				}
			}
			if ($candidate instanceof \ProcessWire\Language && $candidate->id > 0) {
				$targetLangObj = $candidate;
			}
		}

		if ($currentPage instanceof Page) {
			$defaultCurrentUrl = ResolutionContext::resolvePageUrl($currentPage, $language);
		} else {
			$defaultCurrentUrl = (string) $input->url();
		}

		$currentUrl = isset($options['currentUrl']) && is_string($options['currentUrl']) && $options['currentUrl'] !== ''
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
					if ($childItem->isUnpublished() || isset($seenParents[$childId])) {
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
				$eid = strtolower(trim((string) $rawItem->getUnformatted('target_entry_id')));
				$etype = strtolower(trim((string) $rawItem->getUnformatted('target_entry_type')));
				if ($eid !== '' && !NavigationBlueprints::isInternalSystemType($this->entries, $etype)) {
					$referencedEntryKeys[$eid] = $eid;
					if ($etype !== '') {
						$referencedEntryKeys[$etype . ':' . $eid] = $etype . ':' . $eid;
					}
					if (Uuid::isValid($eid)) {
						$entryIdsToPreload[$eid] = $eid;
					}
				}
			}
		}

		/** @var array<int, Page> $preloadedPages */
		$preloadedPages = [];
		if ($pageIdsToPreload !== []) {
			foreach ($pages->getById(array_values($pageIdsToPreload)) as $loadedPage) {
				if ($loadedPage instanceof Page && $loadedPage->id > 0) {
					$preloadedPages[(int) $loadedPage->id] = $loadedPage;
				}
			}
		}

		/** @var array<string, EntryItem> $preloadedEntries */
		$preloadedEntries = [];
		if ($entryIdsToPreload !== []) {
			$foundEntries = $this->entries->getMany(array_values($entryIdsToPreload));
			foreach ($foundEntries as $loadedEntry) {
				if (
					$loadedEntry instanceof EntryItem
					&& !$loadedEntry->isNull()
					&& !NavigationBlueprints::isInternalSystemType($this->entries, $loadedEntry->type)
				) {
					$preloadedEntries[strtolower($loadedEntry->id)] = $loadedEntry;
					$loadedSlug = strtolower(trim((string) $loadedEntry->name));
					if ($loadedSlug !== '') {
						$pair = strtolower($loadedEntry->type) . ':' . $loadedSlug;
						$referencedEntryKeys[$pair] = $pair;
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
					if (FieldSensitivityPolicy::isSensitive($bpFieldDef)) {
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
			language: $language,
		);

		$visited = [];
		$prevUserLang = $user->language ?? null;
		$shouldRestoreLang = $targetLangObj !== null
			&& (!$prevUserLang instanceof \ProcessWire\Language || (int) $prevUserLang->id !== (int) $targetLangObj->id);
		if ($shouldRestoreLang) {
			$user->language = $targetLangObj;
		}
		try {
			$rootNodes = $this->buildBranch('', 0, $byParent, $context, $visited, $sensitiveLookup);
		} finally {
			if ($shouldRestoreLang && $prevUserLang instanceof \ProcessWire\Language) {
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
			$selector = sprintf(
				'type=%s, menu_handle=%s, status!=%d',
				$nodeType,
				$safeHandle,
				EntryItem::STATUS_TRASH
			);
			if ($includeUnpublished) {
				$selector .= ', include=all';
			}

			$total += $this->entries->count($selector);
		}

		return $total;
	}

	/**
	 * Load raw `EntryItem` records belonging to `$menu`.
	 *
	 * @return list<EntryItem>
	 */
	public function loadRawNodes(MenuDefinition $menu, bool $includeUnpublished = false): array
	{
		$safeHandle = $this->wire()->sanitizer->selectorValue($menu->handle);

		$itemsById = [];
		foreach (NavigationBlueprints::registeredNodeTypes($this->entries, $menu) as $nodeType) {
			$selector = sprintf(
				'type=%s, menu_handle=%s, status!=%d, sort=sort, limit=5000',
				$nodeType,
				$safeHandle,
				EntryItem::STATUS_TRASH
			);
			if ($includeUnpublished) {
				$selector .= ', include=all';
			}

			$found = $this->entries->find($selector);
			foreach ($found as $item) {
				if (!$item instanceof EntryItem) {
					continue;
				}
				if (!$includeUnpublished && !$item->isPublished()) {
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

			$isNodePublished = !$rawItem->isUnpublished();
			if (!$isNodePublished && !$context->includeHiddenNodes) {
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
				$customData[$fieldKey] = $rawItem->get($fieldKey);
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
