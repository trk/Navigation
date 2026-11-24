<?php

declare(strict_types=1);

namespace Totoglu\Navigation\Transfer;

use ProcessWire\Wire;
use ProcessWire\Entries;
use ProcessWire\WireException;
use Totoglu\Entries\Entity\EntryItem;
use Totoglu\Entries\Entity\Uuid;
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
		$allMenus = $this->menuRegistry->all();
		if ($menuHandle !== null && trim($menuHandle) !== '') {
			$normalized = MenuDefinition::normalizeHandle($menuHandle);
			$allMenus = isset($allMenus[$normalized]) ? [$normalized => $allMenus[$normalized]] : [];
		}

		$baseNodeFields = NavigationBlueprints::baseNodeFieldNames();
		$exportedMenus = [];
		foreach ($allMenus as $menu) {
			$bpName = NavigationBlueprints::registerMenuNodeBlueprint($this->entries, $menu);
			$blueprint = $this->entries->registry()->get($bpName);
			$rawNodes = $this->treeBuilder->loadRawNodes($menu, true);
			$exportedNodes = [];

			$sensitiveLookup = [];
			if ($blueprint instanceof Blueprint) {
				foreach ($blueprint->fields as $bpFieldName => $bpFieldDef) {
					if (FieldSensitivityPolicy::isSensitive($bpFieldDef)) {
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
					if ($val instanceof \ProcessWire\Page) {
						$val = (int) $val->id;
					} elseif ($val instanceof \Totoglu\Entries\Language\EntryLanguageValue) {
						$val = $val->jsonSerialize();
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
		if (is_string($payload)) {
			if (strlen($payload) > self::MAX_IMPORT_BYTES) {
				throw new WireException('Import JSON payload exceeds the 10 MB maximum size limit.');
			}
			try {
				$decoded = json_decode($payload, true, 64, JSON_THROW_ON_ERROR);
			} catch (\JsonException $e) {
				throw new WireException('Invalid JSON payload for Navigation import: ' . $e->getMessage(), 0, $e);
			}
			if (!is_array($decoded)) {
				throw new WireException('Invalid JSON payload for Navigation import.');
			}
			$payload = $decoded;
		}

		$mode = strtolower(trim($mode));
		if (!in_array($mode, ['upsert', 'replace', 'skip'], true)) {
			throw new WireException("Invalid import mode '{$mode}'. Allowed modes: upsert, replace, skip.");
		}

		if (!isset($payload['menus']) || !is_array($payload['menus'])) {
			throw new WireException('Invalid Navigation JSON payload: missing "menus" array.');
		}
		$menusList = $payload['menus'];

		$runImport = function () use ($menusList, $mode, $dryRun): array {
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
				$mergedMenuData = ($existingMenu !== null && !isset($menuData['fields']) && $existingMenu->fields !== [])
					? array_merge($menuData, ['fields' => $existingMenu->fields])
					: $menuData;
				$menuDef = $existingMenu !== null && $mode === 'skip'
					? $existingMenu
					: MenuDefinition::fromArray(
						$handle,
						$mergedMenuData,
						$existingMenu?->isFileBacked() ? 'hybrid' : 'db',
						$existingMenu->sourceFile ?? '',
						$existingMenu->entryId ?? '',
					);
				$bpName = NavigationBlueprints::registerMenuNodeBlueprint($this->entries, $menuDef);

				$existingNodes = $mode === 'replace' ? $this->treeBuilder->loadRawNodes($menuDef, true) : [];
				if ($mode === 'replace') {
					foreach ($existingNodes as $existingNode) {
						if ($existingNode->hasStatus(EntryItem::STATUS_LOCKED)) {
							throw new WireException($this->_('This record is locked and cannot be modified.'));
						}
					}
				}

				$nodesList = isset($menuBlock['nodes']) && is_array($menuBlock['nodes']) ? $menuBlock['nodes'] : [];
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

					$existingNode = $this->entries->get($nodeId);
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
							throw new WireException('Invalid node entry classification during Navigation import.');
						}
						$this->hierarchyManager->normalizeAndValidateNode($item, $menuDef, true);
					}

					$parentMap = [];
					if ($mode !== 'replace') {
						foreach ($this->treeBuilder->loadRawNodes($menuDef, true) as $existingItem) {
							$parentMap[strtolower($existingItem->id)] = strtolower(trim((string) $existingItem->get('parent_node_id')));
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

					$depths = $this->hierarchyManager->resolveHierarchyDepths($parentMap, $menuDef, true);

					foreach ($toSave as $item) {
						$id = strtolower($item->id);
						$item->set('parent_node_id', $parentMap[$id] ?? '');
						$item->set('node_depth', $depths[$id] ?? 0);
					}
				}

				if ($existingMenu === null || $existingMenu->isDatabaseBacked()) {
					if ($existingMenu === null || $mode !== 'skip') {
						if (!$dryRun) {
							$this->menuRegistry->saveMenu($menuDef);
						}
						$importedMenus++;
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
}
