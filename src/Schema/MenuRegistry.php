<?php

declare(strict_types=1);

namespace Totoglu\Navigation\Schema;

use ProcessWire\Wire;
use ProcessWire\Entries;
use ProcessWire\WireException;
use ProcessWire\Navigation;
use Totoglu\Entries\Entity\EntryItem;
use Totoglu\Entries\Entity\Uuid;
use Totoglu\Entries\Schema\YamlParser;
use Totoglu\Navigation\Entity\MenuDefinition;
use Totoglu\Navigation\Security\NavigationSelectorGuard;

/**
 * Discovers, merges, and manages `MenuDefinition` schemas from `site/navigation/*.{yaml,yml,php}`
 * and database-backed `navigation-menus` records in `Entries`.
 */
final class MenuRegistry extends Wire
{
	private static int $cacheEpoch = 0;

	private int $resolvedEpoch = -1;

	/** @var list<string> */
	private array $paths = [];

	/** @var array<string, MenuDefinition>|null */
	private ?array $resolvedMenus = null;

	private string $resolvedSignature = '';

	/** @var array<string, bool> */
	private array $suppressedCascadeHandles = [];

	private bool $pendingWireCacheClear = false;

	public function __construct(
		private readonly Entries $entries,
		?string $defaultPath = null,
	) {
		parent::__construct();
		if (!$this->wire()) {
			$this->entries->wire($this);
		}

		if ($defaultPath !== null && trim($defaultPath) !== '') {
			$this->addPath($defaultPath);
		} else {
			$this->addPath($this->wire()->config->paths->site . 'navigation');
		}
	}

	/**
	 * Register a filesystem directory containing menu YAML/PHP definitions.
	 */
	public function addPath(string $path): self
	{
		if (str_contains($path, "\0")) {
			return $this;
		}
		$normalized = rtrim(str_replace('\\', '/', trim($path)), '/');
		if ($normalized !== '' && !in_array($normalized, $this->paths, true)) {
			$this->paths[] = $normalized;
			$this->resolvedMenus = null;
			$this->resolvedSignature = '';
			$this->resolvedEpoch = -1;
		}

		return $this;
	}

	/**
	 * Clear in-memory and WireCache menu definition caches.
	 */
	public function clearCache(): void
	{
		self::$cacheEpoch++;
		$this->resolvedMenus = null;
		$this->resolvedSignature = '';
		$this->resolvedEpoch = -1;
		if ($this->wire()->database->inTransaction()) {
			$this->pendingWireCacheClear = true;
			return;
		}

		$this->pendingWireCacheClear = false;
		if (!(bool) $this->wire()->config->demo) {
			$this->wire()->cache->deleteFor(Navigation::CACHE_NAMESPACE, '__file_discovery:*');
		}
	}

	/**
	 * Flush deferred file-discovery L2 `WireCache` invalidation once no database transaction is active.
	 */
	public function flushPendingWireCache(): void
	{
		if (!$this->pendingWireCacheClear || $this->wire()->database->inTransaction()) {
			return;
		}

		$this->pendingWireCacheClear = false;
		if (!(bool) $this->wire()->config->demo) {
			$this->wire()->cache->deleteFor(Navigation::CACHE_NAMESPACE, '__file_discovery:*');
		}
	}

