<?php

declare(strict_types=1);

namespace Totoglu\Navigation\Hierarchy;

use ProcessWire\Entries;
use ProcessWire\Wire;
use ProcessWire\WireException;
use Totoglu\Entries\Entity\EntryItem;
use Totoglu\Entries\Entity\Uuid;
use Totoglu\Navigation\Entity\MenuDefinition;
use Totoglu\Navigation\Entity\NodeType;
use Totoglu\Navigation\Entity\PassiveKind;
use Totoglu\Navigation\Resolution\TreeBuilder;
use Totoglu\Navigation\Schema\MenuRegistry;
use Totoglu\Navigation\Schema\NavigationBlueprints;
use Totoglu\Navigation\Security\NavigationSelectorGuard;

/**
 * Deep module encapsulating navigation node creation, hierarchy validation
 * (cycle detection, `maxDepth`, subtree span, and `STATUS_LOCKED` enforcement),
 * sibling sorting, indent/outdent, flat batch reordering, duplication, and deletion.
 */
final class NodeHierarchyManager extends Wire
{
	private readonly NodePayloadMapper $mapper;

	public function __construct(
		private readonly Entries $entries,
		private readonly MenuRegistry $menuRegistry,
		private readonly TreeBuilder $treeBuilder,
	) {
		parent::__construct();
		if (!$this->wire()) {
			$this->entries->wire($this);
		}
		$this->mapper = new NodePayloadMapper($this->entries);
		$this->wire($this->mapper);
	}

	/**
	 * Instantiate a new navigation node `EntryItem` for `$menuHandle` (does not persist until `saveNode()`).
	 *
	 * @param array<string, mixed> $data
	 */
	public function createNode(string $menuHandle, array $data = []): EntryItem
	{
		$normalized = MenuDefinition::normalizeHandle($menuHandle);
		if ($normalized === '') {
			throw new WireException($this->_('Menu handle cannot be empty when creating a navigation node.'));
		}

		$menu = $this->resolveMenu($normalized);
		$bpName = NavigationBlueprints::registerMenuNodeBlueprint($this->entries, $menu);

		$parentId = isset($data['parent_node_id']) && is_string($data['parent_node_id'])
			? strtolower(trim($data['parent_node_id']))
			: '';

		$depth = 0;
		if ($parentId !== '') {
			if (!Uuid::isValid($parentId)) {
				throw new WireException(sprintf(
					$this->_("Parent navigation node '%s' does not exist in menu '%s'."),
					$parentId,
					$menu->handle
				));
			}
			$parentNode = $this->entries->get($parentId);
			if (
				!$parentNode instanceof EntryItem
				|| $parentNode->isNull()
				|| !NavigationBlueprints::isNodeType($parentNode->type)
				|| MenuDefinition::normalizeHandle((string) $parentNode->get('menu_handle')) !== $menu->handle
			) {
				throw new WireException(sprintf(
					$this->_("Parent navigation node '%s' does not exist in menu '%s'."),
					$parentId,
					$menu->handle
				));
			}
			if (self::isDividerItem($parentNode)) {
				throw new WireException($this->_('Divider navigation items cannot have child items.'));
			}
			$depth = ((int) $parentNode->get('node_depth')) + 1;
			if ($depth >= $menu->maxDepth) {
				throw new WireException(sprintf(
					$this->_('Cannot add child node at depth %d; menu "%s" allows a maximum depth of %d.'),
					$depth + 1,
					$menu->handle,
					$menu->maxDepth
				));
			}
		}

		$safeFields = NavigationSelectorGuard::filterAllowedNodeFields($data, $menu);
		$payload = array_merge([
			'menu_handle' => $menu->handle,
			'parent_node_id' => $parentId,
			'node_depth' => $depth,
			'node_type' => NodeType::Page->value,
			'sync_status' => true,
			'override_title' => false,
			'open_new_tab' => false,
		], $safeFields);

		$payload['menu_handle'] = $menu->handle;
		$payload['parent_node_id'] = $parentId;
		$payload['node_depth'] = $depth;

		$node = $this->entries->create($bpName, $payload);
		if (array_key_exists('target_link', $data)) {
			$rawExplicitType = strtolower(trim(NavigationSelectorGuard::scalarInput($data['node_type'] ?? 'link')));
			if (!in_array($rawExplicitType, [NodeType::Passive->value, NodeType::Children->value], true)) {
				NodePayloadMapper::applyLinkFieldToNode($node, $data['target_link']);
			}
		}
		if (isset($data['sort']) && is_numeric($data['sort'])) {
			$node->sort = max(0, (int) $data['sort']);
		} else {
			$node->sort = $this->nextSortOrder($menu, $parentId);
		}

		$this->normalizeAndValidateNode($node, $menu, false);

		return $node;
	}

