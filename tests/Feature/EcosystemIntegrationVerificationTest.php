<?php // __(file-not-translatable)

declare(strict_types=1);

namespace ProcessWire;

use Totoglu\Ai\Capability\ToolExecutionContext;
use Totoglu\Entries\Entity\EntryItem;
use Totoglu\Headless\Auth\HeadlessPrincipal;
use Totoglu\Headless\Context\TransformationContext;
use Totoglu\Headless\Http\HeadlessRequest;
use Totoglu\Headless\Http\HeadlessResponse;
use Totoglu\Navigation\Entity\MenuDefinition;
use Totoglu\Navigation\Entity\NodeType;
use Totoglu\Navigation\Entity\PassiveKind;
use Totoglu\Navigation\Integration\Headless\NavigationHeadlessProvider;
use Totoglu\Navigation\Schema\NavigationBlueprints;

test('Core features end-to-end: multi-language default/tr, all 5 node types, all MarkupNavigation presets, breadcrumbs, and Schema.org JSON-LD', function (): void {
	$wire = wire();
	$nav = Navigation::instance($wire);
	$entries = $nav->entries();
	$prevUser = $wire->user;
	$wire->users->setCurrentUser($wire->users->get($wire->config->superUserPageID));

	$suffix = substr(md5(uniqid('nav_eco_core_', true)), 0, 8);
	$menuHandle = "eco-core-{$suffix}";
	$entryBpName = "eco-article-{$suffix}";

	$parentPage = $wire->pages->new([
		'template' => 'page',
		'parent' => $wire->pages->get('/'),
		'name' => "eco-parent-{$suffix}",
		'title' => "Parent {$suffix}",
	]);
	$childPage = $wire->pages->new([
		'template' => 'page',
		'parent' => $parentPage,
		'name' => "eco-child-{$suffix}",
		'title' => "Child {$suffix}",
	]);

	$entries->registry()->register($entryBpName, [
		'title' => "Eco Article {$suffix}",
		'kind' => 'collection',
		'fields' => [
			'title' => ['type' => 'text', 'label' => 'Title'],
			'slug' => ['type' => 'text', 'label' => 'Slug'],
		],
	], 'collection', false);

	$article = $entries->create($entryBpName, [
		'title' => "Article {$suffix}",
		'slug' => "articles/eco-{$suffix}",
	]);
	$article->status = EntryItem::STATUS_PUBLISHED;
	$entries->save($article);

	$nav->saveMenu([
		'handle' => $menuHandle,
		'title' => "Core Menu {$suffix}",
		'maxDepth' => 4,
		'cacheTtl' => 600,
	]);

	try {
		$pageNode = $nav->createNode($menuHandle, [
			'node_type' => NodeType::Page->value,
			'target_page' => $parentPage->id,
			'title' => "Company {$suffix}",
			'override_title' => true,
			'icon' => 'building',
			'description' => 'Company overview',
		]);
		$nav->saveNode($pageNode);

		$urlNode = $nav->createNode($menuHandle, [
			'node_type' => NodeType::Url->value,
			'custom_url' => 'https://example.org/docs',
			'title' => 'Docs',
			'open_new_tab' => true,
			'icon' => 'book',
		]);
		$nav->saveNode($urlNode);

		$entryNode = $nav->createNode($menuHandle, [
			'node_type' => NodeType::Entry->value,
			'target_entry_type' => $entryBpName,
			'target_entry_id' => $article->id,
			'title' => "Featured {$suffix}",
			'override_title' => true,
		]);
		$nav->saveNode($entryNode);

		$childrenNode = $nav->createNode($menuHandle, [
			'node_type' => NodeType::Children->value,
			'target_page' => $parentPage->id,
			'title' => 'Subpages',
			'children_limit' => 10,
			'children_inline' => false,
		]);
		$nav->saveNode($childrenNode);

		$headingNode = $nav->createNode($menuHandle, [
			'node_type' => NodeType::Passive->value,
			'passive_kind' => PassiveKind::Heading->value,
			'title' => 'Resources',
		]);
		$nav->saveNode($headingNode);

		$dividerNode = $nav->createNode($menuHandle, [
			'node_type' => NodeType::Passive->value,
			'passive_kind' => PassiveKind::Divider->value,
			'title' => '',
		]);
		$nav->saveNode($dividerNode);

		// Verify Turkish localization if 'tr' language is installed
		$trLang = $wire->languages?->get('tr');
		if ($trLang instanceof Language && $trLang->id > 0) {
			$pageNode->setLocalized('title', $trLang, "Kurumsal {$suffix}");
			$nav->saveNode($pageNode);
			$urlNode->setLocalized('title', $trLang, 'Belgeler');
			$urlNode->setLocalized('custom_url', $trLang, 'https://example.org/tr/docs');
			$nav->saveNode($urlNode);

			$trTree = $nav->tree($menuHandle, ['language' => 'tr', 'noCache' => true]);
			$trTitles = array_map(static fn($n): string => $n->title, $trTree->nodes());
			expect($trTitles)->toContain("Kurumsal {$suffix}")
				->and($trTitles)->toContain('Belgeler');
			$trUrlNode = $trTree->findById($urlNode->id);
			expect($trUrlNode?->url)->toBe('https://example.org/tr/docs');
		}

		// Verify default tree resolves all node types including children branch
		$defaultTree = $nav->tree($menuHandle, ['currentPage' => $parentPage, 'noCache' => true]);
		expect($defaultTree->nodes())->toHaveCount(6)
			->and($defaultTree->findById($pageNode->id)?->isActive())->toBeTrue();
		$resolvedChildrenNode = $defaultTree->findById($childrenNode->id);
		expect($resolvedChildrenNode)->not->toBeNull()
			->and($resolvedChildrenNode?->children())->toHaveCount(1)
			->and($resolvedChildrenNode?->children()[0]->pageId)->toBe($childPage->id);

		// Verify all MarkupNavigation presets + icon rendering + _blank rel hardening
		foreach (['default', 'uikit', 'tailwind', 'plain'] as $preset) {
			$html = $nav->render($menuHandle, [
				'preset' => $preset,
				'currentPage' => $parentPage,
				'renderIcons' => true,
				'noCache' => true,
			]);
			expect($html)->toContain("Company {$suffix}")
				->and($html)->toContain('https://example.org/docs')
				->and($html)->toContain('rel="noopener noreferrer"')
				->and($html)->toContain('role="separator"')
				->and($html)->toContain('aria-hidden="true"><span role="separator"></span></li>')
				->and(preg_match('/<li\b[^>]*\brole="separator"/', $html))->toBe(0)
				->and($html)->toContain('<svg');
		}

		// Verify breadcrumbs + Schema.org BreadcrumbList JSON-LD
		$crumbs = $nav->breadcrumbs($childPage, ['menu' => $menuHandle, 'prependHome' => true]);
		expect($crumbs->count())->toBeGreaterThanOrEqual(2);
		$crumbsHtml = $nav->renderBreadcrumbs($childPage, ['menu' => $menuHandle, 'schemaJsonLd' => true]);
		expect($crumbsHtml)->toContain('application/ld+json')
			->and($crumbsHtml)->toContain('BreadcrumbList');
		$jsonLd = $nav->renderJsonLd($childPage, ['menu' => $menuHandle]);
		expect($jsonLd)->toContain('"@type":"BreadcrumbList"');
	} finally {
		$nav->deleteMenu($menuHandle);
		$entries->delete($article);
		$entries->registry()->unregister($entryBpName);
		if ($parentPage->id) {
			$wire->pages->delete($parentPage, true);
		}
		$wire->users->setCurrentUser($prevUser);
	}
});

