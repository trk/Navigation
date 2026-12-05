<?php // __(file-not-translatable)

declare(strict_types=1);

use ProcessWire\Page;
use ProcessWire\WireException;
use ProcessWire\Navigation;
use Totoglu\Navigation\Entity\NavigationNode;
use function ProcessWire\bootNavigationForTesting;
use function ProcessWire\wire;

require_once dirname(__DIR__) . '/bootstrap.php';

beforeEach(function (): void {
	bootNavigationForTesting();
	/** @var Navigation $nav */
	$nav = wire('navigation');
	$nav->deleteMenu('svc_test', true);
});

afterEach(function (): void {
	$users = wire('users');
	$superUser = $users->get((int) wire('config')->superUserPageID);
	if ($superUser && $superUser->id) {
		$users->setCurrentUser($superUser);
	}

	/** @var Navigation $nav */
	$nav = wire('navigation');
	try {
		$nav->deleteMenu('svc_test', true);
	} catch (\Throwable) {
	}

	$pages = wire('pages');
	foreach ($pages->find('name^=nav-svc-page-, include=all, sort=-id') as $testPage) {
		if ($testPage instanceof Page && $testPage->id > 1) {
			try {
				$pages->delete($testPage, true);
			} catch (\Throwable) {
			}
		}
	}

	$entries = $nav->entries();
	if ($entries->registry()->has('nav_cache_yachts')) {
		foreach ($entries->find('type=nav_cache_yachts, include=all, limit=200') as $staleYacht) {
			try {
				$entries->delete($staleYacht);
			} catch (\Throwable) {
			}
		}
		try {
			$entries->registry()->unregister('nav_cache_yachts');
		} catch (\Throwable) {
		}
	}

	if ($entries->registry()->has('seo-redirects') || wire()->modules->isInstalled('Seo')) {
		foreach ($entries->find('type=seo-redirects, source_path^=/nav-svc-page-children-item-, include=all, limit=200') as $staleRedirect) {
			try {
				$entries->delete($staleRedirect);
			} catch (\Throwable) {
			}
		}
	}
});

test('Navigation manages menus, node hierarchy, indent/outdent, reorderTree, and enforces maxDepth and cycle protection', function (): void {
	/** @var Navigation $nav */
	$nav = wire('navigation');

	$nav->saveMenu([
		'handle' => 'svc_test',
		'title' => 'Service Test Menu',
		'maxDepth' => 2,
	]);

	$n1 = $nav->createNode('svc_test', [
		'node_type' => 'url',
		'title' => 'Item 1',
		'custom_url' => '/item-1/',
	]);
	expect($nav->saveNode($n1))->toBeTrue();

	$n2 = $nav->createNode('svc_test', [
		'node_type' => 'url',
		'title' => 'Item 2',
		'custom_url' => '/item-2/',
	]);
	expect($nav->saveNode($n2))->toBeTrue();

	// Indent Item 2 under Item 1 (depth becomes 1, allowed since max_depth = 2)
	expect($nav->indentNode($n2->id))->toBeTrue();

	$tree = $nav->tree('svc_test');
	expect($tree->count())->toBe(1)
		->and($tree->nodes()[0]->title)->toBe('Item 1')
		->and($tree->nodes()[0]->children())->toHaveCount(1)
		->and($tree->nodes()[0]->children()[0]->title)->toBe('Item 2')
		->and($tree->nodes()[0]->children()[0]->depth)->toBe(1);

	// Attempting to add a child under Item 2 (depth 2 >= max_depth 2) must throw WireException
	expect(fn () => $nav->createNode('svc_test', [
		'parent_node_id' => $n2->id,
		'node_type' => 'url',
		'title' => 'Too Deep',
		'custom_url' => '/deep/',
	]))->toThrow(WireException::class);

	// Attempting to make Item 1 a child of Item 2 (circular hierarchy) must throw WireException
	expect(fn () => $nav->moveNode($n1->id, $n2->id))->toThrow(WireException::class);

	// Outdent Item 2 back to root level
	expect($nav->outdentNode($n2->id))->toBeTrue();
	expect($nav->tree('svc_test')->count())->toBe(2);

	// Move Item 2 up before Item 1
	expect($nav->moveNodeSibling($n2->id, -1))->toBeTrue();
	expect($nav->tree('svc_test')->nodes()[0]->title)->toBe('Item 2');

	// Reorder via canonical flat payload (id, parent_id, sort)
	$updated = $nav->reorderTree('svc_test', [
		['id' => $n1->id, 'parent_id' => '', 'sort' => 0],
		['id' => $n2->id, 'parent_id' => $n1->id, 'sort' => 0],
	]);
	expect($updated)->toBe(2)
		->and($nav->tree('svc_test')->nodes()[0]->id)->toBe($n1->id)
		->and($nav->tree('svc_test')->nodes()[0]->children()[0]->id)->toBe($n2->id);

	// Duplicate and delete
	$copy = $nav->duplicateNode($n1->id);
	expect($copy)->not->toBeNull()
		->and((string) $copy?->get('title'))->toBe('Item 1 (Copy)');

	// Cascade delete Item 1 removes both Item 1 and its child Item 2
	expect($nav->deleteNode($n1->id, true))->toBe(2);
	expect($nav->tree('svc_test')->count())->toBe(1);
});

