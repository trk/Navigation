<?php

declare(strict_types=1);

namespace Totoglu\Navigation\Transfer;

use ProcessWire\Page;
use ProcessWire\PageArray;
use ProcessWire\Pagefile;
use ProcessWire\Pagefiles;
use ProcessWire\User;
use ProcessWire\Wire;
use ProcessWire\Entries;
use ProcessWire\WireException;
use Totoglu\Entries\Entity\EntryArray;
use Totoglu\Entries\Entity\EntryItem;
use Totoglu\Entries\Entity\Uuid;
use Totoglu\Entries\Language\EntryLanguageValue;
use Totoglu\Entries\Schema\Blueprint;
use Totoglu\Entries\Schema\FieldSensitivityPolicy;
use Totoglu\Navigation\Entity\MenuDefinition;
use Totoglu\Navigation\Hierarchy\NodeHierarchyManager;
use Totoglu\Navigation\Resolution\TreeBuilder;
use Totoglu\Navigation\Schema\MenuRegistry;
use Totoglu\Navigation\Schema\NavigationBlueprints;
use Totoglu\Navigation\Security\NavigationSelectorGuard;

/**
 * Exports and imports `Navigation` menu definitions and hierarchical node trees as portable JSON payloads.
 */
final class NavigationPorter extends Wire
{
	public const int MAX_IMPORT_BYTES = 10_485_760;
	public const int MAX_IMPORT_MENUS = 500;
	public const int MAX_IMPORT_NODES_PER_MENU = 5000;
	public const int MAX_IMPORT_TOTAL_NODES = 20000;

	public function __construct(
		private readonly Entries $entries,
		private readonly MenuRegistry $menuRegistry,
		private readonly TreeBuilder $treeBuilder,
		private readonly NodeHierarchyManager $hierarchyManager,
	) {
		parent::__construct();
		if (!$this->wire()) {
			$this->entries->wire($this);
		}
	}