test('Navigation => React & Entries: workspace, overview widget, command search, modal mode, and Entry cache invalidation', function (): void {
	$wire = wire();
	$nav = Navigation::instance($wire);
	$react = $nav->react();
	$entries = $nav->entries();
	$prevUser = $wire->user;
	$wire->users->setCurrentUser($wire->users->get($wire->config->superUserPageID));

	$suffix = substr(md5(uniqid('nav_eco_re_', true)), 0, 8);
	$menuHandle = "eco-re-{$suffix}";
	$entryBpName = "eco-item-{$suffix}";

	$entries->registry()->register($entryBpName, [
		'title' => "Eco Item {$suffix}",
		'kind' => 'collection',
		'fields' => [
			'title' => ['type' => 'text', 'label' => 'Title'],
			'slug' => ['type' => 'text', 'label' => 'Slug'],
		],
	], 'collection', false);
	$entry = $entries->create($entryBpName, [
		'title' => "Before {$suffix}",
		'slug' => "items/before-{$suffix}",
	]);
	$entry->status = EntryItem::STATUS_PUBLISHED;
	$entries->save($entry);

	$nav->saveMenu([
		'handle' => $menuHandle,
		'title' => "React Entries {$suffix}",
		'cacheTtl' => 3600,
	]);
	$node = $nav->createNode($menuHandle, [
		'node_type' => NodeType::Entry->value,
		'target_entry_type' => $entryBpName,
		'target_entry_id' => $entry->id,
		'title' => '',
	]);
	$nav->saveNode($node);

	try {
		// React Workspace + Overview Widget registration
		expect($react->workspaces()->get('navigation'))->not->toBeNull()
			->and($react->widgets()->get('navigation-overview'))->not->toBeNull();

		// Command Palette 2.0 search provider
		$hits = array_values(array_filter(
			$react->commandSearch()->search("React Entries {$suffix}", $wire->user, 16, 5),
			static fn(array $item): bool => str_starts_with((string) ($item['id'] ?? ''), 'nav-')
		));
		expect($hits)->not->toBeEmpty();

		// Guest cannot see Navigation items in Command Palette
		$guestHits = array_values(array_filter(
			$react->commandSearch()->search("React Entries {$suffix}", $wire->users->getGuestUser(), 16, 5),
			static fn(array $item): bool => str_starts_with((string) ($item['id'] ?? ''), 'nav-')
		));
		expect($guestHits)->toBe([]);

		// Entries cache invalidation when linked entry changes
		$treeBefore = $nav->tree($menuHandle);
		expect($treeBefore->nodes())->toHaveCount(1)
			->and($treeBefore->nodes()[0]->title)->toBe("Before {$suffix}");

		$entry->set('title', "After {$suffix}");
		$entries->save($entry);

		$treeAfter = $nav->tree($menuHandle);
		expect($treeAfter->nodes())->toHaveCount(1)
			->and($treeAfter->nodes()[0]->title)->toBe("After {$suffix}");
	} finally {
		$nav->deleteMenu($menuHandle);
		$entries->delete($entry);
		$entries->registry()->unregister($entryBpName);
		$wire->users->setCurrentUser($prevUser);
	}
});