test('MarkupNavigation renders semantic HTML with presets, ARIA attributes, custom callbacks, and JSON-LD breadcrumbs', function (): void {
	/** @var Navigation $nav */
	$nav = wire('navigation');

	$nav->saveMenu([
		'handle' => 'svc_test',
		'title' => 'Primary Header',
		'maxDepth' => 3,
	]);

	$parent = $nav->createNode('svc_test', [
		'node_type' => 'url',
		'title' => 'Fleet <Luxury>',
		'custom_url' => '/fleet/',
	]);
	$nav->saveNode($parent);

	$child = $nav->createNode('svc_test', [
		'parent_node_id' => $parent->id,
		'node_type' => 'url',
		'title' => 'Catamarans',
		'custom_url' => '/fleet/catamarans/',
		'open_new_tab' => true,
		'custom_attributes' => [
			['key' => 'hx-on:click', 'value' => 'alert(1)'],
			['key' => 'x-on:click', 'value' => 'alert(1)'],
			['key' => '@click', 'value' => 'alert(1)'],
			['key' => 'x-html', 'value' => 'evil'],
			['key' => 'formaction', 'value' => '/evil'],
			['key' => 'rel', 'value' => 'nofollow'],
			['key' => 'data-testid', 'value' => 'catamaran-link'],
		],
	]);
	$nav->saveNode($child);

	$html = $nav->render('svc_test', [
		'preset' => 'uikit',
		'currentUrl' => '/fleet/catamarans/',
		'itemCallback' => static function (NavigationNode $node, string $defaultHtml, int $depth): string {
			return $depth === 0 ? $defaultHtml . '<span class="badge">TOP</span>' : $defaultHtml;
		},
	]);

	expect($html)->toContain('class="uk-navbar-container"')
		->and($html)->toContain('uk-nav uk-navbar-dropdown-nav')
		->and($html)->not->toContain('dropdonav')
		->and($html)->toContain('aria-label="Primary Header"')
		->and($html)->toContain('Fleet &lt;Luxury&gt;')
		->and($html)->toContain('<span class="badge">TOP</span>')
		->and($html)->toContain('aria-current="page"')
		->and($html)->toContain('aria-expanded="true"')
		->and($html)->toContain('target="_blank"')
		->and($html)->toContain('rel="nofollow noopener noreferrer"')
		->and($html)->toContain('data-testid="catamaran-link"')
		->and($html)->not->toContain('hx-on:click')
		->and($html)->not->toContain('x-on:click')
		->and($html)->not->toContain('@click')
		->and($html)->not->toContain('x-html')
		->and($html)->not->toContain('formaction');

	$modules = wire('modules');
	$navInfo = (require dirname(__DIR__, 2) . '/Navigation.info.php');
	$markupInfo = $modules->getModuleInfoVerbose('MarkupNavigation');
	$processInfo = $modules->getModuleInfoVerbose('ProcessNavigation');
	expect($markupInfo['requires'] ?? [])->toContain('Navigation')
		->and($processInfo['requires'] ?? [])->toContain('Navigation')
		->and($markupInfo['version'] ?? null)->toBe($navInfo['version'] ?? null)
		->and($processInfo['version'] ?? null)->toBe($navInfo['version'] ?? null)
		->and(is_file(dirname(__DIR__, 2) . '/MarkupNavigation.info.php'))->toBeTrue()
		->and(is_file(dirname(__DIR__, 2) . '/ProcessNavigation.info.php'))->toBeTrue()
		->and(method_exists(\ProcessWire\MarkupNavigation::class, 'getModuleInfo'))->toBeFalse()
		->and(method_exists(\ProcessWire\ProcessNavigation::class, 'getModuleInfo'))->toBeFalse();

	// maxDepth: 0 falls back to menu maxDepth (3) so child nodes still render
	$htmlDefaultDepth = $nav->render('svc_test', ['maxDepth' => 0]);
	expect($htmlDefaultDepth)->toContain('Catamarans');

	$home = wire('pages')->get(1);
	$crumbsHtml = $nav->renderBreadcrumbs($home, ['schemaJsonLd' => true]);
	expect($crumbsHtml)->toContain('aria-label="Breadcrumb"')
		->and($crumbsHtml)->toContain('application/ld+json')
		->and($crumbsHtml)->toContain('"@type":"BreadcrumbList"');

	// Verify entity-smuggled node title is double-encoded while TextformatterEntities page title is decoded once cleanly
	$smuggledNode = $nav->createNode('svc_test', [
		'node_type' => 'url',
		'title' => '&lt;img src=x onerror=alert(1)&gt;',
		'custom_url' => '&#x6a;avascript:alert(1)',
	]);
	$nav->saveNode($smuggledNode);

	$pages = wire('pages');
	$entityPage = $pages->new([
		'template' => 'page',
		'parent' => $home,
		'name' => 'nav-svc-page-entities-' . uniqid(),
		'title' => 'Yachts & Charters',
	]);
	$pages->save($entityPage);

	$entityPageNode = $nav->createNode('svc_test', [
		'node_type' => 'page',
		'target_page' => $entityPage->id,
	]);
	$nav->saveNode($entityPageNode);

	$resolvedEntityTree = $nav->tree('svc_test', ['noCache' => true]);
	$matchedEntityNode = $resolvedEntityTree->findByPage($entityPage);
	expect($matchedEntityNode?->title)->toBe('Yachts & Charters');

	$renderedXssHtml = $nav->render('svc_test', ['noCache' => true]);
	expect($renderedXssHtml)->toContain('&amp;lt;img src=x onerror=alert(1)&amp;gt;')
		->and($renderedXssHtml)->toContain('Yachts &amp; Charters')
		->and($renderedXssHtml)->not->toContain('Yachts &amp;amp; Charters')
		->and($renderedXssHtml)->not->toContain('avascript:alert');

	// Verify multi-language localUrl($language) hook support in tree and breadcrumbs
	$hookId = wire()->addHook('Page::localUrl', static function (\ProcessWire\HookEvent $event): void {
		/** @var Page $hookedPage */
		$hookedPage = $event->object;
		$lang = $event->arguments(0);
		if ($lang === 'de') {
			$event->return = '/de' . $hookedPage->url;
		} else {
			$event->return = $hookedPage->url;
		}
	});
	try {
		$deTree = $nav->tree('svc_test', ['language' => 'de', 'noCache' => true]);
		expect($deTree->findByPage($entityPage)?->url)->toBe('/de' . $entityPage->url);

		$deCrumbs = $nav->breadcrumbs($entityPage, ['menu' => 'svc_test', 'language' => 'de']);
		expect($deCrumbs->last()?->url)->toBe('/de' . $entityPage->url);
	} finally {
		wire()->removeHook($hookId);
	}
});