	/**
	 * Validate hierarchy constraints (`maxDepth`, parent existence, cycle safety), normalize/sanitize fields, and persist `$node`.
	 */
	public function saveNode(EntryItem $node): bool
	{
		if (!NavigationBlueprints::isNodeType($node->type)) {
			throw new WireException($this->_('Invalid entry blueprint type for navigation node.'));
		}

		$menuHandle = MenuDefinition::normalizeHandle((string) $node->get('menu_handle'));
		if ($menuHandle === '') {
			throw new WireException($this->_('Navigation node requires a valid menu_handle.'));
		}

		$menu = $this->resolveMenu($menuHandle);
		NavigationBlueprints::registerMenuNodeBlueprint($this->entries, $menu);

		return $this->persistNode($node, $menu);
	}

	/**
	 * @param array{byId: array<string, EntryItem>, byParent: array<string, list<EntryItem>>}|null $preloadedIndex
	 */
	private function persistNode(EntryItem $node, MenuDefinition $menu, ?array $preloadedIndex = null): bool
	{
		$nodeId = strtolower(trim($node->id));
		$index = $preloadedIndex ?? $this->indexNodesByMenu($menu);

		if ($node->created > 0 || ($nodeId !== '' && Uuid::isValid($nodeId))) {
			$persisted = $nodeId !== '' ? ($index['byId'][$nodeId] ?? $this->entries->get($nodeId)) : null;
			if ($persisted instanceof EntryItem && !$persisted->isNull()) {
				$this->assertNodeUnlocked($persisted);
			}
		}

		$this->normalizeAndValidateNode($node, $menu, true);

		$parentId = strtolower(trim((string) $node->get('parent_node_id')));

		if ($parentId !== '') {
			if (!Uuid::isValid($parentId) || $parentId === $nodeId) {
				throw new WireException($this->_('A navigation node cannot be its own parent.'));
			}

			$parentNode = $index['byId'][$parentId] ?? $this->entries->get($parentId);
			if (
				!$parentNode instanceof EntryItem
				|| $parentNode->isNull()
				|| !NavigationBlueprints::isNodeType($parentNode->type)
				|| MenuDefinition::normalizeHandle((string) $parentNode->get('menu_handle')) !== $menu->handle
			) {
				throw new WireException(sprintf(
					$this->_("Parent node '%s' does not exist in menu '%s'."),
					$parentId,
					$menu->handle
				));
			}
			if (self::isDividerItem($parentNode)) {
				throw new WireException($this->_('Divider navigation items cannot have child items.'));
			}

			$cursor = $parentNode;
			$hops = 0;
			while ($cursor instanceof EntryItem && !$cursor->isNull()) {
				$cursorParentId = strtolower(trim((string) $cursor->get('parent_node_id')));
				if ($cursorParentId === '') {
					break;
				}
				if ($cursorParentId === $nodeId) {
					throw new WireException($this->_('Circular navigation hierarchy detected: cannot move a node inside its own descendant.'));
				}
				if (++$hops > 20) {
					throw new WireException($this->_('Maximum navigation nesting hops exceeded.'));
				}
				$cursor = $index['byId'][$cursorParentId] ?? null;
			}

			$depth = $hops + 1;
			$subtreeSpan = $this->measureSubtreeDepthSpan($index['byParent'], $nodeId);
			if ($depth + $subtreeSpan >= $menu->maxDepth) {
				throw new WireException(sprintf(
					$this->_('Cannot place node at depth %d (subtree span +%d); menu "%s" allows a maximum depth of %d.'),
					$depth + 1,
					$subtreeSpan,
					$menu->handle,
					$menu->maxDepth
				));
			}

			$node->set('parent_node_id', $parentId);
			$node->set('node_depth', $depth);
		} else {
			$node->set('parent_node_id', '');
			$node->set('node_depth', 0);
		}

		$node->set('menu_handle', $menu->handle);

		$hasDescendants = $nodeId !== ''
			&& isset($index['byParent'][$nodeId])
			&& $index['byParent'][$nodeId] !== [];
		if ($hasDescendants && self::isDividerItem($node)) {
			throw new WireException($this->_('Divider navigation items cannot have child items.'));
		}

		if (!$hasDescendants) {
			return $this->entries->save($node);
		}

		return (bool) $this->entries->transaction(function () use ($node, $index, $nodeId): bool {
			$saved = $this->entries->save($node);
			if ($saved) {
				$this->recalculateDescendantDepthsFromMap($index['byParent'], $nodeId, (int) $node->get('node_depth'));
			}

			return $saved;
		});
	}

