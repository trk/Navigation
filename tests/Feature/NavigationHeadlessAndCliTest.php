<?php // __(file-not-translatable)

declare(strict_types=1);

use ProcessWire\Headless;
use ProcessWire\Language;
use ProcessWire\Navigation;
use Symfony\Component\Console\Input\ArrayInput;
use Symfony\Component\Console\Output\BufferedOutput;
use Totoglu\Headless\Context\TransformationContext;
use Totoglu\Headless\Http\HeadlessRequest;
use Totoglu\Navigation\Commands\MakeNavigationCommand;
use Totoglu\Navigation\Commands\NavigationClearCommand;
use Totoglu\Navigation\Commands\NavigationExportCommand;
use Totoglu\Navigation\Commands\NavigationImportCommand;
use Totoglu\Navigation\Commands\NavigationListCommand;
use function ProcessWire\bootNavigationForTesting;
use function ProcessWire\wire;

require_once dirname(__DIR__) . '/bootstrap.php';

beforeEach(function (): void {
	bootNavigationForTesting();
	/** @var Navigation $nav */
	$nav = wire('navigation');
	$nav->deleteMenu('headless_test', true);
	$nav->deleteMenu('cli_test', true);
	$nav->deleteMenu('uninstall_test_menu', true);
});

afterEach(function (): void {
	/** @var ?Navigation $nav */
	$nav = wire('navigation');
	if ($nav instanceof Navigation) {
		$nav->deleteMenu('headless_test', true);
		$nav->deleteMenu('cli_test', true);
		$nav->deleteMenu('uninstall_test_menu', true);
	}
});