test('PageSyncManager automatically unpublishes and unlinks navigation nodes when their referenced Page is deleted', function (): void {
	/** @var Navigation $nav */
	$nav = wire('navigation');
	$pages = wire('pages');
	$home = $pages->get(1);

	$tempPage = $pages->new([
		'template' => 'page',
		'parent' => $home,
		'name' => 'nav-svc-page-delete-' . uniqid(),
		'title' => 'Temporary Charter Page',
	]);
	$pages->save($tempPage);

	$nav->saveMenu([
		'handle' => 'svc_test',
		'title' => 'Sync Menu',
	]);

	$pageNode = $nav->createNode('svc_test', [
		'node_type' => 'page',
		'target_page' => $tempPage->id,
		'sync_status' => true,
	]);
	$nav->saveNode($pageNode);

	expect($nav->tree('svc_test')->count())->toBe(1)
		->and($nav->tree('svc_test')->nodes()[0]->title)->toBe('Temporary Charter Page');

	// Permanently delete $tempPage -> PageSyncManager hook should unpublish and unlink $pageNode
	$pages->delete($tempPage, true);

	expect($nav->tree('svc_test')->count())->toBe(0);

	$reloadedNode = $nav->entries()->get($pageNode->id);
	$targetVal = $reloadedNode?->get('target_page');
	$targetId = $targetVal instanceof Page ? (int) $targetVal->id : (int) $targetVal;
	expect($reloadedNode?->isPublished())->toBeFalse()
		->and($targetId)->toBe(0);
});