	/**
	 * Move `$nodeId` to a new parent (`null` or `''` for root) and optional sort position.
	 *
	 * @return ?string Normalized menu handle when moved, or `null` on failure.
	 */
	public function moveNode(string $nodeId, ?string $newParentId, ?int $newSort = null): ?string
	{
		return $this->entries->transaction(function () use ($nodeId, $newParentId, $newSort): ?string {
			$node = $this->requireNode($nodeId);
			$this->assertNodeUnlocked($node);

			$menu = $this->resolveMenu((string) $node->get('menu_handle'));
			$index = $this->indexNodesByMenu($menu);

			return $this->moveNodeWithinTransaction($node, $menu, $newParentId, $newSort, $index);
		});
	}

	/**
	 * @param array{byId: array<string, EntryItem>, byParent: array<string, list<EntryItem>>} $index
	 */
	private function moveNodeWithinTransaction(
		EntryItem $node,
		MenuDefinition $menu,
		?string $newParentId,
		?int $newSort,
		array $index,
	): ?string {
		$normalizedParentId = strtolower(trim((string) $newParentId));
		$node->set('parent_node_id', $normalizedParentId);
		if ($newSort !== null) {
			$node->sort = max(0, $newSort);
		} else {
			$siblings = $this->sortedSiblingsFromIndex($index, $normalizedParentId);
			$maxSort = 0;
			foreach ($siblings as $sib) {
				if ($sib->sort >= $maxSort) {
					$maxSort = $sib->sort + 1;
				}
			}
			$node->sort = $maxSort;
		}

		NavigationBlueprints::registerMenuNodeBlueprint($this->entries, $menu);
		$saved = $this->persistNode($node, $menu, $index);
		if ($saved && $newSort !== null) {
			$this->reindexSiblingsWithInserted($index, $normalizedParentId, $node, max(0, $newSort));
		}

		return $saved ? $menu->handle : null;
	}

	/**
	 * Indent `$nodeId` one level deeper by making it the last child of its immediate previous sibling.
	 *
	 * @return ?string Normalized menu handle when indented, or `null` when unchanged.
	 */
	public function indentNode(string $nodeId): ?string
	{
		return $this->entries->transaction(function () use ($nodeId): ?string {
			$node = $this->findNode($nodeId);
			if ($node === null) {
				return null;
			}
			$this->assertNodeUnlocked($node);

			$menu = $this->resolveMenu((string) $node->get('menu_handle'));
			$index = $this->indexNodesByMenu($menu);
			$currentParentId = strtolower(trim((string) $node->get('parent_node_id')));
			$siblings = $this->sortedSiblingsFromIndex($index, $currentParentId);
			$prevSibling = null;
			foreach ($siblings as $sib) {
				if (strtolower($sib->id) === strtolower($node->id)) {
					break;
				}
				$prevSibling = $sib;
			}

			if (!$prevSibling instanceof EntryItem || self::isDividerItem($prevSibling)) {
				return null;
			}

			return $this->moveNodeWithinTransaction($node, $menu, $prevSibling->id, null, $index);
		});
	}

	/**
	 * Outdent `$nodeId` one level up by making it the next sibling after its current parent.
	 *
	 * @return ?string Normalized menu handle when outdented, or `null` when unchanged.
	 */
	public function outdentNode(string $nodeId): ?string
	{
		return $this->entries->transaction(function () use ($nodeId): ?string {
			$node = $this->findNode($nodeId);
			if ($node === null) {
				return null;
			}
			$this->assertNodeUnlocked($node);

			$currentParentId = strtolower(trim((string) $node->get('parent_node_id')));
			if ($currentParentId === '') {
				return null;
			}

			$menu = $this->resolveMenu((string) $node->get('menu_handle'));
			$index = $this->indexNodesByMenu($menu);
			$parentNode = $index['byId'][$currentParentId] ?? $this->findNode($currentParentId);
			if (!$parentNode instanceof EntryItem || $parentNode->isNull()) {
				return null;
			}

			$grandParentId = strtolower(trim((string) $parentNode->get('parent_node_id')));
			$grandSiblings = $this->sortedSiblingsFromIndex($index, $grandParentId);
			$parentIndex = $this->findNodeIndex($grandSiblings, $parentNode->id);
			$insertSort = $parentIndex >= 0 ? $parentIndex + 1 : $parentNode->sort + 1;

			return $this->moveNodeWithinTransaction($node, $menu, $grandParentId, $insertSort, $index);
		});
	}

