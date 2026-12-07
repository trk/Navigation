<?php // __(file-not-translatable)

declare(strict_types=1);

use ProcessWire\Navigation;
use function ProcessWire\bootNavigationForTesting;
use function ProcessWire\wire;

require_once dirname(__DIR__) . '/bootstrap.php';

beforeEach(function (): void {
	bootNavigationForTesting();
	/** @var Navigation $nav */
	$nav = wire('navigation');
	$nav->deleteMenu('admin_test', true);
});

afterEach(function (): void {
	/** @var Navigation $nav */
	$nav = wire('navigation');
	$nav->deleteMenu('admin_test', true);
});

test('ProcessNavigation workspace renders Inertia props and executes tree actions, drawer save, and flat reorderTree', function (): void {
	$wire = wire();
	/** @var Navigation $nav */
	$nav = wire('navigation');
	$input = $wire->input;
	$session = $wire->session;

	$nav->saveMenu([
		'handle' => 'admin_test',
		'title' => 'Admin Test Menu',
		'maxDepth' => 3,
	]);

	$root1 = $nav->createNode('admin_test', [
		'title' => 'First Node',
		'node_type' => 'url',
		'custom_url' => '/first/',
	]);
	$nav->saveNode($root1);

	$root2 = $nav->createNode('admin_test', [
		'title' => 'Second Node',
		'node_type' => 'passive',
		'passive_kind' => 'heading',
	]);
	$nav->saveNode($root2);

	$process = new \ProcessWire\ProcessNavigation();
	$wire->wire($process);
	$process->init();

	$readProps = static function () use ($wire): array {
		$inertia = $wire->modules->get('Inertia');
		$pageObj = is_object($inertia) && method_exists($inertia, 'getActiveResponse')
			? ($inertia->getActiveResponse()?->toPageObject() ?? null)
			: null;
		return is_array($pageObj) ? ($pageObj['props'] ?? []) : [];
	};

	$prevMethod = $_SERVER['REQUEST_METHOD'] ?? null;
	$dispatchPost = static function (string $action, array $extra = []) use ($process, $input, $session, $readProps): array {
		$csrfName = (string) $session->CSRF->getTokenName();
		$csrfVal = (string) $session->CSRF->getTokenValue();
		$input->post->removeAll();
		$_POST = [$csrfName => $csrfVal];
		$_SERVER['REQUEST_METHOD'] = 'POST';
		$input->post->set($csrfName, $csrfVal);
		$input->post->set('menu', 'admin_test');
		$input->post->set('nav_action', $action);
		foreach ($extra as $k => $v) {
			$input->post->set((string) $k, $v);
		}
		$process->execute();
		return $readProps();
	};

	try {
		unset($_SERVER['REQUEST_METHOD']);
		$input->get->set('menu', 'admin_test');
		$html = $process->execute();
		$props = $readProps();

		expect($props['nodes'][1]['passiveKind'] ?? null)->toBe('heading')
			->and($html)->toContain('Navigation/Workspace')
			->and($html)->toContain('First Node')
			->and($html)->toContain('Second Node')
			->and($html)->not->toContain('nav-node-row')
			->and($html)->not->toContain('nav-workspace-root')
			->and($html)->not->toContain('uk-button');

		// Indent & outdent actions
		$indentProps = $dispatchPost('indent:' . $root2->id);
		$reloaded2 = $nav->entries()->get($root2->id);
		expect((string) $reloaded2?->get('parent_node_id'))->toBe($root1->id)
			->and((int) $reloaded2?->get('node_depth'))->toBe(1)
			->and($indentProps['flashMessage'] ?? '')->toBe('Navigation item indented.');

		$outdentProps = $dispatchPost('outdent:' . $root2->id);
		$reloaded2Outdent = $nav->entries()->get($root2->id);
		expect((string) $reloaded2Outdent?->get('parent_node_id'))->toBe('')
			->and((int) $reloaded2Outdent?->get('node_depth'))->toBe(0)
			->and($outdentProps['flashMessage'] ?? '')->toBe('Navigation item moved out one level.');

		// Toggle publish/unpublish
		$hideProps = $dispatchPost('toggleNode:' . $root2->id);
		expect($nav->entries()->get($root2->id)?->isPublished())->toBeFalse()
			->and($hideProps['flashMessage'] ?? '')->toBe('Navigation item hidden from frontend menus.');

		$showProps = $dispatchPost('toggleNode:' . $root2->id);
		expect($nav->entries()->get($root2->id)?->isPublished())->toBeTrue()
			->and($showProps['flashMessage'] ?? '')->toBe('Navigation item published.');

		// Sibling moveUp & moveDown
		$dispatchPost('moveUp:' . $root2->id);
		expect($nav->tree('admin_test')->nodes()[0]->id)->toBe($root2->id);

		$dispatchPost('moveDown:' . $root2->id);
		expect($nav->tree('admin_test')->nodes()[0]->id)->toBe($root1->id);

		// Create via saveDrawerNode
		$saveProps = $dispatchPost('saveDrawerNode', [
			'nav_node_id' => '',
			'parent_node_id' => '',
			'node_type' => 'link',
			'title' => 'Third Node',
			'target_link_present' => '1',
			'target_link' => json_encode(['type' => 'url', 'url' => '/third/'], JSON_THROW_ON_ERROR),
		]);
		expect($saveProps['flashMessage'] ?? '')->toBe('Saved navigation item.')
			->and($nav->tree('admin_test')->count())->toBe(3);

		// Entry link via saveDrawerNode
		$entrySaveProps = $dispatchPost('saveDrawerNode', [
			'nav_node_id' => '',
			'parent_node_id' => '',
			'node_type' => 'link',
			'title' => 'Featured Yacht',
			'target_link_present' => '1',
			'target_link' => json_encode([
				'type' => 'entry',
				'resourceType' => 'yachts',
				'resourceId' => 'aegean-star',
			], JSON_THROW_ON_ERROR),
		]);
		expect($entrySaveProps['flashError'] ?? '')->toBe('')
			->and($entrySaveProps['flashMessage'] ?? '')->toBe('Saved navigation item.');
		$entryNode = $nav->entries()->findOne('type=navigation-nodes, menu_handle=admin_test, title="Featured Yacht", include=all');
		expect($entryNode)->not->toBeNull()
			->and((string) $entryNode->get('target_entry_type'))->toBe('yachts')
			->and((string) $entryNode->get('target_entry_id'))->toBe('aegean-star');

		// Flat reorderTree payload
		$dispatchPost('reorderTree', [
			'nav_tree_order_json' => json_encode([
				['id' => $root2->id, 'parent_id' => '', 'sort' => 0],
				['id' => $root1->id, 'parent_id' => $root2->id, 'sort' => 0],
			], JSON_THROW_ON_ERROR),
		]);
		expect($nav->entries()->get($root1->id)?->get('parent_node_id'))->toBe($root2->id);

		// Duplicate & delete
		$dupProps = $dispatchPost('duplicateNode:' . $root1->id);
		expect($dupProps['flashMessage'] ?? '')->toContain('Duplicated navigation item');

		$delProps = $dispatchPost('deleteNode:' . $root2->id);
		expect($delProps['flashMessage'] ?? '')->toContain('Deleted');

		// Cross-menu IDOR protection rejects nodes belonging to another menu
		$nav->saveMenu(['handle' => 'other_menu', 'title' => 'Other Menu']);
		$otherNode = $nav->createNode('other_menu', ['title' => 'Foreign Node', 'node_type' => 'url', 'custom_url' => '/foreign/']);
		$nav->saveNode($otherNode);

		$idorDelProps = $dispatchPost('deleteNode:' . $otherNode->id);
		expect($idorDelProps['flashError'] ?? '')->toContain('not found in this menu')
			->and($nav->entries()->get($otherNode->id))->not->toBeNull();

		$idorEditProps = $dispatchPost('openEditNode:' . $otherNode->id);
		expect($idorEditProps['flashError'] ?? '')->toContain('not found in this menu')
			->and($idorEditProps['nodeDrawer'] ?? null)->toBeNull();

		// Unknown nav_action safely no-ops without mutating
		$unknownProps = $dispatchPost('unknownVerb:' . $root1->id);
		expect($unknownProps['flashError'] ?? '')->toBe('');

		// queryRefresh and clearMenuCache actions
		$refreshProps = $dispatchPost('queryRefresh');
		expect($refreshProps['flashMessage'] ?? '')->toContain('refreshed');

		$cacheProps = $dispatchPost('clearMenuCache');
		expect($cacheProps['flashMessage'] ?? '')->toContain('Cleared cache');
	} finally {
		$input->get->remove('menu');
		$input->post->removeAll();
		$_POST = [];
		if ($prevMethod === null) {
			unset($_SERVER['REQUEST_METHOD']);
		} else {
			$_SERVER['REQUEST_METHOD'] = $prevMethod;
		}
		$nav->deleteMenu('other_menu', true);
	}
});

test('ProcessNavigation renders Workspace, ?import=1 Dialog, and Entries/RecordEditor for /edit-menu/', function (): void {
	/** @var Navigation $nav */
	$nav = wire('navigation');
	$nav->saveMenu([
		'handle' => 'admin_test',
		'title' => 'Admin Test Menu',
		'maxDepth' => 3,
	]);

	$process = new \ProcessWire\ProcessNavigation();
	wire($process);
	$process->init();

	$input = wire('input');
	$prevMethod = $_SERVER['REQUEST_METHOD'] ?? null;
	unset($_SERVER['REQUEST_METHOD']);

	try {
		$input->get->set('menu', 'admin_test');
		$workspaceHtml = $process->execute();

		expect($workspaceHtml)->toContain('Navigation/Workspace')
			->and($workspaceHtml)->toContain('?menu=admin_test')
			->and($workspaceHtml)->toContain('Navigation')
			->and($workspaceHtml)->toContain('Admin Test Menu')
			->and($workspaceHtml)->not->toContain('Navigation/Editor');

		// ?import=1 opens Import Dialog inside Navigation/Workspace
		$input->get->set('import', '1');
		$importWsHtml = $process->execute();
		$input->get->remove('import');
		expect($importWsHtml)->toContain('Navigation/Workspace')
			->and($importWsHtml)->toContain('"initialImportOpen":true')
			->and($importWsHtml)->toContain('Import Navigation JSON');

		// Missing ?handle= on executeEditMenu throws WirePermissionException
		$input->get->remove('menu');
		$input->get->set('handle', 'missing_nonexistent_menu');
		expect(fn () => $process->executeEditMenu())->toThrow(\ProcessWire\WirePermissionException::class);
		$input->get->remove('handle');

		// Invalid ?id= on executeEditMenu throws WirePermissionException
		$input->get->set('id', 'not-a-valid-uuid');
		expect(fn () => $process->executeEditMenu())->toThrow(\ProcessWire\WirePermissionException::class);
		$input->get->remove('id');

		// executeEditMenu renders Entries/RecordEditor via DualSourceRecordEditor
		$input->get->set('handle', 'admin_test');
		$editMenuHtml = $process->executeEditMenu();
		$inertia = wire('modules')->get('Inertia');
		$menuPageObj = is_object($inertia) && method_exists($inertia, 'getActiveResponse')
			? ($inertia->getActiveResponse()?->toPageObject() ?? null)
			: null;
		expect($editMenuHtml)->toContain('Entries/RecordEditor')
			->and($editMenuHtml)->toContain('Admin Test Menu')
			->and($menuPageObj['component'] ?? null)->toBe('Entries/RecordEditor')
			->and($menuPageObj['props']['workspace']['navItems'] ?? null)->toBeArray()->not->toBeEmpty()
			->and($editMenuHtml)->not->toContain('<form id="ProcessNavigationMenuForm"');
	} finally {
		$input->get->remove('menu');
		$input->get->remove('import');
		$input->get->remove('handle');
		$input->get->remove('id');
		if ($prevMethod === null) {
			unset($_SERVER['REQUEST_METHOD']);
		} else {
			$_SERVER['REQUEST_METHOD'] = $prevMethod;
		}
	}
});

