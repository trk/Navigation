<?php

declare(strict_types=1);

namespace Totoglu\Navigation\Entity;

/**
 * Resolved hierarchical collection of `NavigationNode` items for a single menu.
 *
 * @implements \IteratorAggregate<int, NavigationNode>
 */
final class NavigationTree implements \Countable, \IteratorAggregate, \JsonSerializable
{
	/**
	 * @param list<NavigationNode> $rootNodes
	 * @param list<int> $referencedPageIds
	 * @param list<string> $referencedEntryKeys
	 * @param list<int> $childrenParentIds
	 */
	public function __construct(
		public readonly MenuDefinition $menu,
		private readonly array $rootNodes = [],
		private readonly array $referencedPageIds = [],
		private readonly array $referencedEntryKeys = [],
		private readonly array $childrenParentIds = [],
	) {
	}

	/**
	 * Return unique positive ProcessWire Page IDs referenced by nodes in this tree.
	 *
	 * @return list<int>
	 */
	public function referencedPageIds(): array
	{
		$ids = [];
		foreach ($this->referencedPageIds as $pid) {
			$id = (int) $pid;
			if ($id > 0) {
				$ids[$id] = $id;
			}
		}
		foreach ($this->flatten() as $node) {
			if ($node->pageId > 0) {
				$ids[$node->pageId] = $node->pageId;
			}
		}
		ksort($ids);

		return array_values($ids);
	}

	/**
	 * Return normalized entry reference keys (`uuid` and `type:slug`) referenced by `entry` nodes in this tree.
	 *
	 * @return list<string>
	 */
	public function referencedEntryKeys(): array
	{
		$keys = [];
		foreach ($this->referencedEntryKeys as $key) {
			$normalized = strtolower(trim((string) $key));
			if ($normalized !== '') {
				$keys[$normalized] = $normalized;
			}
		}
		foreach ($this->flatten() as $node) {
			if ($node->entryId !== '') {
				$eid = strtolower(trim($node->entryId));
				$keys[$eid] = $eid;
				if ($node->entryType !== '') {
					$pair = strtolower(trim($node->entryType)) . ':' . $eid;
					$keys[$pair] = $pair;
				}
			}
		}
		ksort($keys);

		return array_values($keys);
	}

	/**
	 * Return unique positive parent Page IDs tracked by `Page Children` (`children`) nodes in this tree.
	 *
	 * @return list<int>
	 */
	public function childrenParentIds(): array
	{
		$ids = [];
		foreach ($this->childrenParentIds as $pid) {
			$id = (int) $pid;
			if ($id > 0) {
				$ids[$id] = $id;
			}
		}
		ksort($ids);

		return array_values($ids);
	}

	/**
	 * Return top-level root nodes in the tree.
	 *
	 * @return list<NavigationNode>
	 */
	public function nodes(): array
	{
		return $this->rootNodes;
	}

	/**
	 * Return all nodes in the tree flattened in depth-first pre-order traversal.
	 *
	 * @return list<NavigationNode>
	 */
	public function flatten(): array
	{
		$flat = [];
		$walk = static function (array $nodes) use (&$walk, &$flat): void {
			foreach ($nodes as $node) {
				$flat[] = $node;
				if ($node->hasChildren()) {
					$walk($node->children());
				}
			}
		};
		$walk($this->rootNodes);

		return $flat;
	}

	/**
	 * Find a node in the tree by its UUID.
	 */
	public function findById(string $id): ?NavigationNode
	{
		$needle = strtolower(trim($id));
		if ($needle === '') {
			return null;
		}
		foreach ($this->flatten() as $node) {
			if (strtolower($node->id) === $needle) {
				return $node;
			}
		}

		return null;
	}

	/**
	 * Find the deepest node linked to the given ProcessWire Page or Page ID.
	 */
	public function findByPage(\ProcessWire\Page|int $page): ?NavigationNode
	{
		$pageId = $page instanceof \ProcessWire\Page ? (int) $page->id : $page;
		if ($pageId <= 0) {
			return null;
		}
		$matched = null;
		foreach ($this->flatten() as $node) {
			if ($node->pageId === $pageId) {
				if ($matched === null || $node->depth >= $matched->depth) {
					$matched = $node;
				}
			}
		}

		return $matched;
	}

	/**
	 * Return the currently active node (deepest active match if multiple exist).
	 */
	public function activeNode(): ?NavigationNode
	{
		$matched = null;
		foreach ($this->flatten() as $node) {
			if ($node->isActive()) {
				if ($matched === null || $node->depth >= $matched->depth) {
					$matched = $node;
				}
			}
		}

		return $matched;
	}

