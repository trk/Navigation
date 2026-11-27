<?php // __(file-not-translatable)

declare(strict_types=1);

use ProcessWire\HookEvent;
use ProcessWire\Page;
use ProcessWire\ProcessNavigation;
use ProcessWire\WireException;
use ProcessWire\Headless;
use ProcessWire\Navigation;
use Symfony\Component\Console\Input\ArrayInput;
use Symfony\Component\Console\Output\BufferedOutput;
use Totoglu\Entries\Entity\EntryItem;
use Totoglu\Entries\Language\EntryLanguageValue;
use Totoglu\Headless\Http\HeadlessRequest;
use Totoglu\Navigation\Commands\MakeNavigationCommand;
use Totoglu\Navigation\Commands\NavigationExportCommand;
use Totoglu\Navigation\Commands\NavigationImportCommand;
use Totoglu\Navigation\Contracts\NodeTargetResolverInterface;
use Totoglu\Navigation\Entity\MenuDefinition;
use Totoglu\Navigation\Entity\NavigationTree;
use Totoglu\Navigation\Resolution\ResolutionContext;
use Totoglu\Navigation\Resolution\ResolvedTarget;
use Totoglu\Navigation\Resolution\TreeBuilder;
use Totoglu\Navigation\Schema\MenuRegistry;
use Totoglu\Navigation\Schema\NavigationBlueprints;
use Totoglu\Navigation\Hierarchy\NodeHierarchyManager;
use Totoglu\Navigation\Hierarchy\NodePayloadMapper;
use Totoglu\Navigation\Support\NodeEditorFormBuilder;
use function ProcessWire\bootNavigationForTesting;
use function ProcessWire\wire;

require_once dirname(__DIR__) . '/bootstrap.php';

beforeEach(function (): void {
	bootNavigationForTesting();
	/** @var Navigation $nav */
	$nav = wire('navigation');
	foreach (['edge_test', 'edge_skip_test', 'edge_headless_test', 'edge_rbac_menu'] as $handle) {
		$nav->deleteMenu($handle, true);
	}
});

afterEach(function (): void {
	$users = wire('users');
	$superUser = $users->get((int) wire('config')->superUserPageID);
	if ($superUser && $superUser->id) {
		$users->setCurrentUser($superUser);
	}

	/** @var ?Navigation $nav */
	$nav = wire('navigation');
	if ($nav instanceof Navigation) {
		foreach (['edge_test', 'edge_skip_test', 'edge_headless_test', 'edge_rbac_menu'] as $handle) {
			$nav->deleteMenu($handle, true);
		}
	}

	$pages = wire('pages');
	foreach ($pages->find('name^=nav-edge-page-, include=all, sort=-id') as $testPage) {
		if ($testPage instanceof Page && $testPage->id > 1) {
			$pages->delete($testPage, true);
		}
	}
});

test('__invoke shortcut, custom NodeTargetResolverInterface adapter, and idempotent applyActiveContext work cleanly', function (): void {
	/** @var Navigation $nav */
	$nav = wire('navigation');

	$nav->saveMenu([
		'handle' => 'edge_test',
		'title' => 'Edge Invoke Menu',
		'maxDepth' => 3,
	]);

	$n1 = $nav->createNode('edge_test', [
		'node_type' => 'url',
		'title' => 'Alpha Route',
		'custom_url' => '/alpha-route/',
	]);
	$nav->saveNode($n1);

	$n2 = $nav->createNode('edge_test', [
		'node_type' => 'url',
		'title' => 'Beta Route',
		'custom_url' => '/beta-route/',
	]);
	$nav->saveNode($n2);

	// 1. Direct __invoke() shortcut
	$invokedTree = $nav('edge_test', ['currentUrl' => '/alpha-route/']);
	expect($invokedTree)->toBeInstanceOf(NavigationTree::class)
		->and($invokedTree->nodes())->toHaveCount(2)
		->and($invokedTree->nodes()[0]->isActive())->toBeTrue()
		->and($invokedTree->nodes()[1]->isActive())->toBeFalse();

	// 2. Re-applying active context onto the same tree resets previous active/trail states cleanly
	$treeBuilder = new TreeBuilder($nav->entries());
	wire($treeBuilder);
	$treeBuilder->applyActiveContext($invokedTree, null, '/beta-route/');
	expect($invokedTree->nodes()[0]->isActive())->toBeFalse()
		->and($invokedTree->nodes()[0]->isActiveTrail())->toBeFalse()
		->and($invokedTree->nodes()[1]->isActive())->toBeTrue()
		->and($invokedTree->nodes()[1]->isActiveTrail())->toBeTrue();

	// 3. Custom NodeTargetResolverInterface adapter registration
	$customAdapter = new class implements NodeTargetResolverInterface {
		public function supports(string $nodeType): bool
		{
			return $nodeType === 'url';
		}

		public function resolve(EntryItem $rawNode, ResolutionContext $context): ResolvedTarget
		{
			$rawUrl = trim((string) $rawNode->get('custom_url'));
			if (str_starts_with($rawUrl, '/custom-adapter/')) {
				return new ResolvedTarget(
					title: 'Adapted: ' . (string) $rawNode->get('title'),
					url: $rawUrl . '?via=adapter',
					visible: true,
					targetPublished: true,
				);
			}

			return new ResolvedTarget(
				title: (string) $rawNode->get('title'),
				url: $rawUrl !== '' ? $rawUrl : '#',
				visible: true,
				targetPublished: true,
			);
		}
	};

	try {
		$isolatedNav = new Navigation();
		wire($isolatedNav);
		$isolatedNav->registerAdapter($customAdapter);

		$adaptedNode = $nav->createNode('edge_test', [
			'node_type' => 'url',
			'title' => 'Marina Guide',
			'custom_url' => '/custom-adapter/marinas',
		]);
		$nav->saveNode($adaptedNode);

		$adaptedTree = $isolatedNav->tree('edge_test', ['noCache' => true]);
		$foundAdapted = $adaptedTree->findById($adaptedNode->id);
		expect($foundAdapted?->title)->toBe('Adapted: Marina Guide')
			->and($foundAdapted?->url)->toBe('/custom-adapter/marinas?via=adapter');
	} finally {
		$nav->wired();
	}
});

test('inline Page Children expansion splices frontend children cleanly without leaking synthetic nodes into admin workspace or parent options', function (): void {
	/** @var Navigation $nav */
	$nav = wire('navigation');
	$pages = wire('pages');
	$home = $pages->get(1);

	$section = $pages->new([
		'template' => 'page',
		'parent' => $home,
		'name' => 'nav-edge-page-section-' . uniqid(),
		'title' => 'Destinations',
	]);
	$pages->save($section);

	$child1 = $pages->new([
		'template' => 'page',
		'parent' => $section,
		'name' => 'nav-edge-page-gocek-' . uniqid(),
		'title' => 'Gocek Bays',
	]);
	$pages->save($child1);

	$child2 = $pages->new([
		'template' => 'page',
		'parent' => $section,
		'name' => 'nav-edge-page-bodrum-' . uniqid(),
		'title' => 'Bodrum Coast',
	]);
	$pages->save($child2);

	$nav->saveMenu([
		'handle' => 'edge_test',
		'title' => 'Inline Page Children Menu',
		'maxDepth' => 3,
	]);

	$staticNode = $nav->createNode('edge_test', [
		'node_type' => 'url',
		'title' => 'Home Link',
		'custom_url' => '/',
	]);
	$nav->saveNode($staticNode);

	$inlineChildren = $nav->createNode('edge_test', [
		'node_type' => 'children',
		'title' => 'Inline Destinations',
		'override_title' => true,
		'target_page' => $section->id,
		'children_sort_field' => 'id',
		'children_sort_dir' => 'asc',
		'children_limit' => 10,
		'children_inline' => true,
	]);
	$nav->saveNode($inlineChildren);

	$dropdownChildren = $nav->createNode('edge_test', [
		'node_type' => 'children',
		'title' => 'Dropdown Destinations',
		'override_title' => true,
		'target_page' => $section->id,
		'children_sort_field' => 'id',
		'children_sort_dir' => 'asc',
		'children_limit' => 10,
		'children_inline' => false,
	]);
	$nav->saveNode($dropdownChildren);

	// 1. Frontend tree splices inline Page Children directly at root level (depth 0)
	$frontendTree = $nav->tree('edge_test', ['noCache' => true]);
	$rootTitles = array_map(static fn ($n): string => $n->title, $frontendTree->nodes());
	expect($rootTitles)->toBe(['Home Link', 'Gocek Bays', 'Bodrum Coast', 'Dropdown Destinations'])
		->and($frontendTree->nodes()[3]->children())->toHaveCount(2);

	// 2. ProcessNavigation Workspace props exclude synthetic '-page-*' nodes from both editable tree rows and parent_node_id options
	$process = new ProcessNavigation();
	wire($process);
	$process->init();

	$input = wire('input');
	$session = wire('session');
	$prevMethod = $_SERVER['REQUEST_METHOD'] ?? null;
	unset($_SERVER['REQUEST_METHOD']);
	$input->get->set('menu', 'edge_test');
	$process->execute();

	$inertia = wire('modules')->get('Inertia');
	$pageObj = is_object($inertia) && method_exists($inertia, 'getActiveResponse')
		? ($inertia->getActiveResponse()?->toPageObject() ?? null)
		: null;
	$props = is_array($pageObj) ? ($pageObj['props'] ?? []) : [];

	$adminNodeIds = [];
	$walkAdmin = static function (array $rows) use (&$walkAdmin, &$adminNodeIds): void {
		foreach ($rows as $row) {
			$adminNodeIds[] = (string) $row['id'];
			if (!empty($row['children']) && is_array($row['children'])) {
				$walkAdmin($row['children']);
			}
		}
	};
	$walkAdmin($props['nodes'] ?? []);

	expect($adminNodeIds)->toBe([$staticNode->id, $inlineChildren->id, $dropdownChildren->id])
		->and($props)->not->toHaveKey('parentOptions')
		->and($props)->not->toHaveKey('quickParentId');

	// 3. ProcessNavigation Sheet drawer (openEditNode) excludes synthetic nodes, self, descendants, and depth-overflowing parents
	$childUnderStatic = $nav->createNode('edge_test', [
		'parent_node_id' => $staticNode->id,
		'node_type' => 'url',
		'title' => 'Nested Sublink',
		'custom_url' => '/sub/',
	]);
	$nav->saveNode($childUnderStatic);

	try {
		$csrfName = (string) $session->CSRF->getTokenName();
		$csrfVal = (string) $session->CSRF->getTokenValue();
		$_SERVER['REQUEST_METHOD'] = 'POST';
		$_POST[$csrfName] = $csrfVal;
		$input->post->set($csrfName, $csrfVal);
		$input->post->set('menu', 'edge_test');
		$input->post->set('nav_action', 'openEditNode:' . $staticNode->id);
		$process->execute();

		$drawerObj = is_object($inertia) && method_exists($inertia, 'getActiveResponse')
			? ($inertia->getActiveResponse()?->toPageObject() ?? null)
			: null;
		$drawerFormJson = (string) json_encode($drawerObj['props']['nodeDrawer']['form'] ?? [], JSON_THROW_ON_ERROR);

		expect($drawerFormJson)->not->toContain($inlineChildren->id . '-page-')
			->and($drawerFormJson)->not->toContain($dropdownChildren->id . '-page-')
			->and($drawerFormJson)->not->toContain($childUnderStatic->id);
	} finally {
		$input->get->remove('menu');
		$input->post->removeAll();
		$_POST = [];
		if ($prevMethod === null) {
			unset($_SERVER['REQUEST_METHOD']);
		} else {
			$_SERVER['REQUEST_METHOD'] = $prevMethod;
		}
	}
});