	/**
	 * Shift `$nodeId` up (`$direction = -1`) or down (`$direction = 1`) among its siblings.
	 */
	public function moveNodeSibling(string $nodeId, int $direction): ?string
	{
		return $this->entries->transaction(function () use ($nodeId, $direction): ?string {
			$node = $this->findNode($nodeId);
			if ($node === null) {
				return null;
			}
			$this->assertNodeUnlocked($node);

			$menu = $this->resolveMenu((string) $node->get('menu_handle'));
			$parentId = strtolower(trim((string) $node->get('parent_node_id')));
			$siblings = $this->siblingsOf($menu, $parentId);
			$count = count($siblings);
			if ($count <= 1) {
				return null;
			}

			$currentIndex = $this->findNodeIndex($siblings, $node->id);
			if ($currentIndex < 0) {
				return null;
			}

			$targetIndex = $currentIndex + ($direction < 0 ? -1 : 1);
			if ($targetIndex < 0 || $targetIndex >= $count) {
				return null;
			}
			$this->assertNodeUnlocked($siblings[$targetIndex]);

			$temp = $siblings[$currentIndex];
			$siblings[$currentIndex] = $siblings[$targetIndex];
			$siblings[$targetIndex] = $temp;

			$toSave = [];
			foreach ($siblings as $sortIdx => $sib) {
				if ($sib->sort !== $sortIdx) {
					$this->assertNodeUnlocked($sib);
					$sib->sort = $sortIdx;
					$toSave[] = $sib;
				}
			}

			if ($toSave !== []) {
				$this->entries->saveMany($toSave);
			}

			return $menu->handle;
		});
	}

	/**
	 * Batch-reorder a menu's entire node tree from the canonical flat list `[{'id': '...', 'parent_id': '...', 'sort': 0}]`.
	 *
	 * @param list<array<string, mixed>> $treeOrder
	 */
	public function reorderTree(string $menuHandle, array $treeOrder): int
	{
		$flatSpec = $this->normalizeFlatReorderPayload($treeOrder);
		if ($flatSpec === []) {
			return 0;
		}

		return (int) $this->entries->transaction(function () use ($menuHandle, $flatSpec): int {
			$menu = $this->resolveMenu($menuHandle);
			$rawNodes = $this->treeBuilder->loadRawNodes($menu, true);
			if ($rawNodes === []) {
				return 0;
			}

			/** @var array<string, EntryItem> $nodesById */
			$nodesById = [];
			foreach ($rawNodes as $rawNode) {
				$nodesById[strtolower($rawNode->id)] = $rawNode;
			}

			foreach ($flatSpec as $spec) {
				$id = $spec['id'];
				if (!isset($nodesById[$id])) {
					continue;
				}
				$existingNode = $nodesById[$id];
				if (!$existingNode->hasStatus(EntryItem::STATUS_LOCKED)) {
					continue;
				}
				$existingParentId = strtolower(trim((string) $existingNode->get('parent_node_id')));
				if ($spec['parent_id'] !== $existingParentId || $spec['sort'] !== $existingNode->sort) {
					throw new WireException($this->_('This record is locked and cannot be modified.'));
				}
			}

			/** @var array<string, string> $parentMap */
			$parentMap = [];
			foreach ($nodesById as $id => $item) {
				$parentMap[$id] = strtolower(trim((string) $item->get('parent_node_id')));
			}
			foreach ($flatSpec as $spec) {
				if (isset($nodesById[$spec['id']])) {
					if ($spec['parent_id'] !== '' && !isset($nodesById[$spec['parent_id']])) {
						throw new WireException(sprintf(
							$this->_("Invalid parent node '%s' in reorder payload."),
							$spec['parent_id']
						));
					}
					$parentMap[$spec['id']] = $spec['parent_id'];
				}
			}

			$this->assertParentMapHasNoDividerParents($parentMap, $nodesById);
			$computedDepths = $this->resolveHierarchyDepths($parentMap, $menu, true);

			/** @var array<string, EntryItem> $toSaveById */
			$toSaveById = [];
			foreach ($flatSpec as $spec) {
				$id = $spec['id'];
				if (!isset($nodesById[$id])) {
					continue;
				}
				$node = $nodesById[$id];
				$existingParentId = strtolower(trim((string) $node->get('parent_node_id')));
				$existingDepth = (int) $node->get('node_depth');
				$newDepth = $computedDepths[$id] ?? 0;
				if ($spec['parent_id'] === $existingParentId && $newDepth === $existingDepth && $spec['sort'] === $node->sort) {
					continue;
				}
				$this->assertNodeUnlocked($node);
				$node->set('parent_node_id', $spec['parent_id']);
				$node->set('node_depth', $newDepth);
				$node->sort = $spec['sort'];
				$toSaveById[$id] = $node;
			}

			foreach ($nodesById as $id => $node) {
				if (isset($toSaveById[$id])) {
					continue;
				}
				$newDepth = $computedDepths[$id] ?? 0;
				if ((int) $node->get('node_depth') !== $newDepth) {
					$this->assertNodeUnlocked($node);
					$node->set('node_depth', $newDepth);
					$toSaveById[$id] = $node;
				}
			}

			if ($toSaveById === []) {
				return 0;
			}

			return $this->entries->saveMany(array_values($toSaveById));
		});
	}