	/**
	 * Export one or all menus and their node hierarchies, omitting sensitive custom fields.
	 *
	 * @return array{version: int, exportedAt: string, menus: list<array<string, mixed>>}
	 */
	public function export(?string $menuHandle = null): array
	{
		if ((bool) $this->wire()->config->demo) {
			throw new \ProcessWire\WirePermissionException('Navigation export is disabled in demo mode.');
		}
		$allMenus = $this->menuRegistry->all();
		if ($menuHandle !== null && trim($menuHandle) !== '') {
			$normalized = MenuDefinition::normalizeHandle($menuHandle);
			$allMenus = isset($allMenus[$normalized]) ? [$normalized => $allMenus[$normalized]] : [];
		}

		$baseNodeFields = NavigationBlueprints::baseNodeFieldNames();
		$restrictedUser = $this->resolveRestrictedWebUser();
		$exportedMenus = [];
		foreach ($allMenus as $menu) {
			$bpName = NavigationBlueprints::registerMenuNodeBlueprint($this->entries, $menu);
			$blueprint = $this->entries->registry()->get($bpName);
			$rawNodes = $this->treeBuilder->loadRawNodes($menu, true);
			$exportedNodes = [];

			$sensitiveLookup = [];
			if ($blueprint instanceof Blueprint) {
				foreach ($blueprint->fields as $bpFieldName => $bpFieldDef) {
					if (
						FieldSensitivityPolicy::isSensitive($bpFieldDef)
						|| ($restrictedUser !== null && !$bpFieldDef->isViewableBy($restrictedUser))
					) {
						$sensitiveLookup[$bpFieldName] = true;
					}
				}
			}

			foreach ($rawNodes as $node) {
				$node->of(false);
				$fieldsData = [];
				$fieldKeys = array_unique([
					...$baseNodeFields,
					...array_keys($menu->fields),
				]);

				foreach ($fieldKeys as $fieldKey) {
					if (isset($sensitiveLookup[$fieldKey])) {
						continue;
					}
					$val = $node->get($fieldKey);
					if ($val instanceof Page) {
						$val = $val->id > 0 ? (int) $val->id : 0;
					} elseif ($val instanceof PageArray) {
						$pageIds = [];
						foreach ($val as $pageRef) {
							if ($pageRef->id > 0) {
								$pageIds[] = (int) $pageRef->id;
							}
						}
						$val = $pageIds;
					} elseif ($val instanceof Pagefile) {
						$val = $val->basename();
					} elseif ($val instanceof Pagefiles) {
						$files = [];
						foreach ($val as $file) {
							if ($file instanceof Pagefile) {
								$files[] = $file->basename();
							}
						}
						$val = $files;
					} elseif ($val instanceof EntryItem) {
						$val = $val->id;
					} elseif ($val instanceof EntryArray) {
						$entryIds = [];
						foreach ($val as $entryRef) {
							if ($entryRef->id !== '') {
								$entryIds[] = $entryRef->id;
							}
						}
						$val = $entryIds;
					} elseif ($val instanceof EntryLanguageValue) {
						$val = $val->jsonSerialize();
					} elseif (is_object($val)) {
						$resolvedMedia = $node->resolveMedia($fieldKey);
						$extMedia = array_values(array_filter(
							$resolvedMedia,
							static fn(array $m): bool => $m['source'] !== 'local' && $m['id'] !== ''
						));
						if ($extMedia !== []) {
							$serialized = array_map(
								static fn(array $m): array => ['media_id' => $m['id'], 'url' => $m['url']],
								$extMedia
							);
							$val = is_iterable($val) ? $serialized : $serialized[0];
						}
					}
					$fieldsData[$fieldKey] = $val;
				}

				$exportedNodes[] = [
					'id' => $node->id,
					'name' => $node->name,
					'status' => $node->status,
					'sort' => $node->sort,
					'fields' => $fieldsData,
				];
			}

			$exportedMenus[] = [
				'menu' => [
					'handle' => $menu->handle,
					'title' => $menu->title,
					'description' => $menu->description,
					'icon' => $menu->icon,
					'maxDepth' => $menu->maxDepth,
					'cacheTtl' => $menu->cacheTtl,
					'includeHiddenPages' => $menu->includeHiddenPages,
					'permission' => $menu->permission,
					'source' => $menu->source,
				],
				'nodes' => $exportedNodes,
			];
		}

		return [
			'version' => 1,
			'exportedAt' => gmdate('c'),
			'menus' => $exportedMenus,
		];
	}

	/**
	 * Export menus and nodes as a pretty-printed JSON string.
	 */
	public function exportJson(?string $menuHandle = null): string
	{
		if ((bool) $this->wire()->config->demo) {
			throw new \ProcessWire\WirePermissionException('Navigation export is disabled in demo mode.');
		}
		return json_encode(
			$this->export($menuHandle),
			JSON_PRETTY_PRINT | JSON_HEX_TAG | JSON_HEX_AMP | JSON_HEX_APOS | JSON_HEX_QUOT | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR
		);
	}