test('NodeHierarchyManager handles subtree depth spans, non-cascading promotion, sibling sort gaps/ties, and flat reorderTree payloads', function (): void {
	/** @var Navigation $nav */
	$nav = wire('navigation');
	$entries = $nav->entries();

	$nav->saveMenu([
		'handle' => 'edge_test',
		'title' => 'Hierarchy Precision Menu',
		'maxDepth' => 3,
	]);

	$first = $nav->createNode('edge_test', [
		'node_type' => 'url',
		'title' => 'First Root',
		'custom_url' => '/first/',
		'sort' => 0,
	]);
	$nav->saveNode($first);

	$middle = $nav->createNode('edge_test', [
		'node_type' => 'url',
		'title' => 'Middle Parent',
		'custom_url' => '/middle/',
		'sort' => 10,
	]);
	$nav->saveNode($middle);

	$last = $nav->createNode('edge_test', [
		'node_type' => 'url',
		'title' => 'Last Root',
		'custom_url' => '/last/',
		'sort' => 20,
	]);
	$nav->saveNode($last);

	$childA = $nav->createNode('edge_test', [
		'parent_node_id' => $middle->id,
		'node_type' => 'url',
		'title' => 'Child A',
		'custom_url' => '/middle/a/',
	]);
	$nav->saveNode($childA);

	$grandChildA1 = $nav->createNode('edge_test', [
		'parent_node_id' => $childA->id,
		'node_type' => 'url',
		'title' => 'Grandchild A1',
		'custom_url' => '/middle/a/1/',
	]);
	$nav->saveNode($grandChildA1);

	// 1. Subtree span protection: $middle has subtree span +2 (depth 0 -> 1 -> 2). Moving $middle under $first (depth 1 + span 2 = 3 >= maxDepth 3) must throw
	expect(fn () => $nav->moveNode($middle->id, $first->id))->toThrow(WireException::class);

	// 2. duplicateNode() with gapped sibling sorts (0, 10, 20) inserts clone immediately after $middle (before $last)
	$clonedMiddle = $nav->duplicateNode($middle->id);
	expect($clonedMiddle)->not->toBeNull();
	$rootOrderAfterDup = array_map(static fn ($n): string => $n->id, $nav->tree('edge_test')->nodes());
	expect($rootOrderAfterDup)->toBe([$first->id, $middle->id, $clonedMiddle?->id, $last->id]);
	if ($clonedMiddle !== null) {
		$nav->deleteNode($clonedMiddle->id, true);
	}

	// 3. deleteNode($middle->id, cascadeChildren: false) promotes $childA to root between $first and $last and recalculates $grandChildA1 depth to 1
	// Even if $middle had a corrupted stored node_depth in DB, promotion computes true depth from $parentOfTarget
	$middleReloaded = $entries->get($middle->id);
	$middleReloaded?->set('node_depth', 7);
	if ($middleReloaded !== null) {
		$entries->save($middleReloaded);
	}

	expect($nav->deleteNode($middle->id, false))->toBe(1);

	$treeAfterPromote = $nav->tree('edge_test', ['noCache' => true]);
	$rootTitlesAfterPromote = array_map(static fn ($n): string => $n->title, $treeAfterPromote->nodes());
	expect($rootTitlesAfterPromote)->toBe(['First Root', 'Child A', 'Last Root'])
		->and((int) $entries->get($childA->id)?->get('node_depth'))->toBe(0)
		->and((int) $entries->get($grandChildA1->id)?->get('node_depth'))->toBe(1)
		->and($treeAfterPromote->nodes()[1]->children()[0]->title)->toBe('Grandchild A1');

	// 4. Flat reorderTree payload + cycle and invalid parent_id rejection
	$updatedFlat = $nav->reorderTree('edge_test', [
		['id' => $last->id, 'parent_id' => '', 'sort' => 0],
		['id' => $first->id, 'parent_id' => $last->id, 'sort' => 0],
		['id' => $childA->id, 'parent_id' => '', 'sort' => 1],
		['id' => $grandChildA1->id, 'parent_id' => $childA->id, 'sort' => 0],
	]);
	expect($updatedFlat)->toBeGreaterThanOrEqual(2)
		->and($nav->tree('edge_test')->nodes()[0]->id)->toBe($last->id)
		->and($nav->tree('edge_test')->nodes()[0]->children()[0]->id)->toBe($first->id);

	// Cycle in reorderTree must throw WireException
	expect(fn () => $nav->reorderTree('edge_test', [
		['id' => $childA->id, 'parent_id' => $grandChildA1->id, 'sort' => 0],
		['id' => $grandChildA1->id, 'parent_id' => $childA->id, 'sort' => 0],
	]))->toThrow(WireException::class);

	// Unknown foreign parent_id in reorderTree must throw WireException
	expect(fn () => $nav->reorderTree('edge_test', [
		['id' => $last->id, 'parent_id' => '01950000-0000-7000-8000-999999999999', 'sort' => 0],
	]))->toThrow(WireException::class);
});

test('L2 WireCache hydration preserves entryKeys and childrenParentIds, and all mutations dispatch lifecycle events', function (): void {
	/** @var Navigation $nav */
	$nav = wire('navigation');
	$entries = $nav->entries();

	$dispatchedEvents = [];
	$hookId = $nav->addHookAfter('dispatchEvent', static function (HookEvent $event) use (&$dispatchedEvents): void {
		$dispatchedEvents[] = [
			'event' => (string) $event->arguments(0),
			'payload' => (array) $event->arguments(1),
		];
	});

	$entries->register('nav_edge_vessels', [
		'title' => 'Edge Vessels',
		'kind' => 'collection',
		'hidden' => false,
		'labelField' => 'title',
		'previewUrl' => '/vessels/{name}/',
		'fields' => [
			'title' => ['type' => 'text', 'label' => 'Title'],
		],
	], 'collection', true);

	$vessel = $entries->create('nav_edge_vessels', [
		'title' => 'S/Y Poseidon',
		'name' => 'sy-poseidon-' . uniqid(),
	]);
	$entries->save($vessel);

	try {
		$nav->saveMenu([
			'handle' => 'edge_test',
			'title' => 'Cached Events Menu',
			'maxDepth' => 3,
			'cacheTtl' => 3600,
		]);

		$n1 = $nav->createNode('edge_test', [
			'node_type' => 'entry',
			'target_entry_type' => 'nav_edge_vessels',
			'target_entry_id' => $vessel->id,
		]);
		$nav->saveNode($n1);

		$n2 = $nav->createNode('edge_test', [
			'node_type' => 'children',
			'title' => 'Dynamic Pages',
			'target_page' => 1,
			'children_limit' => 5,
		]);
		$nav->saveNode($n2);

		// Populate L2 WireCache
		$initialTree = $nav->tree('edge_test', ['currentUrl' => '/one/']);
		expect($initialTree->referencedEntryKeys())->not->toBeEmpty()
			->and($initialTree->childrenParentIds())->toContain(1);

		// Hydrate from L2 WireCache via a different currentUrl (misses L1, hits L2 fromArray)
		$l2HydratedTree = $nav->tree('edge_test', ['currentUrl' => '/two/']);
		expect($l2HydratedTree->referencedEntryKeys())->toContain(strtolower($vessel->id))
			->and($l2HydratedTree->childrenParentIds())->toContain(1);

		// Exercise indent, outdent, moveNodeSibling, moveNode, duplicateNode, reorderTree, import, deleteNode, deleteMenu
		$n3 = $nav->createNode('edge_test', [
			'node_type' => 'url',
			'title' => 'Third Sibling',
			'custom_url' => '/third/',
		]);
		$nav->saveNode($n3);

		$dispatchedEvents = [];
		expect($nav->indentNode($n3->id))->toBeTrue();
		expect($nav->outdentNode($n3->id))->toBeTrue();
		expect($nav->moveNodeSibling($n3->id, -1))->toBeTrue();
		expect($nav->moveNode($n3->id, $n1->id))->toBeTrue();
		$dup = $nav->duplicateNode($n1->id);
		expect($dup)->not->toBeNull();
		if ($dup !== null) {
			expect($nav->deleteNode($dup->id, true))->toBe(1);
		}

		$exported = $nav->export('edge_test');
		$nav->import($exported, 'upsert');
		$nav->deleteMenu('edge_test', true);

		$eventNames = array_column($dispatchedEvents, 'event');
		expect(array_values(array_filter($eventNames, static fn (string $e): bool => $e === 'navigation.reordered')))->toHaveCount(4)
			->and($eventNames)->toContain('navigation.saved')
			->and($eventNames)->toContain('navigation.deleted');
	} finally {
		$nav->removeHook($hookId);
		$entries->delete($vessel);
		$entries->registry()->unregister('nav_edge_vessels');
	}
});

test('MarkupNavigation presets, wrapper tags, dropdownAria, hybrid ancestor breadcrumbs, and standalone JSON-LD render accurately', function (): void {
	/** @var Navigation $nav */
	$nav = wire('navigation');
	$pages = wire('pages');
	$home = $pages->get(1);

	$services = $pages->new([
		'template' => 'page',
		'parent' => $home,
		'name' => 'nav-edge-page-services-' . uniqid(),
		'title' => 'Services',
	]);
	$pages->save($services);

	$charter = $pages->new([
		'template' => 'page',
		'parent' => $services,
		'name' => 'nav-edge-page-charter-' . uniqid(),
		'title' => 'Charter Management',
	]);
	$pages->save($charter);

	$nav->saveMenu([
		'handle' => 'edge_test',
		'title' => 'Markup Presets Menu',
		'maxDepth' => 3,
	]);

	$servicesNode = $nav->createNode('edge_test', [
		'node_type' => 'page',
		'target_page' => $services->id,
		'title' => 'Bespoke Services',
		'override_title' => true,
	]);
	$nav->saveNode($servicesNode);

	$childUrl = $nav->createNode('edge_test', [
		'parent_node_id' => $servicesNode->id,
		'node_type' => 'url',
		'title' => 'Brochure',
		'custom_url' => '/brochure.pdf',
	]);
	$nav->saveNode($childUrl);

	// 1. Tailwind, plain, wrapperless navTag='', aside navTag, disallowed navTag fallback, and dropdownAria=false
	$tailwindHtml = $nav->render('edge_test', ['preset' => 'tailwind']);
	expect($tailwindHtml)->toContain('flex items-center gap-6')
		->and($tailwindHtml)->toContain('aria-haspopup="true"');

	$plainWrapperless = $nav->render('edge_test', [
		'preset' => 'plain',
		'navTag' => '',
		'dropdownAria' => false,
	]);
	expect($plainWrapperless)->toStartWith('<ul')
		->and($plainWrapperless)->not->toContain('<nav')
		->and($plainWrapperless)->not->toContain('aria-haspopup');

	$sanitizedTagHtml = $nav->render('edge_test', ['navTag' => 'script']);
	expect($sanitizedTagHtml)->toStartWith('<nav ')
		->and($sanitizedTagHtml)->not->toContain('<script');

	$asideHtml = $nav->render('edge_test', ['navTag' => 'aside']);
	expect($asideHtml)->toStartWith('<aside ');

	// 2. Hybrid ancestor breadcrumbs: $charter is NOT in menu, but its parent $services IS in menu with custom label 'Bespoke Services'
	$crumbs = $nav->breadcrumbs($charter, [
		'menu' => 'edge_test',
		'homeLabel' => 'Start',
	]);
	$crumbTitles = array_map(static fn ($c): string => $c->title, $crumbs->items());
	expect($crumbTitles)->toBe(['Start', 'Bespoke Services', 'Charter Management'])
		->and($crumbs->last()?->isCurrent)->toBeTrue();

	// String shorthand + prependHome=false + includeCurrent=false + separator='/'
	$trimmedCrumbsHtml = $nav->renderBreadcrumbs($charter, [
		'menu' => 'edge_test',
		'prependHome' => false,
		'includeCurrent' => false,
		'separator' => '/',
	]);
	expect($trimmedCrumbsHtml)->toContain('Bespoke Services')
		->and($trimmedCrumbsHtml)->toContain('<a ')
		->and($trimmedCrumbsHtml)->not->toContain('aria-current="page"')
		->and($trimmedCrumbsHtml)->not->toContain('Charter Management')
		->and($trimmedCrumbsHtml)->not->toContain('nav-breadcrumb-sep');

	$sepHtml = $nav->renderBreadcrumbs($charter, [
		'menu' => 'edge_test',
		'separator' => '/',
	]);
	expect($sepHtml)->toContain('nav-breadcrumb-sep')
		->and($sepHtml)->toContain('/');

	// Standalone renderJsonLd() and NullPage safety
	$jsonLd = $nav->renderJsonLd($charter, ['menu' => 'edge_test']);
	expect($jsonLd)->toStartWith('<script type="application/ld+json">')
		->and($jsonLd)->toContain('Bespoke Services');

	$nullPage = $pages->newNullPage();
	expect($nav->breadcrumbs($nullPage)->isEmpty())->toBeTrue()
		->and($nav->renderBreadcrumbs($nullPage))->toBe('')
		->and($nav->renderJsonLd($nullPage))->toBe('');
});

