<?php

declare(strict_types=1);

namespace Totoglu\Navigation\Sync;

use ProcessWire\HookEvent;
use ProcessWire\Page;
use ProcessWire\Wire;
use ProcessWire\Entries;
use ProcessWire\Navigation;
use Totoglu\Entries\Entity\EntryItem;
use Totoglu\Entries\Storage\TableManager;
use Totoglu\Navigation\Entity\MenuDefinition;
use Totoglu\Navigation\Schema\MenuRegistry;
use Totoglu\Navigation\Schema\NavigationBlueprints;
use Totoglu\Navigation\Security\NavigationSelectorGuard;

/**
 * Synchronizes navigation nodes and invalidates navigation caches when referenced ProcessWire `Page` records
 * are saved, moved, unpublished, trashed, restored, or permanently deleted.
 */
final class PageSyncManager extends Wire
{
	private bool $hooksRegistered = false;
	private bool $cascadingMenuNodes = false;

	/** @var list<string> */
	private array $hookIds = [];

	/** @var array<int, int> */
	private array $deletingPageParentIds = [];

	/**
	 * Keyed captured delete targets per `Entries::delete` / `deleteMany` / `emptyTrash` invocation so thrown exceptions cannot skew state.
	 *
	 * @var array<string, array{menus: array<string, MenuDefinition>, handles: array<string, string>, entries: list<EntryItem>, clearAll: bool}>
	 */
	private array $pendingDeletesByKey = [];

	public function __construct(
		private readonly Navigation $navigation,
		private readonly \Closure $menuRegistryResolver,
	) {
		parent::__construct();
		if (!$this->wire()) {
			$this->navigation->wire($this);
		}
	}

	private function resolveMenuRegistry(): MenuRegistry
	{
		return ($this->menuRegistryResolver)();
	}

	public function unregisterHooks(): void
	{
		foreach ($this->hookIds as $hookId) {
			if ($hookId !== '') {
				$this->removeHook($hookId);
			}
		}
		$this->hookIds = [];
		$this->hooksRegistered = false;
		$this->deletingPageParentIds = [];
		$this->pendingDeletesByKey = [];
	}

	public function registerHooks(): void
	{
		if ($this->hooksRegistered) {
			return;
		}
		$this->hooksRegistered = true;

		$invalidate = function (HookEvent $event): void {
			if ($this->navigation !== Navigation::instance($event->wire() ?? $this)) {
				return;
			}
			$page = $event->arguments(0);
			if (!$page instanceof Page || !$page->id || NavigationSelectorGuard::isSystemPage($page, $this->wire()->config)) {
				return;
			}
			$pageId = (int) $page->id;
			$parentId = (int) $page->parent_id;
			$this->navigation->invalidateForPage($pageId, $parentId);
			$prevParent = $page->parentPrevious;
			if ($prevParent instanceof Page && $prevParent->id > 0 && (int) $prevParent->id !== $parentId) {
				$this->navigation->invalidateForPage($pageId, (int) $prevParent->id);
			}
		};

		$this->hookIds[] = $this->addHookAfter('Pages::savedPageOrField', $invalidate);
		$this->hookIds[] = $this->addHookAfter('Pages::sorted', $invalidate);
		$this->hookIds[] = $this->addHookAfter('Pages::statusChanged', $invalidate);
		$this->hookIds[] = $this->addHookAfter('Pages::moved', $invalidate);
		$this->hookIds[] = $this->addHookAfter('Pages::trashed', $invalidate);
		$this->hookIds[] = $this->addHookAfter('Pages::restored', $invalidate);

		$this->hookIds[] = $this->addHookAfter('Pages::deleteReady', function (HookEvent $event): void {
			if ($this->navigation !== Navigation::instance($event->wire() ?? $this)) {
				return;
			}
			$page = $event->arguments(0);
			if ($page instanceof Page && $page->id > 0 && !NavigationSelectorGuard::isSystemPage($page, $this->wire()->config)) {
				if (count($this->deletingPageParentIds) >= 200) {
					$this->deletingPageParentIds = [];
				}
				$this->deletingPageParentIds[(int) $page->id] = (int) $page->parent_id;
			}
		});

		$this->hookIds[] = $this->addHookAfter('Pages::deleted', function (HookEvent $event): void {
			if ($this->navigation !== Navigation::instance($event->wire() ?? $this)) {
				return;
			}
			$page = $event->arguments(0);
			if (!$page instanceof Page || !$page->id) {
				return;
			}
			$pageId = (int) $page->id;
			$parentId = (int) ($page->parent_id ?: ($this->deletingPageParentIds[$pageId] ?? 0));
			unset($this->deletingPageParentIds[$pageId]);
			if (NavigationSelectorGuard::isSystemPage($page, $this->wire()->config)) {
				return;
			}
			$this->handlePageDeleted($pageId, $parentId);
		});

		$this->registerEntriesLifecycleHooks();
	}