test('ProcessNavigation gates routes by permission and blocks mutating actions in demo mode while keeping queryRefresh read-only', function (): void {
	/** @var Navigation $nav */
	$nav = wire('navigation');
	$nav->saveMenu([
		'handle' => 'admin_test',
		'title' => 'Admin Test Menu',
		'maxDepth' => 3,
		'cacheTtl' => 3600,
	]);

	$root1 = $nav->createNode('admin_test', [
		'title' => 'First Secret Node',
		'node_type' => 'url',
		'custom_url' => '/first/',
	]);
	$nav->saveNode($root1);

	$root2 = $nav->createNode('admin_test', [
		'title' => 'Second Secret Node',
		'node_type' => 'url',
		'custom_url' => '/second/',
	]);
	$nav->saveNode($root2);

	$process = new \ProcessWire\ProcessNavigation();
	wire($process);
	$process->init();

	$config = wire('config');
	$input = wire('input');
	$session = wire('session');
	$cache = wire('cache');
	$originalDemo = (bool) $config->demo;
	$prevMethod = $_SERVER['REQUEST_METHOD'] ?? null;

	$readProps = static function (): array {
		$inertia = wire('modules')->get('Inertia');
		$pageObj = is_object($inertia) && method_exists($inertia, 'getActiveResponse')
			? ($inertia->getActiveResponse()?->toPageObject() ?? null)
			: null;
		return is_array($pageObj) ? ($pageObj['props'] ?? []) : [];
	};

	try {
		// 1. Demo mode blocks mutating actions (indent:{id}, deleteNode:{id}, clearMenuCache, importJson)
		$nav->tree('admin_test');
		expect($cache->getFor(Navigation::CACHE_NAMESPACE, 'admin_test:*'))->not->toBeEmpty();

		$config->demo = true;
		$csrfName = (string) $session->CSRF->getTokenName();
		$csrfVal = (string) $session->CSRF->getTokenValue();
		$_SERVER['REQUEST_METHOD'] = 'POST';
		$_POST = [$csrfName => $csrfVal];
		$input->get->set('menu', 'admin_test');
		$input->post->set($csrfName, $csrfVal);
		$input->post->set('menu', 'admin_test');
		$input->post->set('nav_action', 'indent:' . $root2->id);
		$process->execute();
		$indentProps = $readProps();

		expect($indentProps['flashError'] ?? '')->toContain('demo mode')
			->and((string) $nav->entries()->get($root2->id)?->get('parent_node_id'))->toBe('');

		$_SERVER['REQUEST_METHOD'] = 'POST';
		$_POST = [$csrfName => $csrfVal];
		$input->post->set($csrfName, $csrfVal);
		$input->post->set('menu', 'admin_test');
		$input->post->set('nav_action', 'deleteNode:' . $root2->id);
		$process->execute();
		expect($readProps()['flashError'] ?? '')->toContain('demo mode')
			->and($nav->entries()->get($root2->id))->not->toBeNull();

		// queryRefresh remains available read-only and does NOT clear persistent L2 WireCache
		$_SERVER['REQUEST_METHOD'] = 'POST';
		$_POST = [$csrfName => $csrfVal];
		$input->post->set($csrfName, $csrfVal);
		$input->post->set('menu', 'admin_test');
		$input->post->set('nav_action', 'queryRefresh');
		$process->execute();
		expect($readProps()['flashMessage'] ?? '')->toContain('refreshed')
			->and($cache->getFor(Navigation::CACHE_NAMESPACE, 'admin_test:*'))->not->toBeEmpty();
	} finally {
		$config->demo = $originalDemo;
		$input->get->remove('menu');
		$input->post->removeAll();
		$_POST = [];
		if ($prevMethod === null) {
			unset($_SERVER['REQUEST_METHOD']);
		} else {
			$_SERVER['REQUEST_METHOD'] = $prevMethod;
		}
	}

	// 2. Switch to guest user (no navigation permission) and verify ProcessNavigation endpoints reject access
	$users = wire('users');
	$originalUser = wire('user');
	$guest = $users->get('guest');

	try {
		$users->setCurrentUser($guest);

		$guestProcess = new \ProcessWire\ProcessNavigation();
		wire($guestProcess);
		$guestProcess->init();
		expect(fn () => $guestProcess->execute())->toThrow(\ProcessWire\WirePermissionException::class)
			->and(fn () => $guestProcess->executeEditMenu())->toThrow(\ProcessWire\WirePermissionException::class)
			->and(fn () => $guestProcess->executeExport())->toThrow(\ProcessWire\WirePermissionException::class)
			->and(fn () => $guestProcess->executeNavJSON(['getArray' => true]))->toThrow(\ProcessWire\WirePermissionException::class);
	} finally {
		if ($originalUser) {
			$users->setCurrentUser($originalUser);
		}
	}

	// 3. ProcessNavigation exposes Navigation + Entries island scripts and styles (never ProcessEntries.js)
	$navScripts = implode(' ', $process->getModuleScriptAssets());
	$navStyles = implode(' ', $process->getModuleStyleAssets());
	expect($navScripts)
		->toContain('ProcessNavigation.js')
		->toContain('InputfieldEntriesBlocks.js')
		->toContain('InputfieldEntries.js')
		->not->toContain('ProcessEntries.js')
		->and($navStyles)->toContain('dist/Navigation.css')
		->and($navStyles)->toContain('Entries.css');

	$baseScripts = implode(' ', $process->getModuleScriptAssets(false));
	$baseStyles = implode(' ', $process->getModuleStyleAssets(false));
	expect($baseScripts)
		->toContain('ProcessNavigation.js')
		->not->toContain('InputfieldEntries')
		->not->toContain('ProcessEntries.js')
		->and($baseStyles)->toContain('dist/Navigation.css')
		->and($baseStyles)->not->toContain('Entries.css');
});