	/**
	 * Return all discovered `MenuDefinition` schemas keyed by menu handle.
	 *
	 * @return array<string, MenuDefinition>
	 */
	public function all(): array
	{
		$inTransaction = $this->wire()->database->inTransaction();
		$filesSignature = $this->computeFilesSignature();
		if (
			!$inTransaction
			&& $this->resolvedMenus !== null
			&& $this->resolvedEpoch === self::$cacheEpoch
			&& $this->resolvedSignature === $filesSignature
		) {
			return $this->resolvedMenus;
		}

		NavigationBlueprints::register($this->entries);

		$menus = $this->discoverFileMenus($filesSignature);

		$discoveryFailed = false;

		// 2. Discover database-backed `navigation-menus` records (always fresh)
		try {
			$dbItems = $this->entries->find(sprintf(
				'type=%s, include=all, status!=trash, sort=sort, limit=500',
				NavigationBlueprints::TYPE_MENUS
			));

			foreach ($dbItems as $item) {
				if (!$item instanceof EntryItem || $item->isTrash()) {
					continue;
				}
				$handle = MenuDefinition::normalizeHandle((string) ($item->getUnformatted('handle') ?? ''));
				$hydrated = MenuDefinition::fromEntryItem($item, $menus[$handle] ?? null);
				if ($hydrated !== null) {
					$menus[$hydrated->handle] = $hydrated;
				}
			}
		} catch (\Throwable $e) {
			$discoveryFailed = true;
			if ($this->isMissingTableException($e)) {
				// Benign fail-safe: database table or blueprint not yet created during initial install/bootstrap
			} else {
				$logMessage = sprintf('MenuRegistry discovery error: [%s] %s in %s:%d', $e::class, $e->getMessage(), $e->getFile(), $e->getLine());
				if (!(bool) $this->wire()->config->demo) {
					$log = $this->wire()->log;
					$log->save('exceptions', $logMessage);
					$log->error($logMessage);
				}
				$this->resolvedMenus = null;
				throw $e;
			}
		}

		// 3. Register per-menu node blueprints when custom fields exist
		foreach ($menus as $menu) {
			NavigationBlueprints::registerMenuNodeBlueprint($this->entries, $menu);
		}

		if (!$discoveryFailed && !$inTransaction) {
			$this->resolvedMenus = $menus;
			$this->resolvedSignature = $filesSignature;
			$this->resolvedEpoch = self::$cacheEpoch;
		} elseif ($discoveryFailed) {
			$this->resolvedMenus = null;
		}

		return $menus;
	}

	/**
	 * Discover file-based YAML/PHP definitions from disk, caching the parsed result in WireCache.
	 *
	 * @return array<string, MenuDefinition>
	 */
	private function discoverFileMenus(string $filesSignature): array
	{
		$cache = $this->wire()->cache;
		$inTransaction = $this->wire()->database->inTransaction();
		if (!$inTransaction) {
			$this->flushPendingWireCache();
		}
		$cacheKey = '__file_discovery:' . md5(implode('|', $this->paths));

		$cached = !$this->pendingWireCacheClear
			? $cache->getFor(Navigation::CACHE_NAMESPACE, $cacheKey)
			: null;
		if (
			is_array($cached)
			&& ($cached['signature'] ?? '') === $filesSignature
			&& isset($cached['menus'])
			&& is_array($cached['menus'])
		) {
			$hydrated = [];
			foreach ($cached['menus'] as $handle => $menuData) {
				if (!is_string($handle) || !is_array($menuData)) {
					continue;
				}
				$hydrated[$handle] = MenuDefinition::fromArray(
					$handle,
					$menuData,
					(string) ($menuData['source'] ?? 'yaml'),
					(string) ($menuData['sourceFile'] ?? ''),
					(string) ($menuData['entryId'] ?? '')
				);
			}
			return $hydrated;
		}

		$fileMenus = [];
		foreach ($this->collectValidDefinitionFiles() as $entry) {
			$handle = MenuDefinition::normalizeHandle($entry['baseName']);
			if ($handle === '') {
				continue;
			}
			$raw = $this->parseMenuFile($entry['realFile'], $entry['ext']);
			if ($raw === null) {
				continue;
			}
			$menu = MenuDefinition::fromArray($handle, $raw, 'yaml', $entry['realFile']);
			$fileMenus[$menu->handle] = $menu;
		}

		$serialized = [];
		foreach ($fileMenus as $menu) {
			$serialized[$menu->handle] = [
				'handle' => $menu->handle,
				'title' => $menu->title,
				'description' => $menu->description,
				'icon' => $menu->icon,
				'maxDepth' => $menu->maxDepth,
				'cacheTtl' => $menu->cacheTtl,
				'includeHiddenPages' => $menu->includeHiddenPages,
				'permission' => $menu->permission,
				'hasInvalidPermission' => $menu->hasInvalidPermission,
				'fields' => $menu->fields,
				'source' => $menu->source,
				'entryId' => $menu->entryId,
				'sourceFile' => $menu->sourceFile,
			];
		}
		if (!$inTransaction && !(bool) $this->wire()->config->demo) {
			$cache->saveFor(Navigation::CACHE_NAMESPACE, $cacheKey, [
				'signature' => $filesSignature,
				'menus' => $serialized,
			], 3600);
		}

		return $fileMenus;
	}

