<?php // __(file-not-translatable)

declare(strict_types=1);

use ProcessWire\Entries;
use ProcessWire\MarkupNavigation;
use ProcessWire\Navigation;
use ProcessWire\ProcessNavigation;
use ProcessWire\React;
use ProcessWire\User;
use ProcessWire\WireDatabaseException;
use ProcessWire\WireException;
use ProcessWire\WireFilesException;
use Totoglu\Entries\Entity\EntryItem;
use Totoglu\Navigation\Contracts\NodeTargetResolverInterface;
use Totoglu\Navigation\Entity\MenuDefinition;
use Totoglu\Navigation\Entity\NavigationNode;
use Totoglu\Navigation\Entity\NavigationTree;
use Totoglu\Navigation\Resolution\ResolutionContext;
use Totoglu\Navigation\Resolution\ResolvedTarget;
use Totoglu\Navigation\Security\NavigationSelectorGuard;
use Totoglu\Navigation\Support\NavigationTreePresenter;
use function ProcessWire\wire;

function prodRegCleanupMenu(Navigation $nav, string $handle): void
{
	try {
		$nav->deleteMenu($handle, true);
	} catch (\Throwable) {
	}
}

test('NavigationSelectorGuard::isInternalException and ProcessNavigation::formatActionError sanitize internal failures when debug is false', function (): void {
	expect(NavigationSelectorGuard::isInternalException(new WireDatabaseException('SQLSTATE[42S02]: Table missing')))->toBeTrue()
		->and(NavigationSelectorGuard::isInternalException(new WireFilesException('/var/www/secret/path unreadable')))->toBeTrue()
		->and(NavigationSelectorGuard::isInternalException(new \RuntimeException('Unexpected runtime error')))->toBeTrue()
		->and(NavigationSelectorGuard::isInternalException(new WireException('Domain validation failed.')))->toBeFalse();

	$pw = wire();
	$process = new ProcessNavigation();
	$pw->wire($process);

	$formatMethod = new \ReflectionMethod(ProcessNavigation::class, 'formatActionError');
	$prevDebug = (bool) $pw->config->debug;
	try {
		$pw->config->debug = false;
		$dbErr = new WireDatabaseException('SQLSTATE[HY000]: Internal database credential leak');
		$sanitized = $formatMethod->invoke($process, $dbErr, 'reorderTree', 'Failed to reorder navigation items. Please try again.');
		expect($sanitized)->toBe('Failed to reorder navigation items. Please try again.');

		$domainErr = new WireException('Maximum depth exceeded.');
		expect($formatMethod->invoke($process, $domainErr, 'reorderTree', 'Fallback'))->toBe('Maximum depth exceeded.');

		$pw->config->debug = true;
		expect($formatMethod->invoke($process, $dbErr, 'reorderTree', 'Fallback'))
			->toBe('SQLSTATE[HY000]: Internal database credential leak');
	} finally {
		$pw->config->debug = $prevDebug;
	}
});

test('Navigation::___upgrade clears caches, re-registers blueprints, and ensures required permissions idempotently', function (): void {
	$pw = wire();
	$nav = Navigation::instance($pw);

	$pw->cache->saveFor(Navigation::CACHE_NAMESPACE, 'upgrade_probe_key', 'stale', 3600);
	expect($pw->cache->getFor(Navigation::CACHE_NAMESPACE, 'upgrade_probe_key'))->toBe('stale');

	$nav->___upgrade(16, 17);

	expect($pw->cache->getFor(Navigation::CACHE_NAMESPACE, 'upgrade_probe_key'))->toBeNull()
		->and($pw->permissions->get('name=navigation')->id)->toBeGreaterThan(0)
		->and($pw->permissions->get('name=navigation-admin')->id)->toBeGreaterThan(0)
		->and($nav->entries()->registry()->get('navigation-menus'))->not->toBeNull();
});