	private function registerEntriesLifecycleHooks(): void
	{
		$handleMutatedItem = function (EntryItem $item, Entries $entries): void {
			if ($item->type === NavigationBlueprints::TYPE_MENUS) {
				$handle = MenuDefinition::normalizeHandle((string) ($item->getUnformatted('handle') ?? ''));
				$this->resolveMenuRegistry()->clearCache();
				$this->navigation->clearCache($handle !== '' ? $handle : null);
			} elseif (NavigationBlueprints::isNodeType($item->type)) {
				$handle = MenuDefinition::normalizeHandle((string) $item->getUnformatted('menu_handle'));
				$this->navigation->clearCache($handle !== '' ? $handle : null);
			} elseif (!NavigationBlueprints::isInternalSystemType($entries, $item->type)) {
				$this->navigation->invalidateForEntry($item);
			}
		};

		$this->hookIds[] = $this->addHookAfter('Entries::saved', function (HookEvent $event) use ($handleMutatedItem): void {
			if ($this->navigation !== Navigation::instance($event->wire() ?? $this)) {
				return;
			}
			$item = $event->arguments(0);
			if (!$item instanceof EntryItem || $item->isNull()) {
				return;
			}
			$entries = $event->object instanceof Entries ? $event->object : $this->navigation->entries();
			$handleMutatedItem($item, $entries);
		});

		foreach (['Entries::publishDraft', 'Entries::restoreRevision', 'Entries::restoreRevisionFields'] as $itemHook) {
			$this->hookIds[] = $this->addHookAfter($itemHook, function (HookEvent $event) use ($handleMutatedItem): void {
				if ($this->navigation !== Navigation::instance($event->wire() ?? $this)) {
					return;
				}
				$returned = $event->return;
				$entries = $event->object instanceof Entries ? $event->object : $this->navigation->entries();
				$item = $returned instanceof EntryItem && !$returned->isNull() ? $returned : null;
				if ($item === null) {
					$arg0 = $event->arguments(0);
					if ($arg0 instanceof EntryItem && !$arg0->isNull()) {
						$item = $arg0;
					} elseif (is_string($arg0) && trim($arg0) !== '') {
						$loaded = $entries->get(trim($arg0));
						if ($loaded instanceof EntryItem && !$loaded->isNull()) {
							$item = $loaded;
						}
					}
				}
				if ($item !== null) {
					$handleMutatedItem($item, $entries);
				}
			});
		}

		$this->hookIds[] = $this->addHookAfter('Entries::updateMany', function (HookEvent $event): void {
			if ($this->navigation !== Navigation::instance($event->wire() ?? $this) || (int) $event->return <= 0) {
				return;
			}
			$entries = $event->object instanceof Entries ? $event->object : $this->navigation->entries();
			$selector = (string) $event->arguments(0);
			$explicitType = $this->extractSelectorType($selector);
			if ($explicitType !== '' && !NavigationBlueprints::isNavigationType($explicitType) && NavigationBlueprints::isInternalSystemType($entries, $explicitType)) {
				return;
			}
			if ($explicitType === '' || NavigationBlueprints::isNavigationType($explicitType)) {
				$this->resolveMenuRegistry()->clearCache();
			}
			$this->navigation->clearCache();
		});

		$this->hookIds[] = $this->addHookAfter('Entries::processScheduledPublications', function (HookEvent $event): void {
			if ($this->navigation !== Navigation::instance($event->wire() ?? $this)) {
				return;
			}
			$result = $event->return;
			if (!is_array($result)) {
				return;
			}
			$changed = (int) ($result['published'] ?? 0) + (int) ($result['expired'] ?? 0);
			if ($changed <= 0) {
				return;
			}
			$entries = $event->object instanceof Entries ? $event->object : $this->navigation->entries();
			$argType = is_string($event->arguments(0)) ? strtolower(trim((string) $event->arguments(0))) : '';
			if ($argType !== '' && !NavigationBlueprints::isNavigationType($argType) && NavigationBlueprints::isInternalSystemType($entries, $argType)) {
				return;
			}
			if ($argType === '' || NavigationBlueprints::isNavigationType($argType)) {
				$this->resolveMenuRegistry()->clearCache();
			}
			$this->navigation->clearCache();
		});

		foreach (['Entries::trash', 'Entries::restore'] as $statusHook) {
			$this->hookIds[] = $this->addHookAfter($statusHook, function (HookEvent $event): void {
				if ($this->navigation !== Navigation::instance($event->wire() ?? $this) || !$event->return) {
					return;
				}
				$entries = $event->object instanceof Entries ? $event->object : $this->navigation->entries();
				$arg = $event->arguments(0);
				$item = null;
				if ($arg instanceof EntryItem) {
					$item = $arg;
				} elseif (is_string($arg) && trim($arg) !== '') {
					$item = $entries->get(trim($arg));
				}

				if ($item instanceof EntryItem && !$item->isNull()) {
					if (NavigationBlueprints::isNavigationType($item->type)) {
						$this->resolveMenuRegistry()->clearCache();
						$this->navigation->clearCache();
					} elseif (!NavigationBlueprints::isInternalSystemType($entries, $item->type)) {
						$this->navigation->invalidateForEntry($item);
					}
					return;
				}

				$this->resolveMenuRegistry()->clearCache();
				$this->navigation->clearCache();
			});
		}

		$deleteKeyForSingle = static function (mixed $arg): string {
			if ($arg instanceof EntryItem) {
				return 'delete:item:' . strtolower(trim($arg->id ?: ('obj-' . spl_object_id($arg))));
			}
			return 'delete:raw:' . strtolower(trim(is_scalar($arg) ? (string) $arg : ''));
		};

		$deleteKeyForBatch = static function (mixed $items): string {
			$parts = [];
			if (is_iterable($items)) {
				foreach ($items as $item) {
					if ($item instanceof EntryItem) {
						$parts[] = strtolower(trim($item->id ?: ('obj-' . spl_object_id($item))));
					} elseif (is_scalar($item)) {
						$parts[] = strtolower(trim((string) $item));
					}
				}
			}
			sort($parts);
			return 'deleteMany:' . sha1(implode('|', $parts));
		};

		$this->hookIds[] = $this->addHookBefore('Entries::delete', function (HookEvent $event) use ($deleteKeyForSingle): void {
			if ($this->navigation !== Navigation::instance($event->wire() ?? $this) || $this->cascadingMenuNodes) {
				return;
			}
			$entries = $event->object instanceof Entries ? $event->object : $this->navigation->entries();
			$key = $deleteKeyForSingle($event->arguments(0));
			$this->storePendingDelete($key, $this->captureDeletingTargets($entries, [$event->arguments(0)]));
		});

		$this->hookIds[] = $this->addHookAfter('Entries::delete', function (HookEvent $event) use ($deleteKeyForSingle): void {
			if ($this->navigation !== Navigation::instance($event->wire() ?? $this) || $this->cascadingMenuNodes) {
				return;
			}
			$key = $deleteKeyForSingle($event->arguments(0));
			$captured = $this->pullPendingDelete($key);
			if (!$event->return) {
				return;
			}
			$entries = $event->object instanceof Entries ? $event->object : $this->navigation->entries();
			$this->finalizeEntriesDelete($entries, $captured);
		});

		$this->hookIds[] = $this->addHookBefore('Entries::deleteMany', function (HookEvent $event) use ($deleteKeyForBatch): void {
			if ($this->navigation !== Navigation::instance($event->wire() ?? $this) || $this->cascadingMenuNodes) {
				return;
			}
			$entries = $event->object instanceof Entries ? $event->object : $this->navigation->entries();
			$items = $event->arguments(0);
			$list = is_array($items) ? $items : (is_iterable($items) ? iterator_to_array($items, false) : []);
			if (!is_array($items) && is_iterable($items)) {
				$event->arguments(0, $list);
			}
			$key = $deleteKeyForBatch($list);
			$this->storePendingDelete($key, $this->captureDeletingTargets($entries, $list));
		}, ['priority' => 50]);

		$this->hookIds[] = $this->addHookAfter('Entries::deleteMany', function (HookEvent $event) use ($deleteKeyForBatch): void {
			if ($this->navigation !== Navigation::instance($event->wire() ?? $this) || $this->cascadingMenuNodes) {
				return;
			}
			$items = $event->arguments(0);
			$key = $deleteKeyForBatch(is_iterable($items) ? $items : []);
			$captured = $this->pullPendingDelete($key);
			if ((int) $event->return <= 0) {
				return;
			}
			$entries = $event->object instanceof Entries ? $event->object : $this->navigation->entries();
			$this->finalizeEntriesDelete($entries, $captured);
		});

		$this->hookIds[] = $this->addHookBefore('Entries::emptyTrash', function (HookEvent $event): void {
			if ($this->navigation !== Navigation::instance($event->wire() ?? $this) || $this->cascadingMenuNodes) {
				return;
			}
			$entries = $event->object instanceof Entries ? $event->object : $this->navigation->entries();
			$typeArg = $event->arguments(0);
			$cleanType = is_string($typeArg) ? trim($typeArg) : '';
			$olderThanDaysArg = $event->arguments(1);
			$olderThanDays = is_int($olderThanDaysArg) && $olderThanDaysArg >= 1 ? $olderThanDaysArg : null;
			$cutoff = $olderThanDays !== null ? (time() - ($olderThanDays * 86400)) : null;
			$candidates = [];
			$clearAll = false;
			if ($cleanType === '') {
				NavigationBlueprints::register($entries);
				foreach ($entries->find('type=' . NavigationBlueprints::TYPE_MENUS . ', include=trash, limit=5000') as $trashedMenu) {
					if ($cutoff === null || ($trashedMenu instanceof EntryItem && $trashedMenu->modified < $cutoff)) {
						$candidates[] = $trashedMenu;
					}
				}
				$clearAll = true;
			} elseif ($cleanType === NavigationBlueprints::TYPE_MENUS) {
				NavigationBlueprints::register($entries);
				foreach ($entries->find('type=' . NavigationBlueprints::TYPE_MENUS . ', include=trash, limit=5000') as $trashedMenu) {
					if ($cutoff === null || ($trashedMenu instanceof EntryItem && $trashedMenu->modified < $cutoff)) {
						$candidates[] = $trashedMenu;
					}
				}
			} elseif (NavigationBlueprints::isNodeType($cleanType)) {
				NavigationBlueprints::register($entries);
				$sanitizer = $event->wire()->sanitizer;
				$safeNodeType = $sanitizer->selectorValue($cleanType);
				foreach ($entries->find('type=' . $safeNodeType . ', include=trash, limit=5000') as $trashedNode) {
					if ($cutoff === null || ($trashedNode instanceof EntryItem && $trashedNode->modified < $cutoff)) {
						$candidates[] = $trashedNode;
					}
				}
			} elseif (!NavigationBlueprints::isInternalSystemType($entries, $cleanType)) {
				$sanitizer = $event->wire()->sanitizer;
				$safeType = $sanitizer->selectorValue($cleanType);
				foreach ($entries->find('type=' . $safeType . ', include=trash, limit=5000') as $trashedEntry) {
					if ($cutoff === null || ($trashedEntry instanceof EntryItem && $trashedEntry->modified < $cutoff)) {
						$candidates[] = $trashedEntry;
					}
				}
			}
			$key = 'emptyTrash:' . strtolower($cleanType) . ':' . ($olderThanDays !== null ? (string) $olderThanDays : 'all');
			$this->storePendingDelete($key, [
				...$this->captureDeletingTargets($entries, $candidates),
				'clearAll' => $clearAll,
			]);
		});

		$this->hookIds[] = $this->addHookAfter('Entries::emptyTrash', function (HookEvent $event): void {
			if ($this->navigation !== Navigation::instance($event->wire() ?? $this) || $this->cascadingMenuNodes) {
				return;
			}
			$typeArg = $event->arguments(0);
			$cleanType = is_string($typeArg) ? trim($typeArg) : '';
			$olderThanDaysArg = $event->arguments(1);
			$olderThanDays = is_int($olderThanDaysArg) && $olderThanDaysArg >= 1 ? $olderThanDaysArg : null;
			$key = 'emptyTrash:' . strtolower($cleanType) . ':' . ($olderThanDays !== null ? (string) $olderThanDays : 'all');
			$captured = $this->pullPendingDelete($key);
			if ((int) $event->return <= 0) {
				return;
			}
			$entries = $event->object instanceof Entries ? $event->object : $this->navigation->entries();
			$this->finalizeEntriesDelete($entries, $captured);
		});
	}

