<?php

declare(strict_types=1);

namespace Totoglu\Navigation\Entity;

use Totoglu\Entries\Entity\EntryItem;
use Totoglu\Entries\Schema\FieldSensitivityPolicy;
use Totoglu\Navigation\Security\NavigationSelectorGuard;

/**
 * Immutable definition of a Navigation menu resolved from `site/navigation/*.yaml` or `navigation-menus`.
 */
readonly class MenuDefinition implements \JsonSerializable
{
	/**
	 * @param array<string, mixed> $fields Custom Entries field definitions attached to nodes of this menu
	 */
	public function __construct(
		public string $handle,
		public string $title,
		public string $description = '',
		public string $icon = 'menu-2',
		public int $maxDepth = 3,
		public int $cacheTtl = 3600,
		public bool $includeHiddenPages = false,
		public string $permission = '',
		public array $fields = [],
		public string $source = 'yaml',
		public string $entryId = '',
		public string $sourceFile = '',
		public bool $hasInvalidPermission = false,
	) {
	}

	/**
	 * Hydrate a `MenuDefinition` from a parsed YAML/PHP array specification.
	 *
	 * @param array<string, mixed> $data
	 */
	public static function fromArray(string $handle, array $data, string $source = 'yaml', string $sourceFile = '', string $entryId = ''): self
	{
		$normalizedHandle = self::normalizeHandle(
			isset($data['handle']) && is_string($data['handle']) && trim($data['handle']) !== ''
				? $data['handle']
				: $handle
		);

		$title = isset($data['title']) && is_string($data['title']) && trim($data['title']) !== ''
			? trim($data['title'])
			: ucwords(str_replace(['_', '-'], ' ', $normalizedHandle));

		$description = isset($data['description']) && is_string($data['description'])
			? trim($data['description'])
			: '';

		$sanitizedIcon = isset($data['icon']) ? NavigationSelectorGuard::sanitizeIconName($data['icon']) : '';
		$icon = $sanitizedIcon !== '' ? $sanitizedIcon : 'menu-2';

		$rawDepth = $data['maxDepth'] ?? 3;
		$maxDepth = is_numeric($rawDepth) ? max(1, min(10, (int) $rawDepth)) : 3;

		$rawTtl = $data['cacheTtl'] ?? 3600;
		$cacheTtl = is_numeric($rawTtl) ? max(0, (int) $rawTtl) : 3600;

		$includeHidden = (bool) ($data['includeHiddenPages'] ?? false);

		$rawPermission = $data['permission'] ?? '';
		$hasNonScalarPermission = $rawPermission !== [] && !is_scalar($rawPermission);
		$rawPermissionStr = is_scalar($rawPermission) ? trim((string) $rawPermission) : '';
		$permission = $rawPermissionStr !== ''
			? NavigationSelectorGuard::sanitizePermissionName($rawPermissionStr)
			: '';
		$hasInvalidPermission = $hasNonScalarPermission || ($rawPermissionStr !== '' && $permission === '') || !empty($data['hasInvalidPermission']);

		$fields = isset($data['fields']) && is_array($data['fields']) ? $data['fields'] : [];

		return new self(
			handle: $normalizedHandle,
			title: $title,
			description: $description,
			icon: $icon,
			maxDepth: $maxDepth,
			cacheTtl: $cacheTtl,
			includeHiddenPages: $includeHidden,
			permission: $permission,
			fields: $fields,
			source: $source,
			entryId: $entryId,
			sourceFile: $sourceFile,
			hasInvalidPermission: $hasInvalidPermission,
		);
	}

	/**
	 * Hydrate a `MenuDefinition` from a database `navigation-menus` `EntryItem`, optionally merging file-backed YAML fields.
	 */
	public static function fromEntryItem(EntryItem $item, ?self $yamlMenu = null): ?self
	{
		$handle = self::normalizeHandle((string) ($item->getUnformatted('handle') ?? ''));
		if ($handle === '') {
			return null;
		}

		$rawTitle = trim((string) ($item->get('title') ?? ''));
		$title = $rawTitle !== ''
			? $rawTitle
			: ($yamlMenu->title ?? ucwords(str_replace(['_', '-'], ' ', $handle)));

		$rawDesc = $item->get('description');
		$description = $rawDesc !== null
			? trim((string) $rawDesc)
			: ($yamlMenu->description ?? '');

		$rawIcon = NavigationSelectorGuard::sanitizeIconName($item->getUnformatted('icon') ?? $item->get('icon'));
		$icon = $rawIcon !== '' ? $rawIcon : ($yamlMenu->icon ?? 'menu-2');

		$rawDepth = $item->get('max_depth');
		$maxDepth = ($rawDepth !== null && $rawDepth !== '' && is_numeric($rawDepth))
			? max(1, min(10, (int) $rawDepth))
			: ($yamlMenu->maxDepth ?? 3);

		$rawTtl = $item->get('cache_ttl');
		$cacheTtl = ($rawTtl !== null && $rawTtl !== '' && is_numeric($rawTtl))
			? max(0, (int) $rawTtl)
			: ($yamlMenu->cacheTtl ?? 3600);

		$rawIncludeHidden = $item->get('include_hidden_pages');
		$includeHidden = $rawIncludeHidden !== null
			? (bool) $rawIncludeHidden
			: ($yamlMenu->includeHiddenPages ?? false);

		$rawPermission = $item->get('permission');
		$hasNonScalarDbPermission = $rawPermission !== null && $rawPermission !== [] && !is_scalar($rawPermission);
		$rawPermissionStr = is_scalar($rawPermission) ? trim((string) $rawPermission) : '';
		$sanitizedPermission = NavigationSelectorGuard::sanitizePermissionName($rawPermissionStr);
		$hasInvalidDbPermission = $hasNonScalarDbPermission || ($rawPermissionStr !== '' && $sanitizedPermission === '');
		$permission = $sanitizedPermission !== ''
			? $sanitizedPermission
			: ($hasInvalidDbPermission ? '' : ($yamlMenu->permission ?? ''));
		$hasInvalidPermission = $hasInvalidDbPermission || (!$hasNonScalarDbPermission && $rawPermissionStr === '' && ($yamlMenu->hasInvalidPermission ?? false));

		return new self(
			handle: $handle,
			title: $title,
			description: $description,
			icon: $icon,
			maxDepth: $maxDepth,
			cacheTtl: $cacheTtl,
			includeHiddenPages: $includeHidden,
			permission: $permission,
			fields: $yamlMenu->fields ?? [],
			source: $yamlMenu !== null ? 'hybrid' : 'db',
			entryId: $item->id,
			sourceFile: $yamlMenu->sourceFile ?? '',
			hasInvalidPermission: $hasInvalidPermission,
		);
	}

	/**
	 * Convert this `MenuDefinition` into a database `navigation-menus` `snake_case` seed array.
	 *
	 * @return array<string, mixed>
	 */
	public function toEntrySeedArray(): array
	{
		return [
			'handle' => $this->handle,
			'title' => $this->title,
			'description' => $this->description,
			'icon' => $this->icon,
			'max_depth' => $this->maxDepth,
			'cache_ttl' => $this->cacheTtl,
			'include_hidden_pages' => $this->includeHiddenPages,
			'permission' => $this->permission,
		];
	}

	/**
	 * Normalize a menu handle to lowercase `[a-z0-9_-]`.
	 */
	public static function normalizeHandle(string $handle): string
	{
		$clean = strtolower(trim($handle));
		$clean = (string) preg_replace('/[^a-z0-9_-]+/', '-', $clean);
		return trim($clean, '-_');
	}

	/**
	 * Return the Entries node blueprint name for this menu (`navigation-nodes` or `navigation-node-{handle}` when custom fields exist).
	 */
	public function nodeBlueprintName(): string
	{
		if ($this->fields !== []) {
			return 'navigation-node-' . str_replace('_', '-', $this->handle);
		}

		return 'navigation-nodes';
	}

	/**
	 * Return whether this menu is defined in a YAML/PHP file on disk.
	 */
	public function isFileBacked(): bool
	{
		return $this->source === 'yaml' || $this->source === 'hybrid';
	}

	/**
	 * Return whether this menu has a database entry in `navigation-menus`.
	 */
	public function isDatabaseBacked(): bool
	{
		return $this->entryId !== '' || $this->source === 'db' || $this->source === 'hybrid';
	}

	/**
	 * Return public-safe menu metadata for unauthenticated public API discovery endpoints.
	 *
	 * @return array{
	 *   handle: string,
	 *   title: string,
	 *   description: string,
	 *   icon: string,
	 *   maxDepth: int,
	 *   customFields: list<string>
	 * }
	 */
	public function toPublicArray(): array
	{
		$publicCustomFields = [];
		foreach ($this->fields as $fieldKey => $spec) {
			if (is_array($spec)) {
				$nestedSettings = is_array($spec['settings'] ?? null) ? $spec['settings'] : [];
				$effective = array_merge($nestedSettings, $spec);
				$fieldType = (string) ($effective['type'] ?? '');
				if (FieldSensitivityPolicy::isSensitiveTypeAndSettings($fieldType, $effective)) {
					continue;
				}
				if (!empty($effective['viewRoles']) || !empty($effective['roles']) || !empty($effective['permission'])) {
					continue;
				}
			}
			$publicCustomFields[] = $fieldKey;
		}

		return [
			'handle' => $this->handle,
			'title' => $this->title,
			'description' => $this->description,
			'icon' => $this->icon,
			'maxDepth' => $this->maxDepth,
			'customFields' => $publicCustomFields,
		];
	}

	/**
	 * @return array<string, mixed>
	 */
	public function toArray(): array
	{
		return [
			'handle' => $this->handle,
			'title' => $this->title,
			'description' => $this->description,
			'icon' => $this->icon,
			'maxDepth' => $this->maxDepth,
			'cacheTtl' => $this->cacheTtl,
			'includeHiddenPages' => $this->includeHiddenPages,
			'permission' => $this->permission,
			'customFields' => array_keys($this->fields),
			'nodeBlueprint' => $this->nodeBlueprintName(),
			'source' => $this->source,
			'entryId' => $this->entryId,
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