test('NavigationHeadlessProvider exposes /navigation, /navigation/{handle}, breadcrumbs, reorder, OpenAPI 3.1, and TypeScript schemas', function (): void {
	/** @var Navigation $nav */
	$nav = wire('navigation');

	$headless = Headless::instance($nav);
	if (!$headless instanceof Headless) {
		$headless = new Headless();
		wire($headless);
		$headless->wired();
		$headless->init();
		$headless->ready();
	}

	\Totoglu\Navigation\Integration\Headless\Integration::attach($nav, $headless);

	// 1. OpenAPI 3.1 & TypeScript schema check (including pageIds on NavigationTree)
	$openApi = $headless->buildOpenApiSchema();
	expect($openApi['paths'])->toHaveKey('/api/v1/navigation')
		->and($openApi['paths'])->toHaveKey('/api/v1/navigation/{handle}')
		->and($openApi['paths'])->toHaveKey('/api/v1/navigation/{handle}/breadcrumbs')
		->and($openApi['paths'])->toHaveKey('/api/v1/navigation/{handle}/reorder');

	$provider = new \Totoglu\Navigation\Integration\Headless\NavigationHeadlessProvider($nav, wire('sanitizer'));
	$providerSchema = $provider->schema();
	$breadcrumbParamNames = array_column($providerSchema['/navigation/breadcrumbs']['get']['parameters'], 'name');
	expect($provider->componentSchemas()['NavigationTree']['properties'])->toHaveKey('pageIds')
		->and($provider->typeScript('navigation'))->toContain('pageIds: number[];')
		->and($breadcrumbParamNames)->toContain('prepend_home', 'include_current')
		->and($providerSchema['/navigation/{handle}/reorder']['post'])->toHaveKey('requestBody')
		->and($providerSchema['/navigation/{handle}/reorder']['post']['requestBody']['required'])->toBeTrue();

	// 2. Create menu and hierarchical nodes
	$nav->saveMenu([
		'handle' => 'headless_test',
		'title' => 'Headless Menu',
		'maxDepth' => 3,
	]);

	$n1 = $nav->createNode('headless_test', [
		'node_type' => 'page',
		'target_page' => 1,
		'title' => 'Home Link',
		'override_title' => true,
	]);
	$nav->saveNode($n1);

	$n2 = $nav->createNode('headless_test', [
		'node_type' => 'url',
		'title' => 'Docs Link',
		'custom_url' => '/docs/',
	]);
	$nav->saveNode($n2);

	// 3. GET /api/v1/navigation returns only sanitized public metadata (no internal permission/nodeBlueprint/source/entryId)
	$listRes = $headless->handle(new HeadlessRequest(
		method: 'GET',
		path: '/api/v1/navigation',
	));
	expect($listRes->status)->toBe(200)
		->and($listRes->data['total'])->toBeGreaterThanOrEqual(1);
	foreach (($listRes->data['menus'] ?? []) as $publicMenu) {
		expect($publicMenu)->toHaveKeys(['handle', 'title', 'description', 'icon', 'maxDepth', 'customFields'])
			->and($publicMenu)->not->toHaveKey('permission')
			->and($publicMenu)->not->toHaveKey('nodeBlueprint')
			->and($publicMenu)->not->toHaveKey('source')
			->and($publicMenu)->not->toHaveKey('entryId');
	}

	// 4. GET /api/v1/navigation/headless_test
	$treeRes = $headless->handle(new HeadlessRequest(
		method: 'GET',
		path: '/api/v1/navigation/headless_test',
		query: ['page_id' => '1'],
	));
	expect($treeRes->status)->toBe(200)
		->and($treeRes->data['menu']['handle'])->toBe('headless_test')
		->and($treeRes->data['nodes'])->toHaveCount(2)
		->and($treeRes->data['nodes'][0]['title'])->toBe('Home Link')
		->and($treeRes->data['nodes'][0]['isActive'])->toBeTrue();

	// 5. GET /api/v1/navigation/headless_test/breadcrumbs
	$crumbsRes = $headless->handle(new HeadlessRequest(
		method: 'GET',
		path: '/api/v1/navigation/headless_test/breadcrumbs',
		query: ['page_id' => '1'],
	));
	expect($crumbsRes->status)->toBe(200)
		->and($crumbsRes->data)->toHaveKeys(['breadcrumbs', 'schema'])
		->and($crumbsRes->data['schema']['@type'])->toBe('BreadcrumbList');

	// 6. Scope enforcement: token without navigation:read is rejected on GET; read-only token cannot reorder
	$superuser = wire('users')->get('roles=superuser');
	$unrelatedJwt = $headless->issueJwtToken($superuser, ['pages:read']);
	$forbiddenReadRes = $headless->handle(new HeadlessRequest(
		method: 'GET',
		path: '/api/v1/navigation/headless_test',
		headers: ['Authorization' => 'Bearer ' . $unrelatedJwt],
	));
	expect($forbiddenReadRes->status)->toBe(403);

	$readOnlyJwt = $headless->issueJwtToken($superuser, ['navigation:read']);
	$allowedReadRes = $headless->handle(new HeadlessRequest(
		method: 'GET',
		path: '/api/v1/navigation/headless_test',
		headers: ['Authorization' => 'Bearer ' . $readOnlyJwt],
	));
	expect($allowedReadRes->status)->toBe(200);

	$forbiddenReorderRes = $headless->handle(new HeadlessRequest(
		method: 'POST',
		path: '/api/v1/navigation/headless_test/reorder',
		headers: ['Authorization' => 'Bearer ' . $readOnlyJwt],
		body: [
			'nodes' => [
				['id' => $n2->id, 'parent_id' => '', 'sort' => 0],
				['id' => $n1->id, 'parent_id' => $n2->id, 'sort' => 0],
			],
		],
	));
	expect($forbiddenReorderRes->status)->toBe(403)
		->and($nav->tree('headless_test')->nodes()[0]->id)->toBe($n1->id);

	// 7. POST /api/v1/navigation/headless_test/reorder with navigation:write (canonical flat payload)
	$writeJwt = $headless->issueJwtToken($superuser, ['navigation:write']);
	$reorderRes = $headless->handle(new HeadlessRequest(
		method: 'POST',
		path: '/api/v1/navigation/headless_test/reorder',
		headers: ['Authorization' => 'Bearer ' . $writeJwt],
		body: [
			'nodes' => [
				['id' => $n2->id, 'parent_id' => '', 'sort' => 0],
				['id' => $n1->id, 'parent_id' => $n2->id, 'sort' => 0],
			],
		],
	));
	expect($reorderRes->status)->toBe(200)
		->and($reorderRes->data['updated'])->toBe(2)
		->and($nav->tree('headless_test')->nodes()[0]->id)->toBe($n2->id)
		->and($nav->tree('headless_test')->nodes()[0]->children()[0]->id)->toBe($n1->id);

	// 8. POST /api/v1/navigation/{handle}/reorder blocks moving STATUS_LOCKED nodes (422) and demo mode (403)
	$lockedItem = $nav->entries()->get($n1->id);
	expect($lockedItem)->not->toBeNull();
	$lockedItem->addStatus(\Totoglu\Entries\Entity\EntryItem::STATUS_LOCKED);
	$nav->saveNode($lockedItem);

	$lockedReorderRes = $headless->handle(new HeadlessRequest(
		method: 'POST',
		path: '/api/v1/navigation/headless_test/reorder',
		headers: ['Authorization' => 'Bearer ' . $writeJwt],
		body: [
			'nodes' => [
				[
					'id' => $n1->id,
					'parent_id' => '',
					'sort' => 0,
				],
				[
					'id' => $n2->id,
					'parent_id' => '',
					'sort' => 1,
				],
			],
		],
	));
	expect($lockedReorderRes->status)->toBe(422)
		->and($lockedReorderRes->errors[0]['code'] ?? '')->toBe('validation_error')
		->and($lockedReorderRes->errors[0]['message'] ?? '')->toContain('locked');

	$lockedItem->removeStatus(\Totoglu\Entries\Entity\EntryItem::STATUS_LOCKED);
	$nav->entries()->save($lockedItem);

	$config = wire('config');
	$prevDemo = $config->demo;
	$config->demo = true;
	try {
		$demoReorderRes = $headless->handle(new HeadlessRequest(
			method: 'POST',
			path: '/api/v1/navigation/headless_test/reorder',
			headers: ['Authorization' => 'Bearer ' . $writeJwt],
			body: [
				'nodes' => [
					['id' => $n1->id, 'parent_id' => '', 'sort' => 0],
					['id' => $n2->id, 'parent_id' => '', 'sort' => 1],
				],
			],
		));
		expect($demoReorderRes->status)->toBe(403)
			->and($demoReorderRes->errors[0]['code'] ?? '')->toBe('demo_mode');
	} finally {
		$config->demo = $prevDemo;
	}
});

