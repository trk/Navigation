<?php // __(file-not-translatable)

declare(strict_types=1);

use Totoglu\Navigation\Entity\BreadcrumbItem;
use Totoglu\Navigation\Entity\MenuDefinition;
use Totoglu\Navigation\Entity\NavigationBreadcrumbs;
use Totoglu\Navigation\Entity\NavigationNode;
use Totoglu\Navigation\Entity\NavigationTree;
use Totoglu\Navigation\Schema\MenuRegistry;
use Totoglu\Navigation\Schema\NavigationBlueprints;
use function ProcessWire\bootNavigationForTesting;

require_once dirname(__DIR__) . '/bootstrap.php';

beforeEach(function (): void {
	bootNavigationForTesting();
});

test('MenuDefinition normalizes handles, clamps depth, and resolves node blueprint names', function (): void {
	$menu = MenuDefinition::fromArray('Main Header!', [
		'title' => 'Main Navigation',
		'maxDepth' => 99,
		'cacheTtl' => 1800,
		'fields' => [
			'badge_text' => [
				'type' => 'text',
				'label' => 'Badge Text',
			],
		],
	]);

	expect($menu->handle)->toBe('main-header')
		->and($menu->title)->toBe('Main Navigation')
		->and($menu->maxDepth)->toBe(10)
		->and($menu->cacheTtl)->toBe(1800)
		->and($menu->nodeBlueprintName())->toBe('navigation-node-main-header')
		->and($menu->isFileBacked())->toBeTrue();

	$simpleMenu = MenuDefinition::fromArray('footer_links', [
		'max_depth' => 8,
		'cache_ttl' => 120,
		'include_hidden_pages' => true,
	]);
	expect($simpleMenu->handle)->toBe('footer_links')
		->and($simpleMenu->title)->toBe('Footer Links')
		->and($simpleMenu->maxDepth)->toBe(3)
		->and($simpleMenu->cacheTtl)->toBe(3600)
		->and($simpleMenu->includeHiddenPages)->toBeFalse()
		->and($simpleMenu->nodeBlueprintName())->toBe(NavigationBlueprints::TYPE_NODES);

	$seed = $menu->toEntrySeedArray();
	expect($seed)->toMatchArray([
		'handle' => 'main-header',
		'title' => 'Main Navigation',
		'max_depth' => 10,
		'cache_ttl' => 1800,
		'include_hidden_pages' => false,
	]);

	$menusBlueprint = NavigationBlueprints::menusBlueprintDefinition();
	$nodesBlueprint = NavigationBlueprints::nodesBlueprintDefinition();
	expect($menusBlueprint['fields']['title']['useLanguages'] ?? false)->toBeFalse()
		->and($menusBlueprint['fields']['description']['useLanguages'] ?? false)->toBeFalse()
		->and($nodesBlueprint['fields']['title']['useLanguages'] ?? false)->toBeTrue()
		->and($nodesBlueprint['fields']['custom_url']['useLanguages'] ?? false)->toBeTrue();
});

test('NavigationNode and NavigationTree traverse hierarchy, ancestors, and active trails accurately', function (): void {
	$menu = MenuDefinition::fromArray('main', ['title' => 'Main']);

	$root = new NavigationNode(
		id: '01900000-0000-7000-8000-000000000001',
		menuHandle: 'main',
		parentId: '',
		type: 'page',
		title: 'Products',
		url: '/products/',
		depth: 0,
		pageId: 1010,
	);

	$child = new NavigationNode(
		id: '01900000-0000-7000-8000-000000000002',
		menuHandle: 'main',
		parentId: $root->id,
		type: 'page',
		title: 'Yachts',
		url: '/products/yachts/',
		depth: 1,
		pageId: 1020,
		customData: ['badge_text' => 'Hot'],
	);

	$grandChild = new NavigationNode(
		id: '01900000-0000-7000-8000-000000000003',
		menuHandle: 'main',
		parentId: $child->id,
		type: 'url',
		title: 'Catamarans',
		url: '/products/yachts/catamarans/',
		depth: 2,
	);

	$grandChild->setActive(true);
	$child->setActiveTrail(true);
	$root->setActiveTrail(true);

	$child->addChild($grandChild);
	$root->addChild($child);

	$tree = new NavigationTree($menu, [$root]);

	expect($tree->count())->toBe(1)
		->and($tree->totalCount())->toBe(3)
		->and($tree->findById($grandChild->id))->toBe($grandChild)
		->and($tree->findByPage(1020))->toBe($child)
		->and($tree->activeNode())->toBe($grandChild)
		->and($grandChild->ancestors())->toBe([$root, $child])
		->and($tree->activeTrail())->toBe([$root, $child, $grandChild])
		->and($child->getCustom('badge_text'))->toBe('Hot')
		->and($tree->toArray())->toHaveKeys(['menu', 'totalRootNodes', 'totalNodes', 'nodes'])
		->and($tree->toArray())->not->toHaveKey('totalCount');
});