test('PHP menu discovery, EntryLanguageValue sanitization, Porter skip mode, file-backed menu delete guard, and Workspace widget callbacks work cleanly', function (): void {
	/** @var Navigation $nav */
	$nav = wire('navigation');
	$entries = $nav->entries();

	$tempDir = sys_get_temp_dir() . '/nav_php_menu_' . uniqid();
	mkdir($tempDir, 0777, true);
	file_put_contents($tempDir . '/.hidden.yaml', "title: Hidden Dotfile\n");
	file_put_contents($tempDir . '/php_defined.php', <<<'PHP'
<?php
return [
	'title' => 'PHP Defined Menu',
	'maxDepth' => 4,
	'fields' => [
		'tagline' => [
			'type' => 'text',
			'label' => 'Tagline',
			'useLanguages' => true,
		],
	],
];
PHP);

	$registry = new MenuRegistry($entries, $tempDir);
	wire($registry);

	try {
		$discovered = $registry->all();
		expect($discovered)->toHaveKey('php_defined')
			->and($discovered)->not->toHaveKey('hidden')
			->and($discovered['php_defined']->title)->toBe('PHP Defined Menu')
			->and($discovered['php_defined']->maxDepth)->toBe(4);

		// Multi-language EntryLanguageValue sanitization (secondary locale javascript: URI must be neutralized to '#')
		$nav->addPath($tempDir);
		$mlUrl = EntryLanguageValue::importFromArray([
			'values' => [
				'default' => '/en/charters/',
				'tr' => 'javascript:alert(1)',
			],
		]);
		wire($mlUrl);

		$mlTitle = EntryLanguageValue::importFromArray([
			'values' => [
				'default' => 'Charters',
				'tr' => 'Mavi Yolculuk',
			],
		]);
		wire($mlTitle);

		$mlTagline = EntryLanguageValue::importFromArray([
			'values' => [
				'default' => 'Luxury Fleet',
				'tr' => 'Lüks Filo',
			],
		]);
		wire($mlTagline);

		$mlNode = $nav->createNode('php_defined', [
			'node_type' => 'url',
			'title' => $mlTitle,
			'custom_url' => $mlUrl,
			'tagline' => $mlTagline,
		]);
		$nav->saveNode($mlNode);

		$savedCustomUrl = $mlNode->getUnformatted('custom_url');
		expect($savedCustomUrl)->toBeInstanceOf(EntryLanguageValue::class)
			->and($savedCustomUrl->getLanguageValue('default'))->toBe('/en/charters/')
			->and($savedCustomUrl->getLanguageValue('tr'))->toBe('#');

		// Export + Import in 'skip' mode
		$exported = $nav->export('php_defined');
		$exported['menus'][0]['nodes'][] = [
			'id' => '01950000-0000-7000-8000-000000000888',
			'fields' => [
				'node_type' => 'url',
				'title' => 'Newly Appended Skip Node',
				'custom_url' => '/appended/',
			],
		];

		$skipStats = $nav->import($exported, 'skip');
		expect($skipStats['skipped'])->toBe(1)
			->and($skipStats['nodes'])->toBe(1)
			->and($nav->countNodes('php_defined'))->toBe(2);

		// Corrupt JSON throws WireException
		expect(fn () => $nav->import('{not-valid-json', 'upsert'))->toThrow(WireException::class);

		// File-backed YAML/PHP menu ignores crafted Delete-on-Save POST so nodes are never wiped
		$nav->saveMenu([
			'handle' => 'php_defined',
			'title' => 'Hybrid Override Title',
			'maxDepth' => 4,
		]);
		$process = new ProcessNavigation();
		wire($process);
		$process->init();

		$session = wire('session');
		$input = wire('input');
		$tokenName = $session->CSRF->getTokenName();
		$tokenValue = $session->CSRF->getTokenValue();
		$prevMethod = $_SERVER['REQUEST_METHOD'] ?? null;
		$_SERVER['REQUEST_METHOD'] = 'POST';
		$_POST[$tokenName] = $tokenValue;
		$input->post->set($tokenName, $tokenValue);
		$input->get->set('handle', 'php_defined');
		$input->post->set('submit_save_menu', '1');
		$input->post->set('_entries_delete_confirm', '1');

		try {
			$process->executeEditMenu();
			expect($nav->countNodes('php_defined'))->toBe(2);
		} finally {
			$input->post->remove('submit_save_menu');
			$input->post->remove('_entries_delete_confirm');
			$input->post->remove($tokenName);
			unset($_POST[$tokenName]);
			$input->get->set('handle', '');
			if ($prevMethod === null) {
				unset($_SERVER['REQUEST_METHOD']);
			} else {
				$_SERVER['REQUEST_METHOD'] = $prevMethod;
			}
		}

		// Verify ProcessReactWorkspace 'navigation' workspace stats & 'navigation-overview' widget callbacks
		$workspace = $nav->react();
		$registeredWs = $workspace->workspaces()->get('navigation');
		expect($registeredWs)->not->toBeNull();
		if (is_array($registeredWs) && isset($registeredWs['statsCallback']) && is_callable($registeredWs['statsCallback'])) {
			$stats = ($registeredWs['statsCallback'])();
			expect($stats)->toBeArray()
				->and($stats)->toHaveCount(2);
		}
	} finally {
		$nav->deleteMenu('php_defined', true);
		foreach ($entries->find('type=navigation-node-php-defined, include=all, limit=500') as $leftover) {
			$entries->delete($leftover);
		}
		$entries->registry()->unregister('navigation-node-php-defined');
		@unlink($tempDir . '/.hidden.yaml');
		@unlink($tempDir . '/php_defined.php');
		@rmdir($tempDir);
	}
});

test('NavigationHeadlessProvider enforces full HTTP status matrix (400/401/403/404/405/422) and CLI commands report structured errors', function (): void {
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

	$permissions = wire('permissions');
	$roles = wire('roles');
	$users = wire('users');
	$vipPerm = $permissions->add('nav-headless-vip-' . uniqid());
	$permissions->save($vipPerm);

	$limitedRole = $roles->add('nav-headless-role-' . uniqid());
	$wnPerm = $permissions->get('navigation');
	if ($wnPerm && $wnPerm->id) {
		$limitedRole->addPermission($wnPerm);
	}
	$roles->save($limitedRole);

	$limitedUser = $users->add('nav-headless-user-' . uniqid());
	$limitedUser->pass = 'TempPass123!@#';
	$limitedUser->addRole($limitedRole);
	$users->save($limitedUser);

	try {
		$nav->saveMenu([
			'handle' => 'edge_headless_test',
			'title' => 'Headless Edge Menu',
			'maxDepth' => 2,
		]);
		$nav->saveMenu([
			'handle' => 'edge_rbac_menu',
			'title' => 'Restricted Headless Menu',
			'permission' => $vipPerm->name,
		]);

		$n1 = $nav->createNode('edge_headless_test', [
			'node_type' => 'page',
			'target_page' => 1,
		]);
		$nav->saveNode($n1);

		$n2 = $nav->createNode('edge_headless_test', [
			'node_type' => 'url',
			'title' => 'Docs',
			'custom_url' => '/docs/',
		]);
		$nav->saveNode($n2);

		// 1. Global GET /api/v1/navigation/breadcrumbs
		$globalCrumbs = $headless->handle(new HeadlessRequest(
			method: 'GET',
			path: '/api/v1/navigation/breadcrumbs',
			query: ['page_id' => '1', 'prepend_home' => 'true', 'include_current' => 'true'],
		));
		expect($globalCrumbs->status)->toBe(200)
			->and($globalCrumbs->data['schema']['@type'])->toBe('BreadcrumbList');

		// 2. 405 Method Not Allowed checks (with valid auth header so gateway forwards mutating verbs to provider)
		$superuser = $users->get((int) wire('config')->superUserPageID);
		$superWriteJwt = $headless->issueJwtToken($superuser, ['navigation:write']);
		$authHeaders = ['Authorization' => 'Bearer ' . $superWriteJwt];

		expect($headless->handle(new HeadlessRequest(method: 'POST', path: '/api/v1/navigation', headers: $authHeaders))->status)->toBe(405)
			->and($headless->handle(new HeadlessRequest(method: 'POST', path: '/api/v1/navigation/breadcrumbs', headers: $authHeaders))->status)->toBe(405)
			->and($headless->handle(new HeadlessRequest(method: 'POST', path: '/api/v1/navigation/edge_headless_test', headers: $authHeaders))->status)->toBe(405)
			->and($headless->handle(new HeadlessRequest(method: 'POST', path: '/api/v1/navigation/edge_headless_test/breadcrumbs', headers: $authHeaders))->status)->toBe(405)
			->and($headless->handle(new HeadlessRequest(method: 'GET', path: '/api/v1/navigation/edge_headless_test/reorder'))->status)->toBe(405);

		// 3. 400 Invalid Handle & 404 Not Found checks
		expect($headless->handle(new HeadlessRequest(method: 'GET', path: '/api/v1/navigation/---'))->status)->toBe(400)
			->and($headless->handle(new HeadlessRequest(method: 'GET', path: '/api/v1/navigation/missing_menu_xyz'))->status)->toBe(404)
			->and($headless->handle(new HeadlessRequest(method: 'GET', path: '/api/v1/navigation/missing_menu_xyz/breadcrumbs'))->status)->toBe(404)
			->and($headless->handle(new HeadlessRequest(method: 'GET', path: '/api/v1/navigation/edge_headless_test/unknown_sub'))->status)->toBe(404);

		// 4. 401 Unauthorized on unauthenticated POST /reorder
		expect($headless->handle(new HeadlessRequest(
			method: 'POST',
			path: '/api/v1/navigation/edge_headless_test/reorder',
			body: ['nodes' => [['id' => $n1->id]]],
		))->status)->toBe(401);

		// 5. 403 Forbidden when authenticated user has navigation:write JWT scope but lacks ProcessWire menu permission
		$limitedWriteJwt = $headless->issueJwtToken($limitedUser, ['navigation:write']);
		expect($headless->handle(new HeadlessRequest(
			method: 'POST',
			path: '/api/v1/navigation/edge_rbac_menu/reorder',
			headers: ['Authorization' => 'Bearer ' . $limitedWriteJwt],
			body: ['nodes' => [['id' => $n1->id]]],
		))->status)->toBe(403);

		// 6. 422 Invalid / Bare-Array / Depth-Overflowing Payload on POST /reorder
		expect($headless->handle(new HeadlessRequest(
			method: 'POST',
			path: '/api/v1/navigation/edge_headless_test/reorder',
			headers: $authHeaders,
			body: ['nodes' => []],
		))->status)->toBe(422);

		expect($headless->handle(new HeadlessRequest(
			method: 'POST',
			path: '/api/v1/navigation/edge_headless_test/reorder',
			headers: ['Authorization' => 'Bearer ' . $superWriteJwt],
			body: [['id' => $n1->id]],
		))->status)->toBe(422);

		$n3 = $nav->createNode('edge_headless_test', [
			'node_type' => 'url',
			'title' => 'Third Level Overflow',
			'custom_url' => '/overflow/',
		]);
		$nav->saveNode($n3);

		// Menu maxDepth = 2, so flat payload nesting 3 levels deep (0 -> 1 -> 2) returns 422 validation_error
		$overflowRes = $headless->handle(new HeadlessRequest(
			method: 'POST',
			path: '/api/v1/navigation/edge_headless_test/reorder',
			headers: ['Authorization' => 'Bearer ' . $superWriteJwt],
			body: [
				'nodes' => [
					['id' => $n1->id, 'parent_id' => '', 'sort' => 0],
					['id' => $n2->id, 'parent_id' => $n1->id, 'sort' => 0],
					['id' => $n3->id, 'parent_id' => $n2->id, 'sort' => 0],
				],
			],
		));
		expect($overflowRes->status)->toBe(422);

		// 7. CLI structured error & --stdout branches
		$makeCmd = new MakeNavigationCommand();
		$badHandleOut = new BufferedOutput();
		expect($makeCmd->run(new ArrayInput(['handle' => '---', '--json' => true]), $badHandleOut))->toBe(1);
		expect(json_decode($badHandleOut->fetch(), true)['error']['code'] ?? '')->toBe('invalid_handle');

		$exportCmd = new NavigationExportCommand();
		$stdoutBuf = new BufferedOutput();
		expect($exportCmd->run(new ArrayInput(['--menu' => 'edge_headless_test', '--stdout' => true]), $stdoutBuf))->toBe(0);
		expect(json_decode($stdoutBuf->fetch(), true)['menus'][0]['menu']['handle'] ?? '')->toBe('edge_headless_test');

		$exportBadExtOut = new BufferedOutput();
		expect($exportCmd->run(new ArrayInput(['path' => sys_get_temp_dir() . '/nav-bad.php', '--json' => true]), $exportBadExtOut))->toBe(1);
		expect(json_decode($exportBadExtOut->fetch(), true)['error']['code'] ?? '')->toBe('invalid_extension');

		$importCmd = new NavigationImportCommand();
		$importBadExtOut = new BufferedOutput();
		expect($importCmd->run(new ArrayInput(['path' => '/etc/passwd', '--json' => true]), $importBadExtOut))->toBe(1);
		expect(json_decode($importBadExtOut->fetch(), true)['error']['code'] ?? '')->toBe('invalid_extension');

		expect(NavigationBlueprints::isNodeType('navigation-node-main'))->toBeTrue()
			->and(NavigationBlueprints::isNodeType('navigation-node-main, status=1'))->toBeFalse();

		$missingOut = new BufferedOutput();
		expect($importCmd->run(new ArrayInput(['path' => '/nonexistent/nav-missing.json', '--json' => true]), $missingOut))->toBe(1);
		expect(json_decode($missingOut->fetch(), true)['error']['code'] ?? '')->toBe('file_not_found');

		$corruptFile = sys_get_temp_dir() . '/nav-corrupt-' . uniqid() . '.json';
		file_put_contents($corruptFile, '{broken-json');
		try {
			$badModeOut = new BufferedOutput();
			expect($importCmd->run(new ArrayInput(['path' => $corruptFile, '--mode' => 'badmode', '--json' => true]), $badModeOut))->toBe(1);
			expect(json_decode($badModeOut->fetch(), true)['error']['code'] ?? '')->toBe('invalid_mode');

			$corruptOut = new BufferedOutput();
			expect($importCmd->run(new ArrayInput(['path' => $corruptFile, '--mode' => 'upsert', '--json' => true]), $corruptOut))->toBe(1);
			expect(json_decode($corruptOut->fetch(), true)['error']['code'] ?? '')->toBe('import_failed');
		} finally {
			@unlink($corruptFile);
		}
	} finally {
		if ($limitedUser->id) {
			$users->delete($limitedUser);
		}
		if ($limitedRole->id) {
			$roles->delete($limitedRole);
		}
		if ($vipPerm->id) {
			$permissions->delete($vipPerm);
		}
	}
});