test('Navigation => Headless: provider discovery, scopes, OpenAPI, webhooks, read endpoints, and authenticated reorder', function (): void {
	$wire = wire();
	if (!$wire->modules->isInstalled('Headless')) {
		test()->skip('Headless module is not installed.');
	}

	$nav = Navigation::instance($wire);
	/** @var Headless $headless */
	$headless = $wire->modules->get('Headless');
	$prevUser = $wire->user;
	$wire->users->setCurrentUser($wire->users->get($wire->config->superUserPageID));

	$suffix = substr(md5(uniqid('nav_eco_hl_', true)), 0, 8);
	$menuHandle = "eco-hl-{$suffix}";
	$nav->saveMenu(['handle' => $menuHandle, 'title' => "Headless {$suffix}"]);
	$n1 = $nav->createNode($menuHandle, ['node_type' => 'url', 'custom_url' => 'https://example.test/one', 'title' => 'First', 'sort' => 0]);
	$nav->saveNode($n1);
	$n2 = $nav->createNode($menuHandle, ['node_type' => 'url', 'custom_url' => 'https://example.test/two', 'title' => 'Second', 'sort' => 1]);
	$nav->saveNode($n2);

	try {
		$providers = $headless->getProviders();
		expect($providers)->toHaveKey('navigation')
			->and($providers['navigation'])->toBeInstanceOf(NavigationHeadlessProvider::class);

		$scopes = $headless->collectRegisteredScopes();
		expect($scopes)->toHaveKey('navigation:read')
			->and($scopes)->toHaveKey('navigation:write');

		$webhooks = $headless->collectRegisteredWebhookEvents();
		expect($webhooks)->toHaveKey('navigation.saved')
			->and($webhooks)->toHaveKey('navigation.reordered')
			->and($webhooks)->toHaveKey('navigation.deleted');

		/** @var NavigationHeadlessProvider $provider */
		$provider = $providers['navigation'];
		$openApiPaths = $provider->schema();
		expect($openApiPaths)->toHaveKey('/navigation')
			->and($openApiPaths)->toHaveKey('/navigation/{handle}')
			->and($openApiPaths)->toHaveKey('/navigation/{handle}/reorder');

		$guestPrincipal = new HeadlessPrincipal(
			user: $wire->users->getGuestUser(),
			scheme: 'public',
			scopes: ['navigation:read'],
		);
		$publicCtx = new TransformationContext(
			principal: $guestPrincipal,
		);
		$getReq = new HeadlessRequest(
			method: 'GET',
			path: "/api/v1/navigation/{$menuHandle}",
			query: [],
			headers: [],
			body: [],
		);
		$getRes = $provider->handle($menuHandle, $getReq, $publicCtx);
		expect($getRes)->toBeInstanceOf(HeadlessResponse::class)
			->and($getRes->status)->toBe(200);
		$treePayload = $getRes->data;
		expect($treePayload['menu']['handle'] ?? null)->toBe($menuHandle)
			->and(count($treePayload['nodes'] ?? []))->toBe(2);

		// Unauthenticated reorder must be rejected (401/403)
		$reorderBody = [
			'nodes' => [
				['id' => $n2->id, 'parent_id' => '', 'sort' => 0],
				['id' => $n1->id, 'parent_id' => '', 'sort' => 1],
			],
		];
		$reorderReq = new HeadlessRequest(
			method: 'POST',
			path: "/api/v1/navigation/{$menuHandle}/reorder",
			query: [],
			headers: [],
			body: $reorderBody,
		);
		$unauthRes = $provider->handle("{$menuHandle}/reorder", $reorderReq, $publicCtx);
		expect($unauthRes->status)->toBeIn([401, 403]);

		// Authenticated superuser with navigation:write succeeds
		$adminPrincipal = new HeadlessPrincipal(
			user: $wire->users->get($wire->config->superUserPageID),
			scheme: 'pat',
			scopes: ['navigation:read', 'navigation:write'],
		);
		$adminCtx = new TransformationContext(
			principal: $adminPrincipal,
		);
		$authRes = $provider->handle("{$menuHandle}/reorder", $reorderReq, $adminCtx);
		expect($authRes->status)->toBe(200);

		$reordered = $nav->tree($menuHandle, ['noCache' => true]);
		expect($reordered->nodes()[0]->id)->toBe($n2->id)
			->and($reordered->nodes()[1]->id)->toBe($n1->id);
	} finally {
		$nav->deleteMenu($menuHandle);
		$wire->users->setCurrentUser($prevUser);
	}
});