	/**
	 * @param array{menus: array<string, MenuDefinition>, handles: array<string, string>, entries: list<EntryItem>, clearAll: bool} $captured
	 */
	private function storePendingDelete(string $key, array $captured): void
	{
		if (count($this->pendingDeletesByKey) >= 100) {
			$oldest = array_key_first($this->pendingDeletesByKey);
			if ($oldest !== null) {
				unset($this->pendingDeletesByKey[$oldest]);
			}
		}
		$this->pendingDeletesByKey[$key] = $captured;
	}

	/**
	 * @return array{menus: array<string, MenuDefinition>, handles: array<string, string>, entries: list<EntryItem>, clearAll: bool}
	 */
	private function pullPendingDelete(string $key): array
	{
		$captured = $this->pendingDeletesByKey[$key] ?? ['menus' => [], 'handles' => [], 'entries' => [], 'clearAll' => false];
		unset($this->pendingDeletesByKey[$key]);

		return $captured;
	}

	private function extractSelectorType(string $selector): string
	{
		if (preg_match('/(?:^|,)\s*type\s*=\s*([a-zA-Z0-9_\-|]+)/', $selector, $match) === 1) {
			$raw = strtolower(trim($match[1]));
			if (str_contains($raw, '|')) {
				return '';
			}
			return $raw;
		}

		return '';
	}