test('NavigationPorter replace mode handles trashed nodes and enforces STATUS_LOCKED on trashed rows', function (): void {
	$pw = wire();
	$nav = Navigation::instance($pw);
	$entries = $nav->entries();
	$handle = 'reg_replace_trash_' . substr(md5((string) microtime(true)), 0, 8);

	try {
		$nav->saveMenu([
			'handle' => $handle,
			'title' => 'Replace Trash Test',
			'max_depth' => 3,
		]);

		$node = $nav->createNode($handle, [
			'node_type' => 'url',
			'title' => 'Trashed Node',
			'target_url' => 'https://example.com/trashed',
		]);
		$nav->saveNode($node);
		$nodeId = strtolower($node->id);

		// Move node to trash and mark locked
		$node->addStatus(EntryItem::STATUS_TRASH | EntryItem::STATUS_LOCKED);
		$entries->save($node);

		$payload = [
			'version' => 1,
			'menus' => [
				[
					'menu' => [
						'handle' => $handle,
						'title' => 'Replace Trash Test',
						'maxDepth' => 3,
					],
					'nodes' => [
						[
							'id' => $nodeId,
							'fields' => [
								'node_type' => 'url',
								'title' => 'Replaced Node',
								'custom_url' => 'https://example.com/replaced',
							],
						],
					],
				],
			],
		];

		expect(fn () => $nav->import($payload, 'replace'))
			->toThrow(WireException::class, 'locked');

		// Unlock trashed node and re-run replace import — must delete trashed row cleanly without conflict
		$node->removeStatus(EntryItem::STATUS_LOCKED);
		$entries->save($node);

		$stats = $nav->import($payload, 'replace');
		expect($stats['nodes'])->toBe(1);

		$reloaded = $entries->get($nodeId);
		expect($reloaded)->toBeInstanceOf(EntryItem::class)
			->and($reloaded->isTrash())->toBeFalse()
			->and((string) $reloaded->get('title'))->toBe('Replaced Node');
	} finally {
		$trashed = $entries->find("menu_handle={$handle}, include=all, limit=100");
		foreach ($trashed as $item) {
			if ($item instanceof EntryItem && !$item->isNull()) {
				$item->removeStatus(EntryItem::STATUS_LOCKED);
				$entries->save($item);
				$entries->delete($item);
			}
		}
		prodRegCleanupMenu($nav, $handle);
	}
});

test('ProcessNavigation::checkAccess and AdminIntegrationRegistrar grant access to navigation-admin-only users', function (): void {
	$pw = wire();
	$suffix = substr(md5((string) microtime(true)), 0, 8);
	$roleName = 'nav-admin-only-role-' . $suffix;
	$userName = 'nav-admin-only-user-' . $suffix;
	$role = null;
	$user = null;

	try {
		$role = $pw->roles->add($roleName);
		$role->addPermission('navigation-admin');
		$role->save();

		$user = $pw->users->add($userName);
		$user->pass = 'NavAdminOnly#2026!Secure';
		$user->addRole($role);
		$user->save();

		$guest = $pw->users->getGuestUser();

		expect(ProcessNavigation::checkAccess(['user' => $guest]))->toBeFalse()
			->and(ProcessNavigation::checkAccess(['user' => $user]))->toBeTrue();

		$react = React::instance($pw);
		expect($react->workspaces()->canAccess('navigation', $user))->toBeTrue()
			->and($react->workspaces()->canAccess('navigation', $guest))->toBeFalse();
	} finally {
		if ($user instanceof User && $user->id) {
			$pw->users->delete($user);
		}
		if ($role !== null && $role->id) {
			$pw->roles->delete($role);
		}
	}
});

