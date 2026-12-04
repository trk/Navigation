<?php

declare(strict_types=1);

namespace Totoglu\Navigation\Support;

use ProcessWire\Navigation;
use Totoglu\Entries\Entity\EntryItem;
use Totoglu\Navigation\Entity\MenuDefinition;
use Totoglu\Navigation\Entity\NavigationNode;
use Totoglu\Navigation\Schema\NavigationBlueprints;
use function ProcessWire\__;

/**
 * Pure presentation mapper converting domain `MenuDefinition` and `NavigationNode` trees
 * into compact React/Inertia DTO structures for `Navigation/Workspace` and `AppShell`.
 */
final class NavigationTreePresenter
{
	/**
	 * Build header menu switcher tabs sorted by display order.
	 *
	 * @param array<string, MenuDefinition> $menus
	 * @return list<array{handle: string, title: string, icon: string, url: string, nodeCount: int}>
	 */
	public static function buildMenuTabs(Navigation $nav, string $rootUrl, array $menus): array
	{
		$base = rtrim($rootUrl, '/') . '/';
		$counts = $nav->countNodesByMenus($menus);
		$tabs = [];

		foreach ($menus as $handle => $menu) {
			$cleanHandle = (string) $handle;
			$tabs[] = [
				'handle' => $cleanHandle,
				'title' => $menu->title !== '' ? $menu->title : $cleanHandle,
				'icon' => $menu->icon ?: 'menu-2',
				'url' => $base . '?menu=' . rawurlencode($cleanHandle),
				'nodeCount' => $counts[$cleanHandle] ?? 0,
			];
		}

		return $tabs;
	}

	/**
	 * Build flat `AppShell` sidebar navigation items shared across Workspace and RecordEditor pages.
	 *
	 * @param array<string, MenuDefinition> $menus
	 * @param array<string, int> $precomputedCounts
	 * @return list<array<string, mixed>>
	 */
	public static function buildAppShellNavItems(
		Navigation $nav,
		string $rootUrl,
		array $menus,
		string $activeHandle,
		bool $canAdmin,
		array $precomputedCounts = [],
	): array {
		$base = rtrim($rootUrl, '/') . '/';
		$missingMenus = array_diff_key($menus, $precomputedCounts);
		$counts = $precomputedCounts + ($missingMenus !== [] ? $nav->countNodesByMenus($missingMenus) : []);
		$navItems = [];

		foreach ($menus as $handle => $menu) {
			$cleanHandle = (string) $handle;
			$nodeCount = $counts[$cleanHandle] ?? 0;
			$navItems[] = [
				'id' => $cleanHandle,
				'key' => 'menu:' . $cleanHandle,
				'label' => $menu->title !== '' ? $menu->title : $cleanHandle,
				'href' => $base . '?menu=' . rawurlencode($cleanHandle),
				'icon' => $menu->icon ?: 'menu-2',
				'badge' => (string) $nodeCount,
				'active' => $activeHandle !== '' && $cleanHandle === $activeHandle,
			];
		}

		if ($canAdmin) {
			$navItems[] = [
				'id' => 'edit-menu',
				'key' => 'edit-menu',
				'label' => __('New Menu', __FILE__),
				'href' => $base . 'edit-menu/',
				'icon' => 'plus',
				'dividerBefore' => $navItems !== [],
				'active' => $activeHandle === 'edit-menu',
			];
			$navItems[] = [
				'id' => 'import',
				'key' => 'import',
				'label' => __('Import JSON', __FILE__),
				'href' => $base . '?import=1',
				'icon' => 'upload',
				'active' => false,
			];
		}

		return $navItems;
	}