test('NavigationHeadlessProvider forwards TransformationContext::$language on tree and breadcrumbs requests', function (): void {
	/** @var Navigation $nav */
	$nav = wire('navigation');
	$languages = wire('languages');
	$user = wire('user');
	$home = wire('pages')->get(1);

	$secondaryLang = null;
	if ($languages !== null) {
		foreach ($languages as $lang) {
			if ($lang instanceof Language && !$lang->isDefault()) {
				$secondaryLang = $lang;
				break;
			}
		}
	}
	expect($secondaryLang)->toBeInstanceOf(Language::class);

	$prevUserLang = $user->language ?? null;
	$hookId = null;

	try {
		if ($languages !== null) {
			$user->language = $languages->getDefault();
		}

		$nav->saveMenu([
			'handle' => 'headless_test',
			'title' => 'Headless Localized Menu',
			'maxDepth' => 3,
		]);

		$node = $nav->createNode('headless_test', [
			'node_type' => 'page',
			'target_page' => (int) $home->id,
			'title' => [
				'default' => 'Home EN',
				'values' => [
					'default' => 'Home EN',
					$secondaryLang->name => 'Ana Sayfa TR',
				],
			],
			'override_title' => true,
		]);
		$nav->saveNode($node);

		$hookId = wire()->addHook('Page::localUrl', static function (\ProcessWire\HookEvent $event) use ($secondaryLang): void {
			$langArg = $event->arguments(0);
			$matched = ($langArg instanceof Language && (int) $langArg->id === (int) $secondaryLang->id)
				|| (is_string($langArg) && $langArg === $secondaryLang->name)
				|| (is_int($langArg) && $langArg === (int) $secondaryLang->id);
			if ($matched) {
				$event->return = '/' . $secondaryLang->name . '/';
			}
		});

		$provider = new \Totoglu\Navigation\Integration\Headless\NavigationHeadlessProvider($nav, wire('sanitizer'));
		$ctx = new TransformationContext(language: $secondaryLang);

		$treeRes = $provider->handle(
			'headless_test',
			new HeadlessRequest(method: 'GET', path: '/api/v1/navigation/headless_test', query: ['page_id' => '1']),
			$ctx
		);
		expect($treeRes->status)->toBe(200)
			->and($treeRes->data['nodes'][0]['title'] ?? '')->toBe('Ana Sayfa TR')
			->and($treeRes->data['nodes'][0]['url'] ?? '')->toBe('/' . $secondaryLang->name . '/');

		$crumbsRes = $provider->handle(
			'headless_test/breadcrumbs',
			new HeadlessRequest(method: 'GET', path: '/api/v1/navigation/headless_test/breadcrumbs', query: ['page_id' => '1']),
			$ctx
		);
		expect($crumbsRes->status)->toBe(200)
			->and($crumbsRes->data['breadcrumbs'][0]['title'] ?? '')->toBe('Ana Sayfa TR')
			->and($crumbsRes->data['breadcrumbs'][0]['url'] ?? '')->toBe('/' . $secondaryLang->name . '/');
	} finally {
		if ($hookId !== null) {
			wire()->removeHook($hookId);
		}
		if ($prevUserLang instanceof Language) {
			$user->language = $prevUserLang;
		}
	}
});