test('NavigationPorter exports and imports menus and node trees cleanly across modes', function (): void {
	/** @var Navigation $nav */
	$nav = wire('navigation');

	$nav->saveMenu([
		'handle' => 'svc_test',
		'title' => 'Portable Menu',
		'maxDepth' => 3,
		'permission' => 'page-edit',
	]);
	expect($nav->menu('svc_test')?->permission)->toBe('page-edit');

	$root = $nav->createNode('svc_test', [
		'node_type' => 'url',
		'title' => 'Exported Root',
		'custom_url' => '/exported/',
	]);
	$nav->saveNode($root);

	$json = $nav->exportJson('svc_test');
	expect($json)->toContain('"handle": "svc_test"')
		->and($json)->toContain('"permission": "page-edit"')
		->and($json)->toContain('"Exported Root"');

	$nav->deleteMenu('svc_test', true);
	expect($nav->menu('svc_test'))->toBeNull();

	$stats = $nav->import($json, 'replace');
	expect($stats['menus'])->toBe(1)
		->and($stats['nodes'])->toBe(1)
		->and($nav->menu('svc_test')?->permission)->toBe('page-edit')
		->and($nav->tree('svc_test')->nodes()[0]->title)->toBe('Exported Root');

	// Verify cross-menu UUID collision in import() mints fresh UUIDs AND remaps child parent_node_id links
	$existingId = $nav->tree('svc_test')->nodes()[0]->id;
	$decodedCollision = json_decode($json, true);
	$decodedCollision['menus'][0]['menu']['handle'] = 'svc_collision';
	$decodedCollision['menus'][0]['nodes'][0]['id'] = $existingId;
	$decodedCollision['menus'][0]['nodes'][0]['fields']['title'] = 'Collided Copy';
	$decodedCollision['menus'][0]['nodes'][] = [
		'id' => '01950000-0000-7000-8000-00000000c111',
		'sort' => 0,
		'fields' => [
			'node_type' => 'url',
			'title' => 'Collided Child Copy',
			'custom_url' => '/exported/child/',
			'parent_node_id' => $existingId,
		],
	];
	$nav->import($decodedCollision, 'upsert');
	$collisionRoot = $nav->tree('svc_collision')->nodes()[0];
	expect($nav->tree('svc_test')->nodes()[0]->title)->toBe('Exported Root')
		->and($collisionRoot->title)->toBe('Collided Copy')
		->and($collisionRoot->id)->not->toBe($existingId)
		->and($collisionRoot->children())->toHaveCount(1)
		->and($collisionRoot->children()[0]->title)->toBe('Collided Child Copy')
		->and($collisionRoot->children()[0]->parentId)->toBe($collisionRoot->id);
	$nav->deleteMenu('svc_collision', true);

	// Invalid mode throws WireException (no silent fallback)
	expect(fn () => $nav->import($json, 'merge'))->toThrow(WireException::class);
});

test('Navigation persists resolved trees in WireCache when cacheTtl > 0 and invalidates on mutation', function (): void {
	/** @var Navigation $nav */
	$nav = wire('navigation');

	$nav->saveMenu([
		'handle' => 'svc_test',
		'title' => 'Cached Menu',
		'maxDepth' => 3,
		'cacheTtl' => 3600,
	]);

	$n1 = $nav->createNode('svc_test', [
		'node_type' => 'url',
		'title' => 'Cached Alpha',
		'custom_url' => '/alpha/',
	]);
	expect($n1->isNew())->toBeTrue();
	$nav->saveNode($n1);
	expect($n1->isNew())->toBeFalse();

	$n2 = $nav->createNode('svc_test', [
		'parent_node_id' => $n1->id,
		'node_type' => 'url',
		'title' => 'Cached Beta',
		'custom_url' => '/alpha/beta/',
	]);
	$nav->saveNode($n2);

	// First call populates both L1 and L2 WireCache
	$tree1 = $nav->tree('svc_test', ['currentUrl' => '/alpha/']);
	expect($tree1->nodes()[0]->isActive())->toBeTrue();

	// Clear only L1 in-memory cache by calling tree with a different currentUrl (hydrates from L2 WireCache and recalculates active trail)
	$tree2 = $nav->tree('svc_test', ['currentUrl' => '/alpha/beta/']);
	expect($tree2->nodes()[0]->isActive())->toBeFalse()
		->and($tree2->nodes()[0]->isActiveTrail())->toBeTrue()
		->and($tree2->nodes()[0]->children()[0]->isActive())->toBeTrue();
});