test('ProcessNavigation enforces demo mode, IDOR target guards, YAML menu settings round-trip, and menu-level RBAC filtering', function (): void {
	/** @var Navigation $nav */
	$nav = wire('navigation');
	$config = wire('config');
	$input = wire('input');
	$users = wire('users');
	$roles = wire('roles');
	$permissions = wire('permissions');

	// Verify newly added i18n keys exist in ProcessNavigation::translations()
	$process = new \ProcessWire\ProcessNavigation();
	wire($process);
	$process->init();
	$catalog = $process->translations();
	expect($catalog['drawer'])->toHaveKeys(['addTitle', 'editTitle', 'subtitle'])
		->and($catalog['actions'])->toHaveKeys(['addLink', 'addPageChildren', 'addHeading', 'addDivider', 'addText'])
		->and($catalog['tree'])->toHaveKeys(['typePage', 'typeUrl', 'typeEntry', 'typeChildren', 'typeHeading', 'typeDivider', 'typeText'])
		->and($catalog['editor'])->toHaveKeys(['loadJsonFile', 'loadJsonDescription']);

	// 1. YAML menu settings seeding & round-trip in executeEditMenu()
	$tempDir = sys_get_temp_dir() . '/nav_yaml_edit_' . uniqid();
	mkdir($tempDir, 0777, true);
	file_put_contents($tempDir . '/yaml_roundtrip.yaml', <<<YAML
title: YAML Roundtrip Menu
maxDepth: 5
cacheTtl: 120
includeHiddenPages: true
icon: compass
YAML);
	$nav->addPath($tempDir);

	$prevRequestMethod = $_SERVER['REQUEST_METHOD'] ?? null;
	$originalDemo = (bool) $config->demo;
	$originalUser = wire('user');
	$editorUser = null;
	$editorRole = null;
	$vipPerm = null;

	$session = wire('session');
	$tokenName = $session->CSRF->getTokenName();
	$tokenValue = $session->CSRF->getTokenValue();
	$beginPost = static function () use ($input, $tokenName, $tokenValue): void {
		$_SERVER['REQUEST_METHOD'] = 'POST';
		$_POST[$tokenName] = $tokenValue;
		$input->post->set($tokenName, $tokenValue);
	};

	$redirectedTo = '';
	$redirectHookId = $session->addHookBefore('redirect', function (\ProcessWire\HookEvent $event) use (&$redirectedTo): void {
		$redirectedTo = (string) $event->arguments(0);
		$event->replace = true;
	});

	try {
		unset($_SERVER['REQUEST_METHOD']);
		$input->get->set('handle', 'yaml_roundtrip');
		$editYamlHtml = $process->executeEditMenu();
		expect($editYamlHtml)->toContain('120')
			->and($editYamlHtml)->toContain('compass');

		// Saving YAML menu via executeEditMenu() preserves YAML settings (maxDepth, cacheTtl, includeHiddenPages)
		$beginPost();
		$input->get->set('handle', 'yaml_roundtrip');
		$input->post->set('submit_save_menu', '1');
		$input->post->set('handle', 'yaml_roundtrip');
		$input->post->set('title', 'YAML Roundtrip Edited');
		$input->post->set('max_depth', '5');
		$input->post->set('cache_ttl', '120');
		$input->post->set('include_hidden_pages', '1');
		$input->post->set('icon', 'compass');
		$process->executeEditMenu();
		$savedHybrid = $nav->menu('yaml_roundtrip');
		expect($redirectedTo)->toContain('edit-menu/?id=')
			->and($savedHybrid)->not->toBeNull()
			->and($savedHybrid?->title)->toBe('YAML Roundtrip Edited')
			->and($savedHybrid?->maxDepth)->toBe(5)
			->and($savedHybrid?->cacheTtl)->toBe(120)
			->and($savedHybrid?->includeHiddenPages)->toBeTrue();
		$input->post->remove('submit_save_menu');
		$input->post->remove('max_depth');
		$input->post->remove('cache_ttl');
		$input->post->remove('include_hidden_pages');
		$input->post->remove('icon');
		$input->get->remove('handle');
		$nav->deleteMenu('yaml_roundtrip', false);

		$readInertiaProps = static function (): array {
			$inertia = wire('modules')->get('Inertia');
			$prop = is_object($inertia) && method_exists($inertia, 'getActiveResponse')
				? ($inertia->getActiveResponse()?->toPageObject() ?? null)
				: null;
			return is_array($prop) ? ($prop['props'] ?? []) : [];
		};

		// 2. Demo mode blocks POST mutations in Workspace drawer, executeEditMenu, and Workspace importJson
		$nav->saveMenu([
			'handle' => 'admin_test',
			'title' => 'Admin Test Menu',
			'maxDepth' => 3,
		]);
		$existingNode = $nav->createNode('admin_test', [
			'node_type' => 'url',
			'title' => 'Protected Demo Node',
			'custom_url' => '/protected/',
		]);
		$nav->saveNode($existingNode);

		$config->demo = true;
		wire()->errors(['clear' => true]);

		// Demo mode on Workspace saveDrawerNode (delete attempt)
		$beginPost();
		$input->get->set('menu', 'admin_test');
		$input->post->set('nav_action', 'saveDrawerNode');
		$input->post->set('nav_node_id', $existingNode->id);
		$input->post->set('_entries_delete_confirm', '1');
		$process->execute();
		$demoDeleteProps = $readInertiaProps();
		expect($nav->entries()->get($existingNode->id))->not->toBeNull()
			->and((string) ($demoDeleteProps['flashError'] ?? ''))->toContain('demo mode');
		$input->post->remove('_entries_delete_confirm');

		// Demo mode on Workspace saveDrawerNode (save attempt)
		$beginPost();
		$input->post->set('nav_action', 'saveDrawerNode');
		$input->post->set('nav_node_id', $existingNode->id);
		$input->post->set('node_type', 'url');
		$input->post->set('title', 'Mutated In Demo');
		$input->post->set('custom_url', '/mutated/');
		$process->execute();
		$demoSaveProps = $readInertiaProps();
		expect((string) $nav->entries()->get($existingNode->id)?->get('title'))->toBe('Protected Demo Node')
			->and((string) ($demoSaveProps['flashError'] ?? ''))->toContain('demo mode');
		$input->post->remove('nav_action');
		$input->post->remove('nav_node_id');
		$input->post->remove('custom_url');
		$input->post->remove('node_type');
		$input->post->remove('title');

		// Demo mode on executeEditMenu (save attempt)
		$beginPost();
		$input->get->remove('menu');
		$input->get->set('handle', 'admin_test');
		$input->post->set('submit_save_menu', '1');
		$input->post->set('handle', 'admin_test');
		$input->post->set('title', 'Mutated Menu Title');
		$demoMenuSaveHtml = $process->executeEditMenu();
		$demoMenuErrors = implode(' ', wire()->errors('array'));
		expect($nav->menu('admin_test')?->title)->toBe('Admin Test Menu')
			->and($demoMenuErrors . ' ' . $demoMenuSaveHtml)->toContain('demo mode');
		wire()->errors(['clear' => true]);
		$input->post->remove('submit_save_menu');
		$input->post->remove('handle');
		$input->post->remove('title');
		$input->get->remove('handle');

		// Demo mode on Workspace importJson
		$beginPost();
		$input->post->set('nav_action', 'importJson');
		$input->post->set('import_mode', 'replace');
		$input->post->set('import_json', json_encode([
			'version' => 1,
			'menus' => [
				[
					'menu' => ['handle' => 'demo_imported', 'title' => 'Should Not Import'],
					'nodes' => [],
				],
			],
		], JSON_THROW_ON_ERROR));
		$process->execute();
		$demoImportProps = $readInertiaProps();
		expect($nav->menu('demo_imported'))->toBeNull()
			->and((string) ($demoImportProps['importError'] ?? ''))->toContain('demo mode')
			->and($demoImportProps['initialImportOpen'] ?? false)->toBeTrue();
		$input->post->remove('nav_action');
		$input->post->remove('import_mode');
		$input->post->remove('import_json');

		// 3. IDOR / forbidden target_page=2 rejection in Workspace saveDrawerNode when demo mode is off
		$config->demo = false;
		$beginPost();
		$input->get->set('menu', 'admin_test');
		$input->post->set('nav_action', 'saveDrawerNode');
		$input->post->set('node_type', 'link');
		$input->post->set('target_link_present', '1');
		$input->post->set('target_link', json_encode(['type' => 'page', 'pageId' => 2], JSON_THROW_ON_ERROR));
		$input->post->set('title', 'Forbidden Admin');
		$process->execute();
		$idorProps = $readInertiaProps();
		$idorJson = json_encode($idorProps['nodeDrawer'] ?? [], JSON_THROW_ON_ERROR);
		expect($idorProps['nodeDrawer']['open'] ?? false)->toBeTrue()
			->and($idorJson)->toContain('Target page does not exist or is not viewable');
		$input->post->remove('nav_action');
		$input->post->remove('node_type');
		$input->post->remove('target_link_present');
		$input->post->remove('target_link');
		$input->post->remove('title');
		unset($_POST[$tokenName]);
		$input->post->remove($tokenName);

		// 4. Menu-level RBAC filtering in executeNavJSON and ProcessNavigation::execute
		unset($_SERVER['REQUEST_METHOD']);
		$input->get->remove('menu');
		$vipPermName = 'nav-vip-perm-' . uniqid();
		$vipPerm = $permissions->add($vipPermName);
		$permissions->save($vipPerm);

		$nav->saveMenu([
			'handle' => 'vip_only_menu',
			'title' => 'VIP Secret Menu',
			'permission' => $vipPermName,
		]);

		$wnPerm = $permissions->get('navigation');
		if (!$wnPerm || !$wnPerm->id) {
			$wnPerm = $permissions->add('navigation');
			$permissions->save($wnPerm);
		}

		$editorRole = $roles->add('nav-editor-role-' . uniqid());
		$editorRole->addPermission($wnPerm);
		$roles->save($editorRole);

		$editorUser = $users->add('nav-editor-user-' . uniqid());
		$editorUser->pass = 'TempPass123!@#';
		$editorUser->addRole($editorRole);
		$users->save($editorUser);

		$users->setCurrentUser($editorUser);
		$manageableForEditor = $nav->manageableMenus($editorUser);

		expect(array_key_exists('admin_test', $manageableForEditor))->toBeTrue()
			->and(array_key_exists('vip_only_menu', $manageableForEditor))->toBeFalse()
			->and($nav->canEditMenu('admin_test', $editorUser))->toBeTrue()
			->and($nav->canEditMenu('vip_only_menu', $editorUser))->toBeFalse()
			->and($nav->canAdminister($editorUser))->toBeFalse();

		$navJson = json_decode($process->executeNavJSON(), true);
		$jsonUrls = array_column($navJson['list'] ?? [], 'url');
		$jsonLabels = implode("\n", array_map(static fn (array $row): string => (string) ($row['label'] ?? ''), $navJson['list'] ?? []));
		expect($jsonUrls)->toContain('?menu=admin_test')
			->and($jsonUrls)->not->toContain('?menu=vip_only_menu')
			->and($jsonUrls)->not->toContain('?import=1')
			->and($jsonUrls)->not->toContain('edit?id=')
			->and($jsonLabels)->toContain('Admin Test Menu')
			->and($jsonLabels)->not->toContain('VIP Secret Menu')
			->and($navJson['add'] ?? null)->toBeNull();
		foreach ($navJson['list'] ?? [] as $row) {
			expect((string) ($row['icon'] ?? ''))->toStartWith('rwv--');
		}

		$input->get->set('menu', 'vip_only_menu');
		$process->execute();
		$wsProps = $readInertiaProps();
		$wsHandles = array_map(static fn (array $m): string => (string) $m['handle'], $wsProps['menus'] ?? []);
		expect($wsHandles)->toContain('admin_test')
			->and($wsHandles)->not->toContain('vip_only_menu')
			->and($wsProps['activeMenu']['handle'] ?? '')->not->toBe('vip_only_menu');
	} finally {
		$session->removeHook($redirectHookId);
		unset($_POST[$tokenName]);
		$input->post->remove($tokenName);
		$config->demo = $originalDemo;
		if ($prevRequestMethod === null) {
			unset($_SERVER['REQUEST_METHOD']);
		} else {
			$_SERVER['REQUEST_METHOD'] = $prevRequestMethod;
		}
		if ($originalUser) {
			$users->setCurrentUser($originalUser);
		}
		if ($editorUser && $editorUser->id) {
			$users->delete($editorUser);
		}
		if ($editorRole && $editorRole->id) {
			$roles->delete($editorRole);
		}
		if ($vipPerm && $vipPerm->id) {
			$permissions->delete($vipPerm);
		}
		$nav->deleteMenu('vip_only_menu', true);
		$nav->deleteMenu('yaml_roundtrip', true);
		@unlink($tempDir . '/yaml_roundtrip.yaml');
		@rmdir($tempDir);
	}
});