test('Navigation CLI commands scaffold, list, clear, export, and import menus cleanly', function (): void {
	/** @var Navigation $nav */
	$nav = wire('navigation');

	// 1. make:navigation --db --json
	$makeCmd = new MakeNavigationCommand();
	$makeOut = new BufferedOutput();
	$exitCode = $makeCmd->run(new ArrayInput([
		'handle' => 'cli_test',
		'--title' => 'CLI Test Menu',
		'--max-depth' => '4',
		'--db' => true,
		'--json' => true,
	]), $makeOut);

	expect($exitCode)->toBe(0);
	$makePayload = json_decode($makeOut->fetch(), true);
	expect($makePayload['ok'])->toBeTrue()
		->and($makePayload['data']['handle'])->toBe('cli_test')
		->and($nav->menu('cli_test')?->maxDepth)->toBe(4);

	$node = $nav->createNode('cli_test', [
		'node_type' => 'url',
		'title' => 'CLI Node',
		'custom_url' => '/cli-node/',
	]);
	$nav->saveNode($node);

	// 2. navigation:list --json
	$listCmd = new NavigationListCommand();
	$listOut = new BufferedOutput();
	expect($listCmd->run(new ArrayInput(['--json' => true]), $listOut))->toBe(0);
	$listPayload = json_decode($listOut->fetch(), true);
	expect($listPayload['ok'])->toBeTrue()
		->and($listPayload['data']['total'])->toBeGreaterThanOrEqual(1);

	// 3. navigation:clear --menu=cli_test --json
	$clearCmd = new NavigationClearCommand();
	$clearOut = new BufferedOutput();
	expect($clearCmd->run(new ArrayInput(['--menu' => 'cli_test', '--json' => true]), $clearOut))->toBe(0);
	$clearPayload = json_decode($clearOut->fetch(), true);
	expect($clearPayload['data']['cleared'])->toBe('cli_test');

	// 4. navigation:export & navigation:import
	$tmpFile = sys_get_temp_dir() . '/nav-cli-export-' . uniqid() . '.json';
	try {
		$exportCmd = new NavigationExportCommand();
		$exportOut = new BufferedOutput();
		expect($exportCmd->run(new ArrayInput([
			'path' => $tmpFile,
			'--menu' => 'cli_test',
		]), $exportOut))->toBe(0);
		expect(is_file($tmpFile))->toBeTrue();

		$stdoutJsonOut = new BufferedOutput();
		expect($exportCmd->run(new ArrayInput([
			'--menu' => 'cli_test',
			'--stdout' => true,
			'--json' => true,
		]), $stdoutJsonOut))->toBe(0);
		$stdoutJsonPayload = json_decode($stdoutJsonOut->fetch(), true);
		expect($stdoutJsonPayload['ok'] ?? null)->toBeTrue()
			->and($stdoutJsonPayload['data']['menu'] ?? null)->toBe('cli_test')
			->and($stdoutJsonPayload['data']['bundle']['menus'][0]['menu']['handle'] ?? null)->toBe('cli_test');

		$nav->deleteMenu('cli_test', true);
		expect($nav->menu('cli_test'))->toBeNull();

		// Destructive --mode=replace with --json requires --force (CONFIRMATION_REQUIRED)
		$unconfirmedCmd = new NavigationImportCommand();
		$unconfirmedOut = new BufferedOutput();
		expect($unconfirmedCmd->run(new ArrayInput([
			'path' => $tmpFile,
			'--mode' => 'replace',
			'--json' => true,
		]), $unconfirmedOut))->toBe(1);
		$unconfirmedPayload = json_decode($unconfirmedOut->fetch(), true);
		expect($unconfirmedPayload['ok'])->toBeFalse()
			->and($unconfirmedPayload['error']['code'] ?? '')->toBe('CONFIRMATION_REQUIRED');

		// --dry-run previews counts without writing to the database
		$dryImportCmd = new NavigationImportCommand();
		$dryImportOut = new BufferedOutput();
		expect($dryImportCmd->run(new ArrayInput([
			'path' => $tmpFile,
			'--mode' => 'replace',
			'--dry-run' => true,
			'--json' => true,
		]), $dryImportOut))->toBe(0);
		$dryImportPayload = json_decode($dryImportOut->fetch(), true);
		expect($dryImportPayload['ok'])->toBeTrue()
			->and($dryImportPayload['data']['dryRun'] ?? null)->toBeTrue()
			->and($dryImportPayload['data']['menus'] ?? 0)->toBe(1)
			->and($dryImportPayload['data']['nodes'] ?? 0)->toBe(1)
			->and($nav->menu('cli_test'))->toBeNull();

		$importCmd = new NavigationImportCommand();
		$importOut = new BufferedOutput();
		expect($importCmd->run(new ArrayInput([
			'path' => $tmpFile,
			'--mode' => 'replace',
			'--force' => true,
			'--json' => true,
		]), $importOut))->toBe(0);

		$importPayload = json_decode($importOut->fetch(), true);
		expect($importPayload['ok'])->toBeTrue()
			->and($importPayload['data']['menus'])->toBe(1)
			->and($importPayload['data']['nodes'])->toBe(1)
			->and($nav->tree('cli_test')->nodes()[0]->title)->toBe('CLI Node');
	} finally {
		if (is_file($tmpFile)) {
			@unlink($tmpFile);
		}
	}

	// 5. make:navigation YAML escaping prevents newline key injection
	$yamlHandle = 'cli_yaml_escape_' . uniqid();
	$yamlPath = rtrim((string) wire('config')->paths->site, '/') . "/navigation/{$yamlHandle}.yaml";
	try {
		$escapeCmd = new MakeNavigationCommand();
		$escapeOut = new BufferedOutput();
		$injectedTitle = "Main Menu\"\npermission: superuser\nx: \"y";
		expect($escapeCmd->run(new ArrayInput([
			'handle' => $yamlHandle,
			'--title' => $injectedTitle,
			'--force' => true,
			'--json' => true,
		]), $escapeOut))->toBe(0);

		$parsedYaml = \Totoglu\Entries\Schema\YamlParser::parseFile($yamlPath);
		expect($parsedYaml)->toBeArray()
			->and($parsedYaml['title'] ?? null)->toBe($injectedTitle)
			->and($parsedYaml['permission'] ?? null)->toBe('navigation')
			->and($parsedYaml['fields']['subtitle']['inheritLanguage'] ?? null)->toBeTrue()
			->and($parsedYaml)->not->toHaveKey('x');
	} finally {
		if (is_file($yamlPath)) {
			@unlink($yamlPath);
		}
		$nav->clearCache($yamlHandle);
	}
});