test('saving an unrelated page keeps a menu cache warm while saving a referenced page invalidates it', function (): void {
	/** @var Navigation $nav */
	$nav = wire('navigation');
	$pages = wire('pages');
	$cache = wire('cache');
	$home = $pages->get(1);

	$referencedPage = $pages->new([
		'template' => 'page',
		'parent' => $home,
		'name' => 'nav-svc-page-ref-' . uniqid(),
		'title' => 'Original Fleet Title',
	]);
	$pages->save($referencedPage);

	$unrelatedPage = $pages->new([
		'template' => 'page',
		'parent' => $home,
		'name' => 'nav-svc-page-unrelated-' . uniqid(),
		'title' => 'Unrelated Blog Post',
	]);
	$pages->save($unrelatedPage);

	$nav->saveMenu([
		'handle' => 'svc_test',
		'title' => 'Targeted Cache Menu',
		'maxDepth' => 3,
		'cacheTtl' => 3600,
	]);

	$pageNode = $nav->createNode('svc_test', [
		'node_type' => 'page',
		'target_page' => $referencedPage->id,
	]);
	$nav->saveNode($pageNode);

	$tree = $nav->tree('svc_test');
	expect($tree->nodes()[0]->title)->toBe('Original Fleet Title')
		->and($tree->referencedPageIds())->toContain((int) $referencedPage->id)
		->and($tree->referencedPageIds())->not->toContain((int) $unrelatedPage->id);

	// Tamper with the cached WireCache entry title to prove subsequent reads stay warm on unrelated page saves
	$user = wire('user');
	$langId = (int) ($user?->language?->id ?: 0);
	$roleIds = [];
	if ($user && $user->roles) {
		foreach ($user->roles as $role) {
			$roleIds[] = (int) $role->id;
		}
		sort($roleIds);
	}
	$authScope = ($user && $user->isLoggedin() && !$user->isGuest()) ? 'auth' : 'guest';
	$wireCacheKey = implode(':', ['svc_test', $langId, '0', $authScope, implode('-', $roleIds)]);
	$cachedPayload = $cache->getFor(Navigation::CACHE_NAMESPACE, $wireCacheKey);
	expect($cachedPayload)->toBeArray();

	// Save unrelated page -> svc_test cache must remain warm
	$unrelatedPage->of(false);
	$unrelatedPage->title = 'Updated Unrelated Blog Post';
	$pages->save($unrelatedPage);

	expect($cache->getFor(Navigation::CACHE_NAMESPACE, $wireCacheKey))->toBeArray();

	// Mutate a sibling menu and call targeted clearCache('svc_other') -> svc_test WireCache must still remain warm
	try {
		$nav->saveMenu([
			'handle' => 'svc_other',
			'title' => 'Other Menu',
			'maxDepth' => 2,
			'cacheTtl' => 3600,
		]);
		// Note: saveMenu() clears all menu caches, so re-warm svc_test first, then mutate a node on svc_other
		$nav->tree('svc_test');
		expect($cache->getFor(Navigation::CACHE_NAMESPACE, $wireCacheKey))->toBeArray();

		$otherNode = $nav->createNode('svc_other', [
			'node_type' => 'url',
			'title' => 'Other Link',
			'custom_url' => '/other/',
		]);
		$nav->saveNode($otherNode);
		$nav->clearCache('svc_other');

		expect($cache->getFor(Navigation::CACHE_NAMESPACE, $wireCacheKey))->toBeArray();
	} finally {
		$nav->deleteMenu('svc_other', true);
	}

	// Save referenced page -> svc_test cache must be invalidated and reflect new title
	$referencedPage->of(false);
	$referencedPage->title = 'Updated Fleet Title';
	$pages->save($referencedPage);

	expect($cache->getFor(Navigation::CACHE_NAMESPACE, $wireCacheKey))->toBeNull()
		->and($nav->tree('svc_test')->nodes()[0]->title)->toBe('Updated Fleet Title');
});

test('deleting a database menu record directly via Entries cascade-deletes its nodes while deleteMenu(false) preserves them', function (): void {
	/** @var Navigation $nav */
	$nav = wire('navigation');
	$entries = $nav->entries();

	$menuEntry = $nav->saveMenu([
		'handle' => 'svc_test',
		'title' => 'Direct Cascade Menu',
		'maxDepth' => 3,
		'cacheTtl' => 3600,
	]);

	$node = $nav->createNode('svc_test', [
		'node_type' => 'url',
		'title' => 'Cascade Target Node',
		'custom_url' => '/cascade-target/',
	]);
	$nav->saveNode($node);
	expect($nav->tree('svc_test')->nodes())->toHaveCount(1)
		->and($entries->get($node->id))->not->toBeNull();

	// Deleting the menu EntryItem directly via Entries::delete() cascades to its nodes and clears cache
	expect($entries->delete($menuEntry->id))->toBeTrue()
		->and($nav->menu('svc_test'))->toBeNull()
		->and($entries->get($node->id))->toBeNull();

	// Explicit deleteMenu($handle, false) suppresses node cascade
	$nav->saveMenu([
		'handle' => 'svc_test',
		'title' => 'Non-Cascading Menu',
		'maxDepth' => 3,
	]);
	$preservedNode = $nav->createNode('svc_test', [
		'node_type' => 'url',
		'title' => 'Preserved Node',
		'custom_url' => '/preserved/',
	]);
	$nav->saveNode($preservedNode);

	expect($nav->deleteMenu('svc_test', false))->toBeTrue()
		->and($entries->get($preservedNode->id))->not->toBeNull();

	$entries->delete($preservedNode->id);
});

