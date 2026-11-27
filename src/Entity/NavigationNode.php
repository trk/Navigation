<?php

declare(strict_types=1);

namespace Totoglu\Navigation\Entity;

use Totoglu\React\Icon\IconManager;
use Totoglu\Entries\Entity\EntryItem;
use Totoglu\Navigation\Security\NavigationSelectorGuard;

/**
 * Resolved runtime navigation node within a `NavigationTree`.
 */
final class NavigationNode implements \JsonSerializable
{
	/** @var list<NavigationNode> */
	private array $children = [];

	private ?self $parent = null;

	/**
	 * @param list<string> $itemClasses
	 * @param list<string> $linkClasses
	 * @param array<string, string> $attributes
	 * @param array<string, mixed> $customData
	 * @param list<NavigationNode> $children
	 */
	public function __construct(
		public readonly string $id,
		public readonly string $menuHandle,
		public readonly string $parentId,
		public readonly string $type,
		public readonly string $title,
		public readonly string $url,
		public readonly int $depth = 0,
		public readonly int $sort = 0,
		public readonly bool $openNewTab = false,
		public readonly bool $isExternal = false,
		public readonly bool $isPassive = false,
		public readonly string $passiveKind = 'heading',
		public readonly int $pageId = 0,
		public readonly string $entryId = '',
		public readonly string $entryType = '',
		public readonly array $itemClasses = [],
		public readonly array $linkClasses = [],
		public readonly array $attributes = [],
		public readonly array $customData = [],
		public readonly bool $visible = true,
		public readonly bool $targetPublished = true,
		private bool $active = false,
		private bool $activeTrail = false,
		private readonly ?EntryItem $entryItem = null,
		array $children = [],
		public readonly string $icon = '',
		public readonly string $description = '',
		public readonly string $panelHandle = '',
	) {
		foreach ($children as $child) {
			$this->addChild($child);
		}
	}

	public function addChild(self $child): self
	{
		$child->parent = $this;
		$this->children[] = $child;
		return $this;
	}

	/**
	 * @return list<NavigationNode>
	 */
	public function children(): array
	{
		return $this->children;
	}

	public function hasChildren(): bool
	{
		return $this->children !== [];
	}

	public function parent(): ?self
	{
		return $this->parent;
	}

	public function isActive(): bool
	{
		return $this->active;
	}

	public function setActive(bool $active): self
	{
		$this->active = $active;
		if ($active) {
			$this->activeTrail = true;
		}
		return $this;
	}

	public function isActiveTrail(): bool
	{
		return $this->activeTrail;
	}

	public function setActiveTrail(bool $activeTrail): self
	{
		$this->activeTrail = $activeTrail;
		return $this;
	}

	public function isDivider(): bool
	{
		return $this->isPassive && $this->passiveKind === PassiveKind::Divider->value;
	}

	/**
	 * Render a sanitized inline vector `<svg>` for `$this->icon` when available, or `''` if unset/unknown.
	 */
	public function iconSvg(int $size = 16, string $extraClass = ''): string
	{
		if ($this->icon === '') {
			return '';
		}

		$overrides = ['size' => $size];
		if ($extraClass !== '') {
			$overrides['class'] = implode(' ', NavigationSelectorGuard::parseCssClasses($extraClass));
		}

		return IconManager::renderSvgMarkup($this->icon, $overrides);
	}

	/**
	 * Access custom field value exposed in this node's filtered `customData` map.
	 */
	public function getCustom(string $field, mixed $default = null): mixed
	{
		return array_key_exists($field, $this->customData) ? $this->customData[$field] : $default;
	}

	/**
	 * Return the backing `EntryItem` when hydrated from `Entries`.
	 */
	public function entryItem(): ?EntryItem
	{
		return $this->entryItem;
	}

	/**
	 * Return ancestor chain from root down to this node's immediate parent.
	 *
	 * @return list<NavigationNode>
	 */
	public function ancestors(): array
	{
		$chain = [];
		$cursor = $this->parent;
		while ($cursor !== null) {
			array_unshift($chain, $cursor);
			$cursor = $cursor->parent;
		}
		return $chain;
	}