	/**
	 * Duplicate a navigation node at the same parent level, immediately after the original.
	 */
	public function duplicateNode(string $nodeId): ?EntryItem
	{
		return $this->entries->transaction(function () use ($nodeId): ?EntryItem {
			$node = $this->findNode($nodeId);
			if ($node === null) {
				return null;
			}

			$menu = $this->resolveMenu((string) $node->get('menu_handle'));
			$index = $this->indexNodesByMenu($menu);
			$parentId = strtolower(trim((string) $node->get('parent_node_id')));
			$siblings = $this->sortedSiblingsFromIndex($index, $parentId);
			$origIndex = $this->findNodeIndex($siblings, $node->id);
			$insertIndex = $origIndex >= 0 ? $origIndex + 1 : $node->sort + 1;

			$cloned = $this->entries->cloneItem($node, [], false);
			$cloned->sort = $insertIndex;

			NavigationBlueprints::registerMenuNodeBlueprint($this->entries, $menu);
			if (!$this->persistNode($cloned, $menu, $index)) {
				throw new WireException($this->_('Failed to duplicate navigation item.'));
			}
			$this->reindexSiblingsWithInserted($index, $parentId, $cloned, $insertIndex);

			return $cloned;
		});
	}

	/**
	 * Delete a navigation node and either cascade-delete its descendants or promote them to its parent.
	 * Rejects deletion whenever the target node or any cascade-deleted descendant is `STATUS_LOCKED`.
	 *
	 * @return array{deletedCount: int, menuHandle: string}
	 */
	public function deleteNode(string $nodeId, bool $cascadeChildren = true): array
	{
		$targetId = strtolower(trim($nodeId));
		if ($targetId === '' || !Uuid::isValid($targetId)) {
			return ['deletedCount' => 0, 'menuHandle' => ''];
		}

		/** @var array{deletedCount: int, menuHandle: string} $result */
		$result = $this->entries->transaction(function () use ($targetId, $cascadeChildren): array {
			$node = $this->findNode($targetId);
			if ($node === null) {
				return ['deletedCount' => 0, 'menuHandle' => ''];
			}

			$this->assertNodeUnlocked($node);

			$menuHandle = (string) $node->get('menu_handle');
			$menu = null;
			try {
				$menu = $this->resolveMenu($menuHandle);
			} catch (WireException) {
				$menu = null;
			} catch (\Throwable $e) {
				if (!(bool) $this->wire()->config->demo) {
					$this->wire()->log->error(sprintf(
						"Navigation: Unexpected error resolving menu '%s' during deleteNode: [%s] %s",
						$menuHandle,
						$e::class,
						$e->getMessage()
					));
				}
				$menu = null;
			}

			$index = $menu !== null ? $this->indexNodesByMenu($menu) : $this->indexOrphanedNodes($node);
			$childrenByParent = $index['byParent'];

			if ($cascadeChildren) {
				$toDelete = [$node];
				$collect = static function (string $pid) use (&$collect, &$toDelete, $childrenByParent): void {
					foreach ($childrenByParent[$pid] ?? [] as $child) {
						$toDelete[] = $child;
						$collect(strtolower($child->id));
					}
				};
				$collect($targetId);

				foreach ($toDelete as $deleteCandidate) {
					$this->assertNodeUnlocked($deleteCandidate);
				}

				$deletedCount = $this->entries->deleteMany($toDelete);
			} else {
				$parentOfTarget = strtolower(trim((string) $node->get('parent_node_id')));
				$depthOfTarget = $parentOfTarget !== '' && isset($index['byId'][$parentOfTarget])
					? ((int) $index['byId'][$parentOfTarget]->get('node_depth')) + 1
					: 0;
				$directChildren = $childrenByParent[$targetId] ?? [];
				usort($directChildren, static fn (EntryItem $a, EntryItem $b): int => $a->sort <=> $b->sort);

				$parentSiblings = $childrenByParent[$parentOfTarget] ?? [];
				usort($parentSiblings, static fn (EntryItem $a, EntryItem $b): int => $a->sort <=> $b->sort);

				$reorderedParentLevel = [];
				foreach ($parentSiblings as $sib) {
					if (strtolower($sib->id) === $targetId) {
						foreach ($directChildren as $child) {
							$reorderedParentLevel[] = $child;
						}
						continue;
					}
					$reorderedParentLevel[] = $sib;
				}

				foreach ($directChildren as $child) {
					$this->assertNodeUnlocked($child);
				}

				$toSave = [];
				foreach ($reorderedParentLevel as $sortIdx => $itemAtLevel) {
					$isPromotedChild = strtolower(trim((string) $itemAtLevel->get('parent_node_id'))) === $targetId;
					$sortChanged = $itemAtLevel->sort !== $sortIdx;
					if ($isPromotedChild || $sortChanged) {
						$this->assertNodeUnlocked($itemAtLevel);
						if ($isPromotedChild) {
							$itemAtLevel->set('parent_node_id', $parentOfTarget);
							$itemAtLevel->set('node_depth', $depthOfTarget);
						}
						$itemAtLevel->sort = $sortIdx;
						$toSave[] = $itemAtLevel;
					}
				}

				if ($toSave !== []) {
					$this->entries->saveMany($toSave);
				}
				foreach ($directChildren as $child) {
					$this->recalculateDescendantDepthsFromMap($childrenByParent, strtolower($child->id), $depthOfTarget);
				}

				$deletedCount = $this->entries->delete($node) ? 1 : 0;
			}

			return [
				'deletedCount' => $deletedCount,
				'menuHandle' => $menu !== null ? $menu->handle : $menuHandle,
			];
		});

		return $result;
	}