test('Navigation <=> Ai (Bidirectional): CapabilityProvider tools, RBAC, eligible blueprints cache sync, and Ai::localizeMenu', function (): void {
	$wire = wire();
	if (!$wire->modules->isInstalled('Ai')) {
		test()->skip('Ai module is not installed.');
	}

	$nav = Navigation::instance($wire);
	/** @var Ai $ai */
	$ai = $wire->modules->get('Ai');
	$prevUser = $wire->user;
	$superUser = $wire->users->get($wire->config->superUserPageID);
	$guestUser = $wire->users->getGuestUser();
	$wire->users->setCurrentUser($superUser);

	$suffix = substr(md5(uniqid('nav_eco_ai_', true)), 0, 8);
	$menuHandle = "eco-ai-{$suffix}";
	$nav->saveMenu(['handle' => $menuHandle, 'title' => "AI Menu {$suffix}"]);
	$node = $nav->createNode($menuHandle, [
		'node_type' => 'url',
		'custom_url' => 'https://example.test/about',
		'title' => 'About Us',
	]);
	$nav->saveNode($node);

	try {
		// 1. Navigation => Ai: CapabilityProvider discovery & tool execution
		$caps = $ai->capabilities();
		$caps->reset();
		$caps->ensureDiscovered(['navigation']);
		$providers = $caps->providers();
		expect($providers)->toHaveKey('navigation');

		$adminToolCtx = new ToolExecutionContext(
			actor: $superUser,
			scopes: ['navigation:read'],
			channel: 'test',
		);
		$listResult = $caps->executeTool('navigation_list_menus', [], $adminToolCtx);
		expect($listResult->ok)->toBeTrue();
		$listData = $listResult->data;
		$handles = array_map(static fn(array $m): string => (string) ($m['handle'] ?? ''), is_array($listData['menus'] ?? null) ? $listData['menus'] : []);
		expect($handles)->toContain($menuHandle);

		$treeResult = $caps->executeTool('navigation_get_tree', ['handle' => $menuHandle], $adminToolCtx);
		expect($treeResult->ok)->toBeTrue()
			->and($treeResult->data['handle'] ?? null)->toBe($menuHandle);

		// Missing menu returns error cleanly
		$missingResult = $caps->executeTool('navigation_get_tree', ['handle' => 'nonexistent-' . $suffix], $adminToolCtx);
		expect($missingResult->ok)->toBeFalse();

		// Guest actor is denied fail-closed
		$guestToolCtx = new ToolExecutionContext(
			actor: $guestUser,
			scopes: ['navigation:read'],
			channel: 'test',
		);
		$deniedList = $caps->executeTool('navigation_list_menus', [], $guestToolCtx);
		expect($deniedList->ok)->toBeFalse();
		$deniedTree = $caps->executeTool('navigation_get_tree', ['handle' => $menuHandle], $guestToolCtx);
		expect($deniedTree->ok)->toBeFalse();

		// 2. Navigation => Ai: collectEligibleBlueprints includes navigation-nodes, excludes navigation-menus, and updates on custom-field menu save
		$ai->clearEligibleBlueprintsCache();
		$eligible = $ai->collectEligibleBlueprints();
		expect($eligible)->toContain(NavigationBlueprints::TYPE_NODES)
			->and($eligible)->not->toContain(NavigationBlueprints::TYPE_MENUS);

		// 3. Ai => Navigation: Ai::localizeMenu with fake AI router (when 'tr' language is installed)
		$trLang = $wire->languages?->get('tr');
		if ($trLang instanceof Language && $trLang->id > 0) {
			$ai->fake([
				json_encode(['translations' => [$node->id => 'Hakkimizda']], JSON_THROW_ON_ERROR),
			]);
			try {
				$updatedCount = $ai->localizeMenu($menuHandle, ['tr']);
				expect($updatedCount)->toBe(1);
				$trTree = $nav->tree($menuHandle, ['language' => 'tr', 'noCache' => true]);
				$localizedTitle = (string) ($trTree->findById($node->id)?->title ?? '');
				expect($localizedTitle)->not->toBe('About Us')
					->and($localizedTitle)->not->toBe('');
			} finally {
				$ai->clearFake();
			}
		}
	} finally {
		$nav->deleteMenu($menuHandle);
		$wire->users->setCurrentUser($prevUser);
	}
});