	/**
	 * @param iterable<mixed> $candidates
	 * @return array{menus: array<string, MenuDefinition>, handles: array<string, string>, entries: list<EntryItem>, clearAll: bool}
	 */
	private function captureDeletingTargets(Entries $entries, iterable $candidates): array
	{
		$menus = [];
		$handles = [];
		$contentEntries = [];
		foreach ($candidates as $candidate) {
			$item = null;
			if ($candidate instanceof EntryItem) {
				$item = $candidate;
			} elseif (is_string($candidate) && trim($candidate) !== '') {
				NavigationBlueprints::register($entries);
				$item = $entries->get(trim($candidate));
			}
			if (!$item instanceof EntryItem || $item->isNull()) {
				continue;
			}
			if ($item->type === NavigationBlueprints::TYPE_MENUS) {
				$menuDef = MenuDefinition::fromEntryItem($item);
				if ($menuDef !== null && $menuDef->handle !== '') {
					$menus[$menuDef->handle] = $menuDef;
					$handles[$menuDef->handle] = $menuDef->handle;
				}
			} elseif (NavigationBlueprints::isNodeType($item->type)) {
				$handle = MenuDefinition::normalizeHandle((string) $item->getUnformatted('menu_handle'));
				if ($handle !== '') {
					$handles[$handle] = $handle;
				}
			} elseif (!NavigationBlueprints::isInternalSystemType($entries, $item->type)) {
				$contentEntries[] = $item;
			}
		}

		return ['menus' => $menus, 'handles' => $handles, 'entries' => $contentEntries, 'clearAll' => false];
	}