it('exposes shared navigation chrome context, card schema forms, and Delete-on-Save for nodes and DB menus', function (): void {
	$wire = wire();
	$nav = $wire->wire('navigation');
	$modules = $wire->modules;
	$input = $wire->input;
	$session = $wire->session;
	$users = $wire->users;

	/** @var \ProcessWire\ProcessNavigation $process */
	$process = $modules->get('ProcessNavigation');
	expect($process)->toBeInstanceOf(\ProcessWire\ProcessNavigation::class);

	$prevUser = $wire->user;
	$prevMethod = $_SERVER['REQUEST_METHOD'] ?? 'GET';
	$handle = 'pest_card_delete_nav';

	if (!$prevUser->isSuperuser()) {
		$superuser = $users->get('roles=superuser, sort=id');
		if ($superuser && $superuser->id) {
			$users->setCurrentUser($superuser);
		}
	}

	$nav->deleteMenu($handle, true);
	$nav->saveMenu([
		'handle' => $handle,
		'title' => 'Pest Card Delete Nav',
		'description' => 'Temporary DB menu for Delete-on-Save test',
		'icon' => 'menu',
		'maxDepth' => 3,
		'cacheTtl' => 60,
	]);

	$node = $nav->createNode($handle, [
		'title' => 'Temporary Delete Node',
		'node_type' => 'link',
		'link_type' => 'url',
		'link_value' => '/temp-delete-node/',
	]);
	expect($nav->saveNode($node))->toBeTrue();
	$nodeId = (string) $node->id;

	$decodeInertiaPage = static function () use ($wire): array {
		$payload = $wire->wire('inertia')->getActiveResponse()?->toPageObject() ?? [];
		expect($payload)->toBeArray()->and($payload['props'] ?? null)->toBeArray();
		return $payload['props'];
	};

	$findNodeByName = static function (array $tree, string $targetName) use (&$findNodeByName): ?array {
		foreach ($tree as $key => $value) {
			if (!is_array($value)) {
				continue;
			}
			if (($value['name'] ?? null) === $targetName) {
				return $value;
			}
			$found = $findNodeByName($value, $targetName);
			if ($found !== null) {
				return $found;
			}
		}
		return null;
	};

	$redirectHookId = null;
	$lastRedirect = '';
	try {
		$csrfName = (string) $session->CSRF->getTokenName();
		$csrfVal = (string) $session->CSRF->getTokenValue();
		$_SERVER['REQUEST_METHOD'] = 'POST';
		$_POST[$csrfName] = $csrfVal;
		$input->post->set($csrfName, $csrfVal);
		$input->get->set('menu', $handle);
		$input->post->set('nav_action', 'openEditNode:' . $nodeId);
		$process->execute();
		$wsDrawerProps = $decodeInertiaPage();
		$drawerForm = $wsDrawerProps['nodeDrawer']['form'] ?? [];

		expect($wsDrawerProps['nodeDrawer']['open'] ?? null)->toBeTrue()
			->and($wsDrawerProps['menus'] ?? null)->toBeArray()->not->toBeEmpty()
			->and($drawerForm['dirtyGuard'] ?? null)->toBeTrue();

		$nodeFormJson = json_encode($drawerForm, JSON_THROW_ON_ERROR);
		expect($nodeFormJson)->not->toContain('"submit_delete_node"')
			->and($nodeFormJson)->not->toContain('"_entries_item_name"')
			->and($nodeFormJson)->not->toContain('"_nav_node_visible"');
		$nodeTabNames = array_map(static fn (array $t): string => (string) ($t['name'] ?? ''), $drawerForm['tabs'] ?? []);
		expect($nodeTabNames)->not->toBeEmpty()
			->and($nodeTabNames[0] ?? null)->toBe('ProcessEntriesContent')
			->and($nodeTabNames[count($nodeTabNames) - 1] ?? null)->toBe('ProcessEntriesSettings')
			->and(count($nodeTabNames))->toBe(count(array_unique($nodeTabNames)));
		if ($wire->modules->isInstalled('Ai')) {
			$aiMod = $wire->modules->get('Ai');
			if (is_object($aiMod) && method_exists($aiMod, 'isEditorStudioEnabled') && $aiMod->isEditorStudioEnabled()) {
				expect($nodeTabNames)->toContain('ProcessEntriesAi');
				$drawerScripts = $wsDrawerProps['nodeDrawer']['scriptAssets'] ?? [];
				expect($drawerScripts)->toBeArray()->not->toBeEmpty();
				expect(implode(' ', array_map('strval', $drawerScripts)))->toContain('AiStudio.js');
			}
		}
		$nodeDeleteDangerZone = $findNodeByName($drawerForm, 'ProcessEntriesDelete');
		expect($nodeDeleteDangerZone)->not->toBeNull()
			->and($nodeDeleteDangerZone['kind'] ?? null)->toBe('danger_zone')
			->and($nodeDeleteDangerZone['dangerZone']['confirmInputName'] ?? null)->toBe('_entries_delete_confirm')
			->and($nodeDeleteDangerZone['dangerZone']['confirmInputValue'] ?? null)->toBe('1');
		$input->post->remove('nav_action');
		$input->post->remove($csrfName);
		unset($_POST[$csrfName]);
		unset($_SERVER['REQUEST_METHOD']);

		// Verify NodeEditorFormBuilder::populateFromInput() validation and persistence for `children` mode
		$csrfName = (string) $session->CSRF->getTokenName();
		$csrfVal = (string) $session->CSRF->getTokenValue();
		$_POST[$csrfName] = $csrfVal;
		$input->post->set($csrfName, $csrfVal);
		$formBuilder = new \Totoglu\Navigation\Support\NodeEditorFormBuilder($nav);
		$navMenuDef = $nav->menu($handle);
		$nodesBp = $nav->entries()->registry()->get(\Totoglu\Navigation\Schema\NavigationBlueprints::registerMenuNodeBlueprint($nav->entries(), $navMenuDef));
		$childrenCandidate = $nav->createNode($handle, ['node_type' => 'children']);
		$childrenForm = $formBuilder->buildForm($childrenCandidate, $nodesBp, $navMenuDef, true, '');
		$missingPageErrors = $formBuilder->populateFromInput($childrenCandidate, $nodesBp, $childrenForm, $navMenuDef, [
			$csrfName => $csrfVal,
			'node_type' => 'children',
			'title' => 'Child Branch',
			'children_sort_field' => 'title',
			'children_sort_dir' => 'desc',
			'children_limit' => '7',
			'children_inline' => '1',
		]);
		expect($missingPageErrors)->toHaveKey('target_page');

		$childrenForm2 = $formBuilder->buildForm($childrenCandidate, $nodesBp, $navMenuDef, true, '');
		$validChildrenErrors = $formBuilder->populateFromInput($childrenCandidate, $nodesBp, $childrenForm2, $navMenuDef, [
			$csrfName => $csrfVal,
			'node_type' => 'children',
			'title' => 'Child Branch',
			'target_page' => '1',
			'children_sort_field' => 'modified',
			'children_sort_dir' => 'desc',
			'children_limit' => '7',
			'children_inline' => '1',
		]);
		expect($validChildrenErrors)->toBe([])
			->and((string) $childrenCandidate->get('node_type'))->toBe('children')
			->and((int) $childrenCandidate->get('target_page'))->toBe(1)
			->and((string) $childrenCandidate->get('children_sort_field'))->toBe('modified')
			->and((string) $childrenCandidate->get('children_sort_dir'))->toBe('desc')
			->and((int) $childrenCandidate->get('children_limit'))->toBe(7)
			->and((bool) $childrenCandidate->get('children_inline'))->toBeTrue();
		$input->post->remove($csrfName);
		unset($_POST[$csrfName]);

		$_SERVER['REQUEST_METHOD'] = 'GET';
		$input->get->remove('menu');
		$input->get->remove('id');
		$input->get->set('handle', $handle);
		$process->executeEditMenu();
		$menuProps = $decodeInertiaPage();

		expect($menuProps['title'] ?? null)->toBeString()->not->toBeEmpty()
			->and($menuProps['workspace']['navItems'] ?? null)->toBeArray()->not->toBeEmpty()
			->and($menuProps['formSchema']['surface'] ?? null)->toBe('card')
			->and($menuProps['formSchema']['dirtyGuard'] ?? null)->toBeTrue();

		$menuFormJson = json_encode($menuProps['formSchema'], JSON_THROW_ON_ERROR);
		expect($menuFormJson)->not->toContain('"submit_delete_menu"')
			->and($menuFormJson)->not->toContain('"_entries_item_name"');
		$menuTabNames = array_map(static fn (array $t): string => (string) ($t['name'] ?? ''), $menuProps['formSchema']['tabs'] ?? []);
		expect($menuTabNames)->toBe(['ProcessEntriesContent', 'ProcessEntriesSettings']);
		$menuDeleteDangerZone = $findNodeByName($menuProps['formSchema'], 'ProcessEntriesDelete');
		expect($menuDeleteDangerZone)->not->toBeNull()
			->and($menuDeleteDangerZone['kind'] ?? null)->toBe('danger_zone')
			->and($menuDeleteDangerZone['dangerZone']['confirmInputName'] ?? null)->toBe('_entries_delete_confirm');

		// Drawer Edit exposes canonical 2-tab Settings with Danger Zone and Drawer Delete deletes cleanly
		$drawerNode = $nav->createNode($handle, [
			'node_type' => 'url',
			'title' => 'Drawer Tab Node',
			'custom_url' => '/drawer-tab-node/',
		]);
		$nav->saveNode($drawerNode);
		$drawerBlankForm = $formBuilder->buildForm($childrenCandidate, $nodesBp, $navMenuDef, true, '');
		expect($drawerBlankForm->getChildByName('ProcessEntriesContent'))->not->toBeNull()
			->and($drawerBlankForm->getChildByName('ProcessEntriesSettings'))->not->toBeNull()
			->and($drawerBlankForm->getChildByName('ProcessEntriesDelete'))->toBeNull()
			->and($drawerBlankForm->getChildByName('_entries_item_name'))->toBeNull();
		$drawerEditForm = $formBuilder->buildForm($drawerNode, $nodesBp, $navMenuDef, false, '');
		$drawerDeleteField = $drawerEditForm->getChildByName('ProcessEntriesDelete');
		expect($drawerEditForm->getChildByName('ProcessEntriesContent'))->not->toBeNull()
			->and($drawerEditForm->getChildByName('ProcessEntriesSettings'))->not->toBeNull()
			->and($drawerDeleteField)->not->toBeNull()
			->and($drawerDeleteField?->get('rwDangerZone')['confirmInputName'] ?? null)->toBe('_entries_delete_confirm')
			->and($drawerEditForm->getChildByName('_entries_item_name'))->toBeNull();

		$redirectHookId = $wire->addHookBefore('Session::redirect', static function (\ProcessWire\HookEvent $event) use (&$lastRedirect): void {
			$lastRedirect = (string) $event->arguments(0);
			$event->replace = true;
		});

		// Drawer Delete-on-Save via Workspace saveDrawerNode (_entries_delete_confirm=1) deletes node cleanly
		$csrfName = (string) $session->CSRF->getTokenName();
		$csrfVal = (string) $session->CSRF->getTokenValue();
		$_SERVER['REQUEST_METHOD'] = 'POST';
		$_POST[$csrfName] = $csrfVal;
		$input->post->set($csrfName, $csrfVal);
		$input->get->remove('handle');
		$input->get->set('menu', $handle);
		$input->post->set('nav_action', 'saveDrawerNode');
		$input->post->set('nav_node_id', $drawerNode->id);
		$input->post->set('_entries_delete_confirm', '1');
		$process->execute();
		expect($nav->entries()->get($drawerNode->id))->toBeNull();
		$input->post->remove('nav_action');
		$input->post->remove('nav_node_id');
		$input->post->remove('_entries_delete_confirm');
		$input->post->remove($csrfName);
		unset($_POST[$csrfName]);

		// Menu revision snapshot + restore via executeEditMenu()
		$updatedMenuDef = $nav->menu($handle);
		expect($updatedMenuDef)->not->toBeNull();
		$revEntryV2 = $nav->saveMenu([
			'handle' => $handle,
			'title' => 'Updated Menu For Revision',
			'description' => $updatedMenuDef?->description ?? '',
		]);
		$menuRevs = $nav->entries()->revisions($revEntryV2->id);
		expect(count($menuRevs))->toBeGreaterThan(1);
		$targetMenuRev = null;
		foreach ($menuRevs as $menuRev) {
			if ((string) $menuRev->get('title') === 'Pest Card Delete Nav') {
				$targetMenuRev = $menuRev;
				break;
			}
		}
		expect($targetMenuRev)->not->toBeNull();
		$csrfName = $session->CSRF->getTokenName();
		$csrfVal = $session->CSRF->getTokenValue();
		$_POST[$csrfName] = $csrfVal;
		$input->get->remove('menu');
		$input->get->set('handle', $handle);
		$input->post->set($csrfName, $csrfVal);
		$input->post->set('restore_revision_id', $targetMenuRev->id);
		$process->executeEditMenu();
		expect($nav->menu($handle)?->title)->toBe('Pest Card Delete Nav');
		$input->post->remove('restore_revision_id');
		$input->post->remove($csrfName);
		unset($_POST[$csrfName]);

		// Drawer Node Delete-on-Save requires _entries_delete_confirm=1
		$csrfName = $session->CSRF->getTokenName();
		$csrfVal = $session->CSRF->getTokenValue();
		$_SERVER['REQUEST_METHOD'] = 'POST';
		$_POST[$csrfName] = $csrfVal;
		$input->get->remove('handle');
		$input->get->set('menu', $handle);
		$input->post->set($csrfName, $csrfVal);
		$input->post->set('nav_action', 'saveDrawerNode');
		$input->post->set('nav_node_id', $nodeId);
		$input->post->set('title', 'Temporary Delete Node');
		$input->post->set('node_type', 'url');
		$input->post->set('custom_url', '/temp-delete-node/');
		$input->post->set('_entries_delete_confirm', '1');
		$process->execute();
		$deletedNodeProps = $decodeInertiaPage();

		expect($nav->entries()->get($nodeId))->toBeNull()
			->and($deletedNodeProps['nodeDrawer'] ?? null)->toBeNull()
			->and((string) ($deletedNodeProps['flashMessage'] ?? ''))->not->toBeEmpty();

		// DB Menu Delete-on-Save via DualSourceRecordEditor requires _entries_delete_confirm=1
		$lastRedirect = '';
		$csrfName = $session->CSRF->getTokenName();
		$csrfVal = $session->CSRF->getTokenValue();
		$_POST[$csrfName] = $csrfVal;
		$input->get->remove('menu');
		$input->get->remove('id');
		$input->get->set('handle', $handle);
		$input->post->remove('nav_action');
		$input->post->remove('nav_node_id');
		$input->post->remove('node_type');
		$input->post->remove('custom_url');
		$input->post->remove('_entries_delete_confirm');
		$input->post->set($csrfName, $csrfVal);
		$input->post->set('submit_save_menu', '1');
		$input->post->set('title', 'Pest Card Delete Nav');
		$input->post->set('handle', $handle);
		$input->post->set('_entries_delete_confirm', '1');
		$process->executeEditMenu();

		expect($nav->menu($handle))->toBeNull()
			->and($lastRedirect)->not->toBeEmpty();
	} finally {
		if ($redirectHookId !== null) {
			$wire->removeHook($redirectHookId);
		}
		$_SERVER['REQUEST_METHOD'] = $prevMethod;
		foreach (['menu', 'id', 'handle'] as $getKey) {
			$input->get->remove($getKey);
		}
		foreach (['submit_save_node', 'submit_save_menu', '_entries_delete_confirm', 'restore_revision_id', 'nav_node_id', 'title', 'handle', 'node_type', 'link_type', 'link_value'] as $postKey) {
			$input->post->remove($postKey);
		}
		$nav->deleteMenu($handle, true);
		if ($prevUser && $prevUser->id) {
			$users->setCurrentUser($prevUser);
		}
	}
});