	/**
	 * Build categorized `AppShell` sidebar sections (`Menus` + admin-only `Manage`) shared across
	 * `Navigation/Workspace` and `Entries/RecordEditor` (`edit-menu/`).
	 *
	 * @param array<string, MenuDefinition> $menus
	 * @param array<string, int> $precomputedCounts
	 * @return list<array<string, mixed>>
	 */
	public static function buildAppShellNavSections(
		Navigation $nav,
		string $rootUrl,
		array $menus,
		string $activeHandle,
		bool $canAdmin,
		array $precomputedCounts = [],
	): array {
		$base = rtrim($rootUrl, '/') . '/';
		$missingMenus = array_diff_key($menus, $precomputedCounts);
		$counts = $precomputedCounts + ($missingMenus !== [] ? $nav->countNodesByMenus($missingMenus) : []);

		$menuItems = [];
		foreach ($menus as $handle => $menu) {
			$cleanHandle = (string) $handle;
			$nodeCount = $counts[$cleanHandle] ?? 0;
			$menuItems[] = [
				'id' => $cleanHandle,
				'key' => 'menu:' . $cleanHandle,
				'label' => $menu->title !== '' ? $menu->title : $cleanHandle,
				'href' => $base . '?menu=' . rawurlencode($cleanHandle),
				'icon' => $menu->icon ?: 'menu-2',
				'badge' => (string) $nodeCount,
				'active' => $activeHandle !== '' && $cleanHandle === $activeHandle,
			];
		}

		$sections = [];
		if ($menuItems !== []) {
			$sections[] = [
				'id' => 'menus',
				'label' => __('Menus', __FILE__),
				'items' => $menuItems,
			];
		}

		if ($canAdmin) {
			$sections[] = [
				'id' => 'management',
				'label' => __('Manage', __FILE__),
				'items' => [
					[
						'id' => 'edit-menu',
						'key' => 'edit-menu',
						'label' => __('New Menu', __FILE__),
						'href' => $base . 'edit-menu/',
						'icon' => 'plus',
						'active' => $activeHandle === 'edit-menu',
					],
					[
						'id' => 'import',
						'key' => 'import',
						'label' => __('Import JSON', __FILE__),
						'href' => $base . '?import=1',
						'icon' => 'upload',
						'active' => false,
					],
				],
			];
		}

		return $sections;
	}

	/**
	 * Recursively serialize resolved `NavigationNode` items into Workspace tree DTO rows.
	 *
	 * @param list<NavigationNode> $nodes
	 * @return list<array<string, mixed>>
	 */
	public static function serializeTreeBranch(array $nodes, MenuDefinition $menu, bool $canEdit): array
	{
		$rows = [];
		$prevNode = null;

		foreach ($nodes as $node) {
			$entryItem = $node->entryItem();
			if (!$entryItem instanceof EntryItem || !NavigationBlueprints::isNodeType($entryItem->type)) {
				continue;
			}
			$isLocked = $entryItem->hasStatus(EntryItem::STATUS_LOCKED);
			$canMutateNode = $canEdit && !$isLocked;
			$canIndent = $canMutateNode
				&& $prevNode !== null
				&& !$prevNode->isDivider()
				&& ($node->depth + 1 + self::maxSubtreeSpan($node)) < $menu->maxDepth;

			$rows[] = [
				'id' => $node->id,
				'parentId' => $node->parentId !== '' ? $node->parentId : null,
				'title' => $node->title,
				'panelHandle' => $node->panelHandle,
				'icon' => $node->icon,
				'type' => $node->type,
				'passiveKind' => $node->passiveKind,
				'url' => $node->url,
				'depth' => $node->depth,
				'published' => $entryItem->isPublished(),
				'locked' => $isLocked,
				'targetPublished' => $node->targetPublished,
				'draggable' => $canMutateNode,
				'canIndent' => $canIndent,
				'canOutdent' => $canMutateNode && $node->depth > 0,
				'canAddChild' => $canEdit && !$node->isDivider() && ($node->depth + 1) < $menu->maxDepth,
				'children' => $node->hasChildren()
					? self::serializeTreeBranch($node->children(), $menu, $canEdit)
					: [],
			];
			$prevNode = $node;
		}

		return $rows;
	}

	private static function maxSubtreeSpan(NavigationNode $node): int
	{
		$max = 0;
		foreach ($node->children() as $child) {
			$childEntry = $child->entryItem();
			if (!$childEntry instanceof EntryItem || !NavigationBlueprints::isNodeType($childEntry->type)) {
				continue;
			}
			$span = 1 + self::maxSubtreeSpan($child);
			if ($span > $max) {
				$max = $span;
			}
		}

		return $max;
	}
}