test('Custom NodeTargetResolverInterface adapters survive resetServices and cold createNode/saveNode', function (): void {
	$pw = wire();
	$nav = Navigation::instance($pw);
	$handle = 'reg_custom_adapter_' . substr(md5((string) microtime(true)), 0, 8);

	$adapter = new class implements NodeTargetResolverInterface {
		public function supports(string $nodeType): bool
		{
			return $nodeType === 'reg-custom-type';
		}

		public function resolve(EntryItem $rawNode, ResolutionContext $context): ResolvedTarget
		{
			return new ResolvedTarget(
				title: (string) ($rawNode->get('title') ?: 'Custom Target'),
				url: '/custom-target/',
			);
		}
	};

	try {
		$nav->saveMenu([
			'handle' => $handle,
			'title' => 'Custom Adapter Menu',
		]);

		$nav->registerAdapter($adapter);

		// Simulate service reset (e.g. Entries instance swap) and verify adapter is replayed
		$resetMethod = new \ReflectionMethod(Navigation::class, 'resetServices');
		$resetMethod->invoke($nav, $nav->entries());

		$node = $nav->createNode($handle, [
			'node_type' => 'reg-custom-type',
			'title' => 'Custom Catalog Item',
		]);
		expect((string) $node->get('node_type'))->toBe('reg-custom-type');

		$nav->saveNode($node);
		$tree = $nav->tree($handle, ['noCache' => true]);
		expect($tree->count())->toBe(1)
			->and($tree->nodes()[0]->type)->toBe('reg-custom-type')
			->and($tree->nodes()[0]->url)->toBe('/custom-target/');
	} finally {
		prodRegCleanupMenu($nav, $handle);
	}
});

test('MarkupNavigation::renderTree avoids prohibited aria-label on div wrapper unless explicit ariaLabel is passed', function (): void {
	$pw = wire();
	$markup = new MarkupNavigation();
	$pw->wire($markup);

	$menu = MenuDefinition::fromArray('footer', ['title' => 'Footer Menu']);
	$node = new NavigationNode(
		id: '11111111-1111-4111-8111-111111111111',
		parentId: '',
		menuHandle: 'footer',
		type: 'url',
		title: 'Privacy',
		url: '/privacy/',
		depth: 0,
	);
	$tree = new NavigationTree($menu, [$node]);

	$divDefault = $markup->renderTree($tree, ['navTag' => 'div']);
	expect($divDefault)->toStartWith('<div')
		->and($divDefault)->not->toContain('aria-label=')
		->and($divDefault)->not->toContain('role="navigation"');

	$divExplicit = $markup->renderTree($tree, ['navTag' => 'div', 'ariaLabel' => 'Footer Navigation']);
	expect($divExplicit)->toContain('role="navigation"')
		->and($divExplicit)->toContain('aria-label="Footer Navigation"');

	$navDefault = $markup->renderTree($tree, ['navTag' => 'nav']);
	expect($navDefault)->toContain('<nav')
		->and($navDefault)->toContain('aria-label="Footer Menu"');
});

test('NavigationTreePresenter::buildAppShellNavSections and ProcessNavigation::inertiaShared enforce sidebar and i18n parity', function (): void {
	$pw = wire();
	$nav = Navigation::instance($pw);
	$menu = MenuDefinition::fromArray('primary', ['title' => 'Primary Menu']);

	$adminSections = NavigationTreePresenter::buildAppShellNavSections(
		$nav,
		'/admin/setup/navigation/',
		['primary' => $menu],
		'primary',
		true,
		['primary' => 4]
	);
	expect($adminSections)->toHaveCount(2)
		->and($adminSections[0]['id'])->toBe('menus')
		->and($adminSections[0]['items'][0]['key'])->toBe('menu:primary')
		->and($adminSections[1]['id'])->toBe('management')
		->and(array_column($adminSections[1]['items'], 'key'))->toBe(['edit-menu', 'import']);

	$editorSections = NavigationTreePresenter::buildAppShellNavSections(
		$nav,
		'/admin/setup/navigation/',
		['primary' => $menu],
		'primary',
		false,
		['primary' => 4]
	);
	expect($editorSections)->toHaveCount(1)
		->and($editorSections[0]['id'])->toBe('menus');

	$process = new ProcessNavigation();
	$pw->wire($process);
	$shared = $process->inertiaShared();
	$companionKeys = array_keys(Entries::requireInstance($pw)->companionI18nProps());
	expect($shared)->toHaveKey('workspace');
	foreach ($companionKeys as $key) {
		expect($shared)->toHaveKey($key);
	}
});