	/**
	 * Validate a `$parentMap` (`nodeId => parentId`) for cycles and compute 0-based `node_depth` for each node.
	 *
	 * @param array<string, string> $parentMap
	 * @return array<string, int>
	 */
	public function resolveHierarchyDepths(array $parentMap, MenuDefinition $menu, bool $strictMaxDepth = true): array
	{
		$depths = [];
		foreach ($parentMap as $id => $parentId) {
			$depth = 0;
			$cursorId = $parentId;
			$seen = [$id => true];

			while ($cursorId !== '') {
				if (isset($seen[$cursorId])) {
					throw new WireException(sprintf(
						$this->_("Circular navigation hierarchy detected in menu '%s'."),
						$menu->handle
					));
				}
				$seen[$cursorId] = true;
				$depth++;
				$cursorId = $parentMap[$cursorId] ?? '';
			}

			if ($strictMaxDepth && $depth >= $menu->maxDepth) {
				throw new WireException(sprintf(
					$this->_('Cannot place node "%s" at depth %d; menu "%s" allows maxDepth of %d.'),
					$id,
					$depth + 1,
					$menu->handle,
					$menu->maxDepth
				));
			}

			$depths[$id] = $strictMaxDepth ? $depth : min($depth, max(0, $menu->maxDepth - 1));
		}

		return $depths;
	}

	/**
	 * Delegate payload normalization and validation to `NodePayloadMapper`.
	 */
	public function normalizeAndValidateNode(EntryItem $node, MenuDefinition $menu, bool $applyFallbackTitle = true): void
	{
		$customTypeChecker = function (string $rawType) use ($menu): bool {
			if ($this->treeBuilder->supportsNodeType($rawType)) {
				return true;
			}
			$nav = $this->wire()->fuel->get('navigation');
			if ($nav instanceof \ProcessWire\Navigation) {
				$nav->ensureCustomAdaptersLoaded($menu);
			}

			return $this->treeBuilder->supportsNodeType($rawType);
		};

		$this->mapper->normalizeAndValidateNode($node, $menu, $applyFallbackTitle, $customTypeChecker);
	}

	private function findNode(string $nodeId): ?EntryItem
	{
		$cleanId = strtolower(trim($nodeId));
		if ($cleanId === '' || !Uuid::isValid($cleanId)) {
			return null;
		}
		$node = $this->entries->get($cleanId);
		if (!$node instanceof EntryItem || $node->isNull() || !NavigationBlueprints::isNodeType($node->type)) {
			return null;
		}

		return $node;
	}

	private function requireNode(string $nodeId): EntryItem
	{
		$node = $this->findNode($nodeId);
		if ($node === null) {
			throw new WireException(sprintf(
				$this->_("Navigation node '%s' not found."),
				$nodeId
			));
		}

		return $node;
	}

	private function assertNodeUnlocked(EntryItem $node): void
	{
		if ($node->hasStatus(EntryItem::STATUS_LOCKED)) {
			throw new WireException($this->_('This record is locked and cannot be modified.'));
		}
	}

	private function resolveMenu(string $menuHandle): MenuDefinition
	{
		$normalized = MenuDefinition::normalizeHandle($menuHandle);
		if ($normalized !== '') {
			$menu = $this->menuRegistry->get($normalized);
			if ($menu !== null) {
				return $menu;
			}
		}

		throw new WireException(sprintf(
			$this->_("Menu '%s' does not exist."),
			$menuHandle
		));
	}

