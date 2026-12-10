<?php

declare(strict_types=1);

namespace Totoglu\Navigation\Support;

use ProcessWire\Navigation;
use ProcessWire\React;
use ProcessWire\User;
use ProcessWire\Wire;
use Totoglu\Navigation\Entity\MenuDefinition;
use Totoglu\React\Workspace\CommandSearchRegistry;

/**
 * Coordinates lazy registration of `Navigation`'s React Workspace, Overview dashboard widget,
 * Command Palette search provider, and admin URL resolution without adding cold-boot overhead.
 */
final class AdminIntegrationRegistrar extends Wire
{
	public function __construct(
		private readonly Navigation $navigation,
	) {
		parent::__construct();
		if (!$this->wire()) {
			$this->navigation->wire($this);
		}
	}

	/**
	 * Register deferred Workspace, Widget, and Command Search callbacks owned by `$navigation`.
	 */
	public function registerDeferredIntegrations(): void
	{
		React::deferModuleRegistration(
			$this->navigation,
			function (React $workspace): void {
				$workspace->registerWorkspace([
					'id' => 'navigation',
					'title' => $this->_('Navigation'),
					'description' => $this->_('Build and organize site menus, hierarchical navigation links, and custom menu items.'),
					'icon' => 'sitemap',
					'process' => 'ProcessNavigation',
					'component' => 'Navigation/Workspace',
					'scripts' => $this->navigation->getModuleScriptAssets(),
					'styles' => $this->navigation->getModuleStyleAssets(),
					'category' => $this->_('Content'),
					'order' => 20,
					'accessCallback' => static fn (User $user): bool => $user->id > 0
						&& !$user->isGuest()
						&& ($user->isSuperuser() || $user->hasPermission('navigation') || $user->hasPermission('navigation-admin')),
					'statsCallback' => function (?User $user = null): array {
						$menus = $this->navigation->manageableMenus($user);
						$counts = $this->navigation->countNodesByMenus($menus);
						$totalItems = array_sum($counts);

						return [
							['label' => $this->_('Menus'), 'value' => (string) count($menus)],
							['label' => $this->_('Items'), 'value' => (string) $totalItems],
						];
					},
				]);
			},
			function (React $workspace): void {
				$workspace->registerWidget([
					'id' => 'navigation-overview',
					'workspaceId' => 'navigation',
					'title' => $this->_('Navigation Menus'),
					'subtitle' => $this->_('Site menus and hierarchical navigation links'),
					'icon' => 'sitemap',
					'size' => 'md',
					'order' => 20,
					'accessCallback' => static fn (User $user): bool => $user->id > 0
						&& !$user->isGuest()
						&& ($user->isSuperuser() || $user->hasPermission('navigation') || $user->hasPermission('navigation-admin')),
					'dataCallback' => function (?User $user = null) use ($workspace): array {
						$menus = $this->navigation->manageableMenus($user);
						$counts = $this->navigation->countNodesByMenus($menus);
						$baseUrl = rtrim($workspace->workspaces()->resolveUrl('navigation'), '/') . '/';
						$totalItems = 0;
						$items = [];

						foreach ($menus as $handle => $menu) {
							$count = $counts[(string) $handle] ?? 0;
							$totalItems += $count;
							if (count($items) < 5) {
								$items[] = [
									'id' => 'menu-' . $handle,
									'title' => $menu->title,
									'subtitle' => $menu->description !== '' ? $menu->description : sprintf($this->_('Menu handle: %s'), $handle),
									'badge' => sprintf($this->_('%d links'), $count),
									'badgeVariant' => 'secondary',
									'icon' => $menu->icon ?: 'menu-2',
									'href' => $baseUrl . '?menu=' . rawurlencode((string) $handle),
								];
							}
						}

						$actions = [
							['label' => $this->_('Manage Menus'), 'href' => $baseUrl, 'icon' => 'sitemap', 'variant' => 'primary'],
						];
						if ($this->navigation->canAdminister($user) && !(bool) $this->wire()->config->demo) {
							$actions[] = ['label' => $this->_('New Menu'), 'href' => $baseUrl . 'edit-menu/', 'icon' => 'plus', 'variant' => 'outline'];
						}

						return [
							'metrics' => [
								['label' => $this->_('Menus'), 'value' => (string) count($menus), 'tone' => 'primary'],
								['label' => $this->_('Total Links'), 'value' => (string) $totalItems],
							],
							'items' => $items,
							'actions' => $actions,
							'emptyText' => $this->_('No navigation menus have been created yet.'),
						];
					},
				]);
			}
		);

		React::deferCommandSearchRegistration(
			$this->navigation,
			function (CommandSearchRegistry $registry, React $react): void {
				$registry->register(
					'navigation',
					fn (string $query, User $user, int $limit): array => $this->searchCommandPaletteRecords($query, $user, $limit, $react),
					[
						'label' => $this->_('Navigation'),
						'permission' => '',
						'order' => 20,
					]
				);
			}
		);
	}

	/**
	 * Search accessible Navigation Menus (merged DB + YAML) for Command Palette 2.0.
	 *
	 * @return list<array<string, mixed>>
	 */
	private function searchCommandPaletteRecords(string $query, User $user, int $limit, React $react): array
	{
		if (
			!$user->isLoggedin()
			|| $user->isGuest()
			|| (!$user->isSuperuser() && !$user->hasPermission('navigation') && !$user->hasPermission('navigation-admin'))
		) {
			return [];
		}

		$trimmed = trim($query);
		if ($trimmed === '') {
			return [];
		}

		$cap = min(5, max(1, $limit));
		$baseUrl = $this->resolveAdminBaseUrl($react);
		$groupLabel = $this->_('Navigation');
		$items = [];

		foreach ($this->navigation->manageableMenus($user) as $handle => $menuDef) {
			$cleanHandle = MenuDefinition::normalizeHandle((string) $handle);
			if ($cleanHandle === '') {
				continue;
			}
			if (
				stripos($menuDef->title, $trimmed) === false
				&& stripos($cleanHandle, $trimmed) === false
				&& stripos($menuDef->description, $trimmed) === false
			) {
				continue;
			}

			$items[] = [
				'id' => 'nav-menu-' . $cleanHandle,
				'label' => $menuDef->title !== '' ? $menuDef->title : $cleanHandle,
				'subtitle' => $cleanHandle,
				'badge' => $this->_('Menu'),
				'group' => $groupLabel,
				'icon' => 'sitemap',
				'href' => $baseUrl . '?menu=' . rawurlencode($cleanHandle),
				'isInertia' => true,
			];
			if (count($items) >= $cap) {
				break;
			}
		}

		return $items;
	}

	private function resolveAdminBaseUrl(React $react): string
	{
		$wire = $this->wire();
		$procId = (int) $wire->modules->getModuleID('ProcessNavigation');
		if ($procId > 0) {
			$adminPage = $wire->pages->get("template=admin, process={$procId}, include=all");
			if ($adminPage->id > 0 && trim((string) $adminPage->url) !== '') {
				return rtrim((string) $adminPage->url, '/') . '/';
			}
		}

		$resolved = trim($react->workspaces()->resolveUrl('navigation'));
		if ($resolved !== '') {
			return rtrim($resolved, '/') . '/';
		}

		return rtrim((string) $wire->config->urls->admin, '/') . '/setup/navigation/';
	}
}