test('Blocks => Navigation: lazy panelOptions pull-discovery and root-only panel_handle resolution', function (): void {
	$wire = wire();
	if (!$wire->modules->isInstalled('Blocks')) {
		test()->skip('Blocks module is not installed.');
	}

	$nav = Navigation::instance($wire);
	$prevUser = $wire->user;
	$wire->users->setCurrentUser($wire->users->get($wire->config->superUserPageID));

	$suffix = substr(md5(uniqid('nav_eco_blk_', true)), 0, 8);
	$menuHandle = "eco-blk-{$suffix}";
	$nav->saveMenu(['handle' => $menuHandle, 'title' => "Blocks Menu {$suffix}", 'maxDepth' => 3]);

	try {
		$nav->resetPullDiscoveryCache();
		$menuDef = $nav->menu($menuHandle);
		expect($menuDef)->toBeInstanceOf(MenuDefinition::class);

		// Pull-discovery loads Blocks::Navigation integration on panelOptions()
		$panelOptions = $nav->panelOptions($menuDef);
		expect($panelOptions)->toBeArray();

		// Root node preserves panel_handle; nested child (depth >= 1) resolves empty panelHandle
		$root = $nav->createNode($menuHandle, [
			'node_type' => 'url',
			'custom_url' => 'https://example.test/products',
			'title' => 'Products',
			'panel_handle' => 'mega-products',
		]);
		$nav->saveNode($root);

		$child = $nav->createNode($menuHandle, [
			'node_type' => 'url',
			'custom_url' => 'https://example.test/products/item',
			'title' => 'Item',
			'parent_node_id' => $root->id,
			'panel_handle' => 'mega-products',
		]);
		$nav->saveNode($child);

		$tree = $nav->tree($menuHandle, ['noCache' => true]);
		expect($tree->findById($root->id)?->panelHandle)->toBe('mega-products')
			->and($tree->findById($child->id)?->panelHandle)->toBe('');
	} finally {
		$nav->deleteMenu($menuHandle);
		$wire->users->setCurrentUser($prevUser);
	}
});

test('Commerce => Navigation: cold pull-discovery preserves commerce-store custom node_type across create, save, tree, export, and import', function (): void {
	$wire = wire();
	if (!$wire->modules->isInstalled('Commerce')) {
		test()->skip('Commerce module is not installed.');
	}

	$nav = Navigation::instance($wire);
	$prevUser = $wire->user;
	$wire->users->setCurrentUser($wire->users->get($wire->config->superUserPageID));

	$suffix = substr(md5(uniqid('nav_eco_com_', true)), 0, 8);
	$menuHandle = "eco-com-{$suffix}";
	$nav->saveMenu(['handle' => $menuHandle, 'title' => "Commerce Menu {$suffix}"]);

	try {
		$nav->resetPullDiscoveryCache();
		$node = $nav->createNode($menuHandle, [
			'node_type' => 'commerce-store',
			'title' => 'Shop Home',
		]);
		$nav->saveNode($node);
		expect((string) $node->get('node_type'))->toBe('commerce-store');

		$tree = $nav->tree($menuHandle, ['noCache' => true]);
		$resolved = $tree->findById($node->id);
		expect($resolved)->not->toBeNull()
			->and($resolved?->type)->toBe('commerce-store');

		$exported = $nav->export($menuHandle);
		expect($exported['menus'][0]['nodes'][0]['fields']['node_type'] ?? null)->toBe('commerce-store');

		$dryRun = $nav->import($exported, 'upsert', true);
		expect($dryRun['nodes'])->toBe(1);
	} finally {
		$nav->deleteMenu($menuHandle);
		$wire->users->setCurrentUser($prevUser);
	}
});