	/**
	 * @param list<EntryItem> $siblings
	 */
	private function findNodeIndex(array $siblings, string $nodeId): int
	{
		$needle = strtolower(trim($nodeId));
		foreach ($siblings as $idx => $sib) {
			if (strtolower($sib->id) === $needle) {
				return $idx;
			}
		}

		return -1;
	}

	/**
	 * Index nodes when the parent menu definition no longer exists or cannot be resolved.
	 *
	 * @return array{byId: array<string, EntryItem>, byParent: array<string, list<EntryItem>>}
	 */
	private function indexOrphanedNodes(EntryItem $node): array
	{
		$menuHandle = (string) $node->get('menu_handle');
		$sanitizer = $this->wire()->sanitizer;
		$safeHandle = $sanitizer->selectorValue($menuHandle);

		$candidateTypes = [NavigationBlueprints::TYPE_NODES];
		if (NavigationBlueprints::isNodeType($node->type) && !in_array($node->type, $candidateTypes, true)) {
			$candidateTypes[] = $node->type;
		}

		$byId = [strtolower($node->id) => $node];
		$byParent = [];

		foreach ($candidateTypes as $type) {
			$safeType = $sanitizer->selectorValue($type);
			$selector = sprintf('type=%s, include=all, status!=trash, limit=5000', $safeType);
			if ($safeHandle !== '') {
				$selector .= ', menu_handle=' . $safeHandle;
			}
			try {
				$found = $this->entries->find($selector);
				foreach ($found as $item) {
					if (!$item instanceof EntryItem || $item->isTrash()) {
						continue;
					}
					$id = strtolower($item->id);
					$pid = strtolower(trim((string) $item->get('parent_node_id')));
					$byId[$id] = $item;
					$byParent[$pid][] = $item;
				}
			} catch (\Throwable $e) {
				if (!(bool) $this->wire()->config->demo) {
					$this->wire()->log->error(sprintf(
						"Navigation: Failed to index orphaned nodes for '%s': [%s] %s",
						$type,
						$e::class,
						$e->getMessage()
					));
				}
			}
		}

		return [
			'byId' => $byId,
			'byParent' => $byParent,
		];
	}

	/**
	 * Load all raw nodes for `$menu` once and index them by ID and by parent ID.
	 *
	 * @return array{byId: array<string, EntryItem>, byParent: array<string, list<EntryItem>>}
	 */
	private function indexNodesByMenu(MenuDefinition $menu): array
	{
		$all = $this->treeBuilder->loadRawNodes($menu, true);
		$byId = [];
		$byParent = [];

		foreach ($all as $item) {
			$id = strtolower($item->id);
			$pid = strtolower(trim((string) $item->get('parent_node_id')));
			$byId[$id] = $item;
			$byParent[$pid][] = $item;
		}

		return [
			'byId' => $byId,
			'byParent' => $byParent,
		];
	}

	/**
	 * @param array{byId: array<string, EntryItem>, byParent: array<string, list<EntryItem>>} $index
	 * @return list<EntryItem>
	 */
	private function sortedSiblingsFromIndex(array $index, string $parentId): array
	{
		$siblings = $index['byParent'][$parentId] ?? [];
		usort($siblings, static fn (EntryItem $a, EntryItem $b): int => $a->sort <=> $b->sort);

		return $siblings;
	}

	/**
	 * @return list<EntryItem>
	 */
	private function siblingsOf(MenuDefinition $menu, string $parentId): array
	{
		return $this->sortedSiblingsFromIndex($this->indexNodesByMenu($menu), $parentId);
	}

	private function nextSortOrder(MenuDefinition $menu, string $parentId): int
	{
		$siblings = $this->siblingsOf($menu, $parentId);
		if ($siblings === []) {
			return 0;
		}
		$max = 0;
		foreach ($siblings as $sib) {
			if ($sib->sort >= $max) {
				$max = $sib->sort + 1;
			}
		}
		return $max;
	}

	/**
	 * @param array{byId: array<string, EntryItem>, byParent: array<string, list<EntryItem>>} $index
	 */
	private function reindexSiblingsWithInserted(array $index, string $parentId, EntryItem $insertedNode, int $targetSort): void
	{
		$siblings = $this->sortedSiblingsFromIndex($index, $parentId);
		$insertedId = strtolower($insertedNode->id);
		$otherSiblings = [];
		foreach ($siblings as $sib) {
			if (strtolower($sib->id) !== $insertedId) {
				$otherSiblings[] = $sib;
			}
		}

		$clampedIndex = max(0, min(count($otherSiblings), $targetSort));
		array_splice($otherSiblings, $clampedIndex, 0, [$insertedNode]);

		$toUpdate = [];
		foreach ($otherSiblings as $idx => $sib) {
			if ($sib->sort !== $idx) {
				$this->assertNodeUnlocked($sib);
				$sib->sort = $idx;
				$toUpdate[] = $sib;
			}
		}

		if ($toUpdate !== []) {
			$this->entries->saveMany($toUpdate);
		}
	}