	/**
	 * Compute a fast mtime/size fingerprint across all configured YAML/PHP menu directories.
	 */
	private function computeFilesSignature(): string
	{
		$parts = [];
		foreach ($this->collectValidDefinitionFiles() as $entry) {
			$parts[] = $entry['realFile'] . ':' . (int) @filemtime($entry['realFile']) . ':' . (int) @filesize($entry['realFile']);
		}

		return md5(implode('|', $parts));
	}

	/**
	 * Collect symlink-safe YAML/PHP menu definition files across registered directories.
	 *
	 * @return list<array{realFile: string, ext: string, baseName: string}>
	 */
	private function collectValidDefinitionFiles(): array
	{
		$collected = [];
		foreach ($this->paths as $dir) {
			if (is_link($dir) || !is_dir($dir)) {
				continue;
			}
			$realDir = realpath($dir);
			if ($realDir === false) {
				continue;
			}
			$files = scandir($realDir);
			if (!is_array($files)) {
				continue;
			}
			sort($files);
			foreach ($files as $file) {
				if ($file === '.' || $file === '..' || str_starts_with($file, '.')) {
					continue;
				}
				$ext = strtolower(pathinfo($file, PATHINFO_EXTENSION));
				if (!in_array($ext, ['yaml', 'yml', 'php'], true)) {
					continue;
				}
				$fullPath = $realDir . DIRECTORY_SEPARATOR . $file;
				if (is_link($fullPath) || !is_file($fullPath)) {
					continue;
				}
				$realFile = realpath($fullPath);
				if ($realFile === false || !str_starts_with($realFile, $realDir . DIRECTORY_SEPARATOR)) {
					continue;
				}
				$collected[] = [
					'realFile' => $realFile,
					'ext' => $ext,
					'baseName' => pathinfo($file, PATHINFO_FILENAME),
				];
			}
		}

		return $collected;
	}

	/**
	 * Check if a menu handle exists.
	 */
	public function has(string $handle): bool
	{
		$normalized = MenuDefinition::normalizeHandle($handle);
		if ($normalized === '') {
			return false;
		}

		$all = $this->all();
		return isset($all[$normalized]);
	}

	/**
	 * Retrieve a single `MenuDefinition` by handle.
	 */
	public function get(string $handle): ?MenuDefinition
	{
		$normalized = MenuDefinition::normalizeHandle($handle);
		if ($normalized === '') {
			return null;
		}

		$all = $this->all();
		return $all[$normalized] ?? null;
	}