test('NavigationBreadcrumbs exposes first, last, and array serialization', function (): void {
	$crumbs = new NavigationBreadcrumbs([
		new BreadcrumbItem('Home', '/', false, 1),
		new BreadcrumbItem('About', '/about/', true, 1002),
	]);

	expect($crumbs->count())->toBe(2)
		->and($crumbs->first()?->title)->toBe('Home')
		->and($crumbs->last()?->isCurrent)->toBeTrue()
		->and($crumbs->toArray())->toHaveCount(2);
});

test('MenuRegistry discovers YAML files, merges database menus, and registers hidden Entries blueprints', function (): void {
	$entries = bootNavigationForTesting();
	$tempDir = sys_get_temp_dir() . '/pw_nav_test_' . uniqid();
	mkdir($tempDir, 0777, true);

	file_put_contents($tempDir . '/header.yaml', <<<YAML
title: Header Menu
maxDepth: 4
fields:
  promo_label:
    type: text
    label: Promo Label
YAML);

	$registry = new MenuRegistry($entries, $tempDir);

	try {
		$menus = $registry->all();
		expect($menus)->toHaveKey('header')
			->and($menus['header']->maxDepth)->toBe(4)
			->and($entries->registry()->has('navigation-node-header'))->toBeTrue()
			->and($entries->registry()->get('navigation-node-header')?->hidden)->toBeTrue();

		// Create a DB menu and verify persistence + discovery
		$savedEntry = $registry->saveMenu([
			'handle' => 'footer_utility',
			'title' => 'Footer Utility',
			'maxDepth' => 2,
		]);
		expect($savedEntry->id)->not->toBe('');

		$freshMenus = $registry->all();
		expect($freshMenus)->toHaveKey('footer_utility')
			->and($freshMenus['footer_utility']->title)->toBe('Footer Utility')
			->and($freshMenus['footer_utility']->source)->toBe('db');

		expect($registry->deleteMenu('footer_utility'))->toBeTrue();
		expect($registry->has('footer_utility'))->toBeFalse();

		// Modifying YAML file with updated mtime invalidates cached discovery in a new MenuRegistry instance
		file_put_contents($tempDir . '/header.yaml', <<<YAML
title: Updated Header Menu
maxDepth: 5
YAML);
		touch($tempDir . '/header.yaml', time() + 10);
		clearstatcache();

		$freshRegistry = new MenuRegistry($entries, $tempDir);
		$reloadedMenus = $freshRegistry->all();
		expect($reloadedMenus['header']->title)->toBe('Updated Header Menu')
			->and($reloadedMenus['header']->maxDepth)->toBe(5);
	} finally {
		@unlink($tempDir . '/header.yaml');
		@rmdir($tempDir);
	}
});

test('Navigation init does not eagerly run menu discovery and encapsulates internal collaborators', function (): void {
	foreach (['menuRegistry', 'treeBuilder', 'treeCache', 'hierarchyManager', 'breadcrumbBuilder', 'pageSyncManager', 'porter'] as $internalMethod) {
		$ref = new \ReflectionMethod(\ProcessWire\Navigation::class, $internalMethod);
		expect($ref->isPublic())->toBeFalse("Expected Navigation::{$internalMethod}() to be non-public.");
	}

	$entries = \ProcessWire\wire('entries');
	$menuQueries = 0;
	$hookId = $entries->addHookBefore('find', static function (\ProcessWire\HookEvent $event) use (&$menuQueries): void {
		$selector = (string) $event->arguments(0);
		if (str_contains($selector, NavigationBlueprints::TYPE_MENUS)) {
			$menuQueries++;
		}
	});

	try {
		$nav = new \ProcessWire\Navigation();
		\ProcessWire\wire($nav);
		$nav->wired();
		$nav->init();

		expect($menuQueries)->toBe(0);

		$nav->menus();
		expect($menuQueries)->toBe(1);
	} finally {
		$entries->removeHook($hookId);
		$existing = \ProcessWire\Navigation::instance();
		$existing->wired();
	}
});