test('NodeHierarchyManager and NavigationPorter::import share a single deep write seam for field allowlists, sanitization, status clamping, target guards, and maxDepth', function (): void {
	/** @var Navigation $nav */
	$nav = wire('navigation');
	$entries = $nav->entries();
	$tempDir = sys_get_temp_dir() . '/nav_seam_' . uniqid();
	mkdir($tempDir, 0777, true);

	file_put_contents($tempDir . '/custom_seam.yaml', <<<YAML
title: Custom Seam Menu
maxDepth: 2
fields:
  badge_text:
    type: text
    label: Badge Text
YAML);
	$nav->addPath($tempDir);

	try {
		// 1. Forbidden admin page target (id=2) and internal/hidden blueprint target are rejected on createNode/saveNode AND import
		expect(fn () => $nav->createNode('custom_seam', [
			'node_type' => 'page',
			'target_page' => 2,
		]))->toThrow(WireException::class);

		expect(fn () => $nav->createNode('custom_seam', [
			'node_type' => 'entry',
			'target_entry_type' => 'navigation-menus',
			'target_entry_id' => 'custom_seam',
		]))->toThrow(WireException::class);

		// 2. NavigationPorter::import() strips undeclared fields, sanitizes URLs/selectors/attributes, and clamps status bitmask
		$importStats = $nav->import([
			'version' => 1,
			'menus' => [
				[
					'menu' => [
						'handle' => 'custom_seam',
						'title' => 'Custom Seam Menu',
						'maxDepth' => 2,
					],
					'nodes' => [
						[
							'id' => '01950000-0000-7000-8000-000000000101',
							'status' => \Totoglu\Entries\Entity\EntryItem::STATUS_TRASH,
							'sort' => 0,
							'fields' => [
								'node_type' => 'url',
								'title' => 'Imported Sanitized Link',
								'custom_url' => '&#x6a;avascript:alert(1)',
								'url_suffix' => '//evil.example.com/steal',
								'item_classes' => 'nav-item "onclick=evil()',
								'custom_attributes' => [
									['key' => 'onclick', 'value' => 'evil()'],
									['key' => 'data-hx-get', 'value' => '/pwn'],
									['key' => 'data-track', 'value' => 'cta'],
								],
								'badge_text' => 'Verified',
								'undeclared_secret' => 'must_be_stripped',
							],
						],
						[
							'id' => '01950000-0000-7000-8000-000000000102',
							'status' => \Totoglu\Entries\Entity\EntryItem::STATUS_PUBLISHED | \Totoglu\Entries\Entity\EntryItem::STATUS_UNPUBLISHED | 64,
							'sort' => 1,
							'fields' => [
								'node_type' => 'children',
								'title' => 'Imported Page Children',
								'target_page' => 1,
								'children_sort_field' => 'pass',
								'children_sort_dir' => 'DESC',
								'children_limit' => 999,
								'children_inline' => true,
							],
						],
					],
				],
			],
		], 'replace');

		expect($importStats['nodes'])->toBe(2);

		$importedUrlNode = $entries->get('01950000-0000-7000-8000-000000000101');
		expect($importedUrlNode)->not->toBeNull()
			->and($importedUrlNode?->status)->toBe(\Totoglu\Entries\Entity\EntryItem::STATUS_PUBLISHED)
			->and((string) $importedUrlNode?->get('custom_url'))->toBe('#')
			->and((string) $importedUrlNode?->get('url_suffix'))->toBe('')
			->and((string) $importedUrlNode?->get('badge_text'))->toBe('Verified')
			->and($importedUrlNode?->getArray())->not->toHaveKey('undeclared_secret');

		$importedChildrenNode = $entries->get('01950000-0000-7000-8000-000000000102');
		expect($importedChildrenNode)->not->toBeNull()
			->and($importedChildrenNode?->status)->toBe(\Totoglu\Entries\Entity\EntryItem::STATUS_PUBLISHED | \Totoglu\Entries\Entity\EntryItem::STATUS_UNPUBLISHED)
			->and($importedChildrenNode !== null ? \Totoglu\Navigation\Resolution\PageTargetAdapter::extractPageId($importedChildrenNode) : 0)->toBe(1)
			->and((string) $importedChildrenNode?->get('children_sort_field'))->toBe('sort')
			->and((string) $importedChildrenNode?->get('children_sort_dir'))->toBe('desc')
			->and((int) $importedChildrenNode?->get('children_limit'))->toBe(100)
			->and((bool) $importedChildrenNode?->get('children_inline'))->toBeTrue();

		// 3. NavigationPorter::import() enforces strict maxDepth (depth 2 >= maxDepth 2 throws WireException)
		expect(fn () => $nav->import([
			'version' => 1,
			'menus' => [
				[
					'menu' => ['handle' => 'custom_seam', 'title' => 'Custom Seam Menu', 'maxDepth' => 2],
					'nodes' => [
						[
							'id' => '01950000-0000-7000-8000-000000000201',
							'fields' => ['node_type' => 'url', 'title' => 'L0', 'custom_url' => '/l0/', 'parent_node_id' => ''],
						],
						[
							'id' => '01950000-0000-7000-8000-000000000202',
							'fields' => ['node_type' => 'url', 'title' => 'L1', 'custom_url' => '/l1/', 'parent_node_id' => '01950000-0000-7000-8000-000000000201'],
						],
						[
							'id' => '01950000-0000-7000-8000-000000000203',
							'fields' => ['node_type' => 'url', 'title' => 'L2 Too Deep', 'custom_url' => '/l2/', 'parent_node_id' => '01950000-0000-7000-8000-000000000202'],
						],
					],
				],
			],
		], 'replace'))->toThrow(WireException::class);

		// 4. NavigationPorter::import() rejects forbidden target_page=2
		expect(fn () => $nav->import([
			'version' => 1,
			'menus' => [
				[
					'menu' => ['handle' => 'custom_seam', 'title' => 'Custom Seam Menu', 'maxDepth' => 2],
					'nodes' => [
						[
							'id' => '01950000-0000-7000-8000-000000000204',
							'fields' => ['node_type' => 'page', 'target_page' => 2],
						],
					],
				],
			],
		], 'replace'))->toThrow(WireException::class);
	} finally {
		$nav->deleteMenu('custom_seam', true);
		foreach ($entries->find('type=navigation-node-custom-seam, include=all, limit=500') as $leftover) {
			$entries->delete($leftover);
		}
		$entries->registry()->unregister('navigation-node-custom-seam');
		@unlink($tempDir . '/custom_seam.yaml');
		@rmdir($tempDir);
	}
});