test('InputfieldReactLink target_link round-trip, NodeEditorFormBuilder, and Workspace Sheet drawer actions work end to end', function (): void {
	/** @var Navigation $nav */
	$nav = wire('navigation');
	$entries = $nav->entries();
	$input = wire('input');

	$menu = new MenuDefinition(
		handle: 'edge_test',
		title: 'Hybrid Drawer Menu',
		maxDepth: 3,
	);
	$nav->saveMenu($menu);

	$otherMenu = new MenuDefinition(
		handle: 'edge_skip_test',
		title: 'Other Menu',
		maxDepth: 2,
	);
	$nav->saveMenu($otherMenu);

	// 1. Direct createNode() + hydrateLinkFieldFromNode() across page, email, tel, anchor, url
	$pageNode = $nav->createNode('edge_test', [
		'title' => 'Home CTA',
		'override_title' => true,
		'custom_attributes' => [
			['key' => 'data-track', 'value' => 'hero-cta'],
			['key' => 'title', 'value' => 'Visit Home'],
		],
		'target_link' => [
			'type' => 'page',
			'pageId' => 1,
			'query' => 'ref=nav',
			'anchor' => 'hero',
			'target' => '_blank',
			'rel' => 'sponsored',
		],
	]);
	$nav->saveNode($pageNode);

	expect($pageNode->get('node_type'))->toBe('page')
		->and((bool) $pageNode->get('open_new_tab'))->toBeTrue()
		->and((string) $pageNode->get('url_suffix'))->toBe('?ref=nav#hero');

	$hydratedPageLink = NodePayloadMapper::hydrateLinkFieldFromNode($pageNode);
	expect($hydratedPageLink['type'])->toBe('page')
		->and($hydratedPageLink['pageId'])->toBe(1)
		->and($hydratedPageLink['query'])->toBe('ref=nav')
		->and($hydratedPageLink['anchor'])->toBe('hero')
		->and($hydratedPageLink['target'])->toBe('_blank')
		->and($hydratedPageLink['rel'])->toBe('sponsored');

	$resolvedTree = $nav->tree('edge_test', ['noCache' => true]);
	$resolvedHomeNode = $resolvedTree->findById($pageNode->id);
	expect($resolvedHomeNode)->not->toBeNull()
		->and($resolvedHomeNode->url)->toContain('?ref=nav#hero')
		->and($resolvedHomeNode->openNewTab)->toBeTrue()
		->and($resolvedHomeNode->attributes['data-track'] ?? null)->toBe('hero-cta')
		->and($resolvedHomeNode->attributes['rel'] ?? null)->toBe('sponsored')
		->and($resolvedHomeNode->attributes['title'] ?? null)->toBe('Visit Home');

	$telNode = $nav->createNode('edge_test', [
		'title' => 'Call Desk',
		'target_link' => [
			'type' => 'tel',
			'url' => '+90 (555) 123-4567',
		],
	]);
	$nav->saveNode($telNode);
	expect($telNode->get('node_type'))->toBe('url')
		->and((string) $telNode->get('custom_url'))->toBe('tel:+905551234567')
		->and(NodePayloadMapper::hydrateLinkFieldFromNode($telNode)['type'])->toBe('tel')
		->and(NodePayloadMapper::hydrateLinkFieldFromNode($telNode)['url'])->toBe('+905551234567');

	// 2. NodeEditorFormBuilder hides duplicate target controls and exposes canonical node_type + target_link
	$bpName = NavigationBlueprints::registerMenuNodeBlueprint($entries, $menu);
	$blueprint = $entries->registry()->get($bpName);
	expect($blueprint)->not->toBeNull();

	$formBuilder = new NodeEditorFormBuilder($nav);
	$drawerForm = $formBuilder->buildForm($pageNode, $blueprint, $menu, false, '', [
		'actionUrl' => '/processwire/setup/navigation/',
	]);
	$serializedDrawerForm = $formBuilder->serializeForm($drawerForm, $blueprint, $pageNode, false);

	expect($drawerForm->getChildByName('target_link'))->not->toBeNull()
		->and((string) $drawerForm->getChildByName('target_page')?->getSetting('showIf'))->toBe('node_type=children')
		->and($drawerForm->getChildByName('passive_kind'))->toBeNull()
		->and($drawerForm->getChildByName('custom_url'))->toBeNull()
		->and($drawerForm->getChildByName('url_suffix'))->toBeNull()
		->and((string) $drawerForm->getChildByName('open_new_tab')?->getSetting('showIf'))->toBe('node_type=children')
		->and($serializedDrawerForm['values']['node_type'] ?? null)->toBe('link')
		->and($serializedDrawerForm['values']['nav_node_id'] ?? null)->toBe($pageNode->id);

	// Empty link + empty title returns inline validation error
	$csrf = wire('session')->CSRF;
	$csrfName = (string) $csrf->getTokenName();
	$csrfValue = (string) $csrf->getTokenValue();

	$prevMethod = $_SERVER['REQUEST_METHOD'] ?? null;
	$_SERVER['REQUEST_METHOD'] = 'POST';
	try {
		$_POST[$csrfName] = $csrfValue;
		$input->post->set($csrfName, $csrfValue);

		$blankItem = $entries->create($blueprint->name, ['menu_handle' => 'edge_test']);
		$blankForm = $formBuilder->buildForm($blankItem, $blueprint, $menu, true, '', [
			'actionUrl' => './',
		]);
		$emptyErrors = $formBuilder->populateFromInput($blankItem, $blueprint, $blankForm, $menu, [
			$csrfName => $csrfValue,
			'node_type' => 'link',
			'title' => '',
			'target_link_present' => '1',
			'target_link' => json_encode(['type' => 'url', 'url' => '']),
		]);
		expect($emptyErrors)->toHaveKey('target_link');

		// Empty heading title returns inline validation error, while divider does not require a title
		$headingErrors = $formBuilder->populateFromInput($blankItem, $blueprint, $blankForm, $menu, [
			$csrfName => $csrfValue,
			'node_type' => 'heading',
			'title' => '',
		]);
		expect($headingErrors)->toHaveKey('title');

		$dividerErrors = $formBuilder->populateFromInput($blankItem, $blueprint, $blankForm, $menu, [
			$csrfName => $csrfValue,
			'node_type' => 'divider',
			'title' => '',
		]);
		expect($dividerErrors)->toBe([]);

		// 3. ProcessNavigation Sheet drawer workflow (createNodeForm, openEditNode, IDOR guard, saveDrawerNode)
		$otherNode = $nav->createNode('edge_skip_test', [
			'node_type' => 'url',
			'title' => 'Foreign Node',
			'custom_url' => 'https://example.org',
		]);
		$nav->saveNode($otherNode);

		$process = new ProcessNavigation();
		wire($process);
		$process->init();

		$readProps = static function (): array {
			$inertia = wire('modules')->get('Inertia');
			$obj = is_object($inertia) && method_exists($inertia, 'getActiveResponse')
				? ($inertia->getActiveResponse()?->toPageObject() ?? null)
				: null;
			return is_array($obj) ? ($obj['props'] ?? []) : [];
		};

		unset($_SERVER['REQUEST_METHOD']);
		$input->get->set('menu', 'edge_test');
		$process->execute();
		$initialProps = $readProps();
		expect($initialProps['createNodeForm'])->toBeArray()
			->and($initialProps['nodeDrawer'])->toBeNull();

		// Cross-menu IDOR attempt on openEditNode must fail
		$_SERVER['REQUEST_METHOD'] = 'POST';
		$_POST[$csrfName] = $csrfValue;
		$input->post->set($csrfName, $csrfValue);
		$input->post->set('menu', 'edge_test');
		$input->post->set('nav_action', 'openEditNode:' . $otherNode->id);
		$process->execute();
		$idorProps = $readProps();
		expect($idorProps['nodeDrawer'])->toBeNull()
			->and($idorProps['flashError'])->toContain('not found in this menu');

		// Valid openEditNode hydrates nodeDrawer
		$input->post->set('nav_action', 'openEditNode:' . $pageNode->id);
		$process->execute();
		$editDrawerPayload = $readProps()['nodeDrawer'];
		expect($editDrawerPayload)->toBeArray()
			->and($editDrawerPayload['open'])->toBeTrue()
			->and($editDrawerPayload['isNew'])->toBeFalse()
			->and($editDrawerPayload['nodeId'])->toBe($pageNode->id);

		// Create new Email child node via saveDrawerNode
		$input->post->removeAll();
		$_POST[$csrfName] = $csrfValue;
		$input->post->set($csrfName, $csrfValue);
		$input->post->set('menu', 'edge_test');
		$input->post->set('nav_action', 'saveDrawerNode');
		$input->post->set('nav_node_id', '');
		$input->post->set('parent_node_id', $pageNode->id);
		$input->post->set('node_type', 'link');
		$input->post->set('title', 'Email Concierge');
		$input->post->set('target_link_present', '1');
		$input->post->set('target_link', json_encode([
			'type' => 'email',
			'url' => 'concierge@example.com',
			'query' => 'subject=Booking',
			'target' => '_self',
		]));

		$process->execute();
		$saveProps = $readProps();
		expect($saveProps['nodeDrawer'])->toBeNull()
			->and($saveProps['flashError'])->toBe('')
			->and($saveProps['flashMessage'])->toBe('Saved navigation item.');

		$treeAfterSave = $nav->tree('edge_test', ['noCache' => true]);
		$savedParent = $treeAfterSave->findById($pageNode->id);
		expect($savedParent)->not->toBeNull()
			->and($savedParent->children())->toHaveCount(1)
			->and($savedParent->children()[0]->title)->toBe('Email Concierge')
			->and($savedParent->children()[0]->url)->toBe('mailto:concierge@example.com?subject=Booking');

		// Attempting to link forbidden admin root (pageId: 2) via saveDrawerNode keeps Sheet open with error
		$input->post->removeAll();
		$_POST[$csrfName] = $csrfValue;
		$input->post->set($csrfName, $csrfValue);
		$input->post->set('menu', 'edge_test');
		$input->post->set('nav_action', 'saveDrawerNode');
		$input->post->set('nav_node_id', '');
		$input->post->set('parent_node_id', '');
		$input->post->set('node_type', 'link');
		$input->post->set('title', 'Forbidden Admin');
		$input->post->set('target_link_present', '1');
		$input->post->set('target_link', json_encode([
			'type' => 'page',
			'pageId' => 2,
		]));

		$process->execute();
		$errProps = $readProps();
		$errDrawerPayload = $errProps['nodeDrawer'];
		expect($errDrawerPayload)->toBeArray()
			->and($errDrawerPayload['open'])->toBeTrue()
			->and($errProps['flashError'])->toContain('Target page does not exist or is not viewable');

		// 4. ProcessReactWorkspace modern controls: InputfieldReactIcon, MarkupReactTab, RangeField, ToggleField, KeyValue keyPattern, and JSON Editor
		$customMenu = new MenuDefinition(
			handle: 'edge_rbac_menu',
			title: 'Custom Tabbed Menu',
			maxDepth: 3,
			fields: [
				'promo_badge' => [
					'type' => 'text',
					'label' => 'Promo Badge',
				],
			],
		);
		$nav->saveMenu($customMenu);

		$iconNode = $nav->createNode('edge_rbac_menu', [
			'title' => 'Explore Fleet',
			'icon' => 'compass',
			'promo_badge' => 'New',
			'target_link' => [
				'type' => 'url',
				'url' => '/explore/',
			],
		]);
		$nav->saveNode($iconNode);

		$resolvedIconTree = $nav->tree('edge_rbac_menu', ['noCache' => true]);
		$resolvedIconNode = $resolvedIconTree->findById($iconNode->id);
		expect($resolvedIconNode)->not->toBeNull()
			->and($resolvedIconNode->icon)->toBe('compass')
			->and($resolvedIconNode->iconSvg(18, 'nav-svg'))->toContain('<svg')
			->and($resolvedIconNode->iconSvg(18, 'nav-svg'))->toContain('rw-icon-compass')
			->and($resolvedIconNode->iconSvg(18, 'nav-svg'))->toContain('nav-svg')
			->and($resolvedIconNode->toArray()['icon'] ?? null)->toBe('compass');

		expect(\Totoglu\Navigation\Security\NavigationSelectorGuard::sanitizeIconName('compass-filled'))->toBe('compass-filled')
			->and(\Totoglu\Navigation\Security\NavigationSelectorGuard::sanitizeIconName('{"name":"sparkles","variant":"filled"}'))->toBe('sparkles-filled')
			->and(\Totoglu\Navigation\Security\NavigationSelectorGuard::sanitizeIconName('bars'))->toBe('menu-2')
			->and(\Totoglu\Navigation\Security\NavigationSelectorGuard::sanitizeIconName('sliders'))->toBe('adjustments-horizontal');

		// Multi-language EntryLanguageValue preserves secondary language values when default falls back to Page title
		$mlVal = new \Totoglu\Entries\Language\EntryLanguageValue();
		wire($mlVal);
		$mlVal->setLanguageValue('default', '');
		$mlVal->setLanguageValue('tr', 'Hakkımızda');
		$mlPageNode = $nav->createNode('edge_rbac_menu', [
			'node_type' => 'page',
			'target_page' => 1,
		]);
		$mlPageNode->set('title', $mlVal);
		$nav->saveNode($mlPageNode);
		$reloadedMlTitle = $mlPageNode->getUnformatted('title');
		expect($reloadedMlTitle)->toBeInstanceOf(\Totoglu\Entries\Language\EntryLanguageValue::class)
			->and($reloadedMlTitle->getLanguageValue('tr'))->toBe('Hakkımızda')
			->and(trim($reloadedMlTitle->getLanguageValue('default')))->not->toBe('');

		$filledNode = \Totoglu\Navigation\Entity\NavigationNode::fromArray(array_merge($resolvedIconNode->toArray(), [
			'icon' => 'compass-filled',
		]));
		expect($filledNode->icon)->toBe('compass-filled')
			->and($filledNode->iconSvg(18))->toContain('fill="currentColor"');

		$rehydratedFromCache = \Totoglu\Navigation\Entity\NavigationNode::fromArray($resolvedIconNode->toArray());
		expect($rehydratedFromCache->icon)->toBe('compass');

		$htmlWithoutIcons = $nav->render('edge_rbac_menu');
		$htmlWithIcons = $nav->render('edge_rbac_menu', ['renderIcons' => true, 'iconSize' => 20]);
		expect($htmlWithoutIcons)->not->toContain('<svg')
			->and($htmlWithIcons)->toContain('<svg')
			->and($htmlWithIcons)->toContain('width="20"')
			->and($htmlWithIcons)->toContain('<span class="nav-label">Explore Fleet</span>');

		// EntryEditorTabs (Content, Settings, Delete) wrapping single-column (columnWidth=100) Content controls
		$customBpName = NavigationBlueprints::registerMenuNodeBlueprint($entries, $customMenu);
		$customBlueprint = $entries->registry()->get($customBpName);
		expect($customBlueprint)->not->toBeNull();

		$standaloneForm = $formBuilder->buildForm($iconNode, $customBlueprint, $customMenu, false, '', [
			'includeDelete' => true,
			'actionUrl' => '/processwire/setup/navigation/',
		]);
		$serializedStandalone = $formBuilder->serializeForm($standaloneForm, $customBlueprint, $iconNode, false);
		$standaloneTabNames = array_map(static fn (array $t): string => (string) ($t['name'] ?? ''), $serializedStandalone['tabs'] ?? []);
		expect($standaloneTabNames)->toBe(['ProcessEntriesContent', 'ProcessEntriesSettings']);
		$standaloneContentFields = $serializedStandalone['tabs'][0]['fields'] ?? [];

		$allRenderedFields = [];
		$collectRenderedFields = static function (array $fields) use (&$collectRenderedFields, &$allRenderedFields): void {
			foreach ($fields as $f) {
				if (!is_array($f)) {
					continue;
				}
				$allRenderedFields[] = $f;
				if (!empty($f['fields']) && is_array($f['fields'])) {
					$collectRenderedFields($f['fields']);
				}
			}
		};
		$collectRenderedFields($standaloneContentFields);

		$renderedByName = [];
		foreach ($allRenderedFields as $renderedField) {
			expect($renderedField['kind'] ?? null)->not->toBe('tabs');
			$type = (string) ($renderedField['type'] ?? '');
			$rName = (string) ($renderedField['name'] ?? '');
			if ($rName !== '') {
				$renderedByName[$rName] = $renderedField;
			}
			if ($type !== 'hidden' && $type !== 'submit') {
				expect($renderedField['width'] ?? null)->toBe(100);
			}
		}

		$nodeTypeField = null;
		$sectionsByName = [];
		$standaloneContentOrder = [];
		foreach ($standaloneContentFields as $topField) {
			if (!is_array($topField)) {
				continue;
			}
			$fName = (string) ($topField['name'] ?? '');
			$standaloneContentOrder[] = $fName;
			if ($fName === 'node_type') {
				$nodeTypeField = $topField;
			}
			if (($topField['kind'] ?? null) === 'section') {
				$sectionsByName[$fName] = $topField;
			}
		}

		expect($nodeTypeField)->not->toBeNull()
			->and($nodeTypeField['type'] ?? null)->toBe('segmented');
		$nodeTypeOptionVals = array_map(static fn (array $opt): string => (string) ($opt['value'] ?? ''), $nodeTypeField['options'] ?? []);
		$nodeTypeOptionLabels = array_map(static fn (array $opt): string => (string) ($opt['label'] ?? ''), $nodeTypeField['options'] ?? []);
		$nodeTypeOptionIcons = array_map(static fn (array $opt): string => (string) ($opt['icon'] ?? ''), $nodeTypeField['options'] ?? []);
		expect($nodeTypeOptionVals)->toBe(['link', 'children', 'heading', 'divider', 'text'])
			->and($nodeTypeOptionIcons)->toBe(['link', 'sitemap', 'heading', 'separator-horizontal', 'file-text']);
		foreach ($nodeTypeOptionLabels as $optLabel) {
			expect($optLabel)->not->toContain('(')->not->toContain(')');
		}

		$sortDirField = $renderedByName['children_sort_dir'] ?? [];
		$sortDirIcons = array_map(static fn (array $opt): string => (string) ($opt['icon'] ?? ''), $sortDirField['options'] ?? []);
		expect($sortDirField['type'] ?? null)->toBe('segmented')
			->and($sortDirIcons)->toBe(['arrow-up', 'arrow-down'])
			->and($renderedByName['parent_node_id']['type'] ?? null)->toBe('combobox')
			->and($renderedByName['parent_node_id']['clearable'] ?? null)->toBeTrue()
			->and($renderedByName['item_classes']['type'] ?? null)->toBe('tags')
			->and($renderedByName['item_classes']['allowCustom'] ?? null)->toBeTrue()
			->and($renderedByName['link_classes']['type'] ?? null)->toBe('tags')
			->and($renderedByName['link_classes']['allowCustom'] ?? null)->toBeTrue();

		expect($standaloneContentOrder)->toContain('nav_section_advanced')
			->and($standaloneContentOrder)->not->toContain('_nav_node_visible');

		$settingsFields = $serializedStandalone['tabs'][1]['fields'] ?? [];
		$settingsDeleteNode = null;
		foreach ($settingsFields as $sf) {
			if (is_array($sf) && ($sf['name'] ?? '') === 'ProcessEntriesDelete') {
				$settingsDeleteNode = $sf;
				break;
			}
		}

		expect(array_keys($sectionsByName))->toBe(['nav_section_display', 'nav_section_custom', 'nav_section_advanced'])
			->and($sectionsByName['nav_section_display']['collapsed'] ?? null)->toBeFalse()
			->and($sectionsByName['nav_section_custom']['collapsed'] ?? null)->toBeFalse()
			->and($sectionsByName['nav_section_advanced']['collapsed'] ?? null)->toBeTrue()
			->and($settingsDeleteNode)->not->toBeNull()
			->and($settingsDeleteNode['kind'] ?? null)->toBe('danger_zone');

		// Empty icon & description collapses nav_section_display automatically; new drawer item omits Delete tab
		$blankNode = $nav->createNode('edge_rbac_menu', [
			'node_type' => 'url',
			'title' => 'Plain Node',
			'custom_url' => '/plain/',
		]);
		$blankForm = $formBuilder->buildForm($blankNode, $customBlueprint, $customMenu, true);
		$serializedBlank = $formBuilder->serializeForm($blankForm, $customBlueprint, $blankNode, true);
		$blankTabNames = array_map(static fn (array $t): string => (string) ($t['name'] ?? ''), $serializedBlank['tabs'] ?? []);
		expect($blankTabNames)->toBe(['ProcessEntriesContent', 'ProcessEntriesSettings']);
		$blankSections = [];
		$blankContentOrder = [];
		foreach ($serializedBlank['tabs'][0]['fields'] ?? [] as $topField) {
			if (!is_array($topField)) {
				continue;
			}
			$blankName = (string) ($topField['name'] ?? '');
			$blankContentOrder[] = $blankName;
			if (($topField['kind'] ?? null) === 'section') {
				$blankSections[$blankName] = $topField;
			}
		}
		expect($blankSections['nav_section_display']['collapsed'] ?? null)->toBeTrue()
			->and(array_key_exists('nav_section_delete', $blankSections))->toBeFalse()
			->and($blankContentOrder)->toContain('nav_section_advanced')
			->and($blankContentOrder)->not->toContain('_nav_node_visible');

		// EntryEditorTabs Settings status (_entries_item_status) controls published/unpublished state; KeyValue keyPattern rejects 'onclick'
		$badKvErrors = $formBuilder->populateFromInput($iconNode, $customBlueprint, $standaloneForm, $customMenu, [
			$csrfName => $csrfValue,
			'node_type' => 'link',
			'title' => 'Explore Fleet',
			'icon' => 'sparkles',
			'target_link_present' => '1',
			'target_link' => json_encode(['type' => 'url', 'url' => '/explore/']),
			'custom_attributes_present' => '1',
			'custom_attributes_key' => ['onclick'],
			'custom_attributes_val' => ['alert(1)'],
		]);
		expect($badKvErrors)->toHaveKey('custom_attributes')
			->and((string) $iconNode->get('icon'))->toBe('sparkles');

		// Unpublish via EntryEditorTabs canonical _entries_item_status through processSubmission()
		$statusPostData = [
			$csrfName => $csrfValue,
			'node_type' => 'link',
			'title' => 'Explore Fleet',
			'icon' => 'sparkles',
			'target_link_present' => '1',
			'target_link' => json_encode(['type' => 'url', 'url' => '/explore/']),
			'_entries_item_status' => (string) (EntryItem::STATUS_PUBLISHED | EntryItem::STATUS_UNPUBLISHED),
		];
		$statusPost = new \ProcessWire\WireInputData($statusPostData);
		wire($statusPost);
		$statusResult = $formBuilder->processSubmission($iconNode, $customBlueprint, $standaloneForm, $customMenu, $statusPost, false);
		expect($statusResult['action'])->toBe('saved')
			->and($iconNode->isUnpublished())->toBeTrue();

		// Page Children mode reads open_new_tab, children_sort_dir, and array-posted tags CSS classes
		$childrenTabNode = $nav->createNode('edge_rbac_menu', ['title' => 'Children Tab Node']);
		$childrenTabForm = $formBuilder->buildForm($childrenTabNode, $customBlueprint, $customMenu, true);
		$childrenTabErrors = $formBuilder->populateFromInput($childrenTabNode, $customBlueprint, $childrenTabForm, $customMenu, [
			$csrfName => $csrfValue,
			'node_type' => 'children',
			'target_page' => '1',
			'children_sort_dir' => 'desc',
			'item_classes_present' => '1',
			'item_classes' => ['nav-cta', 'is-primary'],
			'link_classes_present' => '1',
			'link_classes' => ['btn', 'btn-sm'],
			'open_new_tab' => '1',
		]);
		expect($childrenTabErrors)->toBe([])
			->and((bool) $childrenTabNode->get('open_new_tab'))->toBeTrue()
			->and((string) $childrenTabNode->get('children_sort_dir'))->toBe('desc')
			->and((string) $childrenTabNode->get('item_classes'))->toBe('nav-cta is-primary')
			->and((string) $childrenTabNode->get('link_classes'))->toBe('btn btn-sm');
		$reHydratedForm = $formBuilder->buildForm($childrenTabNode, $customBlueprint, $customMenu, false);
		$reSerialized = $formBuilder->serializeForm($reHydratedForm, $customBlueprint, $childrenTabNode, false);
		expect($reSerialized['values']['item_classes'] ?? null)->toBe(['nav-cta', 'is-primary'])
			->and($reSerialized['values']['link_classes'] ?? null)->toBe(['btn', 'btn-sm']);

		// Link mode 3-way reconciliation for rel between target_link popover and custom_attributes (while preserving manual title)
		$reconcileNode = $nav->createNode('edge_rbac_menu', [
			'title' => 'Reconcile Link',
			'target_link' => ['type' => 'url', 'url' => '/reconcile/'],
		]);
		$nav->saveNode($reconcileNode);
		$reconcileForm1 = $formBuilder->buildForm($reconcileNode, $customBlueprint, $customMenu, false);
		$reconcileErr1 = $formBuilder->populateFromInput($reconcileNode, $customBlueprint, $reconcileForm1, $customMenu, [
			$csrfName => $csrfValue,
			'node_type' => 'link',
			'title' => 'Reconcile Link',
			'target_link_present' => '1',
			'target_link' => json_encode(['type' => 'url', 'url' => '/reconcile/', 'rel' => '']),
			'custom_attributes_present' => '1',
			'custom_attributes_key' => ['rel', 'title'],
			'custom_attributes_val' => ['nofollow', 'Custom Tip'],
		]);
		expect($reconcileErr1)->toBe([]);
		$reconcileAttrs1 = \Totoglu\Navigation\Security\NavigationSelectorGuard::sanitizeAttributes($reconcileNode->getUnformatted('custom_attributes'));
		$hydratedReconcile1 = NodePayloadMapper::hydrateLinkFieldFromNode($reconcileNode);
		expect($reconcileAttrs1['rel'] ?? null)->toBe('nofollow')
			->and($reconcileAttrs1['title'] ?? null)->toBe('Custom Tip')
			->and($hydratedReconcile1['rel'])->toBe('nofollow');

		$reconcileForm2 = $formBuilder->buildForm($reconcileNode, $customBlueprint, $customMenu, false);
		$reconcileErr2 = $formBuilder->populateFromInput($reconcileNode, $customBlueprint, $reconcileForm2, $customMenu, [
			$csrfName => $csrfValue,
			'node_type' => 'link',
			'title' => 'Reconcile Link',
			'target_link_present' => '1',
			'target_link' => json_encode(['type' => 'url', 'url' => '/reconcile/', 'rel' => '']),
			'custom_attributes_present' => '1',
			'custom_attributes_key' => ['rel', 'title'],
			'custom_attributes_val' => ['nofollow', 'Custom Tip'],
		]);
		expect($reconcileErr2)->toBe([]);
		$reconcileAttrs2 = \Totoglu\Navigation\Security\NavigationSelectorGuard::sanitizeAttributes($reconcileNode->getUnformatted('custom_attributes'));
		expect(array_key_exists('rel', $reconcileAttrs2))->toBeFalse()
			->and($reconcileAttrs2['title'] ?? null)->toBe('Custom Tip');

		// Blueprints expose range & suffix controls, and ?import=1 auto-opens Workspace Import Dialog
		$menusDef = NavigationBlueprints::menusBlueprintDefinition();
		expect($menusDef['fields']['max_depth']['type'] ?? null)->toBe('range')
			->and($menusDef['fields']['cache_ttl']['suffix'] ?? null)->toBe('s')
			->and(array_key_exists('target_link', NavigationBlueprints::nodesBlueprintDefinition()['fields']))->toBeFalse();

		$processModule = new ProcessNavigation();
		wire($processModule);
		$processModule->init();
		unset($_SERVER['REQUEST_METHOD']);
		$input->get->set('import', '1');
		$importRender = $processModule->execute();
		$input->get->remove('import');
		expect($importRender)->toContain('"initialImportOpen":true');

		// executeNavJSON(['getArray' => true]) returns array without TypeError, with valid menu URLs, Import, New Menu, and vector icons
		$navJsonArr = $processModule->executeNavJSON(['getArray' => true]);
		expect($navJsonArr)->toBeArray()
			->and($navJsonArr['list'] ?? null)->toBeArray()
			->and($navJsonArr['add']['url'] ?? null)->toBe('edit-menu/')
			->and($navJsonArr['add']['label'] ?? null)->toBe('New Menu')
			->and($navJsonArr['add']['icon'] ?? null)->toBe('rwv--circle-plus');
		$navUrls = array_column($navJsonArr['list'], 'url');
		expect($navUrls)->toContain('?import=1')
			->and($navUrls)->not->toContain('import/')
			->and($navUrls)->not->toContain('edit?id=')
			->and($navUrls)->not->toContain('');
		$css = (string) file_get_contents(\ProcessWire\React::instance(wire())->icons()->generateAdminCss());
		foreach ($navJsonArr['list'] as $navRow) {
			$icon = (string) ($navRow['icon'] ?? '');
			expect($icon)->toStartWith('rwv--')
				->and($css)->toContain('.fa-' . $icon);
		}

		// Empty PageArray on target_page + crafted array POST fields do not trigger fatal/warning casts
		$emptyPaNode = $nav->createNode('edge_rbac_menu', ['title' => 'Empty PA Node']);
		$emptyPaNode->set('target_page', new \ProcessWire\PageArray());
		$formBuilder->populateFromInput($emptyPaNode, $customBlueprint, $standaloneForm, $customMenu, [
			$csrfName => $csrfValue,
			'node_type' => 'link',
			'parent_node_id' => ['crafted-array'],
			'target_link_present' => '1',
			'target_link' => json_encode(['type' => 'url', 'url' => '/safe-empty-pa/']),
		]);
		expect((string) $emptyPaNode->get('parent_node_id'))->toBe('')
			->and((string) $emptyPaNode->get('custom_url'))->toBe('/safe-empty-pa/');

		// Canonical InputfieldReactLink entry round-trip (hydrate -> FormSchemaSerializer -> LinkField JSON submission)
		$entryTargetBp = 'nav_link_target_' . substr(bin2hex(random_bytes(4)), 0, 8);
		$targetEntry = null;
		$entryNode = null;
		$entries->register($entryTargetBp, [
			'title' => 'Nav Target Guides',
			'kind' => 'collection',
			'hidden' => false,
			'fields' => [
				'title' => ['type' => 'text', 'label' => 'Title'],
			],
		]);
		try {
			$targetEntry = $entries->create($entryTargetBp, [
				'title' => 'Caribbean Guide',
				'name' => 'caribbean-guide',
			]);
			$entries->save($targetEntry);

			$entryNode = $nav->createNode('edge_test', [
				'title' => '',
				'target_link' => [
					'type' => 'entry',
					'resourceType' => $entryTargetBp,
					'resourceId' => $targetEntry->id,
					'query' => 'utm=hero',
					'anchor' => 'overview',
				],
			]);
			$nav->saveNode($entryNode);

			$hydratedEntryLink = NodePayloadMapper::hydrateLinkFieldFromNode($entryNode);
			expect($hydratedEntryLink['type'])->toBe('entry')
				->and($hydratedEntryLink['resourceType'])->toBe($entryTargetBp)
				->and($hydratedEntryLink['resourceId'])->toBe($targetEntry->id)
				->and($hydratedEntryLink['query'])->toBe('utm=hero')
				->and($hydratedEntryLink['anchor'])->toBe('overview');

			$entryForm = $formBuilder->buildForm($entryNode, $blueprint, $menu, false, '', [
				'actionUrl' => '/processwire/setup/navigation/',
			]);
			$serializedEntryForm = $formBuilder->serializeForm($entryForm, $blueprint, $entryNode, false);
			$targetLinkField = null;
			$allSerializedFields = is_array($serializedEntryForm['fields'] ?? null) ? $serializedEntryForm['fields'] : [];
			foreach ($serializedEntryForm['tabs'] ?? [] as $serializedTab) {
				if (is_array($serializedTab) && is_array($serializedTab['fields'] ?? null)) {
					$allSerializedFields = array_merge($allSerializedFields, $serializedTab['fields']);
				}
			}
			foreach ($allSerializedFields as $serializedField) {
				if (is_array($serializedField) && ($serializedField['name'] ?? '') === 'target_link') {
					$targetLinkField = $serializedField;
					break;
				}
			}
			expect($serializedEntryForm['values']['target_link']['type'] ?? null)->toBe('entry')
				->and($serializedEntryForm['values']['target_link']['resourceType'] ?? null)->toBe($entryTargetBp)
				->and($serializedEntryForm['values']['target_link']['resourceId'] ?? null)->toBe($targetEntry->id)
				->and($targetLinkField)->toBeArray()
				->and((string) ($targetLinkField['linkConfig']['relationTokens']['entry'] ?? ''))->not->toBe('')
				->and($targetLinkField['linkConfig']['typeLabels']['entry'] ?? null)->toBe('Content Entry')
				->and($targetLinkField['linkConfig']['selectedTarget']['value'] ?? null)->toBe($targetEntry->id);

			$submitPost = new \ProcessWire\WireInputData();
			$submitPost->set($csrfName, $csrfValue);
			$submitPost->set('node_type', 'link');
			$submitPost->set('title', 'Caribbean Guide Updated');
			$submitPost->set('target_link_present', '1');
			$submitPost->set('target_link', (string) json_encode([
				'type' => 'entry',
				'resourceType' => $entryTargetBp,
				'resourceId' => $targetEntry->id,
				'query' => 'utm=nav',
				'anchor' => 'details',
				'target' => '_blank',
				'rel' => 'noopener',
			], JSON_THROW_ON_ERROR));

			$submissionForm = $formBuilder->buildForm($entryNode, $blueprint, $menu, false, '', [
				'actionUrl' => '/processwire/setup/navigation/',
			]);
			$submissionResult = $formBuilder->processSubmission($entryNode, $blueprint, $submissionForm, $menu, $submitPost, false);
			$reloadedEntryNode = $entries->get($entryNode->id);
			$reloadedAttrs = \Totoglu\Navigation\Security\NavigationSelectorGuard::sanitizeAttributes(
				$reloadedEntryNode?->getUnformatted('custom_attributes')
			);
			expect($submissionResult['action'])->toBe('saved')
				->and($reloadedEntryNode)->not->toBeNull()
				->and((string) $reloadedEntryNode?->get('node_type'))->toBe('entry')
				->and((string) $reloadedEntryNode?->get('target_entry_type'))->toBe($entryTargetBp)
				->and((string) $reloadedEntryNode?->get('target_entry_id'))->toBe($targetEntry->id)
				->and((string) $reloadedEntryNode?->get('url_suffix'))->toBe('?utm=nav#details')
				->and((bool) $reloadedEntryNode?->get('open_new_tab'))->toBeTrue()
				->and($reloadedAttrs['rel'] ?? null)->toBe('noopener');
		} finally {
			if ($entryNode instanceof EntryItem && $entryNode->id !== '') {
				$nav->deleteNode($entryNode->id, true);
			}
			if ($targetEntry instanceof EntryItem && $targetEntry->id !== '') {
				$entries->delete($targetEntry);
			}
			$entries->registry()->unregister($entryTargetBp);
		}
	} finally {
		unset($_POST[$csrfName]);
		$input->post->removeAll();
		if ($prevMethod === null) {
			unset($_SERVER['REQUEST_METHOD']);
		} else {
			$_SERVER['REQUEST_METHOD'] = $prevMethod;
		}
	}
});