	/**
	 * @param array<string, list<EntryItem>> $childrenByParent
	 */
	private function measureSubtreeDepthSpan(array $childrenByParent, string $nodeId): int
	{
		if ($nodeId === '') {
			return 0;
		}

		$measure = static function (string $id, array $seen = []) use (&$measure, $childrenByParent): int {
			if (isset($seen[$id]) || !isset($childrenByParent[$id])) {
				return 0;
			}
			$seen[$id] = true;
			$maxChild = 0;
			foreach ($childrenByParent[$id] as $child) {
				$span = 1 + $measure(strtolower($child->id), $seen);
				if ($span > $maxChild) {
					$maxChild = $span;
				}
			}
			return $maxChild;
		};

		return $measure($nodeId);
	}

	/**
	 * @param array<string, list<EntryItem>> $childrenByParent
	 */
	private function recalculateDescendantDepthsFromMap(array $childrenByParent, string $parentId, int $parentDepth): void
	{
		if ($parentId === '') {
			return;
		}

		$toUpdate = [];
		$walk = function (string $pid, int $pDepth, array $seen = []) use (&$walk, &$toUpdate, $childrenByParent): void {
			if (isset($seen[$pid]) || !isset($childrenByParent[$pid])) {
				return;
			}
			$seen[$pid] = true;
			foreach ($childrenByParent[$pid] as $child) {
				$expectedDepth = $pDepth + 1;
				if ((int) $child->get('node_depth') !== $expectedDepth) {
					$this->assertNodeUnlocked($child);
					$child->set('node_depth', $expectedDepth);
					$toUpdate[] = $child;
				}
				$walk(strtolower($child->id), $expectedDepth, $seen);
			}
		};

		$walk($parentId, $parentDepth);
		if ($toUpdate !== []) {
			$this->entries->saveMany($toUpdate);
		}
	}

	/**
	 * Normalize a canonical flat reorder list `[{'id': '...', 'parent_id': '...', 'sort': 0}]`.
	 *
	 * @param list<array<string, mixed>> $treeOrder
	 * @return list<array{id: string, parent_id: string, sort: int}>
	 */
	private function normalizeFlatReorderPayload(array $treeOrder): array
	{
		$flat = [];
		$seenIds = [];
		foreach (array_values($treeOrder) as $idx => $entry) {
			if (!is_array($entry) || !isset($entry['id']) || !is_string($entry['id'])) {
				throw new WireException($this->_('Each reorder row must provide a string UUID "id".'));
			}
			$id = strtolower(trim($entry['id']));
			if ($id === '' || !Uuid::isValid($id)) {
				throw new WireException($this->_('Invalid navigation node UUID in reorder payload.'));
			}
			if (isset($seenIds[$id])) {
				continue;
			}
			$seenIds[$id] = true;
			$rawParent = $entry['parent_id'] ?? '';
			$parentId = is_string($rawParent) ? strtolower(trim($rawParent)) : '';
			if ($parentId !== '' && !Uuid::isValid($parentId)) {
				throw new WireException(sprintf(
					$this->_("Invalid parent node '%s' in reorder payload."),
					$parentId
				));
			}
			$sort = isset($entry['sort']) && is_numeric($entry['sort']) ? (int) $entry['sort'] : $idx;
			$flat[] = [
				'id' => $id,
				'parent_id' => $parentId,
				'sort' => $sort,
			];
		}

		return $flat;
	}

	public static function isDividerItem(EntryItem $item): bool
	{
		return NodeType::tryFromInput($item->get('node_type')) === NodeType::Passive
			&& PassiveKind::fromInput($item->get('passive_kind')) === PassiveKind::Divider;
	}

	/**
	 * Ensure no parent reference in `$parentMap` targets a divider node (`PassiveKind::Divider`).
	 *
	 * @param array<string, string> $parentMap
	 * @param array<string, EntryItem> $nodesById
	 */
	public function assertParentMapHasNoDividerParents(array $parentMap, array $nodesById): void
	{
		foreach ($parentMap as $pid) {
			if ($pid === '') {
				continue;
			}
			$parentItem = $nodesById[$pid] ?? null;
			if ($parentItem instanceof EntryItem && self::isDividerItem($parentItem)) {
				throw new WireException($this->_('Divider navigation items cannot have child items.'));
			}
		}
	}
}