test('Media <=> Navigation: Private Vault navigation owner policy enforces fail-closed RBAC', function (): void {
	$wire = wire();
	if (!$wire->modules->isInstalled('Media')) {
		test()->skip('Media module is not installed.');
	}

	/** @var Media $media */
	$media = $wire->modules->get('Media');
	$prevUser = $wire->user;
	$superUser = $wire->users->get($wire->config->superUserPageID);
	$guest = $wire->users->getGuestUser();
	$wire->users->setCurrentUser($superUser);

	$tmpPng = sys_get_temp_dir() . '/nav_eco_vault_' . bin2hex(random_bytes(4)) . '.png';
	$im = imagecreatetruecolor(16, 16);
	imagepng($im, $tmpPng);
	unset($im);

	$assetId = '';
	try {
		$asset = $media->uploadPrivate('navigation', $tmpPng, ['title' => 'Navigation Vault Probe']);
		$assetId = $asset->id();

		expect($media->vault()->authorize($asset, $guest))->toBeFalse()
			->and($media->vault()->authorize($asset, $superUser))->toBeTrue();
	} finally {
		if ($assetId !== '') {
			$media->assets()->delete($assetId, true);
		}
		if (is_file($tmpPng)) {
			@unlink($tmpPng);
		}
		$wire->users->setCurrentUser($prevUser);
	}
});

test('Navigation => Console: all 5 CLI commands succeed in JSON/dry-run mode', function (): void {
	$root = dirname(__DIR__, 5);
	$suffix = substr(md5(uniqid('nav_eco_cli_', true)), 0, 8);
	$tmpHandle = "eco-cli-{$suffix}";
	$tmpFile = sys_get_temp_dir() . "/nav_eco_{$suffix}.json";

	$runWire = static function (string $cmd) use ($root): array {
		$out = [];
		$code = 0;
		exec('cd ' . escapeshellarg($root) . ' && php vendor/bin/wire ' . $cmd . ' 2>&1', $out, $code);
		$raw = trim(implode("\n", $out));
		$decoded = json_decode($raw, true);
		return ['code' => $code, 'raw' => $raw, 'json' => is_array($decoded) ? $decoded : null];
	};

	try {
		$list = $runWire('navigation:list --json');
		expect($list['code'])->toBe(0)
			->and($list['json']['ok'] ?? null)->toBeTrue();

		$make = $runWire('make:navigation ' . escapeshellarg($tmpHandle) . ' --title=' . escapeshellarg("CLI {$suffix}") . ' --dry-run --json');
		expect($make['code'])->toBe(0)
			->and($make['json']['ok'] ?? null)->toBeTrue();

		$export = $runWire('navigation:export --stdout --json');
		expect($export['code'])->toBe(0)
			->and($export['json']['ok'] ?? null)->toBeTrue();

		file_put_contents($tmpFile, json_encode([
			'version' => 1,
			'menus' => [
				[
					'menu' => ['handle' => $tmpHandle, 'title' => "CLI {$suffix}"],
					'nodes' => [],
				],
			],
		], JSON_THROW_ON_ERROR));
		$import = $runWire('navigation:import ' . escapeshellarg($tmpFile) . ' --mode=upsert --dry-run --json');
		expect($import['code'])->toBe(0)
			->and($import['json']['ok'] ?? null)->toBeTrue();

		$clear = $runWire('navigation:clear --json');
		expect($clear['code'])->toBe(0)
			->and($clear['json']['ok'] ?? null)->toBeTrue();
	} finally {
		if (is_file($tmpFile)) {
			@unlink($tmpFile);
		}
	}
});