test('Navigation::getModuleStyleAssets/ScriptAssets and ProcessNavigation routes enqueue deterministic assets without ProcessEntries.js', function (): void {
	/** @var Navigation $nav */
	$nav = wire('navigation');
	$config = wire('config');
	$input = wire('input');

	$prevScripts = array_values(iterator_to_array($config->scripts));
	$prevStyles = array_values(iterator_to_array($config->styles));
	$prevMethod = $_SERVER['REQUEST_METHOD'] ?? null;

	$nav->saveMenu([
		'handle' => 'admin_test',
		'title' => 'Admin Test Menu',
		'maxDepth' => 3,
	]);
	$node = $nav->createNode('admin_test', [
		'title' => 'Asset Check Node',
		'node_type' => 'url',
		'custom_url' => '/assets-check/',
	]);
	$nav->saveNode($node);

	$process = new \ProcessWire\ProcessNavigation();
	wire($process);
	$process->init();

	try {
		// 1. Default Navigation asset contract (includeEntriesAssets = false): Navigation assets only
		$baseStylesStr = implode(' ', $nav->getModuleStyleAssets(false));
		$baseScriptsStr = implode(' ', $nav->getModuleScriptAssets(false));

		expect($baseStylesStr)
			->toContain('dist/Navigation.css')
			->not->toContain('Entries.css')
			->and($baseScriptsStr)
			->toContain('dist/ProcessNavigation.js')
			->not->toContain('InputfieldEntries')
			->not->toContain('ProcessEntries.js');

		// 2. Navigation asset contract (includeEntriesAssets = true): appends Entries.css + EntriesEditor/InputfieldEntries* in order
		$formStylesStr = implode(' ', $nav->getModuleStyleAssets(true));
		$formScriptsStr = implode(' ', $nav->getModuleScriptAssets(true));

		expect($formStylesStr)
			->toContain('dist/Navigation.css')
			->toContain('Entries.css')
			->and($formScriptsStr)
			->toContain('dist/ProcessNavigation.js')
			->toContain('EntriesEditor.js')
			->toContain('InputfieldEntriesBlocks.js')
			->toContain('InputfieldEntries.js')
			->not->toContain('ProcessEntries.js')
			->and(strpos($formStylesStr, 'dist/Navigation.css'))->toBeLessThan(strpos($formStylesStr, 'Entries.css'))
			->and(strpos($formScriptsStr, 'dist/ProcessNavigation.js'))->toBeLessThan(strpos($formScriptsStr, 'EntriesEditor.js'));

		// 3. ProcessNavigation active routes enqueue expected runtime assets and render expected Inertia pages
		$_SERVER['REQUEST_METHOD'] = 'GET';
		$input->get->set('modal', '1');

		// 3a. Workspace root via ProcessNavigation::execute() (including ?import=1 dialog)
		$config->scripts->removeAll();
		$config->styles->removeAll();
		$input->get->set('menu', 'admin_test');
		$input->get->set('import', '1');
		$wsIslandHtml = $process->execute();
		preg_match_all('/<script\b[^>]+src=["\']([^"\']+)["\']/i', $wsIslandHtml, $wsScriptMatches);
		$wsScriptSrcs = implode(' ', $wsScriptMatches[1] ?? []) . ' ' . implode(' ', $config->scripts->urls());
		expect($wsIslandHtml)->toContain('Navigation/Workspace')
			->and($wsIslandHtml)->toContain('ReactInertia.css')
			->and($wsIslandHtml)->toContain('dist/Navigation.css')
			->and($wsIslandHtml)->toContain('Entries.css')
			->and($wsScriptSrcs)->toContain('ReactInertia.js')
			->and($wsScriptSrcs)->toContain('dist/ProcessNavigation.js')
			->and($wsScriptSrcs)->toContain('EntriesEditor.js')
			->and($wsScriptSrcs)->toContain('InputfieldEntries.js')
			->and($wsScriptSrcs)->not->toContain('ProcessEntries.js');

		// 3b. ProcessNavigation::executeEditMenu() renders via Entries DualSourceRecordEditor (Entries/RecordEditor)
		$config->scripts->removeAll();
		$config->styles->removeAll();
		$input->get->remove('menu');
		$input->get->remove('import');
		$input->get->set('handle', 'admin_test');
		$menuIslandHtml = $process->executeEditMenu();
		preg_match_all('/<script\b[^>]+src=["\']([^"\']+)["\']/i', $menuIslandHtml, $menuScriptMatches);
		$menuScriptSrcs = implode(' ', $menuScriptMatches[1] ?? []) . ' ' . implode(' ', $config->scripts->urls());
		expect($menuIslandHtml)->toContain('Entries/RecordEditor')
			->and($menuIslandHtml)->toContain('ReactInertia.css')
			->and($menuIslandHtml)->toContain('Entries.css')
			->and($menuScriptSrcs)->toContain('ReactInertia.js')
			->and($menuScriptSrcs)->toContain('EntriesEditor.js')
			->and($menuScriptSrcs)->toContain('InputfieldEntries.js')
			->and($menuScriptSrcs)->not->toContain('ProcessEntries.js');
	} finally {
		if ($prevMethod === null) {
			unset($_SERVER['REQUEST_METHOD']);
		} else {
			$_SERVER['REQUEST_METHOD'] = $prevMethod;
		}
		foreach (['menu', 'id', 'handle', 'modal'] as $getKey) {
			$input->get->remove($getKey);
		}
		$config->scripts->removeAll();
		foreach ($prevScripts as $scriptUrl) {
			if (is_string($scriptUrl) && $scriptUrl !== '') {
				$config->scripts->add($scriptUrl);
			}
		}
		$config->styles->removeAll();
		foreach ($prevStyles as $styleUrl) {
			if (is_string($styleUrl) && $styleUrl !== '') {
				$config->styles->add($styleUrl);
			}
		}
	}
});