	/**
	 * Create or update a database-backed menu in `navigation-menus`.
	 *
	 * @param MenuDefinition|array<string, mixed> $menu
	 * @param array{status?: int, revisionNote?: string, expectedModified?: ?int} $saveMeta
	 */
	public function saveMenu(MenuDefinition|array $menu, array $saveMeta = []): EntryItem
	{
		NavigationBlueprints::register($this->entries);

		if (is_array($menu)) {
			$rawHandle = isset($menu['handle']) && is_string($menu['handle']) ? $menu['handle'] : '';
			$rawEntryId = isset($menu['entryId']) && is_string($menu['entryId'])
				? trim($menu['entryId'])
				: (isset($menu['id']) && is_string($menu['id']) ? trim($menu['id']) : '');
			$menuDef = MenuDefinition::fromArray($rawHandle, $menu, 'db', '', $rawEntryId);
		} else {
			$menuDef = $menu;
		}

		if ($menuDef->handle === '') {
			throw new WireException($this->_('Menu handle cannot be empty.'));
		}
		if ($menuDef->hasInvalidPermission || ($menuDef->permission !== '' && NavigationSelectorGuard::sanitizePermissionName($menuDef->permission) === '')) {
			throw new WireException($this->_('Menu permission must be a valid non-numeric ProcessWire permission name.'));
		}
		if (isset($saveMeta['status']) && is_int($saveMeta['status']) && ($saveMeta['status'] & EntryItem::STATUS_TRASH) !== 0) {
			throw new WireException($this->_('Navigation menus cannot be moved to Trash. Use Delete in the Danger Zone instead.'));
		}

		$sanitizer = $this->wire()->sanitizer;
		$safeHandle = $sanitizer->selectorValue($menuDef->handle);

		$existing = null;
		$previousHandle = '';
		if ($menuDef->entryId !== '' && Uuid::isValid($menuDef->entryId)) {
			$byId = $this->entries->get($menuDef->entryId);
			if ($byId instanceof EntryItem && !$byId->isNull() && $byId->type === NavigationBlueprints::TYPE_MENUS) {
				$existing = $byId;
				$previousHandle = MenuDefinition::normalizeHandle((string) ($byId->getUnformatted('handle') ?? ''));
			}
		}

		if (!$existing instanceof EntryItem || $existing->isNull()) {
			$existing = $this->entries->findOne(sprintf(
				'type=%s, handle=%s, include=all',
				NavigationBlueprints::TYPE_MENUS,
				$safeHandle
			));
		}

		$isRenaming = $existing instanceof EntryItem
			&& !$existing->isNull()
			&& $previousHandle !== ''
			&& $previousHandle !== $menuDef->handle;

		if ($isRenaming) {
			$colliding = $this->all()[$menuDef->handle] ?? null;
			if ($colliding !== null && $colliding->entryId !== $existing->id) {
				throw new WireException(sprintf($this->_('A navigation menu with handle "%s" already exists.'), $menuDef->handle));
			}
		}

		if (!$existing instanceof EntryItem || $existing->isNull()) {
			$existing = $this->entries->create(NavigationBlueprints::TYPE_MENUS);
		} elseif ($existing->hasStatus(EntryItem::STATUS_LOCKED)) {
			throw new WireException($this->_('This navigation menu is locked and cannot be modified.'));
		}

		$saveAndMigrate = function () use ($existing, $menuDef, $saveMeta, $isRenaming, $previousHandle, $sanitizer): void {
			$existing->name = $menuDef->handle;
			foreach ($menuDef->toEntrySeedArray() as $fieldKey => $fieldVal) {
				$existing->set($fieldKey, $fieldVal);
			}
			if (isset($saveMeta['status']) && is_int($saveMeta['status']) && $saveMeta['status'] > 0) {
				$existing->status = EntryItem::STATUS_PUBLISHED | ($saveMeta['status'] & EntryItem::STATUS_LOCKED);
			}
			if (isset($saveMeta['revisionNote']) && is_string($saveMeta['revisionNote']) && trim($saveMeta['revisionNote']) !== '') {
				$existing->setRevisionNote(trim($saveMeta['revisionNote']));
			}
			if (isset($saveMeta['expectedModified']) && is_int($saveMeta['expectedModified']) && $saveMeta['expectedModified'] > 0) {
				$existing->setExpectedModified($saveMeta['expectedModified']);
			}

			$renameTypes = [];
			$safeOldHandle = '';
			if ($isRenaming) {
				$safeOldHandle = $sanitizer->selectorValue($previousHandle);
				$renameTypes = NavigationBlueprints::registeredNodeTypes($this->entries, $menuDef);
				$oldCustomType = NavigationBlueprints::NODE_TYPE_PREFIX . str_replace('_', '-', $previousHandle);
				if ($this->entries->registry()->has($oldCustomType) && !in_array($oldCustomType, $renameTypes, true)) {
					$renameTypes[] = $oldCustomType;
				}
				foreach ($renameTypes as $checkType) {
					$lockedCount = $this->entries->count(sprintf(
						'type=%s, menu_handle=%s, status=%d, include=all',
						$checkType,
						$safeOldHandle,
						EntryItem::STATUS_LOCKED
					));
					if ($lockedCount > 0) {
						throw new WireException($this->_('Cannot rename a navigation menu that contains locked items.'));
					}
				}
			}

			$this->entries->save($existing);

			if ($isRenaming) {
				foreach ($renameTypes as $nodeType) {
					while (true) {
						$nodes = $this->entries->find(sprintf(
							'type=%s, menu_handle=%s, include=all, limit=500',
							$nodeType,
							$safeOldHandle
						));
						if ($nodes->count() === 0) {
							break;
						}
						$updatedNodes = [];
						foreach ($nodes as $nodeItem) {
							if ($nodeItem instanceof EntryItem && !$nodeItem->isNull()) {
								$nodeItem->set('menu_handle', $menuDef->handle);
								$updatedNodes[] = $nodeItem;
							}
						}
						if ($updatedNodes === [] || $this->entries->saveMany($updatedNodes) <= 0) {
							break;
						}
					}
				}
			}
		};

		if ($isRenaming) {
			$this->entries->transaction($saveAndMigrate);
		} else {
			$saveAndMigrate();
		}

		$this->clearCache();

		return $existing;
	}