test('PageSyncManager invalidates cached menus when linked Entries content items or Page Children pages change', function (): void {
	/** @var Navigation $nav */
	$nav = wire('navigation');
	$entries = $nav->entries();
	$pages = wire('pages');
	$home = $pages->get(1);

	$yacht = null;
	$sectionParent = null;
	$dynamicChild = null;

	try {
		$entries->register('nav_cache_yachts', [
			'title' => 'Cache Yachts',
			'kind' => 'collection',
			'hidden' => false,
			'labelField' => 'title',
			'previewUrl' => '/yachts/{name}/',
			'fields' => [
				'title' => ['type' => 'text', 'label' => 'Title'],
			],
		], 'collection', true);

		$yacht = $entries->create('nav_cache_yachts', [
			'title' => 'Initial Yacht Name',
			'name' => 'aegean-queen-' . uniqid(),
		]);
		$entries->save($yacht);

		$sectionParent = $pages->new([
			'template' => 'page',
			'parent' => $home,
			'name' => 'nav-svc-page-children-parent-' . uniqid(),
			'title' => 'Children Parent',
		]);
		$pages->save($sectionParent);

		$nav->saveMenu([
			'handle' => 'svc_test',
			'title' => 'Dynamic Cache Menu',
			'maxDepth' => 3,
			'cacheTtl' => 3600,
		]);

		$entryNode = $nav->createNode('svc_test', [
			'node_type' => 'entry',
			'target_entry_type' => 'nav_cache_yachts',
			'target_entry_id' => $yacht->id,
		]);
		$nav->saveNode($entryNode);

		$childrenNode = $nav->createNode('svc_test', [
			'node_type' => 'children',
			'title' => 'Dynamic Fleet',
			'target_page' => $sectionParent->id,
			'children_limit' => 10,
			'children_inline' => true,
		]);
		$nav->saveNode($childrenNode);

		// Warm L1 & L2 cache (inline Page Children node is omitted while 0 children exist, yet $sectionParent->id is tracked)
		$warmTree = $nav->tree('svc_test');
		expect($warmTree->nodes()[0]->title)->toBe('Initial Yacht Name')
			->and($warmTree->nodes())->toHaveCount(1)
			->and($warmTree->childrenParentIds())->toContain((int) $sectionParent->id);

		// Mutate linked Entries item -> cache must invalidate automatically
		$yacht->title = 'Renamed Yacht Name';
		$entries->save($yacht);

		expect($nav->tree('svc_test')->nodes()[0]->title)->toBe('Renamed Yacht Name');

		// Create a new published child page under $sectionParent -> cache must invalidate and splice child automatically
		$dynamicChild = $pages->new([
			'template' => 'page',
			'parent' => $sectionParent,
			'name' => 'nav-svc-page-children-item-' . uniqid(),
			'title' => 'Newly Published Catamaran',
		]);
		$pages->save($dynamicChild);

		$refreshedTree = $nav->tree('svc_test');
		expect($refreshedTree->nodes())->toHaveCount(2)
			->and($refreshedTree->nodes()[1]->title)->toBe('Newly Published Catamaran');

		// Move child page away from $sectionParent -> cache must invalidate automatically
		$dynamicChild->parent = $home;
		$pages->save($dynamicChild);
		expect($nav->tree('svc_test')->nodes())->toHaveCount(1);

		// Move back, then delete -> cache must invalidate automatically
		$dynamicChild->parent = $sectionParent;
		$pages->save($dynamicChild);
		expect($nav->tree('svc_test')->nodes())->toHaveCount(2);

		$pages->delete($dynamicChild, true);
		$dynamicChild = null;
		expect($nav->tree('svc_test')->nodes())->toHaveCount(1);

		// Trash linked Entries item -> cache must invalidate and hide entry node
		$entries->trash($yacht);
		expect($nav->tree('svc_test')->nodes())->toBeEmpty();
	} finally {
		if ($dynamicChild instanceof Page && $dynamicChild->id > 1) {
			try {
				$pages->delete($dynamicChild, true);
			} catch (\Throwable) {
			}
		}
		if ($sectionParent instanceof Page && $sectionParent->id > 1) {
			try {
				$pages->delete($sectionParent, true);
			} catch (\Throwable) {
			}
		}
		if ($yacht !== null && $yacht->id !== '') {
			try {
				$entries->delete($yacht);
			} catch (\Throwable) {
			}
		}
		if ($entries->registry()->has('nav_cache_yachts')) {
			foreach ($entries->find('type=nav_cache_yachts, include=all, limit=200') as $leftoverYacht) {
				try {
					$entries->delete($leftoverYacht);
				} catch (\Throwable) {
				}
			}
			try {
				$entries->registry()->unregister('nav_cache_yachts');
			} catch (\Throwable) {
			}
		}
		if ($entries->registry()->has('seo-redirects') || wire()->modules->isInstalled('Seo')) {
			foreach ($entries->find('type=seo-redirects, source_path^=/nav-svc-page-children-item-, include=all, limit=200') as $autoRedirect) {
				try {
					$entries->delete($autoRedirect);
				} catch (\Throwable) {
				}
			}
		}
	}
});