test('ProcessNavigation enforces import dirtyGuard/value-preservation, menu rename/collision guards, and full field round-trips', function (): void {
	$wire = wire();
	/** @var Navigation $nav */
	$nav = $wire->navigation;
	$input = $wire->input;
	$session = $wire->session;
	$entries = $nav->entries();

	$process = new \ProcessWire\ProcessNavigation();
	$wire->wire($process);
	$process->init();

	$decodeInertiaPage = static function () use ($wire): array {
		$inertia = $wire->modules->get('Inertia');
		$prop = is_object($inertia) && method_exists($inertia, 'getActiveResponse')
			? ($inertia->getActiveResponse()?->toPageObject() ?? null)
			: null;
		return is_array($prop) ? ($prop['props'] ?? []) : [];
	};

	$prevMethod = $_SERVER['REQUEST_METHOD'] ?? null;
	$wire->errors(['clear' => true]);
	$lastRedirect = '';
	$redirectHookId = $wire->addHookBefore('Session::redirect', static function (\ProcessWire\HookEvent $event) use (&$lastRedirect): void {
		$lastRedirect = (string) $event->arguments(0);
		$event->replace = true;
	});

	$clearRequestState = static function () use ($input): void {
		foreach (['menu', 'id', 'handle', 'parent'] as $k) {
			$input->get->remove($k);
		}
		$input->post->removeAll();
		unset($_POST);
		$_POST = [];
	};

	try {
		$nav->deleteMenu('roundtrip_menu', true);
		$nav->deleteMenu('roundtrip_renamed', true);

		// 1. Workspace ?import=1 opens import modal dialog and preserves mode/JSON on invalid payload
		unset($_SERVER['REQUEST_METHOD']);
		$clearRequestState();
		$input->get->set('import', '1');
		$wsGetHtml = $process->execute();
		$importProps = $decodeInertiaPage();
		expect($wsGetHtml)->toContain('Navigation/Workspace')
			->and($importProps['initialImportOpen'] ?? null)->toBeTrue()
			->and(fn () => $nav->import('{"foo": 1}', 'upsert'))->toThrow(\ProcessWire\WireException::class)
			->and($nav->exportJson())->not->toContain('</script>');
		$input->get->remove('import');

		$csrfName = (string) $session->CSRF->getTokenName();
		$csrfVal = (string) $session->CSRF->getTokenValue();
		$_SERVER['REQUEST_METHOD'] = 'POST';
		$_POST[$csrfName] = $csrfVal;
		$input->post->set($csrfName, $csrfVal);
		$input->post->set('nav_action', 'importJson');
		$input->post->set('import_mode', 'replace');
		$input->post->set('import_json', '{"not_navigation":true}');
		$process->execute();
		$importErrProps = $decodeInertiaPage();
		expect((string) ($importErrProps['importError'] ?? ''))->toContain('missing "menus"')
			->and($importErrProps['initialImportOpen'] ?? null)->toBeTrue();
		$clearRequestState();

		// 2. Menu create + handle collision guard + DB rename migrates nodes + full reload check
		$csrfName = (string) $session->CSRF->getTokenName();
		$csrfVal = (string) $session->CSRF->getTokenValue();
		$_SERVER['REQUEST_METHOD'] = 'POST';
		$_POST[$csrfName] = $csrfVal;
		$input->post->set($csrfName, $csrfVal);
		$input->post->set('submit_save_menu', '1');
		$input->post->set('title', 'Roundtrip Menu');
		$input->post->set('handle', 'roundtrip_menu');
		$input->post->set('description', 'Menu roundtrip description');
		$input->post->set('icon', 'compass');
		$input->post->set('max_depth', '5');
		$input->post->set('cache_ttl', '720');
		$input->post->set('include_hidden_pages', '1');
		$process->executeEditMenu();

		$createdMenu = $nav->menu('roundtrip_menu');
		expect($lastRedirect)->toContain('edit-menu/?id=')
			->and($createdMenu)->not->toBeNull()
			->and($createdMenu?->title)->toBe('Roundtrip Menu')
			->and($createdMenu?->description)->toBe('Menu roundtrip description')
			->and($createdMenu?->icon)->toBe('compass')
			->and($createdMenu?->maxDepth)->toBe(5)
			->and($createdMenu?->cacheTtl)->toBe(720)
			->and($createdMenu?->includeHiddenPages)->toBeTrue();
		$clearRequestState();

		// Duplicate create handle on /edit-menu/ rejects without overwriting existing menu
		$wire->errors(['clear' => true]);
		$csrfName = (string) $session->CSRF->getTokenName();
		$csrfVal = (string) $session->CSRF->getTokenValue();
		$_SERVER['REQUEST_METHOD'] = 'POST';
		$_POST[$csrfName] = $csrfVal;
		$input->post->set($csrfName, $csrfVal);
		$input->post->set('submit_save_menu', '1');
		$input->post->set('title', 'Hijack Attempt');
		$input->post->set('handle', 'roundtrip_menu');
		$process->executeEditMenu();
		$dupMenuProps = $decodeInertiaPage();
		$dupErrorsText = implode(' ', $wire->errors('array')) . ' ' . json_encode($dupMenuProps, JSON_THROW_ON_ERROR);
		expect($dupErrorsText)->toContain('unique')
			->and($nav->menu('roundtrip_menu')?->title)->toBe('Roundtrip Menu');
		$wire->errors(['clear' => true]);
		$clearRequestState();

		// Add a multi-language URL node so we verify both multi-lang preservation & DB menu rename migration
		$trLang = $wire->languages?->get('tr');
		$mlUrl = \Totoglu\Entries\Language\EntryLanguageValue::importFromArray([
			'values' => [
				'default' => '/en/initial/',
				'tr' => '/tr/baslangic/',
			],
		]);
		$wire->wire($mlUrl);
		$node = $nav->createNode('roundtrip_menu', [
			'node_type' => 'url',
			'title' => 'Initial Node',
			'custom_url' => $mlUrl,
		]);
		$nav->saveNode($node);

		// Edit node default URL via Workspace drawer saveDrawerNode and reopen drawer to verify persistence & tr URL survival!
		$csrfName = (string) $session->CSRF->getTokenName();
		$csrfVal = (string) $session->CSRF->getTokenValue();
		$_SERVER['REQUEST_METHOD'] = 'POST';
		$input->get->set('menu', 'roundtrip_menu');
		$_POST[$csrfName] = $csrfVal;
		$input->post->set($csrfName, $csrfVal);
		$input->post->set('nav_action', 'saveDrawerNode');
		$input->post->set('nav_node_id', $node->id);
		$input->post->set('node_type', 'link');
		$input->post->set('title', 'Updated Roundtrip Node');
		$input->post->set('icon', 'sparkles');
		$input->post->set('description', 'Detailed link summary');
		$input->post->set('target_link_present', '1');
		$input->post->set('target_link', json_encode([
			'type' => 'url',
			'url' => '/en/updated/',
			'anchor' => 'top',
			'target' => '_blank',
			'rel' => 'sponsored',
		], JSON_THROW_ON_ERROR));
		$input->post->set('override_title', '1');
		$input->post->set('sync_status', '0');
		$input->post->set('item_classes_present', '1');
		$input->post->set('item_classes', ['nav-item-custom', 'is-featured']);
		$input->post->set('link_classes_present', '1');
		$input->post->set('link_classes', ['btn-nav']);
		$input->post->set('custom_attributes_present', '1');
		$input->post->set('custom_attributes_key', ['data-track_id', 'aria-label']);
		$input->post->set('custom_attributes_val', ['cta-1', 'Updated CTA']);
		$input->post->set('_entries_item_status', (string) \Totoglu\Entries\Entity\EntryItem::STATUS_PUBLISHED);
		$process->execute();
		$savedWsProps = $decodeInertiaPage();
		expect($savedWsProps['nodeDrawer'] ?? null)->toBeNull()
			->and((string) ($savedWsProps['flashError'] ?? ''))->toBe('');
		$clearRequestState();

		$entries->clearCache();
		$csrfName = (string) $session->CSRF->getTokenName();
		$csrfVal = (string) $session->CSRF->getTokenValue();
		$_SERVER['REQUEST_METHOD'] = 'POST';
		$_POST[$csrfName] = $csrfVal;
		$input->get->set('menu', 'roundtrip_menu');
		$input->post->set($csrfName, $csrfVal);
		$input->post->set('nav_action', 'openEditNode:' . $node->id);
		$process->execute();
		$reloadedNodeProps = $decodeInertiaPage();
		$reloadedNodeValues = $reloadedNodeProps['nodeDrawer']['form']['values'] ?? [];
		$persistedNode = $entries->get($node->id);
		$persistedUrlVal = $persistedNode?->getUnformatted('custom_url');

		expect($reloadedNodeValues['node_type'] ?? null)->toBe('link')
			->and($reloadedNodeValues['title'] ?? null)->toBe('Updated Roundtrip Node')
			->and($reloadedNodeValues['icon'] ?? null)->toBe('sparkles')
			->and($reloadedNodeValues['description'] ?? null)->toBe('Detailed link summary')
			->and($reloadedNodeValues['target_link']['type'] ?? null)->toBe('url')
			->and($reloadedNodeValues['target_link']['url'] ?? null)->toBe('/en/updated/')
			->and($reloadedNodeValues['target_link']['anchor'] ?? null)->toBe('top')
			->and($reloadedNodeValues['target_link']['target'] ?? null)->toBe('_blank')
			->and($reloadedNodeValues['target_link']['rel'] ?? null)->toBe('sponsored')
			->and((bool) ($reloadedNodeValues['override_title'] ?? false))->toBeTrue()
			->and((bool) ($reloadedNodeValues['sync_status'] ?? true))->toBeFalse()
			->and($reloadedNodeValues['item_classes'] ?? null)->toBe(['nav-item-custom', 'is-featured'])
			->and($reloadedNodeValues['link_classes'] ?? null)->toBe(['btn-nav'])
			->and($reloadedNodeValues['custom_attributes'] ?? null)->toBe([
				'data-track_id' => 'cta-1',
				'aria-label' => 'Updated CTA',
				'rel' => 'sponsored',
			])
			->and(array_key_exists('_nav_node_visible', $reloadedNodeValues))->toBeFalse()
			->and($persistedNode?->isUnpublished())->toBeFalse()
			->and($persistedUrlVal)->toBeInstanceOf(\Totoglu\Entries\Language\EntryLanguageValue::class)
			->and($persistedUrlVal->getLanguageValue('default'))->toBe('/en/updated/#top');
		if ($trLang && $trLang->id) {
			expect($persistedUrlVal->getLanguageValue('tr'))->toBe('/tr/baslangic/');
		}
		$clearRequestState();

		// Rename DB menu handle from 'roundtrip_menu' -> 'roundtrip_renamed' via executeEditMenu() and verify nodes migrate cleanly
		$csrfName = (string) $session->CSRF->getTokenName();
		$csrfVal = (string) $session->CSRF->getTokenValue();
		$_SERVER['REQUEST_METHOD'] = 'POST';
		$input->get->set('handle', 'roundtrip_menu');
		$_POST[$csrfName] = $csrfVal;
		$input->post->set($csrfName, $csrfVal);
		$input->post->set('submit_save_menu', '1');
		$input->post->set('title', 'Roundtrip Menu Renamed');
		$input->post->set('handle', 'roundtrip_renamed');
		$input->post->set('max_depth', '4');
		$input->post->set('cache_ttl', '300');
		$process->executeEditMenu();
		$clearRequestState();

		expect($nav->menu('roundtrip_menu'))->toBeNull()
			->and($nav->menu('roundtrip_renamed'))->not->toBeNull()
			->and($nav->menu('roundtrip_renamed')?->title)->toBe('Roundtrip Menu Renamed')
			->and($nav->tree('roundtrip_renamed')->count())->toBe(1)
			->and($nav->tree('roundtrip_renamed')->nodes()[0]->id)->toBe($node->id);
	} finally {
		$wire->removeHook($redirectHookId);
		$clearRequestState();
		if ($prevMethod === null) {
			unset($_SERVER['REQUEST_METHOD']);
		} else {
			$_SERVER['REQUEST_METHOD'] = $prevMethod;
		}
		$nav->deleteMenu('roundtrip_menu', true);
		$nav->deleteMenu('roundtrip_renamed', true);
		$wire->errors(['clear' => true]);
	}
});