	/**
	 * @param array{menus: array<string, MenuDefinition>, handles: array<string, string>, entries: list<EntryItem>, clearAll: bool} $captured
	 */
	private function finalizeEntriesDelete(Entries $entries, array $captured): void
	{
		foreach ($captured['entries'] as $deletedEntry) {
			$this->navigation->invalidateForEntry($deletedEntry);
		}

		if ($captured['clearAll']) {
			$this->navigation->clearCache();
		}

		if ($captured['menus'] === [] && $captured['handles'] === []) {
			return;
		}

		$menuRegistry = $this->resolveMenuRegistry();
		if ($captured['menus'] !== []) {
			$menuRegistry->clearCache();
		}

		foreach ($captured['handles'] as $handle) {
			$this->navigation->clearCache($handle);
		}

		if ($captured['menus'] === [] || $this->cascadingMenuNodes) {
			return;
		}

		$sanitizer = $this->wire()->sanitizer;
		$this->cascadingMenuNodes = true;
		try {
			foreach ($captured['menus'] as $handle => $menuDef) {
				if ($menuRegistry->isCascadeSuppressed($handle) || $this->navigation->menu($handle) !== null) {
					continue;
				}
				if ($menuDef->entryId !== '') {
					$existingById = $entries->get($menuDef->entryId);
					if ($existingById instanceof EntryItem && !$existingById->isNull()) {
						continue;
					}
				}
				$safeHandle = $sanitizer->selectorValue($handle);
				$existingByHandle = $entries->findOne(sprintf(
					'type=%s, handle=%s, include=all',
					NavigationBlueprints::TYPE_MENUS,
					$safeHandle
				));
				if ($existingByHandle instanceof EntryItem && !$existingByHandle->isNull()) {
					continue;
				}
				NavigationBlueprints::registerMenuNodeBlueprint($entries, $menuDef);
				foreach (NavigationBlueprints::registeredNodeTypes($entries, $menuDef) as $nodeType) {
					while (true) {
						$nodes = $entries->find(sprintf(
							'type=%s, menu_handle=%s, include=all, limit=500',
							$nodeType,
							$safeHandle
						));
						if ($nodes->count() === 0) {
							break;
						}
						if ($entries->deleteMany($nodes) <= 0) {
							break;
						}
					}
				}
				$customNodeBp = $menuDef->nodeBlueprintName();
				if ($customNodeBp !== NavigationBlueprints::TYPE_NODES) {
					$entries->registry()->unregister($customNodeBp);
				}
				$this->navigation->clearCache($handle);
			}
		} finally {
			$this->cascadingMenuNodes = false;
		}
	}