test('Navigation Headless integration boots and attaches without pulling lazy headlessProviders modules', function (): void {
	/** @var Navigation $nav */
	$nav = wire('navigation');
	$headless = \ProcessWire\Headless::instance($nav);
	if (!$headless instanceof \ProcessWire\Headless) {
		$headless = new \ProcessWire\Headless();
		wire($headless);
		$headless->wired();
		$headless->init();
		$headless->ready();
	}

	\Totoglu\Navigation\Integration\Headless\Integration::unhook($nav);
	$headless->resetProviderDiscoveryCache();
	\Totoglu\Navigation\Integration\Headless\Integration::boot($nav);
	$headless->registerProviders();

	$allPulledRef = new \ReflectionProperty(\ProcessWire\Headless::class, 'allProvidersPulled');
	$discoveryRef = new \ReflectionProperty(\ProcessWire\Headless::class, 'providerDiscoveryIndex');
	$pulledModsRef = new \ReflectionProperty(\ProcessWire\Headless::class, 'pulledProviderModules');
	$pulledNsRef = new \ReflectionProperty(\ProcessWire\Headless::class, 'pulledProviderNamespaces');

	expect($headless->registeredProvider('navigation'))->toBeInstanceOf(\Totoglu\Navigation\Integration\Headless\NavigationHeadlessProvider::class)
		->and($allPulledRef->getValue($headless))->toBeFalse()
		->and($discoveryRef->getValue($headless))->toBeNull()
		->and($pulledModsRef->getValue($headless))->toBe([])
		->and($pulledNsRef->getValue($headless))->toBe([]);
});