test('STATUS_LOCKED survives node normalization, blocks workspace mutations until unlocked, saveMenu enforces optimistic locking, and execute preserves raw ampersands', function (): void {
	$wire = wire();
	/** @var \ProcessWire\Navigation $nav */
	$nav = $wire->wire('navigation');
	/** @var \ProcessWire\ProcessNavigation $process */
	$process = $wire->modules->get('ProcessNavigation');
	$input = $wire->input;
	$session = $wire->session;
	$users = $wire->users;
	$prevUser = $users->getCurrentUser();
	$prevMethod = $_SERVER['REQUEST_METHOD'] ?? null;
	$prevEntityEncode = \ProcessWire\__(true, 'entityEncode');

	$superuser = $users->get('roles=superuser, sort=id');
	if ($superuser && $superuser->id) {
		$users->setCurrentUser($superuser);
	}

	$handle = 'pest_hardening_' . substr(uniqid('', false), -6);

	try {
		// 1. saveMenu() persists revisionNote and rejects stale expectedModified directly
		$savedV1 = $nav->saveMenu([
			'handle' => $handle,
			'title' => 'Hardening Menu v1',
		], ['revisionNote' => 'Initial menu creation']);
		$savedV2 = $nav->saveMenu([
			'handle' => $handle,
			'title' => 'Hardening Menu v2',
		], [
			'revisionNote' => 'Second revision note',
			'expectedModified' => $savedV1->modified,
		]);
		$menuRevs = $nav->entries()->revisions($savedV2->id);
		$revNotes = array_map(static fn ($r): string => $r->getRevisionNote(), $menuRevs);
		expect($revNotes)->toContain('Second revision note');

		expect(fn () => $nav->saveMenu([
			'handle' => $handle,
			'title' => 'Stale Overwrite Attempt',
		], ['expectedModified' => 1]))->toThrow(\ProcessWire\WireException::class);

		// 2. Native structured segmented options on children_sort_dir + raw '&' preservation on execute()
		$menuDef = $nav->menu($handle);
		expect($menuDef)->not->toBeNull();
		$bpName = \Totoglu\Navigation\Schema\NavigationBlueprints::registerMenuNodeBlueprint($nav->entries(), $menuDef);
		$blueprint = $nav->entries()->registry()->get($bpName);
		$blankNode = $nav->createNode($handle, ['node_type' => 'children']);
		$formBuilder = new \Totoglu\Navigation\Support\NodeEditorFormBuilder($nav);
		$wire->wire($formBuilder);
		$form = $formBuilder->buildForm($blankNode, $blueprint, $menuDef, true, '');
		$serialized = $formBuilder->serializeForm($form, $blueprint, $blankNode, true);
		$findField = static function (array $nodes, string $target) use (&$findField): ?array {
			foreach ($nodes as $n) {
				if (!is_array($n)) {
					continue;
				}
				if (($n['name'] ?? null) === $target) {
					return $n;
				}
				foreach (['fields', 'tabs'] as $k) {
					if (isset($n[$k]) && is_array($n[$k])) {
						$found = $findField($n[$k], $target);
						if ($found !== null) {
							return $found;
						}
					}
				}
			}
			return null;
		};
		$sortDirField = $findField(array_merge($serialized['fields'] ?? [], $serialized['tabs'] ?? []), 'children_sort_dir');
		expect($sortDirField)->not->toBeNull()
			->and($sortDirField['type'] ?? null)->toBe('segmented')
			->and(array_column($sortDirField['options'] ?? [], 'icon'))->toBe(['arrow-up', 'arrow-down']);

		\ProcessWire\__(true, 'entityEncode', true);
		$_SERVER['REQUEST_METHOD'] = 'GET';
		$input->get->set('menu', $handle);
		$process->execute();
		expect(\ProcessWire\__(true, 'entityEncode'))->toBeTrue();
		$execPage = $wire->wire('inertia')->getActiveResponse()?->toPageObject() ?? [];
		$createSection = $findField(
			array_merge($execPage['props']['createNodeForm']['fields'] ?? [], $execPage['props']['createNodeForm']['tabs'] ?? []),
			'nav_section_display'
		);
		expect($createSection)->not->toBeNull()
			->and($createSection['label'] ?? null)->toBe('Display & Icon');

		// 3. STATUS_LOCKED survives saveNode() and blocks workspace actions until unlocked via Settings tab
		$siblingNode = $nav->createNode($handle, [
			'node_type' => 'url',
			'title' => 'First Unlocked Item',
			'custom_url' => '/first/',
		]);
		$nav->saveNode($siblingNode);

		$lockedNode = $nav->createNode($handle, [
			'node_type' => 'url',
			'title' => 'Locked Item',
			'custom_url' => '/locked/',
		]);
		$lockedNode->addStatus(\Totoglu\Entries\Entity\EntryItem::STATUS_LOCKED);
		expect($nav->saveNode($lockedNode))->toBeTrue();

		$reloadedLocked = $nav->entries()->get($lockedNode->id);
		expect($reloadedLocked)->not->toBeNull()
			->and($reloadedLocked->hasStatus(\Totoglu\Entries\Entity\EntryItem::STATUS_LOCKED))->toBeTrue();

		$process = new \ProcessWire\ProcessNavigation();
		$wire->wire($process);
		$process->init();

		$readInertiaProps = static function () use ($wire): array {
			$inertia = $wire->modules->get('Inertia');
			$prop = is_object($inertia) && method_exists($inertia, 'getActiveResponse')
				? ($inertia->getActiveResponse()?->toPageObject() ?? null)
				: null;
			return is_array($prop) ? ($prop['props'] ?? []) : [];
		};

		$_SERVER['REQUEST_METHOD'] = 'POST';
		$csrfName = (string) $session->CSRF->getTokenName();
		$csrfVal = (string) $session->CSRF->getTokenValue();
		$_POST[$csrfName] = $csrfVal;
		$input->get->set('menu', $handle);
		$input->post->set($csrfName, $csrfVal);

		foreach (['toggleNode', 'deleteNode', 'indent', 'outdent', 'moveUp', 'moveDown'] as $verb) {
			$input->post->set('nav_action', "{$verb}:{$lockedNode->id}");
			$process->execute();
			$wsProps = $readInertiaProps();
			expect(strtolower((string) ($wsProps['flashError'] ?? '')))->toContain('locked');
		}

		// Reorder payload attempting to move locked node fails without mutating position
		$input->post->set('nav_action', 'reorderTree');
		$input->post->set('nav_tree_order_json', json_encode([
			['id' => $lockedNode->id, 'parent_id' => $siblingNode->id, 'sort' => 0],
			['id' => $siblingNode->id, 'parent_id' => '', 'sort' => 1],
		], JSON_THROW_ON_ERROR));
		$process->execute();
		$reorderProps = $readInertiaProps();
		expect(strtolower((string) ($reorderProps['flashError'] ?? '')))->toContain('locked');
		$stillLocked = $nav->entries()->get($lockedNode->id);
		expect((string) $stillLocked?->get('parent_node_id'))->toBe('')
			->and($stillLocked?->sort)->toBe(1);

		// Unlock via drawer Settings tab (_entries_item_locked unchecked) and verify toggle now succeeds
		$input->post->remove('nav_tree_order_json');
		$input->post->set('nav_action', 'saveDrawerNode');
		$input->post->set('nav_node_id', $lockedNode->id);
		$input->post->set('_entries_item_locked', '0');
		$process->execute();
		$unlocked = $nav->entries()->get($lockedNode->id);
		expect($unlocked?->hasStatus(\Totoglu\Entries\Entity\EntryItem::STATUS_LOCKED))->toBeFalse();

		$input->post->remove('nav_node_id');
		$input->post->remove('_entries_item_locked');
		$input->post->set('nav_action', "toggleNode:{$lockedNode->id}");
		$process->execute();
		$toggleProps = $readInertiaProps();
		expect((string) ($toggleProps['flashError'] ?? ''))->toBe('')
			->and((string) ($toggleProps['flashMessage'] ?? ''))->not->toBeEmpty();
	} finally {
		\ProcessWire\__(true, 'entityEncode', is_bool($prevEntityEncode) || is_int($prevEntityEncode) ? $prevEntityEncode : true);
		if ($prevMethod === null) {
			unset($_SERVER['REQUEST_METHOD']);
		} else {
			$_SERVER['REQUEST_METHOD'] = $prevMethod;
		}
		foreach (['menu'] as $k) {
			$input->get->remove($k);
		}
		foreach (['nav_action', 'nav_tree_order_json', 'nav_node_id', '_entries_item_locked'] as $k) {
			$input->post->remove($k);
		}
		$nav->deleteMenu($handle, true);
		if ($prevUser && $prevUser->id) {
			$users->setCurrentUser($prevUser);
		}
		$wire->errors(['clear' => true]);
	}
});