	/**
	 * Unpublish and unlink any navigation nodes pointing to a permanently deleted Page ID.
	 */
	public function handlePageDeleted(int $deletedPageId, int $parentPageId = 0): int
	{
		if ($deletedPageId <= 0) {
			return 0;
		}

		$entries = $this->navigation->entries();
		NavigationBlueprints::register($entries);
		$nodeTypes = NavigationBlueprints::registeredNodeTypes($entries, null, $this->navigation->menus());

		$updatedCount = 0;
		$affectedMenus = [];
		foreach ($nodeTypes as $nodeType) {
			$referencingNodes = $entries->find(sprintf(
				'type=%s, node_type=page|children, target_page=%d, include=all, limit=5000',
				$nodeType,
				$deletedPageId
			));

			$toSave = [];
			foreach ($referencingNodes as $node) {
				if (!$node instanceof EntryItem) {
					continue;
				}
				$menuHandle = trim((string) $node->get('menu_handle'));
				if ($menuHandle !== '') {
					$affectedMenus[$menuHandle] = $menuHandle;
				}
				$syncStatus = $node->get('sync_status') === null ? true : (bool) $node->get('sync_status');
				if ($syncStatus) {
					$node->addStatus(EntryItem::STATUS_UNPUBLISHED);
				}
				$node->set('target_page', 0);
				$toSave[] = $node;
			}

			if ($toSave !== []) {
				$maxRetries = 3;
				for ($attempt = 1; $attempt <= $maxRetries; $attempt++) {
					try {
						$updatedCount += $entries->saveMany($toSave);
						break;
					} catch (\Throwable $e) {
						$isDeadlock = TableManager::isDeadlock($e);

						if ($isDeadlock && $attempt < $maxRetries) {
							usleep(random_int(10000, 50000));
							continue;
						}

						// If an outer transaction exists and deadlocks, or retries are exhausted,
						// log safely rather than aborting ProcessWire core page deletion.
						$database = $this->wire()->database;
						if ($database->inTransaction()) {
							$this->wire()->log->error(sprintf(
								'PageSyncManager: Deadlock updating navigation nodes for deleted page %d: %s',
								$deletedPageId,
								$e->getMessage()
							));
							break;
						}
						throw $e;
					}
				}
			}
		}

		$this->navigation->invalidateForPage($deletedPageId, $parentPageId);
		foreach ($affectedMenus as $menuHandle) {
			$this->navigation->clearCache($menuHandle);
		}

		return $updatedCount;
	}
}