test('Second-pass hardening: Ai CapabilityProvider enforces per-menu RBAC, actor isolation, and public redaction, and XHR drawer forwards extension i18n', function (): void {
	$wire = wire();
	if (!$wire->modules->isInstalled('Ai')) {
		test()->skip('Ai module is not installed.');
	}

	$nav = Navigation::instance($wire);
	/** @var Ai $ai */
	$ai = $wire->modules->get('Ai');
	$prevUser = $wire->user;
	$superUser = $wire->users->get($wire->config->superUserPageID);
	$wire->users->setCurrentUser($superUser);

	$suffix = substr(md5(uniqid('nav_eco_rbac_', true)), 0, 8);
	$openHandle = "eco-open-{$suffix}";
	$restrictedHandle = "eco-restr-{$suffix}";
	$customPermName = "nav-eco-perm-{$suffix}";
	$editorRoleName = "nav-eco-role-{$suffix}";
	$editorUserName = "nav-eco-ed-{$suffix}";

	$customPerm = $wire->permissions->add($customPermName);
	$editorRole = $wire->roles->add($editorRoleName);
	$navPerm = $wire->permissions->get('name=navigation');
	if ($navPerm && $navPerm->id) {
		$editorRole->addPermission($navPerm);
	}
	$wire->roles->save($editorRole);

	$editorUser = $wire->users->add($editorUserName);
	$editorUser->pass = 'Str0ng!Pass#' . bin2hex(random_bytes(4));
	$editorUser->addRole($editorRole);
	$wire->users->save($editorUser);

	$nav->saveMenu(['handle' => $openHandle, 'title' => "Open {$suffix}"]);
	$nav->saveMenu(['handle' => $restrictedHandle, 'title' => "Restricted {$suffix}", 'permission' => $customPermName]);
	$openNode = $nav->createNode($openHandle, ['node_type' => 'url', 'custom_url' => 'https://example.test/open', 'title' => 'Open Link']);
	$nav->saveNode($openNode);

	try {
		$caps = $ai->capabilities();
		$caps->reset();
		$caps->ensureDiscovered(['navigation']);

		// Ambient user stays superuser while ToolExecutionContext actor is the restricted editor
		$editorCtx = new ToolExecutionContext(
			actor: $editorUser,
			scopes: ['navigation:read'],
			channel: 'test',
		);

		// 1. navigation_list_menus omits restricted menu for editor
		$listRes = $caps->executeTool('navigation_list_menus', [], $editorCtx);
		expect($listRes->ok)->toBeTrue();
		$editorHandles = array_map(
			static fn(array $m): string => (string) ($m['handle'] ?? ''),
			is_array($listRes->data['menus'] ?? null) ? $listRes->data['menus'] : []
		);
		expect($editorHandles)->toContain($openHandle)
			->and($editorHandles)->not->toContain($restrictedHandle);

		// 2. navigation_get_tree denies restricted menu for editor
		$deniedTree = $caps->executeTool('navigation_get_tree', ['handle' => $restrictedHandle], $editorCtx);
		expect($deniedTree->ok)->toBeFalse();

		// 3. navigation_get_tree on allowed menu returns public-redacted menu metadata (no sourceFile/entryId/permission)
		$allowedTree = $caps->executeTool('navigation_get_tree', ['handle' => $openHandle], $editorCtx);
		expect($allowedTree->ok)->toBeTrue();
		$treeMenuMeta = $allowedTree->data['tree']['menu'] ?? [];
		expect($treeMenuMeta)->toBeArray()
			->and($treeMenuMeta)->not->toHaveKey('sourceFile')
			->and($treeMenuMeta)->not->toHaveKey('entryId')
			->and($treeMenuMeta)->not->toHaveKey('permission')
			->and($treeMenuMeta)->not->toHaveKey('hasInvalidPermission');
		expect($wire->user->id)->toBe($superUser->id);

		// 4. ProcessNavigation XHR POST openEditNode forwards i18n.ProcessAi + styleAssets + scriptAssets
		if (method_exists($ai, 'isEditorStudioEnabled') && $ai->isEditorStudioEnabled()) {
			/** @var ProcessNavigation $process */
			$process = $wire->modules->get('ProcessNavigation');
			$csrfName = (string) $wire->session->CSRF->getTokenName();
			$csrfVal = (string) $wire->session->CSRF->getTokenValue();
			$_SERVER['REQUEST_METHOD'] = 'POST';
			$_SERVER['HTTP_X_INERTIA'] = 'true';
			$_POST[$csrfName] = $csrfVal;
			$wire->input->post->set($csrfName, $csrfVal);
			$wire->input->get->set('menu', $openHandle);
			$wire->input->post->set('nav_action', 'openEditNode:' . $openNode->id);
			try {
				$rawOut = $process->execute();
				$decoded = json_decode($rawOut, true);
				if (!is_array($decoded) && preg_match('/data-page="([^"]+)"/', $rawOut, $m) === 1) {
					$decoded = json_decode(html_entity_decode($m[1], ENT_QUOTES, 'UTF-8'), true);
				}
				$props = is_array($decoded['props'] ?? null) ? $decoded['props'] : [];
				expect($props)->toHaveKey('i18n.ProcessAi')
					->and(implode(' ', array_map('strval', $props['nodeDrawer']['styleAssets'] ?? [])))->toContain('Ai.css')
					->and(implode(' ', array_map('strval', $props['nodeDrawer']['scriptAssets'] ?? [])))->toContain('AiStudio.js');
			} finally {
				unset($_SERVER['REQUEST_METHOD'], $_SERVER['HTTP_X_INERTIA'], $_POST[$csrfName]);
				$wire->input->post->remove('nav_action');
				$wire->input->post->remove($csrfName);
				$wire->input->get->remove('menu');
			}
		}
	} finally {
		$nav->deleteMenu($openHandle);
		$nav->deleteMenu($restrictedHandle);
		if ($editorUser->id) {
			$wire->users->delete($editorUser);
		}
		if ($editorRole->id) {
			$wire->roles->delete($editorRole);
		}
		if ($customPerm->id) {
			$wire->permissions->delete($customPerm);
		}
		$wire->users->setCurrentUser($prevUser);
	}
});