test('ProcessNavigation handles custom YAML InputfieldFileAjax uploads with IDOR checks, menu pipeline events, locked tree UI state, and node presence notifications', function (): void {
	$wire = wire();
	/** @var \ProcessWire\Navigation $nav */
	$nav = $wire->wire('navigation');
	/** @var \ProcessWire\ProcessNavigation $process */
	$process = $wire->modules->get('ProcessNavigation');
	$input = $wire->input;
	$session = $wire->session;
	$users = $wire->users;
	$config = $wire->config;
	$entries = $nav->entries();

	$prevUser = $users->getCurrentUser();
	$prevMethod = $_SERVER['REQUEST_METHOD'] ?? null;
	$prevDemo = $config->demo;
	$superuser = $users->get('roles=superuser, sort=id');
	if ($superuser && $superuser->id) {
		$users->setCurrentUser($superuser);
	}

	$suffix = substr(uniqid('', false), -6);
	$menuHandle = 'custom_upload_' . $suffix;
	$otherHandle = 'other_menu_' . $suffix;
	$yamlDir = rtrim((string) $config->paths->site, '/') . '/navigation';
	$yamlFile = "{$yamlDir}/{$menuHandle}.yaml";
	$yamlCreatedDir = false;
	$menuDef = null;
	$dispatchedEvents = [];
	$eventHookId = $wire->addHookAfter('Navigation::dispatchEvent', static function (\ProcessWire\HookEvent $event) use (&$dispatchedEvents): void {
		$dispatchedEvents[] = [
			'event' => (string) $event->arguments(0),
			'payload' => (array) $event->arguments(1),
		];
	});
	$lastRedirect = '';
	$redirectHookId = $wire->addHookBefore('Session::redirect', static function (\ProcessWire\HookEvent $event) use (&$lastRedirect): void {
		$lastRedirect = (string) $event->arguments(0);
		$event->replace = true;
	});

	$clearRequest = static function () use ($input): void {
		foreach (['menu', 'id', 'handle', 'parent', 'InputfieldFileAjax', 'entries_upload_uuid', 'entries_upload_type', 'entries_upload_field'] as $k) {
			$input->get->remove($k);
		}
		$input->post->removeAll();
		$_POST = [];
		unset($_SERVER['HTTP_X_FIELDNAME']);
	};

	try {
		if (!is_dir($yamlDir)) {
			mkdir($yamlDir, 0775, true);
			$yamlCreatedDir = true;
		}
		file_put_contents($yamlFile, <<<YAML
title: "Custom Media Menu"
maxDepth: 3
permission: navigation
fields:
  promo_banner:
    type: image
    label: "Promo Banner"
    maxFiles: 1
YAML);
		$nav->clearCache();

		$menuDef = $nav->menu($menuHandle);
		expect($menuDef)->not->toBeNull();
		$nav->saveMenu(['handle' => $otherHandle, 'title' => 'Other Isolation Menu']);

		$node = $nav->createNode($menuHandle, [
			'node_type' => 'url',
			'title' => 'Banner Node',
			'custom_url' => '/banner/',
		]);
		$nav->saveNode($node);

		$otherNode = $nav->createNode($otherHandle, [
			'node_type' => 'url',
			'title' => 'Foreign Node',
			'custom_url' => '/foreign/',
		]);
		$nav->saveNode($otherNode);

		// 1. NodeEditorFormBuilder injects uploadBaseUrl for custom YAML image fields
		$bpName = \Totoglu\Navigation\Schema\NavigationBlueprints::registerMenuNodeBlueprint($entries, $menuDef);
		$bp = $entries->registry()->get($bpName);
		$formBuilder = new \Totoglu\Navigation\Support\NodeEditorFormBuilder($nav);
		$wire->wire($formBuilder);
		$editForm = $formBuilder->buildForm($node, $bp, $menuDef, false, '', [
			'uploadBaseUrl' => '/processwire/setup/navigation/?menu=' . $menuHandle . '&id=' . $node->id,
		]);
		$bannerField = $editForm->getChildByName('promo_banner');
		$bannerPage = $bannerField?->val()?->page;
		$serializedEditForm = $formBuilder->serializeForm($editForm, $bp, $node, false);
		$serializedJson = json_encode($serializedEditForm, JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR);
		expect($bannerField)->not->toBeNull()
			->and($bannerPage)->toBeInstanceOf(\Totoglu\Entries\Media\VirtualFileHost::class)
			->and($bannerPage->editUrl())->toContain('setup/navigation/')
			->and($bannerPage->editUrl())->toContain($node->id)
			->and($serializedJson)->toContain('setup/navigation/');

		// 2. GET InputfieldFileAjax=1 is ignored; POST InputfieldFileAjax=1 handles uploads & blocks cross-menu IDOR
		$_SERVER['REQUEST_METHOD'] = 'GET';
		$input->get->set('menu', $menuHandle);
		$input->get->set('InputfieldFileAjax', '1');
		$input->get->set('entries_upload_uuid', $node->id);
		$input->get->set('entries_upload_field', 'promo_banner');
		$getAjaxWsRes = $process->execute();
		expect($getAjaxWsRes)->toContain('Navigation/Workspace');
		$clearRequest();

		$csrfName = (string) $session->CSRF->getTokenName();
		$csrfVal = (string) $session->CSRF->getTokenValue();

		$_SERVER['REQUEST_METHOD'] = 'POST';
		$_POST[$csrfName] = $csrfVal;
		$input->post->set($csrfName, $csrfVal);
		$input->get->set('menu', $menuHandle);
		$input->get->set('InputfieldFileAjax', '1');
		$input->get->set('entries_upload_uuid', $node->id);
		$input->get->set('entries_upload_field', 'promo_banner');
		$ajaxWsRes = $process->execute();
		expect($ajaxWsRes)->toBeString()
			->and($ajaxWsRes)->not->toContain('Navigation/Workspace');
		$clearRequest();

		// Invalid upload UUID still returns structured JSON upload error
		$_SERVER['REQUEST_METHOD'] = 'POST';
		$_POST[$csrfName] = $csrfVal;
		$input->post->set($csrfName, $csrfVal);
		$input->get->set('menu', $menuHandle);
		$input->get->set('InputfieldFileAjax', '1');
		$input->get->set('entries_upload_uuid', 'not-a-uuid');
		$input->get->set('entries_upload_field', 'promo_banner');
		$invalidUuidWs = json_decode($process->execute(), true);
		expect($invalidUuidWs)->toBeArray()
			->and($invalidUuidWs[0]['error'] ?? null)->toBeTrue()
			->and($invalidUuidWs[0]['message'] ?? '')->toContain('Invalid upload target');
		$clearRequest();

		// Cross-menu IDOR attempt (targeting $otherNode while mounted on $menuHandle) throws WirePermissionException
		$_SERVER['REQUEST_METHOD'] = 'POST';
		$_POST[$csrfName] = $csrfVal;
		$input->post->set($csrfName, $csrfVal);
		$input->get->set('menu', $menuHandle);
		$input->get->set('InputfieldFileAjax', '1');
		$input->get->set('entries_upload_uuid', $otherNode->id);
		$input->get->set('entries_upload_field', 'promo_banner');
		expect(fn () => $process->execute())->toThrow(\ProcessWire\WirePermissionException::class);
		$clearRequest();

		// Demo mode returns JSON upload error instead of executing upload
		$config->demo = true;
		$_SERVER['REQUEST_METHOD'] = 'POST';
		$_POST[$csrfName] = $csrfVal;
		$input->post->set($csrfName, $csrfVal);
		$input->get->set('menu', $menuHandle);
		$input->get->set('InputfieldFileAjax', '1');
		$input->get->set('entries_upload_uuid', $node->id);
		$input->get->set('entries_upload_field', 'promo_banner');
		$demoUpload = json_decode($process->execute(), true);
		expect($demoUpload[0]['error'] ?? null)->toBeTrue()
			->and($demoUpload[0]['message'] ?? '')->toContain('demo');
		$config->demo = $prevDemo;
		$clearRequest();

		// 3. Co-editor presence updates on both navigation:tree:{menu} and entry:{bp}:{id} after node mutation
		$react = \ProcessWire\React::instance($nav);
		$treePresenceKey = 'navigation:tree:' . $menuHandle;
		$nodePresenceKey = 'entry:' . $bp->name . ':' . $node->id;
		$treePresenceToken = $react->issuePresenceToken($treePresenceKey);
		$nodePresenceToken = $react->issuePresenceToken($nodePresenceKey);
		$treeInit = $react->handlePresenceAction(['action' => 'heartbeat', 'presenceToken' => $treePresenceToken, 'clientId' => 'nav-test-client']);
		$nodeInit = $react->handlePresenceAction(['action' => 'heartbeat', 'presenceToken' => $nodePresenceToken, 'clientId' => 'nav-test-client']);
		expect($treeInit['ok'] ?? false)->toBeTrue()
			->and($nodeInit['ok'] ?? false)->toBeTrue();

		$_SERVER['REQUEST_METHOD'] = 'POST';
		$_POST[$csrfName] = $csrfVal;
		$input->post->set($csrfName, $csrfVal);
		$input->get->set('menu', $menuHandle);
		$input->post->set('nav_action', 'saveDrawerNode');
		$input->post->set('nav_node_id', $node->id);
		$input->post->set('node_type', 'link');
		$input->post->set('title', 'Banner Node Presence Updated');
		$input->post->set('target_link_present', '1');
		$input->post->set('target_link', json_encode(['type' => 'url', 'url' => '/banner-v2/'], JSON_THROW_ON_ERROR));
		$process->execute();
		$clearRequest();

		$treePresencePoll = $react->handlePresenceAction(['action' => 'heartbeat', 'presenceToken' => $treePresenceToken, 'clientId' => 'nav-test-client']);
		$nodePresencePoll = $react->handlePresenceAction(['action' => 'heartbeat', 'presenceToken' => $nodePresenceToken, 'clientId' => 'nav-test-client']);
		expect((int) ($treePresencePoll['presence']['lastSaved']['version'] ?? 0))->toBeGreaterThan(0)
			->and((int) ($treePresencePoll['presence']['lastSaved']['savedAt'] ?? 0))->toBeGreaterThan(0)
			->and((int) ($nodePresencePoll['presence']['lastSaved']['version'] ?? 0))->toBeGreaterThan(0)
			->and((int) ($nodePresencePoll['presence']['lastSaved']['savedAt'] ?? 0))->toBeGreaterThan(0);

		$react->handlePresenceAction(['action' => 'leave', 'presenceToken' => $treePresenceToken, 'clientId' => 'nav-test-client']);
		$react->handlePresenceAction(['action' => 'leave', 'presenceToken' => $nodePresenceToken, 'clientId' => 'nav-test-client']);

		// 4. serializeTreeBranch exposes locked=true and disables draggable/canIndent/canOutdent for STATUS_LOCKED nodes
		$unlockedSibling = $nav->createNode($menuHandle, [
			'node_type' => 'url',
			'title' => 'First Row',
			'custom_url' => '/first-row/',
		]);
		$unlockedSibling->sort = 0;
		$nav->saveNode($unlockedSibling);

		$lockedNode = $entries->get($node->id);
		expect($lockedNode)->not->toBeNull();
		$lockedNode->sort = 1;
		$lockedNode->addStatus(\Totoglu\Entries\Entity\EntryItem::STATUS_LOCKED);
		$nav->saveNode($lockedNode);

		unset($_SERVER['REQUEST_METHOD']);
		$input->get->set('menu', $menuHandle);
		$process->execute();
		$inertia = $wire->modules->get('Inertia');
		$wsProps = ($inertia->getActiveResponse()?->toPageObject() ?? [])['props'] ?? [];
		$lockedRow = null;
		foreach ($wsProps['nodes'] ?? [] as $serializedRow) {
			if (($serializedRow['id'] ?? '') === $node->id) {
				$lockedRow = $serializedRow;
				break;
			}
		}
		expect($lockedRow)->not->toBeNull()
			->and($lockedRow['locked'] ?? null)->toBeTrue()
			->and($lockedRow['draggable'] ?? null)->toBeFalse()
			->and($lockedRow['canIndent'] ?? null)->toBeFalse()
			->and($lockedRow['canOutdent'] ?? null)->toBeFalse();

		// Duplicate on workspace action creates copy and emits flashMessage without flashError
		$_SERVER['REQUEST_METHOD'] = 'POST';
		$_POST[$csrfName] = $csrfVal;
		$input->post->set($csrfName, $csrfVal);
		$input->get->set('menu', $menuHandle);
		$input->post->set('nav_action', 'duplicateNode:' . $node->id);
		$process->execute();
		$dupProps = ($inertia->getActiveResponse()?->toPageObject() ?? [])['props'] ?? [];
		expect((string) ($dupProps['flashError'] ?? ''))->toBe('')
			->and((string) ($dupProps['flashMessage'] ?? ''))->not->toBeEmpty()
			->and(count($dupProps['nodes'] ?? []))->toBe(3);
		$clearRequest();

		// 5. Menu pipeline dispatches navigation.deleted on DB delete + PageTargetAdapter::extractPageIdFromValue handles canonical scalars
		$dispatchedEvents = [];
		$lastRedirect = '';
		$_SERVER['REQUEST_METHOD'] = 'POST';
		$_POST[$csrfName] = $csrfVal;
		$input->get->set('handle', $otherHandle);
		$input->post->set($csrfName, $csrfVal);
		$input->post->set('submit_save_menu', '1');
		$input->post->set('_entries_delete_confirm', '1');
		$process->executeEditMenu();
		$clearRequest();

		expect($nav->menu($otherHandle))->toBeNull()
			->and($lastRedirect)->not->toBeEmpty()
			->and(array_column($dispatchedEvents, 'event'))->toContain('navigation.deleted')
			->and(\Totoglu\Navigation\Resolution\PageTargetAdapter::extractPageIdFromValue('42'))->toBe(42)
			->and(\Totoglu\Navigation\Resolution\PageTargetAdapter::extractPageIdFromValue(99))->toBe(99)
			->and(\Totoglu\Navigation\Resolution\PageTargetAdapter::extractPageIdFromValue('[42]'))->toBe(0)
			->and(\Totoglu\Navigation\Resolution\PageTargetAdapter::extractPageIdFromValue(['id' => '99']))->toBe(0)
			->and(\Totoglu\Navigation\Resolution\PageTargetAdapter::extractPageIdFromValue('/about/'))->toBe(0);
	} finally {
		$config->demo = $prevDemo;
		$wire->removeHook($eventHookId);
		$wire->removeHook($redirectHookId);
		$clearRequest();
		if ($prevMethod === null) {
			unset($_SERVER['REQUEST_METHOD']);
		} else {
			$_SERVER['REQUEST_METHOD'] = $prevMethod;
		}
		try {
			$nav->deleteMenu($otherHandle, true);
			$unlockTypes = implode('|', \Totoglu\Navigation\Schema\NavigationBlueprints::registeredNodeTypes($entries, $menuDef));
			foreach ($entries->find('type=' . $unlockTypes . ', menu_handle=' . $menuHandle . ', include=all, limit=100') as $n) {
				if ($n instanceof \Totoglu\Entries\Entity\EntryItem && $n->hasStatus(\Totoglu\Entries\Entity\EntryItem::STATUS_LOCKED)) {
					$n->removeStatus(\Totoglu\Entries\Entity\EntryItem::STATUS_LOCKED);
					$entries->save($n);
				}
			}
			$nav->deleteMenu($menuHandle, true);
		} finally {
			if (is_file($yamlFile)) {
				@unlink($yamlFile);
			}
			if ($yamlCreatedDir && is_dir($yamlDir) && count(@scandir($yamlDir) ?: []) <= 2) {
				@rmdir($yamlDir);
			}
		}
		$nav->clearCache();
		if ($prevUser && $prevUser->id) {
			$users->setCurrentUser($prevUser);
		}
		$wire->errors(['clear' => true]);
	}
});