	/**
	 * Return the active trail of nodes from root down to the active/trail node.
	 *
	 * @return list<NavigationNode>
	 */
	public function activeTrail(): array
	{
		$active = $this->activeNode();
		if ($active !== null) {
			return [...$active->ancestors(), $active];
		}

		$deepestTrail = null;
		foreach ($this->flatten() as $node) {
			if ($node->isActiveTrail()) {
				if ($deepestTrail === null || $node->depth >= $deepestTrail->depth) {
					$deepestTrail = $node;
				}
			}
		}

		if ($deepestTrail !== null) {
			return [...$deepestTrail->ancestors(), $deepestTrail];
		}

		return [];
	}

	public function isEmpty(): bool
	{
		return $this->rootNodes === [];
	}

	public function count(): int
	{
		return count($this->rootNodes);
	}

	public function totalCount(): int
	{
		return count($this->flatten());
	}

	/**
	 * @return \Traversable<int, NavigationNode>
	 */
	public function getIterator(): \Traversable
	{
		return new \ArrayIterator($this->rootNodes);
	}

	/**
	 * Reconstruct a `NavigationTree` from a cached payload generated by `toCachePayload()`.
	 *
	 * @param array<string, mixed> $data
	 */
	public static function fromCachePayload(MenuDefinition $menu, array $data): self
	{
		$rootNodes = [];
		if (isset($data['nodes']) && is_array($data['nodes'])) {
			foreach ($data['nodes'] as $nodeData) {
				if (is_array($nodeData)) {
					$rootNodes[] = NavigationNode::fromArray($nodeData);
				}
			}
		}

		$pageIds = [];
		if (isset($data['pageIds']) && is_array($data['pageIds'])) {
			foreach ($data['pageIds'] as $pid) {
				$id = (int) $pid;
				if ($id > 0) {
					$pageIds[] = $id;
				}
			}
		}

		$entryKeys = [];
		$rawEntryKeys = $data['entryKeys'] ?? [];
		if (is_array($rawEntryKeys)) {
			foreach ($rawEntryKeys as $ek) {
				if (is_string($ek) && trim($ek) !== '') {
					$entryKeys[] = strtolower(trim($ek));
				}
			}
		}

		$childrenParentIds = [];
		$rawChildrenParentIds = $data['childrenParentIds'] ?? [];
		if (is_array($rawChildrenParentIds)) {
			foreach ($rawChildrenParentIds as $pid) {
				$id = (int) $pid;
				if ($id > 0) {
					$childrenParentIds[] = $id;
				}
			}
		}

		return new self($menu, $rootNodes, $pageIds, $entryKeys, $childrenParentIds);
	}

	/**
	 * Serialize full tree plus dependency index metadata for `WireCache` storage.
	 *
	 * @return array<string, mixed>
	 */
	public function toCachePayload(): array
	{
		$payload = $this->toArray();
		$payload['entryKeys'] = $this->referencedEntryKeys();
		$payload['childrenParentIds'] = $this->childrenParentIds();

		return $payload;
	}

	/**
	 * @return array<string, mixed>
	 */
	public function toArray(): array
	{
		return [
			'menu' => $this->menu->toArray(),
			'totalRootNodes' => count($this->rootNodes),
			'totalNodes' => $this->totalCount(),
			'pageIds' => $this->referencedPageIds(),
			'nodes' => array_map(static fn (NavigationNode $node): array => $node->toArray(), $this->rootNodes),
		];
	}

	/**
	 * Serialize this tree using the public Headless-safe menu representation (omitting internal configuration metadata).
	 *
	 * @return array<string, mixed>
	 */
	public function toPublicArray(): array
	{
		$publicNodes = [];
		$publicPageIds = [];
		$totalPublicNodes = 0;

		$collectVisible = static function (NavigationNode $node) use (&$collectVisible, &$publicPageIds, &$totalPublicNodes): void {
			if (!$node->visible) {
				return;
			}
			$totalPublicNodes++;
			if ($node->pageId > 0) {
				$publicPageIds[$node->pageId] = $node->pageId;
			}
			foreach ($node->children() as $child) {
				$collectVisible($child);
			}
		};

		foreach ($this->rootNodes as $node) {
			$nodeData = $node->toPublicArray();
			if ($nodeData !== null) {
				$publicNodes[] = $nodeData;
				$collectVisible($node);
			}
		}
		$publicPageIdsList = array_values($publicPageIds);
		sort($publicPageIdsList);

		return [
			'menu' => $this->menu->toPublicArray(),
			'totalRootNodes' => count($publicNodes),
			'totalNodes' => $totalPublicNodes,
			'pageIds' => $publicPageIdsList,
			'nodes' => $publicNodes,
		];
	}

	/**
	 * @return array<string, mixed>
	 */
	public function jsonSerialize(): array
	{
		return $this->toArray();
	}
}