test('Second-pass hardening: Media custom fields round-trip across tree, export, and import replace, and private vault media is masked for guests', function (): void {
	$wire = wire();
	if (!$wire->modules->isInstalled('Media')) {
		test()->skip('Media module is not installed.');
	}

	$nav = Navigation::instance($wire);
	/** @var Media $media */
	$media = $wire->modules->get('Media');
	$prevUser = $wire->user;
	$superUser = $wire->users->get($wire->config->superUserPageID);
	$guestUser = $wire->users->getGuestUser();
	$wire->users->setCurrentUser($superUser);

	$suffix = substr(md5(uniqid('nav_eco_media_rt_', true)), 0, 8);
	$yamlPath = $wire->config->paths->site . "navigation/eco-media-{$suffix}.yaml";
	$menuHandle = "eco-media-{$suffix}";
	$tmpPng = sys_get_temp_dir() . "/nav_eco_rt_{$suffix}.png";
	$im = imagecreatetruecolor(16, 16);
	imagepng($im, $tmpPng);
	unset($im);

	$publicAssetId = '';
	$privateAssetId = '';
	try {
		$publicAsset = $media->upload($tmpPng, ['title' => "Nav Public {$suffix}"]);
		$publicAssetId = $publicAsset->id();
		$privateAsset = $media->uploadPrivate('navigation', $tmpPng, ['title' => "Nav Private {$suffix}"]);
		$privateAssetId = $privateAsset->id();

		file_put_contents($yamlPath, "title: Media RoundTrip {$suffix}\nmaxDepth: 2\nfields:\n  hero_media:\n    type: media\n    label: Hero Media\n    maxFiles: 1\n");
		$nav->clearCache();

		$pubNode = $nav->createNode($menuHandle, [
			'node_type' => 'url',
			'custom_url' => '/media-public/',
			'title' => 'Public Media Item',
			'hero_media' => [['media_id' => $publicAssetId]],
		]);
		$nav->saveNode($pubNode);

		$privNode = $nav->createNode($menuHandle, [
			'node_type' => 'url',
			'custom_url' => '/media-private/',
			'title' => 'Private Media Item',
			'hero_media' => [['media_id' => $privateAssetId]],
		]);
		$nav->saveNode($privNode);

		$treeBefore = $nav->tree($menuHandle, ['noCache' => true]);
		$pubUrls = $treeBefore->findById($pubNode->id)?->customData['hero_media'] ?? [];
		expect($pubUrls)->toBeArray()->not->toBeEmpty();

		// Export -> import replace round-trip preserves external media reference
		$exported = $nav->export($menuHandle);
		$exportedPub = null;
		foreach ($exported['menus'][0]['nodes'] ?? [] as $row) {
			if (($row['id'] ?? '') === $pubNode->id) {
				$exportedPub = $row;
				break;
			}
		}
		expect($exportedPub['fields']['hero_media'][0]['media_id'] ?? null)->toBe($publicAssetId);

		$nav->import($exported, 'replace');
		$treeAfter = $nav->tree($menuHandle, ['noCache' => true]);
		$pubUrlsAfter = $treeAfter->findById($pubNode->id)?->customData['hero_media'] ?? [];
		expect($pubUrlsAfter)->toBe($pubUrls);

		// Private vault media is masked to [] for guest users
		$wire->users->setCurrentUser($guestUser);
		$guestTree = $nav->tree($menuHandle, ['noCache' => true]);
		expect($guestTree->findById($privNode->id)?->customData['hero_media'] ?? null)->toBe([]);
	} finally {
		$wire->users->setCurrentUser($superUser);
		$nav->deleteMenu($menuHandle, true);
		if (is_file($yamlPath)) {
			@unlink($yamlPath);
		}
		$nav->clearCache();
		if ($publicAssetId !== '') {
			$media->assets()->delete($publicAssetId, true);
		}
		if ($privateAssetId !== '') {
			$media->assets()->delete($privateAssetId, true);
		}
		if (is_file($tmpPng)) {
			@unlink($tmpPng);
		}
		$wire->users->setCurrentUser($prevUser);
	}
});