	/**
	 * Reconstruct a `NavigationNode` hierarchy from its `toArray()` representation (used by `WireCache` hydration).
	 *
	 * @param array<string, mixed> $data
	 */
	public static function fromArray(array $data): self
	{
		$children = [];
		if (isset($data['children']) && is_array($data['children'])) {
			foreach ($data['children'] as $childData) {
				if (is_array($childData)) {
					$children[] = self::fromArray($childData);
				}
			}
		}

		$itemClasses = isset($data['itemClasses']) && is_array($data['itemClasses'])
			? array_values(array_map('strval', $data['itemClasses']))
			: [];
		$linkClasses = isset($data['linkClasses']) && is_array($data['linkClasses'])
			? array_values(array_map('strval', $data['linkClasses']))
			: [];
		$attributes = [];
		if (isset($data['attributes']) && is_array($data['attributes'])) {
			foreach ($data['attributes'] as $k => $v) {
				if (is_string($k) && (is_scalar($v) || $v === null)) {
					$attributes[$k] = (string) $v;
				}
			}
		}

		return new self(
			id: (string) ($data['id'] ?? ''),
			menuHandle: (string) ($data['menuHandle'] ?? ''),
			parentId: (string) ($data['parentId'] ?? ''),
			type: (string) ($data['type'] ?? 'page'),
			title: (string) ($data['title'] ?? ''),
			url: (string) ($data['url'] ?? '#'),
			depth: (int) ($data['depth'] ?? 0),
			sort: (int) ($data['sort'] ?? 0),
			openNewTab: (bool) ($data['openNewTab'] ?? false),
			isExternal: (bool) ($data['isExternal'] ?? false),
			isPassive: (bool) ($data['isPassive'] ?? false),
			passiveKind: (string) ($data['passiveKind'] ?? 'heading'),
			pageId: (int) ($data['pageId'] ?? 0),
			entryId: (string) ($data['entryId'] ?? ''),
			entryType: (string) ($data['entryType'] ?? ''),
			itemClasses: $itemClasses,
			linkClasses: $linkClasses,
			attributes: $attributes,
			customData: isset($data['customData']) && is_array($data['customData']) ? $data['customData'] : [],
			visible: (bool) ($data['visible'] ?? true),
			targetPublished: (bool) ($data['targetPublished'] ?? true),
			active: false,
			activeTrail: false,
			entryItem: null,
			children: $children,
			icon: NavigationSelectorGuard::sanitizeIconName($data['icon'] ?? ''),
			description: is_scalar($data['description'] ?? null) ? trim((string) $data['description']) : '',
			panelHandle: NavigationSelectorGuard::sanitizePanelHandle($data['panelHandle'] ?? ''),
		);
	}

	/**
	 * @return array<string, mixed>
	 */
	public function toArray(): array
	{
		return [
			'id' => $this->id,
			'menuHandle' => $this->menuHandle,
			'parentId' => $this->parentId,
			'type' => $this->type,
			'title' => $this->title,
			'description' => $this->description,
			'panelHandle' => $this->panelHandle,
			'icon' => $this->icon,
			'url' => $this->url,
			'depth' => $this->depth,
			'sort' => $this->sort,
			'openNewTab' => $this->openNewTab,
			'isExternal' => $this->isExternal,
			'isPassive' => $this->isPassive,
			'passiveKind' => $this->passiveKind,
			'pageId' => $this->pageId,
			'entryId' => $this->entryId,
			'entryType' => $this->entryType,
			'visible' => $this->visible,
			'targetPublished' => $this->targetPublished,
			'isActive' => $this->active,
			'isActiveTrail' => $this->activeTrail,
			'hasChildren' => $this->hasChildren(),
			'itemClasses' => $this->itemClasses,
			'linkClasses' => $this->linkClasses,
			'attributes' => $this->attributes,
			'customData' => $this->customData,
			'children' => array_map(static fn (self $child): array => $child->toArray(), $this->children),
		];
	}

	/**
	 * Serialize this visible node and recursively filter out any invisible (`!$child->visible`) descendants.
	 *
	 * @return array<string, mixed>|null
	 */
	public function toPublicArray(): ?array
	{
		if (!$this->visible) {
			return null;
		}

		$publicChildren = [];
		foreach ($this->children as $child) {
			$childData = $child->toPublicArray();
			if ($childData !== null) {
				$publicChildren[] = $childData;
			}
		}

		$data = $this->toArray();
		$data['hasChildren'] = $publicChildren !== [];
		$data['children'] = $publicChildren;

		return $data;
	}

	/**
	 * @return array<string, mixed>
	 */
	public function jsonSerialize(): array
	{
		return $this->toArray();
	}
}