test('enforces numeric-ID permission RBAC rejection, system page guards, symlink containment, transactional replace rollback, and Boost skill sync', function (): void {
	/** @var Navigation $nav */
	$nav = wire('navigation');
	$pages = wire('pages');
	$config = wire('config');
	$users = wire('users');
	$roles = wire('roles');
	$permissions = wire('permissions');

	// 1. Numeric-ID permission strings ("29" = page-view) are stripped and rejected in canEditMenu()
	expect(\Totoglu\Navigation\Security\NavigationSelectorGuard::sanitizePermissionName('29'))->toBe('')
		->and(\Totoglu\Navigation\Security\NavigationSelectorGuard::sanitizePermissionName('navigation'))->toBe('navigation')
		->and(MenuDefinition::fromArray('num_perm_test', ['permission' => '29'])->permission)->toBe('');

	$wnPerm = $permissions->get('navigation') ?: $permissions->add('navigation');
	if (!$wnPerm->id) {
		$permissions->save($wnPerm);
	}
	$roleName = 'nav_num_rbac_role_' . uniqid();
	$userName = 'nav_num_rbac_user_' . uniqid();
	$role = $roles->add($roleName);
	$role->addPermission('page-view');
	$role->addPermission($wnPerm);
	$roles->save($role);

	$editor = $users->add($userName);
	$editor->pass = 'Str0ng!Pass#2026';
	$editor->addRole($role);
	$users->save($editor);

	try {
		$bypassAttemptMenu = new MenuDefinition(
			handle: 'edge_rbac_menu',
			title: 'Numeric Perm Bypass Attempt',
			permission: '29',
		);
		expect($nav->canEditMenu($bypassAttemptMenu, $editor))->toBeFalse()
			->and($nav->canEditMenu($bypassAttemptMenu, $users->get('guest')))->toBeFalse()
			->and($nav->canAdminister($users->get('guest')))->toBeFalse();
	} finally {
		$users->delete($editor);
		$roles->delete($role);
	}

	// 2. NavigationSelectorGuard::isAllowedNavigationPage allows site root (1) and blocks admin (2), trash (7), 404, and admin descendants
	$home = $pages->get(1);
	$adminRoot = $pages->get((int) ($config->adminRootPageID ?: 2));
	$trashRoot = $pages->get((int) ($config->trashPageID ?: 7));
	$http404 = $pages->get((int) ($config->http404PageID ?: 27));
	$setupAdminChild = $pages->get('template=admin, name=setup, include=all');

	expect(\Totoglu\Navigation\Security\NavigationSelectorGuard::isAllowedNavigationPage($home, $config))->toBeTrue()
		->and(\Totoglu\Navigation\Security\NavigationSelectorGuard::isAllowedNavigationPage($adminRoot, $config))->toBeFalse()
		->and(\Totoglu\Navigation\Security\NavigationSelectorGuard::isAllowedNavigationPage($trashRoot, $config))->toBeFalse();
	if ($http404->id > 1) {
		expect(\Totoglu\Navigation\Security\NavigationSelectorGuard::isAllowedNavigationPage($http404, $config))->toBeFalse();
	}
	if ($setupAdminChild->id > 0) {
		expect(\Totoglu\Navigation\Security\NavigationSelectorGuard::isAllowedNavigationPage($setupAdminChild, $config))->toBeFalse();
	}

	// 3. Symlinked YAML/PHP menu files in MenuRegistry paths are ignored
	$outsideDir = sys_get_temp_dir() . '/nav_outside_' . uniqid();
	$menuDir = sys_get_temp_dir() . '/nav_menudir_' . uniqid();
	mkdir($outsideDir, 0777, true);
	mkdir($menuDir, 0777, true);
	$outsideYaml = $outsideDir . '/secret.yaml';
	file_put_contents($outsideYaml, "title: \"Leaked Symlink Menu\"\nmaxDepth: 2\n");
	@symlink($outsideYaml, $menuDir . '/leaked_symlink.yaml');
	file_put_contents($menuDir . '/legit_local.yaml', "title: \"Legit Local Menu\"\nmaxDepth: 2\n");

	try {
		$isolatedRegistry = new \Totoglu\Navigation\Schema\MenuRegistry($nav->entries(), $menuDir);
		wire($isolatedRegistry);
		$discovered = $isolatedRegistry->all();
		expect($discovered)->toHaveKey('legit_local')
			->and($discovered)->not->toHaveKey('leaked_symlink');
	} finally {
		@unlink($menuDir . '/leaked_symlink.yaml');
		@unlink($menuDir . '/legit_local.yaml');
		@unlink($outsideYaml);
		@rmdir($menuDir);
		@rmdir($outsideDir);
	}

	// 4. Transactional pre-validation on import(..., 'replace'): invalid payload never wipes existing nodes
	$nav->saveMenu(['handle' => 'edge_replace_test', 'title' => 'Safe Replace Menu', 'maxDepth' => 2]);
	$safeExistingNode = $nav->createNode('edge_replace_test', [
		'node_type' => 'url',
		'title' => 'Must Survive Failed Replace',
		'custom_url' => '/survive/',
	]);
	$nav->saveNode($safeExistingNode);

	expect(fn () => $nav->import([
		'version' => 1,
		'menus' => [
			[
				'menu' => ['handle' => 'edge_replace_test', 'title' => 'Safe Replace Menu', 'maxDepth' => 2],
				'nodes' => [
					[
						'fields' => [
							'node_type' => 'page',
							'target_page' => 2, // Forbidden admin root triggers WireException
							'title' => 'Invalid Admin Target',
						],
					],
				],
			],
		],
	], 'replace'))->toThrow(\ProcessWire\WireException::class);

	$survivingTree = $nav->tree('edge_replace_test', ['noCache' => true]);
	expect($survivingTree->count())->toBe(1)
		->and($survivingTree->nodes()[0]->title)->toBe('Must Survive Failed Replace');

	// 5. Non-interactive CLI navigation:import --mode=replace without --force returns CONFIRMATION_REQUIRED
	$tmpJson = sys_get_temp_dir() . '/nav_non_interactive_' . uniqid() . '.json';
	file_put_contents($tmpJson, json_encode(['version' => 1, 'menus' => []], JSON_THROW_ON_ERROR));
	try {
		$cmd = new \Totoglu\Navigation\Commands\NavigationImportCommand();
		$arrIn = new \Symfony\Component\Console\Input\ArrayInput([
			'path' => $tmpJson,
			'--mode' => 'replace',
		]);
		$arrIn->setInteractive(false);
		$bufOut = new \Symfony\Component\Console\Output\BufferedOutput();
		$exitCode = $cmd->run($arrIn, $bufOut);
		expect($exitCode)->toBe(\Symfony\Component\Console\Command\Command::FAILURE)
			->and($bufOut->fetch())->toContain('--force');
	} finally {
		@unlink($tmpJson);
		$nav->deleteMenu('edge_replace_test', true);
	}

	// 6. Canonical in-module Boost skill exists, is < 500 lines, and matches root .agents/skills/pw-navigation/SKILL.md
	$moduleSkillPath = dirname(__DIR__, 2) . '/.agents/skills/pw-navigation/SKILL.md';
	$rootSkillPath = dirname(__DIR__, 5) . '/.agents/skills/pw-navigation/SKILL.md';
	expect(is_file($moduleSkillPath))->toBeTrue();
	$moduleSkillContent = (string) file_get_contents($moduleSkillPath);
	expect($moduleSkillContent)->toContain('description: "Use when ')
		->and(substr_count($moduleSkillContent, "\n"))->toBeLessThan(500);
	if (is_file($rootSkillPath)) {
		expect((string) file_get_contents($rootSkillPath))->toBe($moduleSkillContent);
	}

	// 7. resolveModuleAssetUrl blocks path traversal / non-asset extensions, and NavigationBreadcrumbs::toSchemaOrg rejects unsafe base URLs
	expect($nav->resolveModuleAssetUrl('../../config.php'))->toBe('')
		->and($nav->resolveModuleAssetUrl('README.md'))->toBe('')
		->and($nav->resolveModuleAssetUrl('dist/ProcessNavigation.js'))->toContain('/Navigation/dist/ProcessNavigation.js');

	$crumbs = new \Totoglu\Navigation\Entity\NavigationBreadcrumbs([
		new \Totoglu\Navigation\Entity\BreadcrumbItem('About', '/about/', true, 10),
	]);
	$unsafeSchema = $crumbs->toSchemaOrg('javascript:alert(1)');
	$safeSchema = $crumbs->toSchemaOrg('https://example.com/');
	expect($unsafeSchema['itemListElement'][0]['item'] ?? '')->toBe('/about/')
		->and($safeSchema['itemListElement'][0]['item'] ?? '')->toBe('https://example.com/about/');

	// 8. NavigationPorter::import() strips STATUS_LOCKED and STATUS_TRASH bitmasks from untrusted JSON
	$statusImportHandle = 'edge_import_status_' . uniqid();
	try {
		$importedStats = $nav->import([
			'version' => 1,
			'menus' => [
				[
					'menu' => [
						'handle' => $statusImportHandle,
						'title' => 'Status Clamped Menu',
					],
					'nodes' => [
						[
							'status' => \Totoglu\Entries\Entity\EntryItem::STATUS_PUBLISHED
								| \Totoglu\Entries\Entity\EntryItem::STATUS_LOCKED
								| \Totoglu\Entries\Entity\EntryItem::STATUS_TRASH,
							'sort' => 0,
							'fields' => [
								'node_type' => 'url',
								'title' => 'Clamped Node',
								'custom_url' => '/clamped/',
							],
						],
					],
				],
			],
		], 'upsert');
		expect($importedStats['nodes'])->toBe(1);
		$importedTree = $nav->tree($statusImportHandle, ['includeHiddenNodes' => true, 'noCache' => true]);
		$importedEntry = $importedTree->nodes()[0]?->entryItem();
		expect($importedEntry)->not->toBeNull()
			->and($importedEntry->hasStatus(\Totoglu\Entries\Entity\EntryItem::STATUS_LOCKED))->toBeFalse()
			->and($importedEntry->isTrash())->toBeFalse()
			->and($importedEntry->isPublished())->toBeTrue();
	} finally {
		$nav->deleteMenu($statusImportHandle, true);
	}

	// 9. Defer L2 WireCache invalidation inside active DB transactions and flush cleanly post-commit
	$txHandle = 'edge_tx_cache_' . uniqid();
	$database = wire('database');
	$entries = wire('entries');
	$cache = wire('cache');
	try {
		$nav->saveMenu([
			'handle' => $txHandle,
			'title' => 'Transaction Deferred Cache Menu',
			'cacheTtl' => 3600,
		]);
		$txNode = $nav->createNode($txHandle, [
			'node_type' => 'url',
			'title' => 'Before Tx',
			'custom_url' => '/before-tx/',
		]);
		$nav->saveNode($txNode);

		$warmed = $nav->tree($txHandle);
		expect($warmed->nodes()[0]?->title)->toBe('Before Tx');
		$l2Before = $cache->getFor(\ProcessWire\Navigation::CACHE_NAMESPACE, $txHandle . ':*');
		expect($l2Before)->toBeArray()->not->toBeEmpty();

		$started = $database->beginTransaction();
		expect($started)->toBeTrue();
		try {
			$txNode->set('title', 'After Tx');
			expect($entries->save($txNode))->toBeTrue();
			// L2 WireCache row must remain untouched while the transaction is still open
			$l2DuringTx = $cache->getFor(\ProcessWire\Navigation::CACHE_NAMESPACE, $txHandle . ':*');
			expect($l2DuringTx)->toBeArray()->not->toBeEmpty();
			$database->commit();
		} catch (\Throwable $e) {
			if ($database->inTransaction()) {
				$database->rollBack();
			}
			throw $e;
		}

		// First non-transactional tree() call flushes deferred L2 invalidation before checking WireCache
		$resolvedAfterCommit = $nav->tree($txHandle);
		expect($resolvedAfterCommit->nodes()[0]?->title)->toBe('After Tx');
	} finally {
		if ($database->inTransaction()) {
			$database->rollBack();
		}
		$nav->deleteMenu($txHandle, true);
	}
});