	/**
	 * Import menus and node trees from an array or JSON string.
	 *
	 * @param array<string, mixed>|string $payload
	 * @return array{menus: int, nodes: int, skipped: int}
	 */
	public function import(array|string $payload, string $mode = 'upsert', bool $dryRun = false): array
	{
		if (!$dryRun && (bool) $this->wire()->config->demo) {
			throw new \ProcessWire\WirePermissionException('Navigation import is disabled in demo mode.');
		}
		if (is_string($payload)) {
			if (strlen($payload) > self::MAX_IMPORT_BYTES) {
				throw new WireException($this->_('Import JSON payload exceeds the 10 MB maximum size limit.'));
			}
			try {
				$decoded = json_decode($payload, true, 64, JSON_THROW_ON_ERROR);
			} catch (\JsonException $e) {
				throw new WireException(sprintf($this->_('Invalid JSON payload for Navigation import: %s'), $e->getMessage()), 0, $e);
			}
			if (!is_array($decoded)) {
				throw new WireException($this->_('Invalid JSON payload for Navigation import.'));
			}
			$payload = $decoded;
		}

		$mode = strtolower(trim($mode));
		if (!in_array($mode, ['upsert', 'replace', 'skip'], true)) {
			throw new WireException(sprintf($this->_("Invalid import mode '%s'. Allowed modes: upsert, replace, skip."), $mode));
		}

		if (!isset($payload['menus']) || !is_array($payload['menus'])) {
			throw new WireException($this->_('Invalid Navigation JSON payload: missing "menus" array.'));
		}
		$menusList = $payload['menus'];
		if (count($menusList) > self::MAX_IMPORT_MENUS) {
			throw new WireException(sprintf(
				$this->_('Navigation import exceeds maximum allowed menu count (%d).'),
				self::MAX_IMPORT_MENUS
			));
		}

		$totalImportNodes = 0;
		foreach ($menusList as $menuBlockCheck) {
			if (!is_array($menuBlockCheck)) {
				continue;
			}
			$blockNodes = isset($menuBlockCheck['nodes']) && is_array($menuBlockCheck['nodes']) ? $menuBlockCheck['nodes'] : [];
			$menuNodeCount = count($blockNodes);
			if ($menuNodeCount > self::MAX_IMPORT_NODES_PER_MENU) {
				throw new WireException(sprintf(
					$this->_('Navigation menu import exceeds maximum allowed nodes per menu (%d).'),
					self::MAX_IMPORT_NODES_PER_MENU
				));
			}
			$totalImportNodes += $menuNodeCount;
			if ($totalImportNodes > self::MAX_IMPORT_TOTAL_NODES) {
				throw new WireException(sprintf(
					$this->_('Navigation import exceeds maximum total nodes (%d).'),
					self::MAX_IMPORT_TOTAL_NODES
				));
			}
		}

		$restrictedUser = $this->resolveRestrictedWebUser();

		$runImport = function () use ($menusList, $mode, $dryRun, $restrictedUser): array {
			$importedMenus = 0;
			$importedNodes = 0;
			$skippedNodes = 0;

			foreach ($menusList as $menuBlock) {
				if (!is_array($menuBlock) || !isset($menuBlock['menu']) || !is_array($menuBlock['menu'])) {
					continue;
				}
				$menuData = $menuBlock['menu'];
				$handle = MenuDefinition::normalizeHandle((string) ($menuData['handle'] ?? ''));
				if ($handle === '') {
					continue;
				}

				$existingMenu = $this->menuRegistry->get($handle);
				$isMenuLocked = false;
				if ($existingMenu !== null && $existingMenu->entryId !== '') {
					$existingMenuEntry = $this->entries->get($existingMenu->entryId);
					if ($existingMenuEntry instanceof EntryItem && !$existingMenuEntry->isNull() && $existingMenuEntry->hasStatus(EntryItem::STATUS_LOCKED)) {
						$isMenuLocked = true;
						if ($mode === 'replace') {
							throw new WireException($this->_('This record is locked and cannot be modified.'));
						}
					}
				}

				unset($menuData['fields']);
				$mergedMenuData = array_merge($menuData, [
					'fields' => $existingMenu !== null ? $existingMenu->fields : [],
				]);
				$menuDef = $existingMenu !== null && (!$existingMenu->isDatabaseBacked() || $mode === 'skip' || ($mode === 'upsert' && $isMenuLocked))
					? $existingMenu
					: MenuDefinition::fromArray(
						$handle,
						$mergedMenuData,
						$existingMenu?->isFileBacked() ? 'hybrid' : 'db',
						$existingMenu->sourceFile ?? '',
						$existingMenu->entryId ?? '',
					);
				$bpName = NavigationBlueprints::registerMenuNodeBlueprint($this->entries, $menuDef);
				$blueprint = $this->entries->registry()->get($bpName);

				$existingNodes = $mode === 'replace' ? $this->treeBuilder->loadRawNodes($menuDef, true, true) : [];
				if ($mode === 'replace') {
					foreach ($existingNodes as $existingNode) {
						if ($existingNode->hasStatus(EntryItem::STATUS_LOCKED)) {
							throw new WireException($this->_('This record is locked and cannot be modified.'));
						}
					}
				}

				$nodesList = isset($menuBlock['nodes']) && is_array($menuBlock['nodes']) ? $menuBlock['nodes'] : [];
				$candidateIds = [];
				foreach ($nodesList as $rawNode) {
					if (is_array($rawNode) && isset($rawNode['id']) && is_string($rawNode['id'])) {
						$cleanRawId = strtolower(trim($rawNode['id']));
						if ($cleanRawId !== '' && Uuid::isValid($cleanRawId)) {
							$candidateIds[$cleanRawId] = $cleanRawId;
						}
					}
				}
				/** @var array<string, EntryItem> $preloadedNodesById */
				$preloadedNodesById = [];
				if ($candidateIds !== []) {
					foreach (array_chunk(array_values($candidateIds), 250) as $idChunk) {
						foreach ($this->entries->getMany($idChunk) as $loadedExisting) {
							if ($loadedExisting instanceof EntryItem && !$loadedExisting->isNull()) {
								$preloadedNodesById[strtolower($loadedExisting->id)] = $loadedExisting;
							}
						}
					}
				}

				$toSave = [];
				$remappedIds = [];

				foreach ($nodesList as $rawNode) {
					if (!is_array($rawNode)) {
						continue;
					}
					$rawIdStr = isset($rawNode['id']) && is_string($rawNode['id']) ? strtolower(trim($rawNode['id'])) : '';
					$nodeId = ($rawIdStr !== '' && Uuid::isValid($rawIdStr))
						? $rawIdStr
						: Uuid::v7();

					$existingNode = $preloadedNodesById[$nodeId] ?? null;
					if ($existingNode instanceof EntryItem && !$existingNode->isNull()) {
						if (!NavigationBlueprints::isNodeType($existingNode->type)) {
							$skippedNodes++;
							continue;
						}
						if (MenuDefinition::normalizeHandle((string) $existingNode->get('menu_handle')) === $handle) {
							if ($mode === 'skip') {
								$skippedNodes++;
								continue;
							}
							if ($mode === 'upsert' && $existingNode->hasStatus(EntryItem::STATUS_LOCKED)) {
								$skippedNodes++;
								continue;
							}
							if ($mode === 'replace') {
								$item = $this->entries->create($bpName);
								$item->id = $nodeId;
							} else {
								$item = $existingNode;
							}
						} else {
							$item = $this->entries->create($bpName);
							$item->id = Uuid::v7();
						}
					} else {
						$item = $this->entries->create($bpName);
						$item->id = $nodeId;
					}

					if ($rawIdStr !== '' && strtolower($item->id) !== $rawIdStr) {
						$remappedIds[$rawIdStr] = strtolower($item->id);
					}

					if (isset($rawNode['status']) && is_numeric($rawNode['status'])) {
						$item->status = ((int) $rawNode['status']) & (EntryItem::STATUS_PUBLISHED | EntryItem::STATUS_UNPUBLISHED);
					}
					if (isset($rawNode['sort']) && is_numeric($rawNode['sort'])) {
						$item->sort = (int) $rawNode['sort'];
					}

					$rawFields = isset($rawNode['fields']) && is_array($rawNode['fields']) ? $rawNode['fields'] : [];
					$safeFields = NavigationSelectorGuard::filterAllowedNodeFields($rawFields, $menuDef);
					foreach ($safeFields as $fKey => $fVal) {
						if ($restrictedUser !== null && $blueprint instanceof Blueprint) {
							$fDef = $blueprint->fields[$fKey] ?? null;
							if (
								$fDef !== null
								&& (
									FieldSensitivityPolicy::isSensitive($fDef)
									|| !$fDef->isViewableBy($restrictedUser)
									|| !$fDef->isEditableBy($restrictedUser)
									|| $fDef->isReadOnlyFor($item, $restrictedUser)
								)
							) {
								continue;
							}
						}
						$item->set($fKey, $fVal);
					}
					$item->set('menu_handle', $handle);
					$toSave[] = $item;
				}

				if ($toSave !== []) {
					foreach ($toSave as $item) {
						if (
							!NavigationBlueprints::isNodeType($item->type)
							|| $item->kind !== 'collection'
							|| $item->parent_id !== null
						) {
							throw new WireException($this->_('Invalid node entry classification during Navigation import.'));
						}
						$this->hierarchyManager->normalizeAndValidateNode($item, $menuDef, true);
					}

					$parentMap = [];
					/** @var array<string, EntryItem> $existingById */
					$existingById = [];
					if ($mode !== 'replace') {
						foreach ($this->treeBuilder->loadRawNodes($menuDef, true) as $existingItem) {
							$existingItemId = strtolower($existingItem->id);
							$existingById[$existingItemId] = $existingItem;
							$parentMap[$existingItemId] = strtolower(trim((string) $existingItem->get('parent_node_id')));
						}
					}
					foreach ($toSave as $item) {
						$rawPid = strtolower(trim((string) $item->get('parent_node_id')));
						if ($rawPid !== '' && isset($remappedIds[$rawPid])) {
							$rawPid = $remappedIds[$rawPid];
							$item->set('parent_node_id', $rawPid);
						}
						$parentMap[strtolower($item->id)] = $rawPid;
					}

					foreach (array_keys($parentMap) as $id) {
						$pid = $parentMap[$id];
						if ($pid !== '' && (!Uuid::isValid($pid) || $pid === $id || !isset($parentMap[$pid]))) {
							$parentMap[$id] = '';
						}
					}

					$mergedItemsById = $existingById;
					foreach ($toSave as $item) {
						$mergedItemsById[strtolower($item->id)] = $item;
					}
					$this->hierarchyManager->assertParentMapHasNoDividerParents($parentMap, $mergedItemsById);

					$depths = $this->hierarchyManager->resolveHierarchyDepths($parentMap, $menuDef, true);

					/** @var array<string, true> $savedIds */
					$savedIds = [];
					foreach ($toSave as $item) {
						$id = strtolower($item->id);
						$savedIds[$id] = true;
						$item->set('parent_node_id', $parentMap[$id] ?? '');
						$item->set('node_depth', $depths[$id] ?? 0);
					}

					foreach ($existingById as $existingId => $existingNodeItem) {
						if (isset($savedIds[$existingId])) {
							continue;
						}
						$newDepth = $depths[$existingId] ?? 0;
						if ((int) $existingNodeItem->get('node_depth') !== $newDepth) {
							if ($existingNodeItem->hasStatus(EntryItem::STATUS_LOCKED)) {
								throw new WireException($this->_('This record is locked and cannot be modified.'));
							}
							$existingNodeItem->set('node_depth', $newDepth);
							$toSave[] = $existingNodeItem;
						}
					}
				}

				if ($existingMenu === null || $existingMenu->isDatabaseBacked()) {
					if ($existingMenu === null || ($mode !== 'skip' && !($mode === 'upsert' && $isMenuLocked))) {
						if ($menuDef->hasInvalidPermission) {
							throw new WireException($this->_('Menu permission must be a valid non-numeric ProcessWire permission name.'));
						}
						if (!$dryRun) {
							$this->menuRegistry->saveMenu($menuDef);
						}
						$importedMenus++;
					} elseif ($mode === 'upsert' && $isMenuLocked) {
						$skippedNodes++;
					}
				}

				if ($mode === 'replace' && !$dryRun && $existingNodes !== []) {
					$this->entries->deleteMany($existingNodes);
				}

				if ($toSave !== []) {
					$importedNodes += $dryRun ? count($toSave) : $this->entries->saveMany($toSave);
				}
			}

			return [
				'menus' => $importedMenus,
				'nodes' => $importedNodes,
				'skipped' => $skippedNodes,
			];
		};

		/** @var array{menus: int, nodes: int, skipped: int} $stats */
		$stats = $dryRun ? $runImport() : $this->entries->transaction($runImport);

		if (!$dryRun) {
			$this->menuRegistry->clearCache();
		}

		return $stats;
	}

	/**
	 * Return the active ProcessWire user when field-level RBAC restrictions apply, or `null` for superuser/CLI guest.
	 */
	private function resolveRestrictedWebUser(): ?User
	{
		$user = $this->wire()->user;
		if ($user->isSuperuser()) {
			return null;
		}
		if (PHP_SAPI === 'cli' && $user->isGuest()) {
			return null;
		}

		return $user;
	}
}