	/**
	 * Delete a database-backed menu definition (and optionally all its nodes).
	 */
	public function deleteMenu(string $handle, bool $deleteNodes = true): bool
	{
		$normalized = MenuDefinition::normalizeHandle($handle);
		if ($normalized === '') {
			return false;
		}

		$sanitizer = $this->wire()->sanitizer;
		$safeHandle = $sanitizer->selectorValue($normalized);

		$deleted = (bool) $this->entries->transaction(function () use ($deleteNodes, $normalized, $safeHandle): bool {
			$existing = $this->entries->findOne(sprintf(
				'type=%s, handle=%s, include=all',
				NavigationBlueprints::TYPE_MENUS,
				$safeHandle
			));
			if ($existing instanceof EntryItem && !$existing->isNull() && $existing->hasStatus(EntryItem::STATUS_LOCKED)) {
				throw new WireException($this->_('This navigation menu is locked and cannot be deleted.'));
			}

			if ($deleteNodes) {
				$menuDef = $this->get($normalized);
				$nodeBatchesToDelete = [];
				foreach (NavigationBlueprints::registeredNodeTypes($this->entries, $menuDef) as $nodeType) {
					$offset = 0;
					while (true) {
						$nodes = $this->entries->find(sprintf(
							'type=%s, menu_handle=%s, include=all, start=%d, limit=500',
							$nodeType,
							$safeHandle,
							$offset
						));
						if ($nodes->count() === 0) {
							break;
						}
						$batch = [];
						foreach ($nodes as $nodeItem) {
							if ($nodeItem instanceof EntryItem && !$nodeItem->isNull()) {
								if ($nodeItem->hasStatus(EntryItem::STATUS_LOCKED)) {
									throw new WireException($this->_('Cannot delete a navigation menu that contains locked items.'));
								}
								$batch[] = $nodeItem;
							}
						}
						if ($batch !== []) {
							$nodeBatchesToDelete[] = $batch;
						}
						if ($nodes->count() < 500) {
							break;
						}
						$offset += 500;
					}
				}
				foreach ($nodeBatchesToDelete as $batch) {
					$this->entries->deleteMany($batch);
				}
			}

			$deleted = false;
			if ($existing instanceof EntryItem && !$existing->isNull()) {
				$this->suppressedCascadeHandles[$normalized] = true;
				try {
					$deleted = $this->entries->delete($existing);
				} finally {
					unset($this->suppressedCascadeHandles[$normalized]);
				}
			}

			return $deleted;
		});

		$this->clearCache();
		return $deleted;
	}

	/**
	 * Whether `deleteMenu()` is currently handling node lifecycle for `$handle` directly.
	 */
	public function isCascadeSuppressed(string $handle): bool
	{
		$normalized = MenuDefinition::normalizeHandle($handle);
		return $normalized !== '' && !empty($this->suppressedCascadeHandles[$normalized]);
	}

	/**
	 * @return array<string, mixed>|null
	 */
	private function parseMenuFile(string $filePath, string $ext): ?array
	{
		if ($ext === 'yaml' || $ext === 'yml') {
			return YamlParser::parseFile($filePath);
		}
		if ($ext === 'php') {
			$result = include $filePath;
			return is_array($result) ? $result : null;
		}

		return null;
	}

	/**
	 * Inspect whether an exception corresponds to a missing database table during early bootstrap/install.
	 */
	private function isMissingTableException(\Throwable $e): bool
	{
		$check = $e;
		while ($check !== null) {
			$code = (string) $check->getCode();
			if ($code === '1146' || $code === '1051' || strtoupper($code) === '42S02' || strtoupper($code) === '42P01') {
				return true;
			}
			if ($check instanceof \PDOException && is_array($check->errorInfo)) {
				$sqlState = strtoupper((string) ($check->errorInfo[0] ?? ''));
				$driverCode = (string) ($check->errorInfo[1] ?? '');
				if ($sqlState === '42S02' || $sqlState === '42P01' || $driverCode === '1146' || $driverCode === '1051') {
					return true;
				}
			}
			$msg = strtoupper($check->getMessage());
			if (
				str_contains($msg, '42S02')
				|| str_contains($msg, '42P01')
			) {
				return true;
			}
			$check = $check->getPrevious();
		}

		return false;
	}
}