test('Navigation boots and resolves menus cleanly when Headless is uninstalled', function (): void {
	$existing = wire('navigation');
	\Totoglu\Navigation\Integration\Headless\Integration::$simulateUninstalled = true;
	try {
		$isolated = new Navigation();
		wire($isolated);
		$isolated->wired();
		$isolated->init();

		expect($isolated->menus())->toBeArray();
	} finally {
		\Totoglu\Navigation\Integration\Headless\Integration::$simulateUninstalled = false;
		if ($existing instanceof Navigation) {
			$existing->wired();
			wire('modules')->set('Navigation', $existing);
		}
	}
});

test('Navigation install and uninstall lifecycle cleans up menus, nodes, blueprints, caches, logs, permissions, and fuel', function (): void {
	$composer = json_decode((string) file_get_contents(dirname(__DIR__, 2) . '/composer.json'), true);
	expect(array_key_exists('version', $composer))->toBeFalse()
		->and($composer['require']['trk/processwire-entries'] ?? null)->toBe('^1.0')
		->and($composer['require']['trk/processwire-react'] ?? null)->toBe('^1.0 || ^2.0');

	$existing = wire('navigation');
	/** @var Navigation $nav */
	$nav = $existing instanceof Navigation ? $existing : Navigation::instance();
	/** @var Entries $entries */
	$entries = wire('entries');
	$permissions = wire('permissions');
	$cache = wire('cache');
	$log = wire('log');

	$snapshot = [];
	\Totoglu\Navigation\Schema\NavigationBlueprints::register($entries, true);
	foreach ([\Totoglu\Navigation\Schema\NavigationBlueprints::TYPE_MENUS, \Totoglu\Navigation\Schema\NavigationBlueprints::TYPE_NODES] as $type) {
		foreach ($entries->find("type={$type}, include=all, limit=5000") as $item) {
			if ($item instanceof \Totoglu\Entries\Entity\EntryItem) {
				$snapshot[] = clone $item;
			}
		}
	}

	try {
		foreach ((require dirname(__DIR__, 2) . '/Navigation.info.php')['permissions'] as $permName => $permTitle) {
			$perm = $permissions->get($permName);
			if (!$perm || !$perm->id) {
				$perm = $permissions->add($permName);
				$perm->title = $permTitle;
				$permissions->save($perm);
			}
		}
		$nav->___install();
		expect((int) ($permissions->get('navigation')?->id ?? 0))->toBeGreaterThan(0)
			->and((int) ($permissions->get('navigation-admin')?->id ?? 0))->toBeGreaterThan(0);

		$nav->saveMenu([
			'handle' => 'uninstall_test_menu',
			'title' => 'Uninstall Test Menu',
		]);
		$node = $nav->createNode('uninstall_test_menu', [
			'node_type' => 'url',
			'title' => 'Uninstall Node',
			'custom_url' => '/uninstall/',
		]);
		$nav->saveNode($node);

		$cache->saveFor(Navigation::CACHE_NAMESPACE, 'uninstall_test', '1', 60);
		$log->save('navigation', 'uninstall_test_log');

		$countSyncHooks = static function () use ($nav): int {
			return count(wire('hooks')->getHooks(wire('pages'), 'savedPageOrField'))
				+ count(wire('hooks')->getHooks(wire('entries'), 'saved'))
				+ count(wire('hooks')->getHooks($nav, 'Navigation::dispatchEvent'));
		};

		$nav->init();
		$reactInstance = \ProcessWire\React::instance();
		$commandSearch = $reactInstance->commandSearch();
		$workspacesRegistry = $reactInstance->workspaces();
		$widgetsRegistry = $reactInstance->widgets();
		expect($commandSearch->has('navigation'))->toBeTrue()
			->and($workspacesRegistry->get('navigation'))->not->toBeNull()
			->and($widgetsRegistry->get('navigation-overview'))->not->toBeNull();
		$hooksActiveCount = $countSyncHooks();
		$nav->___uninstall();
		$hooksAfterUninstallCount = $countSyncHooks();

		$database = wire('database');
		$remainingItemsStmt = $database->prepare("SELECT COUNT(*) FROM `entries_items` WHERE `type` LIKE 'navigation-%'");
		$database->execute($remainingItemsStmt);
		$remainingHistStmt = $database->prepare("SELECT COUNT(*) FROM `entries_history` WHERE `type` LIKE 'navigation-%'");
		$database->execute($remainingHistStmt);

		expect($entries->registry()->has(\Totoglu\Navigation\Schema\NavigationBlueprints::TYPE_MENUS))->toBeFalse()
			->and($entries->registry()->has(\Totoglu\Navigation\Schema\NavigationBlueprints::TYPE_NODES))->toBeFalse()
			->and($commandSearch->has('navigation'))->toBeFalse()
			->and($workspacesRegistry->get('navigation'))->toBeNull()
			->and($widgetsRegistry->get('navigation-overview'))->toBeNull()
			->and($cache->getFor(Navigation::CACHE_NAMESPACE, 'uninstall_test'))->toBeNull()
			->and((int) ($permissions->get('navigation')?->id ?? 0))->toBe(0)
			->and((int) ($permissions->get('navigation-admin')?->id ?? 0))->toBe(0)
			->and(wire()->fuel->get('navigation'))->toBeNull()
			->and((int) $remainingItemsStmt->fetchColumn())->toBe(0)
			->and((int) $remainingHistStmt->fetchColumn())->toBe(0)
			->and($hooksAfterUninstallCount)->toBeLessThan($hooksActiveCount);

		// Calling init() after uninstall re-registers hooks cleanly without duplicating them
		$nav->wired();
		$nav->init();
		$hooksReinitCount = $countSyncHooks();
		$nav->init();
		expect($countSyncHooks())->toBe($hooksReinitCount)
			->and($hooksReinitCount)->toBeGreaterThan($hooksAfterUninstallCount);
	} finally {
		if ($existing instanceof Navigation) {
			$existing->wired();
			wire('modules')->set('Navigation', $existing);
			$existing->___install();
			$existing->init();
		} else {
			$nav->wired();
			wire('modules')->set('Navigation', $nav);
			$nav->___install();
			$nav->init();
		}
		foreach ((require dirname(__DIR__, 2) . '/Navigation.info.php')['permissions'] as $permName => $permTitle) {
			$perm = $permissions->get($permName);
			if (!$perm || !$perm->id) {
				$perm = $permissions->add($permName);
				$perm->title = $permTitle;
				$permissions->save($perm);
			}
		}
		\Totoglu\Navigation\Schema\NavigationBlueprints::register($entries, true);
		foreach ($snapshot as $restoredItem) {
			$entries->save($restoredItem);
		}
		$nav->clearCache();
	}
});