test('enforces divider childless invariant, accurate canIndent presenter flags, and slug-based entry drawer hydration', function (): void {
	$wire = wire();
	/** @var Navigation $nav */
	$nav = Navigation::instance($wire);
	$entries = $nav->entries();
	$suffix = substr(uniqid('', false), -6);
	$menuHandle = 'p2_div_indent_' . $suffix;
	$colBp = 'nav_p2_slug_col_' . $suffix;
	$slugEntry = null;

	try {
		$nav->saveMenu([
			'handle' => $menuHandle,
			'title' => 'P2 Divider & Indent Menu',
			'maxDepth' => 2,
		]);
		$menu = $nav->menu($menuHandle);
		expect($menu)->not->toBeNull();
		$bpName = NavigationBlueprints::registerMenuNodeBlueprint($entries, $menu);
		$blueprint = $entries->registry()->get($bpName);
		expect($blueprint)->not->toBeNull();

		// 1. Divider childless invariant across createNode, saveNode, moveNode, indentNode, reorderTree, Headless /reorder, and import()
		$divider = $nav->createNode($menuHandle, [
			'node_type' => 'passive',
			'passive_kind' => 'divider',
			'title' => '---',
		]);
		$nav->saveNode($divider);

		$linkOne = $nav->createNode($menuHandle, [
			'node_type' => 'url',
			'title' => 'Link After Divider',
			'custom_url' => '/after-divider/',
		]);
		$nav->saveNode($linkOne);

		expect(fn() => $nav->createNode($menuHandle, [
			'parent_node_id' => $divider->id,
			'node_type' => 'url',
			'title' => 'Child Of Divider',
			'custom_url' => '/bad-child/',
		]))->toThrow(WireException::class);

		expect(fn() => $nav->moveNode($linkOne->id, $divider->id))
			->toThrow(WireException::class);

		expect($nav->indentNode($linkOne->id))->toBeFalse();

		$reloadedAfterIndent = $entries->get($linkOne->id);
		expect((string) $reloadedAfterIndent?->get('parent_node_id'))->toBe('');

		expect(fn() => $nav->reorderTree($menuHandle, [
			['id' => $divider->id, 'parent_id' => '', 'sort' => 0],
			['id' => $linkOne->id, 'parent_id' => $divider->id, 'sort' => 1],
		]))->toThrow(WireException::class);

		// Headless POST /reorder must also reject placing a node under a divider
		$headless = Headless::instance($wire);
		$provider = new \Totoglu\Navigation\Integration\Headless\NavigationHeadlessProvider($nav, $wire->sanitizer);
		$su = $wire->users->get($wire->config->superUserPageID);
		$principal = new \Totoglu\Headless\Auth\HeadlessPrincipal(
			user: $su,
			scheme: 'jwt',
			scopes: ['navigation:write'],
		);
		$ctx = new \Totoglu\Headless\Context\TransformationContext(
			principal: $principal,
		);
		$reorderRes = $provider->handle(
			$menuHandle . '/reorder',
			new HeadlessRequest(
				method: 'POST',
				path: '/api/v1/navigation/' . $menuHandle . '/reorder',
				body: [
					'nodes' => [
						['id' => $divider->id, 'parent_id' => '', 'sort' => 0],
						['id' => $linkOne->id, 'parent_id' => $divider->id, 'sort' => 1],
					],
				],
			),
			$ctx
		);
		expect($reorderRes->status)->toBe(422);

		// Converting a node that already has children into a divider must throw
		$parentLink = $nav->createNode($menuHandle, [
			'node_type' => 'url',
			'title' => 'Parent With Child',
			'custom_url' => '/parent/',
		]);
		$nav->saveNode($parentLink);
		$childOfParent = $nav->createNode($menuHandle, [
			'parent_node_id' => $parentLink->id,
			'node_type' => 'url',
			'title' => 'Nested Child',
			'custom_url' => '/parent/child/',
		]);
		$nav->saveNode($childOfParent);

		$parentLink->set('node_type', 'passive');
		$parentLink->set('passive_kind', 'divider');
		expect(fn() => $nav->saveNode($parentLink))->toThrow(WireException::class);

		// Revert in-memory mutation before NavigationPorter::import test
		$parentLink = $entries->get($parentLink->id);

		// Import must reject parenting under a divider
		$impParentId = \Totoglu\Entries\Entity\Uuid::v7();
		$impChildId = \Totoglu\Entries\Entity\Uuid::v7();
		expect(fn() => $nav->import([
			'version' => 1,
			'menus' => [[
				'menu' => ['handle' => $menuHandle, 'title' => 'P2 Divider & Indent Menu', 'maxDepth' => 2],
				'nodes' => [
					[
						'id' => $impParentId,
						'status' => EntryItem::STATUS_PUBLISHED,
						'sort' => 0,
						'fields' => ['node_type' => 'passive', 'passive_kind' => 'divider', 'title' => '---'],
					],
					[
						'id' => $impChildId,
						'status' => EntryItem::STATUS_PUBLISHED,
						'sort' => 1,
						'fields' => ['parent_node_id' => $impParentId, 'node_type' => 'url', 'title' => 'Bad Import', 'custom_url' => '/bad/'],
					],
				],
			]],
		], 'upsert'))->toThrow(WireException::class);

		// 2. NavigationTreePresenter::serializeTreeBranch() canIndent checks index 0, previous divider, and subtree maxDepth span
		$validSecondLink = $nav->createNode($menuHandle, [
			'node_type' => 'url',
			'title' => 'Valid Indentable Link',
			'custom_url' => '/valid-second/',
		]);
		$nav->saveNode($validSecondLink);

		// Reorder explicitly: [divider (0), linkOne (1, right after divider), parentLink (2, has child -> span=1, maxDepth=2), validSecondLink (3, after parentLink -> span=0)]
		$nav->reorderTree($menuHandle, [
			['id' => $divider->id, 'parent_id' => '', 'sort' => 0],
			['id' => $linkOne->id, 'parent_id' => '', 'sort' => 1],
			['id' => $parentLink->id, 'parent_id' => '', 'sort' => 2],
			['id' => $childOfParent->id, 'parent_id' => $parentLink->id, 'sort' => 0],
			['id' => $validSecondLink->id, 'parent_id' => '', 'sort' => 3],
		]);

		$tree = $nav->tree($menuHandle, ['includeHiddenNodes' => true, 'noCache' => true]);
		$serializedRows = \Totoglu\Navigation\Support\NavigationTreePresenter::serializeTreeBranch($tree->nodes(), $menu, true);
		expect(count($serializedRows))->toBe(4)
			->and($serializedRows[0]['canIndent'])->toBeFalse() // Index 0 root divider
			->and($serializedRows[1]['canIndent'])->toBeFalse() // Follows divider
			->and($serializedRows[2]['canIndent'])->toBeFalse() // Has child (depth 0 + 1 + span 1 = 2 >= maxDepth 2)
			->and($serializedRows[2]['children'][0]['canIndent'] ?? null)->toBeFalse() // Index 0 nested child
			->and($serializedRows[3]['canIndent'])->toBeTrue(); // Follows parentLink at depth 0 with span 0 (< maxDepth 2)

		// 3. Slug-based entry node hydrates selectedTarget on initial NodeEditorFormBuilder serialization
		$entries->register($colBp, [
			'title' => 'Slug Targets',
			'kind' => 'collection',
			'hidden' => false,
			'fields' => ['title' => ['type' => 'text', 'label' => 'Title']],
		], 'collection', false);

		$slugEntry = $entries->create($colBp, [
			'title' => 'Aegean Star Charter',
			'name' => 'aegean-star-' . $suffix,
			'status' => EntryItem::STATUS_PUBLISHED,
		]);
		$entries->save($slugEntry);

		$slugNode = $nav->createNode($menuHandle, [
			'node_type' => 'entry',
			'target_entry_type' => $colBp,
			'target_entry_id' => $slugEntry->name,
			'title' => 'Aegean Link',
		]);
		$nav->saveNode($slugNode);

		$formBuilder = new NodeEditorFormBuilder($nav);
		$wire->wire($formBuilder);
		$form = $formBuilder->buildForm($slugNode, $blueprint, $menu, false, '', [
			'actionUrl' => '/processwire/setup/navigation/',
		]);
		$serialized = $formBuilder->serializeForm($form, $blueprint, $slugNode, false);
		$targetLinkField = null;
		foreach ($serialized['tabs'] ?? [] as $tab) {
			if (is_array($tab) && is_array($tab['fields'] ?? null)) {
				foreach ($tab['fields'] as $f) {
					if (is_array($f) && ($f['name'] ?? '') === 'target_link') {
						$targetLinkField = $f;
						break 2;
					}
				}
			}
		}
		expect($serialized['values']['target_link']['resourceType'] ?? null)->toBe($colBp)
			->and($serialized['values']['target_link']['resourceId'] ?? null)->toBe($slugEntry->id)
			->and($targetLinkField)->toBeArray()
			->and($targetLinkField['linkConfig']['selectedTarget']['value'] ?? null)->toBe($slugEntry->id)
			->and((string) ($targetLinkField['linkConfig']['selectedTarget']['label'] ?? ''))->toContain('Aegean Star Charter');
	} finally {
		$nav->deleteMenu($menuHandle, true);
		if ($slugEntry instanceof EntryItem && $slugEntry->id !== '') {
			$entries->delete($slugEntry);
		}
		if ($entries->registry()->has($colBp)) {
			$entries->purgeTypes([$colBp]);
		}
		$nav->clearCache();
	}
});