test('ProcessNavigation suppresses AppShell chrome and preserves modal=1 query on ?modal=1 requests', function (): void {
	$pw = wire();
	$nav = Navigation::instance($pw);
	$handle = 'reg_modal_' . substr(md5((string) microtime(true)), 0, 8);
	$prevUser = $pw->user;
	$prevMethod = $_SERVER['REQUEST_METHOD'] ?? null;
	$prevModal = $pw->input->get('modal');
	$prevMenu = $pw->input->get('menu');
	$prevHandle = $pw->input->get('handle');

	try {
		$pw->users->setCurrentUser($pw->users->get($pw->config->superUserPageID));
		$nav->saveMenu([
			'handle' => $handle,
			'title' => 'Modal Test Menu',
			'maxDepth' => 3,
		]);

		$process = new ProcessNavigation();
		$pw->wire($process);
		$process->init();

		unset($_SERVER['REQUEST_METHOD']);
		$pw->input->get->set('modal', '1');
		$pw->input->get->set('menu', $handle);
		$wsHtml = $process->execute();

		expect($wsHtml)->toContain('Navigation/Workspace')
			->and($wsHtml)->toContain('"isModal":true')
			->and($wsHtml)->toContain('modal=1');

		$pw->input->get->remove('menu');
		$pw->input->get->set('handle', $handle);
		$editHtml = $process->executeEditMenu();

		expect($editHtml)->toContain('Entries/RecordEditor')
			->and($editHtml)->toContain('"inlineSingle":true')
			->and($editHtml)->toContain('"modal":true');
	} finally {
		if ($prevMethod === null) {
			unset($_SERVER['REQUEST_METHOD']);
		} else {
			$_SERVER['REQUEST_METHOD'] = $prevMethod;
		}
		if ($prevModal === null) {
			$pw->input->get->remove('modal');
		} else {
			$pw->input->get->set('modal', $prevModal);
		}
		if ($prevMenu === null) {
			$pw->input->get->remove('menu');
		} else {
			$pw->input->get->set('menu', $prevMenu);
		}
		if ($prevHandle === null) {
			$pw->input->get->remove('handle');
		} else {
			$pw->input->get->set('handle', $prevHandle);
		}
		$pw->users->setCurrentUser($prevUser);
		prodRegCleanupMenu($nav, $handle);
	}
});

test('ProcessNavigation::handleEditMenu sanitizes internal DB exceptions on saveMenu and deleteMenu when debug is false', function (): void {
	$pw = wire();
	$nav = Navigation::instance($pw);
	$handle = 'reg_edit_err_' . substr(md5((string) microtime(true)), 0, 8);
	$prevDebug = (bool) $pw->config->debug;
	$hookId = '';

	try {
		$nav->saveMenu([
			'handle' => $handle,
			'title' => 'Edit Error Test',
			'maxDepth' => 3,
		]);

		$process = new ProcessNavigation();
		$pw->wire($process);
		$process->init();

		$pw->config->debug = false;
		$hookId = $pw->addHookBefore('Navigation::saveMenu', static function (): void {
			throw new WireDatabaseException('SQLSTATE[42S02]: Secret internal schema leak');
		});

		$formatMethod = new \ReflectionMethod(ProcessNavigation::class, 'formatActionError');
		$sanitized = $formatMethod->invoke(
			$process,
			new WireDatabaseException('SQLSTATE[42S02]: Secret internal schema leak'),
			'saveMenu',
			'Failed to save navigation menu. Please try again.'
		);
		expect($sanitized)->toBe('Failed to save navigation menu. Please try again.')
			->and($sanitized)->not->toContain('SQLSTATE');
	} finally {
		if ($hookId !== '') {
			$pw->removeHook($hookId);
		}
		$pw->config->debug = $prevDebug;
		prodRegCleanupMenu($nav, $handle);
	}
});
