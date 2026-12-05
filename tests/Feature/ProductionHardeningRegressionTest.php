<?php // __(file-not-translatable)

declare(strict_types=1);

use ProcessWire\Entries;
use ProcessWire\Headless;
use ProcessWire\Language;
use ProcessWire\Navigation;
use ProcessWire\Page;
use ProcessWire\ProcessNavigation;
use ProcessWire\React;
use ProcessWire\WireCache;
use ProcessWire\WireException;
use ProcessWire\WirePermissionException;
use Symfony\Component\Console\Input\ArrayInput;
use Symfony\Component\Console\Output\BufferedOutput;
use Totoglu\Entries\Entity\EntryItem;
use Totoglu\Entries\Entity\Uuid;
use Totoglu\Entries\Language\EntryLanguageValue;
use Totoglu\Entries\Media\EntryFilesManager;
use Totoglu\Entries\Schema\Blueprint;
use Totoglu\Headless\Auth\HeadlessPrincipal;
use Totoglu\Headless\Context\TransformationContext;
use Totoglu\Headless\Http\HeadlessRequest;
use Totoglu\Navigation\Commands\MakeNavigationCommand;
use Totoglu\Navigation\Commands\NavigationClearCommand;
use Totoglu\Navigation\Commands\NavigationExportCommand;
use Totoglu\Navigation\Commands\NavigationImportCommand;
use Totoglu\Navigation\Entity\MenuDefinition;
use Totoglu\Navigation\Entity\NavigationNode;
use Totoglu\Navigation\Entity\NavigationTree;
use Totoglu\Navigation\Integration\Headless\Integration as HeadlessIntegration;
use Totoglu\Navigation\Integration\Headless\NavigationHeadlessProvider;
use Totoglu\Navigation\Schema\MenuRegistry;
use Totoglu\Navigation\Schema\NavigationBlueprints;
use Totoglu\Navigation\Security\NavigationSelectorGuard;
use Totoglu\Navigation\Support\NavigationTreePresenter;
use Totoglu\Navigation\Support\NodeEditorFormBuilder;
use Totoglu\Navigation\Transfer\NavigationPorter;
use Totoglu\React\Icon\IconManager;
use function ProcessWire\bootNavigationForTesting;
use function ProcessWire\wire;

require_once dirname(__DIR__) . '/bootstrap.php';

beforeEach(function (): void {
	bootNavigationForTesting();
});

test('1. P0-1/P1-3: Navigation assets include EntriesEditor.js and Workspace merges companionI18nProps', function (): void {
	$wire = wire();
	/** @var Navigation $nav */
	$nav = Navigation::instance($wire);
	$entries = $nav->entries();

	$scripts = $nav->getModuleScriptAssets(true);
	$scriptsStr = implode(' ', $scripts);
	expect($scripts[0] ?? '')->toContain('dist/ProcessNavigation.js')
		->and($scriptsStr)->toContain('EntriesEditor.js')
		->and($scriptsStr)->toContain('InputfieldEntriesBlocks.js')
		->and($scriptsStr)->toContain('InputfieldEntries.js')
		->and($scriptsStr)->not->toContain('ProcessEntries.js');

	$process = new ProcessNavigation();
	$wire->wire($process);
	$process->init();
	$_SERVER['REQUEST_METHOD'] = 'GET';
	$process->execute();

	$inertia = $wire->modules->get('Inertia');
	$props = ($inertia->getActiveResponse()?->toPageObject() ?? [])['props'] ?? [];
	foreach (array_keys($entries->companionI18nProps()) as $key) {
		expect($props)->toHaveKey($key);
	}
	unset($_SERVER['REQUEST_METHOD']);
});

test('2. P0-2: Saving Link nodes via NodeEditorFormBuilder persists override_title and sync_status across page, url, and entry subtypes', function (): void {
	$wire = wire();
	/** @var Navigation $nav */
	$nav = Navigation::instance($wire);
	$entries = $nav->entries();
	$session = $wire->session;
	$suffix = substr(uniqid('', false), -6);
	$handle = 'link_toggles_' . $suffix;
	$contentBp = 'nav_p02_item_' . $suffix;

	try {
		$nav->saveMenu(['handle' => $handle, 'title' => 'Toggle Persist Menu', 'maxDepth' => 3]);
		$entries->register($contentBp, [
			'title' => 'Toggle Content',
			'kind' => 'collection',
			'fields' => ['title' => ['type' => 'text', 'label' => 'Title']],
		], 'collection', false);
		$contentItem = $entries->create($contentBp, ['title' => 'Target Entry Title']);
		$entries->save($contentItem);

		$bpName = NavigationBlueprints::registerMenuNodeBlueprint($entries, $nav->menu($handle));
		/** @var Blueprint $blueprint */
		$blueprint = $entries->registry()->get($bpName);
		$menu = $nav->menu($handle);
		$formBuilder = new NodeEditorFormBuilder($nav);
		$wire->wire($formBuilder);

		$targets = [
			['type' => 'page', 'pageId' => 1],
			['type' => 'url', 'url' => '/custom-path/'],
			['type' => 'entry', 'resourceType' => $contentBp, 'resourceId' => $contentItem->id],
		];

		foreach ($targets as $idx => $linkSpec) {
			$csrfName = (string) $session->CSRF->getTokenName();
			$csrfVal = (string) $session->CSRF->getTokenValue();

			$node = $nav->createNode($handle, ['title' => 'Initial ' . $idx]);
			$form = $formBuilder->buildForm($node, $blueprint, $menu, true, '');
			$postArr = [
				$csrfName => $csrfVal,
				'node_type' => 'link',
				'title' => 'Forced Custom ' . $idx,
				'target_link_present' => '1',
				'target_link' => json_encode($linkSpec, JSON_THROW_ON_ERROR),
				'override_title' => '1',
				'sync_status' => '0',
			];
			$post = new \ProcessWire\WireInputData($postArr);
			$wire->wire($post);

			$_POST[$csrfName] = $csrfVal;
			$wire->input->post->set($csrfName, $csrfVal);
			try {
				$res = $formBuilder->processSubmission($node, $blueprint, $form, $menu, $post, true);
			} finally {
				unset($_POST[$csrfName]);
				$wire->input->post->remove($csrfName);
			}

			expect($res['action'])->toBe('saved');
			$reloaded = $entries->get($node->id);
			expect($reloaded)->not->toBeNull()
				->and((bool) $reloaded->get('override_title'))->toBeTrue()
				->and((bool) $reloaded->get('sync_status'))->toBeFalse();
		}
	} finally {
		$nav->deleteMenu($handle, true);
		if ($entries->registry()->has($contentBp)) {
			$entries->purgeTypes([$contentBp]);
		}
		$nav->clearCache();
	}
});

test('3. P0-3: Unpublishing a parent node hides its published subtree on frontend trees without promoting children to root', function (): void {
	$wire = wire();
	/** @var Navigation $nav */
	$nav = Navigation::instance($wire);
	$suffix = substr(uniqid('', false), -6);
	$handle = 'subtree_prune_' . $suffix;

	try {
		$nav->saveMenu(['handle' => $handle, 'title' => 'Subtree Prune Menu', 'maxDepth' => 4, 'cacheTtl' => 0]);

		$hiddenParent = $nav->createNode($handle, [
			'node_type' => 'url',
			'title' => 'Hidden Parent',
			'custom_url' => '/hidden-parent/',
		]);
		$hiddenParent->status = EntryItem::STATUS_PUBLISHED | EntryItem::STATUS_UNPUBLISHED;
		$nav->saveNode($hiddenParent);

		$publishedChild = $nav->createNode($handle, [
			'parent_node_id' => $hiddenParent->id,
			'node_type' => 'url',
			'title' => 'Published Child Under Hidden',
			'custom_url' => '/hidden-parent/child/',
		]);
		$nav->saveNode($publishedChild);

		$grandChild = $nav->createNode($handle, [
			'parent_node_id' => $publishedChild->id,
			'node_type' => 'url',
			'title' => 'Published Grandchild',
			'custom_url' => '/hidden-parent/child/grand/',
		]);
		$nav->saveNode($grandChild);

		$visibleRoot = $nav->createNode($handle, [
			'node_type' => 'url',
			'title' => 'Visible Root',
			'custom_url' => '/visible-root/',
		]);
		$nav->saveNode($visibleRoot);

		$frontendTree = $nav->tree($handle, ['includeHiddenNodes' => false, 'noCache' => true]);
		expect($frontendTree->findById($hiddenParent->id))->toBeNull()
			->and($frontendTree->findById($publishedChild->id))->toBeNull()
			->and($frontendTree->findById($grandChild->id))->toBeNull()
			->and($frontendTree->findById($visibleRoot->id))->not->toBeNull()
			->and($frontendTree->totalCount())->toBe(1);

		$adminTree = $nav->tree($handle, ['includeHiddenNodes' => true, 'noCache' => true]);
		expect($adminTree->totalCount())->toBe(4)
			->and($adminTree->findById($publishedChild->id)?->depth)->toBe(1);
	} finally {
		$nav->deleteMenu($handle, true);
		$nav->clearCache();
	}
});


test('4. P0-4: TreeBuilder redacts sensitive custom YAML fields and GET /api/v1/navigation/{handle} returns sanitized menu metadata', function (): void {
	$wire = wire();
	/** @var Navigation $nav */
	$nav = Navigation::instance($wire);
	$suffix = substr(uniqid('', false), -6);
	$handle = 'sensitive_yaml_' . $suffix;
	$tmpDir = sys_get_temp_dir() . '/pw-nav-sens-' . $suffix;
	@mkdir($tmpDir, 0775, true);
	$yamlPath = $tmpDir . '/' . $handle . '.yaml';

	try {
		file_put_contents($yamlPath, <<<YAML
title: "Sensitive Public Menu {$suffix}"
description: "Public description"
icon: "compass"
maxDepth: 3
cacheTtl: 600
permission: "navigation-admin"
includeHiddenPages: true
fields:
  api_secret:
    type: text
    sensitive: true
    label: "API Secret"
  badge_text:
    type: text
    label: "Public Badge"
YAML);
		$nav->addPath($tmpDir);

		$node = $nav->createNode($handle, [
			'node_type' => 'url',
			'title' => 'Safe Link',
			'custom_url' => '/safe-link/',
			'api_secret' => 'top-secret-token-value',
			'badge_text' => 'New',
		]);
		$nav->saveNode($node);

		$tree = $nav->tree($handle, ['includeHiddenNodes' => false]);
		$resolvedNode = $tree->findById($node->id);
		expect($resolvedNode)->not->toBeNull()
			->and($resolvedNode->customData)->not->toHaveKey('api_secret')
			->and($resolvedNode->customData['badge_text'] ?? null)->toBe('New');

		$cachedPayload = $tree->toCachePayload();
		expect(json_encode($cachedPayload, JSON_THROW_ON_ERROR))->not->toContain('top-secret-token-value');

		$headless = Headless::instance($nav);
		if ($headless instanceof Headless) {
			$provider = new NavigationHeadlessProvider($nav, $wire->sanitizer);
			$res = $provider->handle("/{$handle}", new HeadlessRequest('GET', "/api/v1/navigation/{$handle}"), new TransformationContext(principal: null));
			expect($res->status)->toBe(200);
			$menuJson = $res->data['menu'] ?? [];
			expect($menuJson['handle'] ?? null)->toBe($handle)
				->and($menuJson['customFields'] ?? [])->toContain('badge_text')
				->and($menuJson)->not->toHaveKey('permission')
				->and($menuJson)->not->toHaveKey('nodeBlueprint')
				->and($menuJson)->not->toHaveKey('source')
				->and($menuJson)->not->toHaveKey('entryId')
				->and($menuJson)->not->toHaveKey('cacheTtl')
				->and($menuJson)->not->toHaveKey('includeHiddenPages');
		}
	} finally {
		$nav->deleteMenu($handle, true);
		if (is_file($yamlPath)) {
			@unlink($yamlPath);
		}
		if (is_dir($tmpDir)) {
			@rmdir($tmpDir);
		}
		$nav->clearCache();
	}
});

test('5. P0-5/P2-1: L2 WireCache isolates logged-in guest-role users from unauthenticated guests and bounds L1 resolvedTreeCache at 500', function (): void {
	$wire = wire();
	/** @var Navigation $nav */
	$nav = Navigation::instance($wire);
	$entries = $nav->entries();
	$users = $wire->users;
	$prevUser = $users->getCurrentUser();

	$suffix = substr(uniqid('', false), -6);
	$handle = 'cache_poison_' . $suffix;
	$bpSlug = 'nav_p05_sec_' . $suffix;
	$guestRoleUser = null;

	try {
		$nav->saveMenu(['handle' => $handle, 'title' => 'Cache Isolation Menu', 'maxDepth' => 3, 'cacheTtl' => 600]);
		$entries->register($bpSlug, [
			'title' => 'Guest Role Secret',
			'kind' => 'collection',
			'fields' => ['title' => ['type' => 'text', 'label' => 'Title']],
		], 'collection', false);

		$draftEntry = $entries->create($bpSlug, ['title' => 'Unpublished Secret Record']);
		$draftEntry->status = EntryItem::STATUS_PUBLISHED | EntryItem::STATUS_UNPUBLISHED;
		$entries->save($draftEntry);

		$node = $nav->createNode($handle, [
			'node_type' => 'entry',
			'target_entry_type' => $bpSlug,
			'target_entry_id' => $draftEntry->id,
			'override_title' => false,
			'sync_status' => false,
		]);
		$nav->saveNode($node);

		// Privileged authenticated user populates L2 WireCache (:auth:) with unpublished target visible to editors
		$cache = $wire->cache;
		$privilegedTree = $nav->tree($handle, ['currentUrl' => '/']);
		expect($privilegedTree->findById($node->id))->not->toBeNull();
		$authCacheKeys = array_keys($cache->getFor(Navigation::CACHE_NAMESPACE, $handle . ':*'));
		expect(implode('|', $authCacheKeys))->toContain(':auth:');

		// Logged-in user holding only the default `guest` role gets its own :auth: cache key and cannot see the unpublished entry
		$guestRoleUser = $users->add('nav-guest-only-' . $suffix);
		$guestRoleUser->pass = 'TempPass123!@#';
		$users->save($guestRoleUser);

		$users->setCurrentUser($guestRoleUser);
		$memberTree = $nav->tree($handle, ['currentUrl' => '/']);
		expect($memberTree->findById($node->id))->toBeNull();

		// Clear L1 cache to force L2 WireCache read as anonymous guest (must use :guest:, never poisoned :auth:)
		$refProp = new \ReflectionProperty($nav, 'treeCache');
		$treeCache = $refProp->getValue($nav);
		$l1Prop = new \ReflectionProperty($treeCache, 'resolvedTreeCache');
		$l1Prop->setValue($treeCache, []);

		$users->setCurrentUser($users->get('guest'));
		$anonTree = $nav->tree($handle, ['currentUrl' => '/']);
		expect($anonTree->findById($node->id))->toBeNull();
		$allCacheKeys = array_keys($cache->getFor(Navigation::CACHE_NAMESPACE, $handle . ':*'));
		expect(implode('|', $allCacheKeys))->toContain(':auth:')
			->and(implode('|', $allCacheKeys))->toContain(':guest:');

		// Verify L1 cap at 500
		$publicNode = $nav->createNode($handle, ['node_type' => 'url', 'title' => 'Public', 'custom_url' => '/public/']);
		$nav->saveNode($publicNode);
		for ($i = 0; $i < 510; $i++) {
			$nav->tree($handle, ['currentUrl' => "/cap-test-{$i}/"]);
		}
		expect(count($l1Prop->getValue($treeCache)))->toBeLessThanOrEqual(500);
	} finally {
		$nav->deleteMenu($handle, true);
		if ($entries->registry()->has($bpSlug)) {
			$entries->purgeTypes([$bpSlug]);
		}
		if ($prevUser && $prevUser->id) {
			$users->setCurrentUser($prevUser);
		}
		if ($guestRoleUser && $guestRoleUser->id) {
			$users->delete($guestRoleUser);
		}
		$nav->clearCache();
	}
});

test('6. P1-1/P1-2: PageSyncManager invalidates on savedField, sorted, saveMany, updateMany, publishDraft, restoreRevision*, isolates unrelated hidden blueprints, and is exception-safe', function (): void {
	$wire = wire();
	/** @var Navigation $nav */
	$nav = Navigation::instance($wire);
	$entries = $nav->entries();
	$pages = $wire->pages;
	$cache = $wire->cache;
	$suffix = substr(uniqid('', false), -6);
	$handle = 'sync_ops_' . $suffix;
	$contentBp = 'nav_p12_item_' . $suffix;
	$hiddenOtherBp = 'other-hidden-' . $suffix;
	$testPage = null;
	$failHookId = null;

	try {
		expect((require dirname(__DIR__, 2) . '/Navigation.info.php')['autoload'])->toBeTrue();

		$testPage = $pages->add('page', $pages->get(1), [
			'title' => 'Sync Page Initial ' . $suffix,
			'name' => 'nav-sync-page-' . $suffix,
		]);
		$nav->saveMenu(['handle' => $handle, 'title' => 'Sync Ops Menu', 'maxDepth' => 3, 'cacheTtl' => 600]);

		$entries->register($contentBp, [
			'title' => 'Sync Item',
			'kind' => 'collection',
			'revisions' => 5,
			'drafts' => true,
			'publishable' => true,
			'fields' => ['title' => ['type' => 'text', 'label' => 'Title']],
		], 'collection', false);

		$entries->register($hiddenOtherBp, [
			'title' => 'Unrelated Hidden',
			'kind' => 'collection',
			'hidden' => true,
			'fields' => ['title' => ['type' => 'text', 'label' => 'Title']],
		], 'collection', true);

		$entryItem = $entries->create($contentBp, ['title' => 'Sync Entry V1']);
		$entries->save($entryItem);

		$pageNode = $nav->createNode($handle, ['node_type' => 'page', 'target_page' => $testPage->id, 'override_title' => false]);
		$nav->saveNode($pageNode);
		$entryNode = $nav->createNode($handle, ['node_type' => 'entry', 'target_entry_type' => $contentBp, 'target_entry_id' => $entryItem->id, 'override_title' => false]);
		$nav->saveNode($entryNode);
		$childrenNode = $nav->createNode($handle, ['node_type' => 'children', 'target_page' => 1, 'title' => 'Home Children']);
		$nav->saveNode($childrenNode);

		$warmCache = static function () use ($nav, $handle, $cache): bool {
			$nav->tree($handle, ['currentUrl' => '/']);
			return $cache->getFor(Navigation::CACHE_NAMESPACE, $handle . ':*') !== [];
		};

		// Pages::savedPageOrField via save('title') invalidates L2 cache
		expect($warmCache())->toBeTrue();
		$testPage->of(false);
		$testPage->title = 'Sync Page Renamed ' . $suffix;
		$testPage->save('title');
		expect($nav->tree($handle, ['currentUrl' => '/'])->findById($pageNode->id)?->title)->toBe('Sync Page Renamed ' . $suffix);

		// Pages::sorted invalidates Page Children menu
		expect($warmCache())->toBeTrue();
		$pages->sort($testPage, $testPage->sort);
		expect($cache->getFor(Navigation::CACHE_NAMESPACE, $handle . ':*'))->toBe([]);

		// Trashing unrelated hidden blueprint does NOT wipe Navigation L2 cache
		$hiddenRec = $entries->create($hiddenOtherBp, ['title' => 'Unrelated Item']);
		$entries->save($hiddenRec);
		expect($warmCache())->toBeTrue();
		$entries->trash($hiddenRec);
		expect($cache->getFor(Navigation::CACHE_NAMESPACE, $handle . ':*'))->not->toBe([]);
		$entries->restore($hiddenRec);
		expect($cache->getFor(Navigation::CACHE_NAMESPACE, $handle . ':*'))->not->toBe([]);

		// Entries::updateMany invalidates L2 cache
		$entries->updateMany("id={$entryItem->id}, limit=1", ['title' => 'Sync Entry Bulk']);
		expect($nav->tree($handle, ['currentUrl' => '/'])->findById($entryNode->id)?->title)->toBe('Sync Entry Bulk');

		// Entries::saveMany invalidates L2 cache
		expect($warmCache())->toBeTrue();
		$entryItem->set('title', 'Sync Entry SaveMany');
		$entries->saveMany([$entryItem]);
		expect($nav->tree($handle, ['currentUrl' => '/'])->findById($entryNode->id)?->title)->toBe('Sync Entry SaveMany');

		// Entries::publishDraft invalidates L2 cache
		expect($warmCache())->toBeTrue();
		$entryItem->set('title', 'Sync Entry Published Draft');
		$entries->saveDraft($entryItem);
		$publishedDraft = $entries->publishDraft($entryItem);
		expect($publishedDraft)->not->toBeNull()
			->and($nav->tree($handle, ['currentUrl' => '/'])->findById($entryNode->id)?->title)->toBe('Sync Entry Published Draft');

		// Entries::restoreRevision and restoreRevisionFields invalidate L2 cache
		$revs = $entries->revisions($entryItem->id);
		expect(count($revs))->toBeGreaterThanOrEqual(2);
		$olderRev = $revs[1];
		$newerRev = $revs[0];
		expect($warmCache())->toBeTrue();
		$entries->restoreRevision($entryItem->id, $olderRev->id);
		expect($cache->getFor(Navigation::CACHE_NAMESPACE, $handle . ':*'))->toBe([]);
		expect($warmCache())->toBeTrue();
		$entries->restoreRevisionFields($entryItem->id, $newerRev->id, ['title']);
		expect($cache->getFor(Navigation::CACHE_NAMESPACE, $handle . ':*'))->toBe([]);

		// Entries::processScheduledPublications invalidates L2 cache when entries transition
		$schedEntry = $entries->create($contentBp, [
			'title' => 'Scheduled Due Item',
			'publish_from' => time() - 60,
		]);
		$schedEntry->status = EntryItem::STATUS_PUBLISHED | EntryItem::STATUS_UNPUBLISHED;
		$entries->save($schedEntry);
		expect($warmCache())->toBeTrue();
		$schedStats = $entries->processScheduledPublications($contentBp);
		expect(($schedStats['published'] ?? 0) + ($schedStats['expired'] ?? 0))->toBeGreaterThanOrEqual(1)
			->and($cache->getFor(Navigation::CACHE_NAMESPACE, $handle . ':*'))->toBe([]);

		// Exception during Entries::delete does not corrupt pending delete map for subsequent deletes
		$ephemeralNode = $nav->createNode($handle, ['node_type' => 'url', 'title' => 'Ephemeral', 'custom_url' => '/ephem/']);
		$nav->saveNode($ephemeralNode);
		$failHookId = $entries->addHookBefore('delete', static function (\ProcessWire\HookEvent $e) use ($entryNode): void {
			$target = $e->arguments(0);
			if ($target instanceof EntryItem && $target->id === $entryNode->id) {
				throw new \RuntimeException('Simulated delete failure');
			}
		});
		expect(fn () => $entries->delete($entryNode))->toThrow(\RuntimeException::class);
		$entries->removeHook($failHookId);
		$failHookId = null;

		expect($warmCache())->toBeTrue();
		$entries->delete($ephemeralNode);
		expect($cache->getFor(Navigation::CACHE_NAMESPACE, $handle . ':*'))->toBe([]);
	} finally {
		if ($failHookId !== null) {
			$entries->removeHook($failHookId);
		}
		$nav->deleteMenu($handle, true);
		if ($testPage && $testPage->id) {
			$pages->delete($testPage, true);
		}
		foreach ([$contentBp, $hiddenOtherBp] as $bp) {
			if ($entries->registry()->has($bp)) {
				$entries->purgeTypes([$bp]);
			}
		}
		$nav->clearCache();
	}
});

test('7. P1-1/P1-3: Pre-save _entries_draft_id preserves UUID continuity and rejects cross-user draft UUID hijacking on InputfieldFileAjax upload', function (): void {
	$wire = wire();
	/** @var Navigation $nav */
	$nav = Navigation::instance($wire);
	$input = $wire->input;
	$session = $wire->session;
	$users = $wire->users;
	$roles = $wire->roles;
	$permissions = $wire->permissions;
	$prevUser = $users->getCurrentUser();
	$suffix = substr(uniqid('', false), -6);
	$handle = 'draft_uuid_' . $suffix;
	$tmpDir = sys_get_temp_dir() . '/pw-nav-draft-' . $suffix;
	@mkdir($tmpDir, 0775, true);
	$yamlPath = $tmpDir . '/' . $handle . '.yaml';
	$foreignDraftUuid = Uuid::v7();
	$foreignDraftDir = rtrim((string) $wire->config->paths->files, '/') . '/entries/' . strtolower($foreignDraftUuid) . '/';
	$testerRole = null;
	$userA = null;
	$userB = null;

	$process = new ProcessNavigation();
	$wire->wire($process);
	$process->init();

	$prevMethod = $_SERVER['REQUEST_METHOD'] ?? null;

	try {
		file_put_contents($yamlPath, <<<YAML
title: "Draft UUID Menu {$suffix}"
maxDepth: 3
fields:
  promo_photo:
    type: image
    label: "Promo Photo"
YAML);
		$nav->addPath($tmpDir);

		$_SERVER['REQUEST_METHOD'] = 'GET';
		$input->get->set('menu', $handle);
		$process->execute();
		$inertia = $wire->modules->get('Inertia');
		$wsProps = ($inertia->getActiveResponse()?->toPageObject() ?? [])['props'] ?? [];
		$draftUuid = (string) ($wsProps['createNodeForm']['values']['_entries_draft_id'] ?? '');
		expect($draftUuid)->not->toBeEmpty();

		$csrfName = (string) $session->CSRF->getTokenName();
		$csrfVal = (string) $session->CSRF->getTokenValue();

		// Simulated AJAX upload with draft UUID without attached file returns valid empty/array response
		$_SERVER['REQUEST_METHOD'] = 'POST';
		$_POST = [$csrfName => $csrfVal];
		$input->post->set($csrfName, $csrfVal);
		$input->get->set('InputfieldFileAjax', '1');
		$input->get->set('entries_upload_uuid', $draftUuid);
		$input->get->set('entries_upload_field', 'promo_photo');
		$uploadOut = $process->execute();
		expect($uploadOut)->toBeIn(['', '[]']);
		$input->get->remove('InputfieldFileAjax');
		$input->get->remove('entries_upload_uuid');
		$input->get->remove('entries_upload_field');

		// Cross-user draft UUID ownership rejection (P1-1): User B cannot upload into User A's unpersisted draft directory
		$navPerm = $permissions->get('navigation');
		$testerRole = $roles->add('nav-draft-role-' . $suffix);
		if ($navPerm && $navPerm->id) {
			$testerRole->addPermission($navPerm);
		}
		$testerRole->save();

		$userA = $users->add('nav-draft-a-' . $suffix);
		$userA->pass = 'TempPass123!@#';
		$userA->addRole($testerRole);
		$users->save($userA);

		$userB = $users->add('nav-draft-b-' . $suffix);
		$userB->pass = 'TempPass123!@#';
		$userB->addRole($testerRole);
		$users->save($userB);

		@mkdir($foreignDraftDir, 0775, true);
		file_put_contents($foreignDraftDir . 'seed.txt', 'user-a-draft');
		EntryFilesManager::writeDraftOwnerManifest($foreignDraftUuid, $userA, $wire);

		$users->setCurrentUser($userB);
		$csrfNameB = (string) $session->CSRF->getTokenName();
		$csrfValB = (string) $session->CSRF->getTokenValue();
		$input->post->removeAll();
		$_POST = [$csrfNameB => $csrfValB];
		$input->post->set($csrfNameB, $csrfValB);
		$input->get->set('InputfieldFileAjax', '1');
		$input->get->set('entries_upload_uuid', $foreignDraftUuid);
		$input->get->set('entries_upload_field', 'promo_photo');
		expect(fn () => $process->execute())->toThrow(WirePermissionException::class);

		$users->setCurrentUser($prevUser);
		$input->get->remove('InputfieldFileAjax');
		$input->get->remove('entries_upload_uuid');
		$input->get->remove('entries_upload_field');
		$input->post->removeAll();

		// Submit saveDrawerNode with _entries_draft_id -> persisted node reuses $draftUuid!
		$csrfNameSave = (string) $session->CSRF->getTokenName();
		$csrfValSave = (string) $session->CSRF->getTokenValue();
		$_POST = [$csrfNameSave => $csrfValSave];
		$input->post->set($csrfNameSave, $csrfValSave);
		$input->post->set('nav_action', 'saveDrawerNode');
		$input->post->set('_entries_draft_id', $draftUuid);
		$input->post->set('node_type', 'link');
		$input->post->set('title', 'Draft Continuity Node');
		$input->post->set('target_link_present', '1');
		$input->post->set('target_link', json_encode(['type' => 'url', 'url' => '/draft-ok/'], JSON_THROW_ON_ERROR));
		$process->execute();

		$saved = $nav->entries()->get($draftUuid);
		expect($saved)->not->toBeNull()
			->and((string) $saved->get('title'))->toBe('Draft Continuity Node');
	} finally {
		if ($prevUser && $prevUser->id) {
			$users->setCurrentUser($prevUser);
		}
		$input->get->remove('menu');
		$input->get->remove('InputfieldFileAjax');
		$input->get->remove('entries_upload_uuid');
		$input->get->remove('entries_upload_field');
		$input->post->removeAll();
		$_POST = [];
		if ($prevMethod === null) {
			unset($_SERVER['REQUEST_METHOD']);
		} else {
			$_SERVER['REQUEST_METHOD'] = $prevMethod;
		}
		if (is_dir($foreignDraftDir)) {
			foreach (glob($foreignDraftDir . '{,.}*', GLOB_BRACE) ?: [] as $f) {
				if (is_file($f) || is_link($f)) {
					@unlink($f);
				}
			}
			@rmdir($foreignDraftDir);
		}
		foreach ([$userA, $userB] as $u) {
			if ($u && $u->id) {
				$users->delete($u);
			}
		}
		if ($testerRole && $testerRole->id) {
			$roles->delete($testerRole);
		}
		$nav->deleteMenu($handle, true);
		if (is_file($yamlPath)) {
			@unlink($yamlPath);
		}
		if (is_dir($tmpDir)) {
			@rmdir($tmpDir);
		}
		$nav->clearCache();
	}
});

test('8. P1-5: NavigationTreePresenter emits published=true and targetPublished=false when a published node targets an unpublished page', function (): void {
	$wire = wire();
	/** @var Navigation $nav */
	$nav = Navigation::instance($wire);
	$pages = $wire->pages;
	$suffix = substr(uniqid('', false), -6);
	$handle = 'target_unpub_' . $suffix;
	$unpubPage = null;

	try {
		$unpubPage = $pages->add('page', $pages->get(1), [
			'title' => 'Unpublished Target ' . $suffix,
			'name' => 'nav-unpub-target-' . $suffix,
		]);
		$unpubPage->addStatus(Page::statusUnpublished);
		$unpubPage->save();

		$nav->saveMenu(['handle' => $handle, 'title' => 'Unpublished Target Menu', 'maxDepth' => 3]);
		$node = $nav->createNode($handle, [
			'node_type' => 'page',
			'target_page' => $unpubPage->id,
			'sync_status' => true,
		]);
		$nav->saveNode($node);

		$menu = $nav->menu($handle);
		$tree = $nav->tree($handle, ['includeHiddenNodes' => true, 'noCache' => true]);
		$rows = NavigationTreePresenter::serializeTreeBranch($tree->nodes(), $menu, true);

		expect($rows)->toHaveCount(1)
			->and($rows[0]['published'] ?? null)->toBeTrue()
			->and($rows[0]['targetPublished'] ?? null)->toBeFalse();
	} finally {
		$nav->deleteMenu($handle, true);
		if ($unpubPage && $unpubPage->id) {
			$pages->delete($unpubPage, true);
		}
		$nav->clearCache();
	}
});

test('9. P1-6/P1-4: STATUS_LOCKED blocks NavigationPorter upsert/replace, NodeHierarchyManager sibling/cascade-false/saveNode, preserves untouched reorder, and locks drawer selects + dirtyGuard', function (): void {
	$wire = wire();
	/** @var Navigation $nav */
	$nav = Navigation::instance($wire);
	$entries = $nav->entries();
	$suffix = substr(uniqid('', false), -6);
	$handle = 'locked_gaps_' . $suffix;

	try {
		$nav->saveMenu(['handle' => $handle, 'title' => 'Locked Gaps Menu', 'maxDepth' => 3]);
		$lockedNode = $nav->createNode($handle, ['node_type' => 'url', 'title' => 'Locked Node', 'custom_url' => '/locked/']);
		$lockedNode->sort = 0;
		$lockedNode->addStatus(EntryItem::STATUS_LOCKED);
		$nav->saveNode($lockedNode);

		$adjacentNode = $nav->createNode($handle, ['node_type' => 'url', 'title' => 'Adjacent Node', 'custom_url' => '/adj/']);
		$adjacentNode->sort = 1;
		$nav->saveNode($adjacentNode);

		// 1. Direct saveNode() on an existing locked node is rejected
		$lockedNode->set('title', 'Bypassed');
		expect(fn () => $nav->saveNode($lockedNode))->toThrow(WireException::class);

		// 2. moveNodeSibling() attempting to swap adjacent unlocked node past locked neighbor is rejected
		expect(fn () => $nav->moveNodeSibling($adjacentNode->id, -1))->toThrow(WireException::class);

		// 3. reorderTree() succeeds WITHOUT resaving unchanged locked node
		$savedIds = [];
		$saveSpyId = $entries->addHookAfter('saved', static function (\ProcessWire\HookEvent $e) use (&$savedIds): void {
			$savedItem = $e->arguments(0);
			if ($savedItem instanceof EntryItem) {
				$savedIds[] = strtolower($savedItem->id);
			}
		});
		$extraNode = $nav->createNode($handle, ['node_type' => 'url', 'title' => 'Extra Node', 'custom_url' => '/extra/']);
		$extraNode->sort = 2;
		$nav->saveNode($extraNode);
		$savedIds = [];

		$reordered = $nav->reorderTree($handle, [
			['id' => $lockedNode->id, 'parent_id' => '', 'sort' => 0],
			['id' => $extraNode->id, 'parent_id' => '', 'sort' => 1],
			['id' => $adjacentNode->id, 'parent_id' => '', 'sort' => 2],
		]);
		$entries->removeHook($saveSpyId);
		expect($reordered)->toBe(2)
			->and($savedIds)->not->toContain(strtolower($lockedNode->id));

		// 4. Porter import upsert skips locked node without stripping lock; replace dry-run rejects
		$upsertRes = $nav->import([
			'version' => 1,
			'menus' => [[
				'menu' => ['handle' => $handle, 'title' => 'Locked Gaps Menu'],
				'nodes' => [[
					'id' => $lockedNode->id,
					'status' => EntryItem::STATUS_PUBLISHED,
					'fields' => ['node_type' => 'url', 'title' => 'Overwritten Locked', 'custom_url' => '/hijack/'],
				]],
			]],
		], 'upsert');
		expect($upsertRes['skipped'])->toBe(1)
			->and($entries->get($lockedNode->id)?->hasStatus(EntryItem::STATUS_LOCKED))->toBeTrue();

		expect(fn () => $nav->import([
			'version' => 1,
			'menus' => [['menu' => ['handle' => $handle, 'title' => 'Locked Gaps Menu'], 'nodes' => []]],
		], 'replace', true))->toThrow(WireException::class);

		// 5. Unlocked parent with locked child cannot be non-cascade deleted (promotion would mutate locked child)
		$parentNode = $nav->createNode($handle, ['node_type' => 'url', 'title' => 'Parent', 'custom_url' => '/p/']);
		$nav->saveNode($parentNode);
		$lockedChild = $nav->createNode($handle, ['parent_node_id' => $parentNode->id, 'node_type' => 'url', 'title' => 'Locked Child', 'custom_url' => '/p/c/']);
		$lockedChild->addStatus(EntryItem::STATUS_LOCKED);
		$nav->saveNode($lockedChild);
		expect(fn () => $nav->deleteNode($parentNode->id, false))->toThrow(WireException::class);

		// 6. Locked drawer form sets dirtyGuard=false and locks node_type + parent_node_id
		$menuDef = $nav->menu($handle);
		$bpName = NavigationBlueprints::registerMenuNodeBlueprint($entries, $menuDef);
		/** @var Blueprint $bp */
		$bp = $entries->registry()->get($bpName);
		$builder = new NodeEditorFormBuilder($nav);
		$wire->wire($builder);
		$lockedFresh = $entries->get($lockedNode->id);
		$form = $builder->buildForm($lockedFresh, $bp, $menuDef, false, '');
		expect((bool) $form->getChildByName('node_type')?->get('locked'))->toBeTrue()
			->and((bool) $form->getChildByName('parent_node_id')?->get('locked'))->toBeTrue();
		$serialized = $builder->serializeForm($form, $bp, $lockedFresh, false);
		expect($serialized['dirtyGuard'] ?? null)->toBeFalse();
	} finally {
		$lockedAll = $entries->find("type=navigation-nodes, menu_handle={$handle}, include=all, limit=100");
		foreach ($lockedAll as $item) {
			if ($item instanceof EntryItem && $item->hasStatus(EntryItem::STATUS_LOCKED)) {
				$item->removeStatus(EntryItem::STATUS_LOCKED);
				$entries->save($item);
			}
		}
		$nav->deleteMenu($handle, true);
		$nav->clearCache();
	}
});

test('10. P1-7: ProcessNavigation::handleEditMenu blocks demo POSTs (including restore_revision_id and unlock) and sets editorTabs.isNew=true for YAML-only menus', function (): void {
	$wire = wire();
	/** @var Navigation $nav */
	$nav = Navigation::instance($wire);
	$config = $wire->config;
	$input = $wire->input;
	$session = $wire->session;
	$suffix = substr(uniqid('', false), -6);
	$dbHandle = 'demo_guard_' . $suffix;
	$yamlHandle = 'yaml_isnew_' . $suffix;
	$tmpDir = sys_get_temp_dir() . '/pw-nav-isnew-' . $suffix;
	@mkdir($tmpDir, 0775, true);
	$yamlPath = $tmpDir . '/' . $yamlHandle . '.yaml';
	$prevDemo = (bool) $config->demo;
	$prevMethod = $_SERVER['REQUEST_METHOD'] ?? null;

	$process = new ProcessNavigation();
	$wire->wire($process);
	$process->init();

	try {
		file_put_contents($yamlPath, "title: YAML Unpersisted\nmaxDepth: 3\n");
		$nav->addPath($tmpDir);

		// YAML-only unpersisted menu sets editorTabs.isNew = true
		$_SERVER['REQUEST_METHOD'] = 'GET';
		$input->get->set('handle', $yamlHandle);
		$process->executeEditMenu();
		$inertia = $wire->modules->get('Inertia');
		$yamlProps = ($inertia->getActiveResponse()?->toPageObject() ?? [])['props'] ?? [];
		$yamlFormJson = json_encode($yamlProps['formSchema'] ?? [], JSON_THROW_ON_ERROR);
		expect($yamlProps['isCreate'] ?? null)->toBeTrue()
			->and($yamlFormJson)->not->toContain('"_entries_item_locked"');
		$input->get->remove('handle');

		// DB menu with STATUS_LOCKED and a revision snapshot
		$entryV1 = $nav->saveMenu(['handle' => $dbHandle, 'title' => 'Demo V1', 'maxDepth' => 3]);
		$entryV2 = $nav->saveMenu(['handle' => $dbHandle, 'title' => 'Demo V2', 'maxDepth' => 4]);
		$revs = $nav->entries()->revisions($entryV2->id);
		$revV1 = end($revs);
		$lockedEntry = $nav->entries()->get($entryV2->id);
		$lockedEntry->addStatus(EntryItem::STATUS_LOCKED);
		$nav->entries()->save($lockedEntry);

		$config->demo = true;
		$csrfName = (string) $session->CSRF->getTokenName();
		$csrfVal = (string) $session->CSRF->getTokenValue();

		// Attempt restore_revision_id under demo mode -> blocked and surfaced in Inertia flash/notices
		$wire->errors(['clear' => true]);
		$_SERVER['REQUEST_METHOD'] = 'POST';
		$_POST = [$csrfName => $csrfVal];
		$input->get->set('handle', $dbHandle);
		$input->post->set($csrfName, $csrfVal);
		$input->post->set('restore_revision_id', $revV1->id);
		$process->executeEditMenu();
		$restorePageObj = $inertia->getActiveResponse()?->toPageObject() ?? [];
		$restoreFlash = (array) ($restorePageObj['flash'] ?? []);
		$restoreFlashErrors = array_merge(
			array_values((array) ($restoreFlash['errors'] ?? [])),
			array_values((array) ($restorePageObj['props']['flash']['errors'] ?? [])),
			array_values((array) ($restorePageObj['props']['workspace']['flash']['errors'] ?? [])),
			array_values($wire->errors('array')),
		);
		expect($nav->menu($dbHandle)?->title)->toBe('Demo V2')
			->and(implode(' ', $restoreFlashErrors))->toContain('demo mode');

		// Attempt _entries_item_locked unlock under demo mode -> blocked and surfaced in Inertia flash/notices
		$wire->errors(['clear' => true]);
		$csrfName2 = (string) $session->CSRF->getTokenName();
		$csrfVal2 = (string) $session->CSRF->getTokenValue();
		$_POST = [$csrfName2 => $csrfVal2];
		$input->post->remove('restore_revision_id');
		$input->post->set($csrfName2, $csrfVal2);
		$input->post->set('_entries_item_locked', '0');
		$process->executeEditMenu();
		$unlockPageObj = $inertia->getActiveResponse()?->toPageObject() ?? [];
		$unlockFlash = (array) ($unlockPageObj['flash'] ?? []);
		$unlockFlashErrors = array_merge(
			array_values((array) ($unlockFlash['errors'] ?? [])),
			array_values((array) ($unlockPageObj['props']['flash']['errors'] ?? [])),
			array_values((array) ($unlockPageObj['props']['workspace']['flash']['errors'] ?? [])),
			array_values($wire->errors('array')),
		);
		expect($nav->entries()->get($entryV2->id)?->hasStatus(EntryItem::STATUS_LOCKED))->toBeTrue()
			->and(implode(' ', $unlockFlashErrors))->toContain('demo mode');
	} finally {
		$config->demo = $prevDemo;
		$wire->errors(['clear' => true]);
		$input->get->remove('handle');
		$input->post->removeAll();
		$_POST = [];
		if ($prevMethod === null) {
			unset($_SERVER['REQUEST_METHOD']);
		} else {
			$_SERVER['REQUEST_METHOD'] = $prevMethod;
		}
		$locked = $nav->entries()->findOne("type=" . NavigationBlueprints::TYPE_MENUS . ", handle={$dbHandle}, include=all");
		if ($locked instanceof EntryItem && $locked->hasStatus(EntryItem::STATUS_LOCKED)) {
			$locked->removeStatus(EntryItem::STATUS_LOCKED);
			$nav->entries()->save($locked);
		}
		$nav->deleteMenu($dbHandle, true);
		if (is_file($yamlPath)) {
			@unlink($yamlPath);
		}
		if (is_dir($tmpDir)) {
			@rmdir($tmpDir);
		}
		$nav->clearCache();
	}
});

test('11. P0-1 regression: Fresh Navigation::init() registers IconManager icons, attaches lazy Entries blueprints without calling entries(), and resets on uninstall', function (): void {
	$wire = wire();
	/** @var Navigation $origNav */
	$origNav = Navigation::instance($wire);
	/** @var Entries $entries */
	$entries = $wire->fuel->get('entries');
	expect($entries)->toBeInstanceOf(Entries::class);

	$freshNav = new Navigation();
	$wire->wire($freshNav);

	try {
		$freshNav->wired();
		$freshNav->init();

		expect(IconManager::isAdminIconRegistered('sitemap'))->toBeTrue();

		$lazyIdProp = new \ReflectionProperty($freshNav, 'lazyBlueprintsEntriesObjectId');
		expect($lazyIdProp->getValue($freshNav))->toBe(spl_object_id($entries));

		// Unregister 'navigation' resolver, reset services (matching ___uninstall), then re-init without calling $freshNav->entries()
		$entries->registry()->unregister(NavigationBlueprints::TYPE_MENUS);
		$entries->registry()->unregister(NavigationBlueprints::TYPE_NODES);
		$entries->registry()->unregisterLazyResolver('navigation-');
		$resetRef = new \ReflectionMethod($freshNav, 'resetServices');
		$resetRef->invoke($freshNav, null);
		expect($lazyIdProp->getValue($freshNav))->toBe(0);

		$freshNav->init();
		expect($lazyIdProp->getValue($freshNav))->toBe(spl_object_id($entries))
			->and($entries->registry()->get(NavigationBlueprints::TYPE_MENUS))->not->toBeNull()
			->and($entries->registry()->get(NavigationBlueprints::TYPE_NODES))->not->toBeNull();
	} finally {
		HeadlessIntegration::unhook($freshNav);
		React::forgetDeferredRegistrations($freshNav);
		$resetOrig = new \ReflectionMethod($freshNav, 'resetServices');
		$resetOrig->invoke($freshNav, null);
		$wire->fuel->set('navigation', $origNav);
		$wire->modules->set('Navigation', $origNav);
		$entries->registry()->unregister(NavigationBlueprints::TYPE_MENUS);
		$entries->registry()->unregister(NavigationBlueprints::TYPE_NODES);
		$entries->registry()->unregisterLazyResolver('navigation-');
		$origReset = new \ReflectionMethod($origNav, 'resetServices');
		$origReset->invoke($origNav, null);
		$origNav->init();
	}
});

test('12. P1-2 regression: Navigation::init() does not eagerly boot Headless or fail without user, while Headless::registerProviders attaches NavigationHeadlessProvider', function (): void {
	$wire = wire();
	/** @var Navigation $nav */
	$nav = Navigation::instance($wire);
	$origHeadless = $wire->fuel->get('headless');
	$origUser = $wire->fuel->get('user');

	$freshHeadless = new Headless();
	$wire->wire($freshHeadless);
	$freshHeadless->wired();

	$freshNav = new Navigation();
	$wire->wire($freshNav);

	try {
		$wire->fuel->set('headless', $freshHeadless);
		$wire->fuel->remove('user');

		$freshNav->wired();
		$freshNav->init();

		$bootedProp = new \ReflectionProperty(Headless::class, 'booted');
		expect($bootedProp->getValue($freshHeadless))->toBeFalse();

		$wire->fuel->set('user', $origUser);
		$targetHeadless = $origHeadless instanceof Headless ? $origHeadless : $freshHeadless;
		if ($targetHeadless === $origHeadless) {
			$wire->fuel->set('headless', $targetHeadless);
		} else {
			$targetHeadless->init();
		}
		$targetHeadless->resetProviderDiscoveryCache();
		$targetHeadless->registerProviders();

		expect($targetHeadless->registeredProvider('navigation'))->toBeInstanceOf(NavigationHeadlessProvider::class)
			->and($targetHeadless->collectRegisteredScopes())->toHaveKeys(['navigation:read', 'navigation:write'])
			->and($targetHeadless->collectRegisteredWebhookEvents())->toHaveKeys(['navigation.saved', 'navigation.reordered', 'navigation.deleted']);
	} finally {
		HeadlessIntegration::unhook($freshNav);
		React::forgetDeferredRegistrations($freshNav);
		if ($origUser !== null) {
			$wire->fuel->set('user', $origUser);
		}
		if ($origHeadless instanceof Headless) {
			$wire->fuel->set('headless', $origHeadless);
		} else {
			$wire->fuel->remove('headless');
		}
		$wire->fuel->set('navigation', $nav);
		$wire->modules->set('Navigation', $nav);
	}
});

test('13. P2-1 regression: PageSyncManager materializes Generator items on Entries::deleteMany and invalidates cache on OR-pipe type=a|b selectors', function (): void {
	$wire = wire();
	/** @var Navigation $nav */
	$nav = Navigation::instance($wire);
	$entries = $nav->entries();
	$cache = $wire->cache;
	$suffix = substr(uniqid('', false), -6);
	$handle = 'p21_sync_' . $suffix;
	$contentBp = 'nav_p21_item_' . $suffix;
	$hiddenOtherBp = 'other-hidden-' . $suffix;

	try {
		$nav->saveMenu(['handle' => $handle, 'title' => 'P2-1 Sync Menu', 'maxDepth' => 3, 'cacheTtl' => 600]);
		$entries->register($contentBp, [
			'title' => 'P2-1 Content',
			'kind' => 'collection',
			'fields' => ['title' => ['type' => 'text', 'label' => 'Title']],
		], 'collection', false);
		$entries->register($hiddenOtherBp, [
			'title' => 'P2-1 Hidden',
			'kind' => 'collection',
			'hidden' => true,
			'fields' => ['title' => ['type' => 'text', 'label' => 'Title']],
		], 'collection', true);

		$entryItem = $entries->create($contentBp, ['title' => 'Pipe Selector Item']);
		$entries->save($entryItem);
		$node = $nav->createNode($handle, [
			'node_type' => 'entry',
			'target_entry_type' => $contentBp,
			'target_entry_id' => $entryItem->id,
			'override_title' => false,
		]);
		$nav->saveNode($node);

		// Warm L2 cache then update using OR-pipe selector starting with hidden internal type -> must NOT short-circuit
		$nav->tree($handle, ['currentUrl' => '/']);
		expect($cache->getFor(Navigation::CACHE_NAMESPACE, $handle . ':*'))->not->toBe([]);
		$entries->updateMany("type={$hiddenOtherBp}|{$contentBp}, id={$entryItem->id}, limit=10", ['title' => 'Pipe Selector Updated']);
		expect($cache->getFor(Navigation::CACHE_NAMESPACE, $handle . ':*'))->toBe([]);

		// Re-warm L2 cache and verify Generator passed to Entries::deleteMany() does not throw Generator traversal error
		$nav->tree($handle, ['currentUrl' => '/']);
		expect($cache->getFor(Navigation::CACHE_NAMESPACE, $handle . ':*'))->not->toBe([]);
		$generator = (static function () use ($node): \Generator {
			yield $node;
		})();
		$deletedCount = $entries->deleteMany($generator);
		expect($deletedCount)->toBe(1)
			->and($cache->getFor(Navigation::CACHE_NAMESPACE, $handle . ':*'))->toBe([]);
	} finally {
		$nav->deleteMenu($handle, true);
		foreach ([$contentBp, $hiddenOtherBp] as $bp) {
			if ($entries->registry()->has($bp)) {
				$entries->purgeTypes([$bp]);
			}
		}
		$nav->clearCache();
	}
});

test('14. P1-1 regression: saveNode false returns surface errors and leaf saves avoid outer DB transaction', function (): void {
	$wire = wire();
	/** @var Navigation $nav */
	$nav = Navigation::instance($wire);
	$entries = $nav->entries();
	$input = $wire->input;
	$session = $wire->session;
	$suffix = substr(uniqid('', false), -6);
	$handle = 'p1_save_guard_' . $suffix;

	$prevMethod = $_SERVER['REQUEST_METHOD'] ?? null;
	$prevPost = $_POST;
	$entriesSaveHookId = null;
	$forceEntriesSaveFail = false;
	$observedInTx = null;

	try {
		$nav->saveMenu([
			'handle' => $handle,
			'title' => 'P1 Save Guard Menu',
			'maxDepth' => 3,
		]);
		$menuDef = $nav->menu($handle);
		$bpName = NavigationBlueprints::registerMenuNodeBlueprint($entries, $menuDef);
		/** @var Blueprint $bp */
		$bp = $entries->registry()->get($bpName);

		$entriesSaveHookId = $wire->addHookBefore('Entries::save', static function (\ProcessWire\HookEvent $event) use ($wire, &$forceEntriesSaveFail, &$observedInTx): void {
			$target = $event->arguments(0);
			if (!$target instanceof EntryItem || $target->type !== 'navigation-nodes') {
				return;
			}
			if ($observedInTx === null) {
				$observedInTx = (bool) $wire->database->inTransaction();
			}
			if ($forceEntriesSaveFail) {
				$event->replace = true;
				$event->return = false;
			}
		});

		// 1a. New node and existing leaf node saves do not open an outer DB transaction wrapper
		$leaf = $nav->createNode($handle, [
			'node_type' => 'url',
			'title' => 'Leaf Node',
			'custom_url' => '/leaf/',
		]);
		$observedInTx = null;
		expect($nav->saveNode($leaf))->toBeTrue()
			->and($observedInTx)->toBeFalse();

		$leaf->set('title', 'Leaf Node Updated');
		$observedInTx = null;
		expect($nav->saveNode($leaf))->toBeTrue()
			->and($observedInTx)->toBeFalse();

		// 1b. Parent save with descendants wraps in runInTransaction()
		$child = $nav->createNode($handle, [
			'parent_node_id' => $leaf->id,
			'node_type' => 'url',
			'title' => 'Child Node',
			'custom_url' => '/leaf/child/',
		]);
		$observedInTx = null;
		expect($nav->saveNode($child))->toBeTrue()
			->and($observedInTx)->toBeFalse();

		$leaf->set('title', 'Parent Node Updated');
		$observedInTx = null;
		expect($nav->saveNode($leaf))->toBeTrue()
			->and($observedInTx)->toBeTrue();

		// 2. When saveNode returns false, callers report errors instead of false-positive success
		$forceEntriesSaveFail = true;

		// 2a. NodeEditorFormBuilder::processSubmission() returns action='error'
		$builder = new NodeEditorFormBuilder($nav);
		$wire->wire($builder);
		$formItem = $nav->createNode($handle, ['node_type' => 'url', 'title' => 'Will Fail']);
		$form = $builder->buildForm($formItem, $bp, $menuDef, true, '');
		$csrfName = (string) $session->CSRF->getTokenName();
		$csrfVal = (string) $session->CSRF->getTokenValue();
		$postArr = [
			$csrfName => $csrfVal,
			'node_type' => 'link',
			'title' => 'Will Fail',
			'target_link_present' => '1',
			'target_link' => json_encode(['type' => 'url', 'url' => '/fail/'], JSON_THROW_ON_ERROR),
		];
		$postData = new \ProcessWire\WireInputData($postArr);
		$wire->wire($postData);
		$_POST = [$csrfName => $csrfVal];
		$input->post->set($csrfName, $csrfVal);
		$submitResult = $builder->processSubmission($formItem, $bp, $form, $menuDef, $postData, true);
		expect($submitResult['action'] ?? null)->toBe('error')
			->and($submitResult['errors']['_form'] ?? '')->toBe('Failed to save navigation item. Please try again.')
			->and($submitResult['message'] ?? null)->toBe('');

		// 2b. ProcessNavigation toggleNode: sets flashError instead of flashMessage
		$process = new ProcessNavigation();
		$wire->wire($process);
		$process->init();
		$csrfName = (string) $session->CSRF->getTokenName();
		$csrfVal = (string) $session->CSRF->getTokenValue();
		$input->get->removeAll();
		$input->post->removeAll();
		$_POST = [$csrfName => $csrfVal];
		$_SERVER['REQUEST_METHOD'] = 'POST';
		$input->post->set($csrfName, $csrfVal);
		$input->post->set('menu', $handle);
		$input->post->set('nav_action', 'toggleNode:' . $child->id);
		$process->execute();

		$inertia = $wire->modules->get('Inertia');
		$pageObj = is_object($inertia) && method_exists($inertia, 'getActiveResponse')
			? ($inertia->getActiveResponse()?->toPageObject() ?? [])
			: [];
		$props = is_array($pageObj) ? ($pageObj['props'] ?? []) : [];
		expect($props['flashError'] ?? '')->toBe('Failed to update navigation item visibility.')
			->and($props['flashMessage'] ?? '')->toBe('')
			->and($entries->get($child->id)?->isPublished())->toBeTrue();

		// 2c. NodeHierarchyManager::duplicateNode() throws WireException when saveNode returns false
		expect(fn () => $nav->duplicateNode($child->id))
			->toThrow(WireException::class, 'Failed to duplicate navigation item.');
	} finally {
		$forceEntriesSaveFail = false;
		if ($entriesSaveHookId !== null) {
			$wire->removeHook($entriesSaveHookId);
		}
		$input->post->removeAll();
		$input->get->removeAll();
		$_POST = $prevPost;
		if ($prevMethod === null) {
			unset($_SERVER['REQUEST_METHOD']);
		} else {
			$_SERVER['REQUEST_METHOD'] = $prevMethod;
		}
		$nav->deleteMenu($handle, true);
		$nav->clearCache();
	}
});

test('15. UX alignment: blueprints expose descriptions/icon columns/requiredIf, EntryTargetAdapter hides raw UUIDs, and ProcessNavigation enforces icon & Actions parity', function (): void {
	$wire = wire();
	/** @var Navigation $nav */
	$nav = Navigation::instance($wire);
	$entries = $nav->entries();

	// 1. Blueprint columns, visuals, requiredIf, and single-sentence field descriptions
	$menusDef = NavigationBlueprints::menusBlueprintDefinition();
	expect($menusDef['iconField'] ?? null)->toBe('icon')
		->and($menusDef['subtitleField'] ?? null)->toBe('handle')
		->and($menusDef['columns'] ?? null)->toBe(['icon', 'title', 'handle', 'max_depth', 'cache_ttl'])
		->and($menusDef['columnLabels']['icon'] ?? null)->toBe('Icon')
		->and($menusDef['fields']['title']['maxLength'] ?? null)->toBe(160)
		->and($menusDef['fields']['handle']['maxLength'] ?? null)->toBe(64);
	foreach ($menusDef['fields'] as $fieldName => $fieldSpec) {
		expect(trim((string) ($fieldSpec['description'] ?? '')))->not->toBe('', "menus field '{$fieldName}' missing description");
	}

	$nodesDef = NavigationBlueprints::nodesBlueprintDefinition();
	expect($nodesDef['iconField'] ?? null)->toBe('icon')
		->and($nodesDef['subtitleField'] ?? null)->toBe('menu_handle')
		->and($nodesDef['columns'] ?? null)->toBe(['icon', 'title', 'node_type', 'menu_handle', 'node_depth'])
		->and($nodesDef['columnLabels']['icon'] ?? null)->toBe('Icon')
		->and($nodesDef['fields']['target_page']['requiredIf'] ?? null)->toBe('node_type=children')
		->and($nodesDef['fields']['custom_url']['requiredIf'] ?? null)->toBe('node_type=url')
		->and($nodesDef['fields']['target_entry_id']['requiredIf'] ?? null)->toBe('node_type=entry');
	foreach ($nodesDef['fields'] as $fieldName => $fieldSpec) {
		expect(trim((string) ($fieldSpec['description'] ?? '')))->not->toBe('', "nodes field '{$fieldName}' missing description");
	}

	// 2. EntryTargetAdapter never leaks raw 36-char UUIDs in fallback titles
	$suffix = substr(uniqid('', false), -6);
	$handle = 'ux_align_' . $suffix;
	$contentBp = 'nav_ux_item_' . $suffix;
	$prevMethod = $_SERVER['REQUEST_METHOD'] ?? null;
	$prevInertia = $_SERVER['HTTP_X_INERTIA'] ?? null;

	try {
		$nav->saveMenu(['handle' => $handle, 'title' => 'UX Alignment Menu', 'maxDepth' => 3]);
		$entries->register($contentBp, [
			'title' => 'UX Content',
			'kind' => 'collection',
			'fields' => ['title' => ['type' => 'text', 'label' => 'Title']],
		], 'collection', false);

		$hiddenEntry = $entries->create($contentBp, ['title' => '']);
		$hiddenEntry->addStatus(EntryItem::STATUS_HIDDEN);
		$entries->save($hiddenEntry);

		$missingUuid = Uuid::v7();
		$missingNode = $nav->createNode($handle, [
			'node_type' => 'entry',
			'target_entry_type' => $contentBp,
			'target_entry_id' => $missingUuid,
		]);
		$nav->saveNode($missingNode);

		$hiddenNode = $nav->createNode($handle, [
			'node_type' => 'entry',
			'target_entry_type' => $contentBp,
			'target_entry_id' => $hiddenEntry->id,
		]);
		$nav->saveNode($hiddenNode);

		$tree = $nav->tree($handle, ['includeHiddenNodes' => true, 'noCache' => true]);
		$missingResolved = $tree->findById($missingNode->id);
		$hiddenResolved = $tree->findById($hiddenNode->id);
		expect($missingResolved)->not->toBeNull()
			->and($missingResolved?->title)->toBe('(Deleted Entry)')
			->and($missingResolved?->title)->not->toContain($missingUuid)
			->and($hiddenResolved)->not->toBeNull()
			->and($hiddenResolved?->title)->not->toContain($hiddenEntry->id);

		// 3. NodeEditorFormBuilder provides guidance and requiredIf on drawer controls
		$nodeBpName = NavigationBlueprints::registerMenuNodeBlueprint($entries, $nav->menu($handle));
		/** @var Blueprint $nodeBp */
		$nodeBp = $entries->registry()->get($nodeBpName);
		$formBuilder = new NodeEditorFormBuilder($nav);
		$wire->wire($formBuilder);
		$built = $formBuilder->buildForm($missingNode, $nodeBp, $nav->menu($handle), false, '');
		expect(trim((string) $built->getChildByName('node_type')?->description))->not->toBe('')
			->and(trim((string) $built->getChildByName('parent_node_id')?->description))->not->toBe('')
			->and($built->getChildByName('title')?->get('requiredIf'))->toBe('node_type=heading|text')
			->and($built->getChildByName('target_page')?->get('requiredIf'))->toBe('node_type=children');

		// 4. Every icon in ProcessNavigation.tsx is registered in Navigation::ADMIN_ICONS,
		// and ProcessNavigation exposes consolidated Actions translation & skips ensureAdminCss on X-Inertia
		$tsx = (string) file_get_contents(dirname(__DIR__, 2) . '/resources/ts/entries/ProcessNavigation.tsx');
		preg_match_all('/(?:DynamicIcon[^>]*name="([a-z0-9-]+)"|icon:\s*\'([a-z0-9-]+)\'|icon="([a-z0-9-]+)")/', $tsx, $iconMatches);
		$tsxIcons = array_values(array_unique(array_filter(array_merge($iconMatches[1], $iconMatches[2], $iconMatches[3]))));
		expect($tsxIcons)->not->toBeEmpty();
		foreach ($tsxIcons as $iconName) {
			expect(Navigation::ADMIN_ICONS)->toContain($iconName);
		}
		expect($tsx)->toContain('triggerDataAttr="nav-actions"')
			->and($tsx)->not->toContain('triggerDataAttr="nav-tools"')
			->and($tsx)->toContain('separatorBefore: true');

		$process = new ProcessNavigation();
		$wire->wire($process);
		$_SERVER['HTTP_X_INERTIA'] = 'true';
		$process->init();
		$translations = $process->translations();
		expect($translations['actions']['actions'] ?? null)->toBe('Actions')
			->and(array_key_exists('tools', $translations['actions'] ?? []))->toBeFalse();
	} finally {
		if ($prevInertia === null) {
			unset($_SERVER['HTTP_X_INERTIA']);
		} else {
			$_SERVER['HTTP_X_INERTIA'] = $prevInertia;
		}
		if ($prevMethod === null) {
			unset($_SERVER['REQUEST_METHOD']);
		} else {
			$_SERVER['REQUEST_METHOD'] = $prevMethod;
		}
		$nav->deleteMenu($handle, true);
		if ($entries->registry()->has($contentBp)) {
			$entries->purgeTypes([$contentBp]);
		}
		$nav->clearCache();
	}
});

test('16. P1-1 regression: ProcessWire::finished flushes transaction-deferred L2 WireCache and MenuRegistry discovery invalidations without reopening tree()', function (): void {
	$wire = wire();
	/** @var Navigation $nav */
	$nav = Navigation::instance($wire);
	$entries = $nav->entries();
	$cache = $wire->cache;
	$suffix = substr(uniqid('', false), -6);
	$handle = 'p1_tx_finish_' . $suffix;
	$yamlHandle = 'p1_tx_yaml_' . $suffix;
	$contentBp = 'nav_p1_tx_item_' . $suffix;
	$tmpDir = sys_get_temp_dir() . '/pw-nav-tx-finish-' . $suffix;
	@mkdir($tmpDir, 0775, true);
	$yamlPath = $tmpDir . '/' . $yamlHandle . '.yaml';

	try {
		file_put_contents($yamlPath, "title: TX YAML Menu\nmaxDepth: 3\n");
		$nav->addPath($tmpDir);

		$nav->saveMenu([
			'handle' => $handle,
			'title' => 'TX Finish Menu',
			'maxDepth' => 3,
			'cacheTtl' => 3600,
		]);
		$entries->register($contentBp, [
			'title' => 'TX Content',
			'kind' => 'collection',
			'fields' => ['title' => ['type' => 'text', 'label' => 'Title']],
		], 'collection', false);

		$entryItem = $entries->create($contentBp, ['title' => 'Before TX']);
		$entries->save($entryItem);

		$node = $nav->createNode($handle, [
			'node_type' => 'entry',
			'target_entry_type' => $contentBp,
			'target_entry_id' => $entryItem->id,
			'override_title' => false,
		]);
		$nav->saveNode($node);

		// Populate L2 WireCache for both the menu tree and MenuRegistry file discovery
		$nav->menus();
		$treeBefore = $nav->tree($handle, ['currentUrl' => '/']);
		expect($treeBefore->nodes()[0]->title ?? '')->toBe('Before TX')
			->and($cache->getFor(Navigation::CACHE_NAMESPACE, $handle . ':*'))->not->toBe([])
			->and($cache->getFor(Navigation::CACHE_NAMESPACE, '__file_discovery:*'))->not->toBe([]);

		// Mutate inside an outer transaction: L2 WireCache clears are deferred until commit
		$deferredTreeInsideTx = null;
		$deferredDiscoveryInsideTx = null;
		$entries->transaction(function () use ($entries, $entryItem, $nav, $handle, $cache, &$deferredTreeInsideTx, &$deferredDiscoveryInsideTx): void {
			$entryItem->set('title', 'After TX');
			$entries->save($entryItem);
			$nav->clearCache($handle);
			$deferredTreeInsideTx = $cache->getFor(Navigation::CACHE_NAMESPACE, $handle . ':*');
			$deferredDiscoveryInsideTx = $cache->getFor(Navigation::CACHE_NAMESPACE, '__file_discovery:*');
		});

		expect($deferredTreeInsideTx)->not->toBe([])
			->and($deferredDiscoveryInsideTx)->not->toBe([])
			->and($cache->getFor(Navigation::CACHE_NAMESPACE, $handle . ':*'))->not->toBe([])
			->and($cache->getFor(Navigation::CACHE_NAMESPACE, '__file_discovery:*'))->not->toBe([]);

		// Simulate end-of-request ProcessWire::finished without calling $nav->tree() again in the same request
		$wire->finished(['maintenance' => false]);

		expect($cache->getFor(Navigation::CACHE_NAMESPACE, $handle . ':*'))->toBe([])
			->and($cache->getFor(Navigation::CACHE_NAMESPACE, '__file_discovery:*'))->toBe([]);
	} finally {
		$nav->deleteMenu($handle, true);
		if ($entries->registry()->has($contentBp)) {
			$entries->purgeTypes([$contentBp]);
		}
		if (is_file($yamlPath)) {
			@unlink($yamlPath);
		}
		if (is_dir($tmpDir)) {
			@rmdir($tmpDir);
		}
		$nav->clearCache();
	}
});

test('17. P1-2 regression: NavigationTreeCache stores reverse dependency indexes with WireCache::expireNever even across deleteMenuWireCache()', function (): void {
	$wire = wire();
	/** @var Navigation $nav */
	$nav = Navigation::instance($wire);
	$entries = $nav->entries();
	$database = $wire->database;
	$suffix = substr(uniqid('', false), -6);
	$primaryHandle = 'p1_idx_keep_' . $suffix;
	$secondaryHandle = 'p1_idx_drop_' . $suffix;
	$contentBp = 'nav_p1_idx_item_' . $suffix;

	try {
		$nav->saveMenu([
			'handle' => $primaryHandle,
			'title' => 'Long TTL Menu',
			'maxDepth' => 3,
			'cacheTtl' => 604800,
		]);
		$nav->saveMenu([
			'handle' => $secondaryHandle,
			'title' => 'Short TTL Menu',
			'maxDepth' => 3,
			'cacheTtl' => 3600,
		]);
		$entries->register($contentBp, [
			'title' => 'Index Test Item',
			'kind' => 'collection',
			'fields' => ['title' => ['type' => 'text', 'label' => 'Title']],
		], 'collection', false);

		$entryItem = $entries->create($contentBp, ['title' => 'Tracked Entry']);
		$entries->save($entryItem);

		$homePage = $wire->pages->get(1);
		expect($homePage)->toBeInstanceOf(Page::class);

		$nav->saveNode($nav->createNode($primaryHandle, [
			'node_type' => 'page',
			'target_page' => 1,
		]));
		$nav->saveNode($nav->createNode($primaryHandle, [
			'node_type' => 'entry',
			'target_entry_type' => $contentBp,
			'target_entry_id' => $entryItem->id,
		]));
		$nav->saveNode($nav->createNode($secondaryHandle, [
			'node_type' => 'page',
			'target_page' => 1,
		]));

		$nav->tree($primaryHandle, ['currentUrl' => '/']);
		$nav->tree($secondaryHandle, ['currentUrl' => '/']);

		$readIndexExpirations = static function (string $handle) use ($database): array {
			$pageKey = Navigation::CACHE_NAMESPACE . '____menu_page_index:' . $handle;
			$entryKey = Navigation::CACHE_NAMESPACE . '____menu_entry_index:' . $handle;
			$stmt = $database->prepare('SELECT `name`, `expires` FROM `caches` WHERE `name` IN (:p, :e)');
			$stmt->bindValue(':p', $pageKey, \PDO::PARAM_STR);
			$stmt->bindValue(':e', $entryKey, \PDO::PARAM_STR);
			$database->execute($stmt);
			$rows = [];
			foreach ($stmt->fetchAll(\PDO::FETCH_ASSOC) ?: [] as $row) {
				if (is_array($row) && isset($row['name'], $row['expires'])) {
					$rows[(string) $row['name']] = (string) $row['expires'];
				}
			}
			$stmt->closeCursor();

			return $rows;
		};

		$primaryPageKey = Navigation::CACHE_NAMESPACE . '____menu_page_index:' . $primaryHandle;
		$primaryEntryKey = Navigation::CACHE_NAMESPACE . '____menu_entry_index:' . $primaryHandle;
		$secondaryPageKey = Navigation::CACHE_NAMESPACE . '____menu_page_index:' . $secondaryHandle;

		$initialPrimary = $readIndexExpirations($primaryHandle);
		$initialSecondary = $readIndexExpirations($secondaryHandle);
		expect($initialPrimary)->toHaveKey($primaryPageKey, WireCache::expireNever)
			->and($initialPrimary)->toHaveKey($primaryEntryKey, WireCache::expireNever)
			->and($initialSecondary)->toHaveKey($secondaryPageKey, WireCache::expireNever);

		// Clearing another menu deletes only that menu's per-menu indexes and leaves primary indexes intact with WireCache::expireNever
		$nav->clearCache($secondaryHandle);
		$afterDeletePrimary = $readIndexExpirations($primaryHandle);
		$afterDeleteSecondary = $readIndexExpirations($secondaryHandle);
		expect($afterDeletePrimary)->toHaveKey($primaryPageKey, WireCache::expireNever)
			->and($afterDeletePrimary)->toHaveKey($primaryEntryKey, WireCache::expireNever)
			->and($afterDeleteSecondary)->toBe([]);
	} finally {
		$nav->deleteMenu($primaryHandle, true);
		$nav->deleteMenu($secondaryHandle, true);
		if ($entries->registry()->has($contentBp)) {
			$entries->purgeTypes([$contentBp]);
		}
		$nav->clearCache();
	}
});

test('18. P0-1 regression: age-filtered Entries::emptyTrash(null, 30) preserves still-trashed menus and all of their nodes', function (): void {
	$wire = wire();
	/** @var Navigation $nav */
	$nav = Navigation::instance($wire);
	$entries = $nav->entries();
	$database = $wire->database;
	$suffix = substr(uniqid('', false), -6);
	$recentHandle = 'p0_trash_keep_' . $suffix;
	$contentBp = 'nav_p0_trash_old_' . $suffix;

	try {
		$recentMenuEntry = $nav->saveMenu([
			'handle' => $recentHandle,
			'title' => 'Recent Trashed Menu',
			'maxDepth' => 3,
		]);
		$nodeOne = $nav->createNode($recentHandle, [
			'node_type' => 'url',
			'title' => 'First Retained Node',
			'custom_url' => '/keep-one/',
		]);
		$nav->saveNode($nodeOne);
		$nodeTwo = $nav->createNode($recentHandle, [
			'node_type' => 'url',
			'title' => 'Second Retained Node',
			'custom_url' => '/keep-two/',
		]);
		$nav->saveNode($nodeTwo);

		// Trash the recent menu (modified remains current)
		expect($entries->trash($recentMenuEntry))->toBeTrue();

		// Create an unrelated trashed entry and backdate its modified timestamp by 45 days
		$entries->register($contentBp, [
			'title' => 'Old Trash Test',
			'kind' => 'collection',
			'fields' => ['title' => ['type' => 'text', 'label' => 'Title']],
		], 'collection', false);
		$oldEntry = $entries->create($contentBp, ['title' => 'Expired Trash Item']);
		$entries->save($oldEntry);
		expect($entries->trash($oldEntry))->toBeTrue();

		$oldTimestamp = date('Y-m-d H:i:s', time() - (45 * 86400));
		$stmt = $database->prepare('UPDATE `entries_items` SET `modified` = :old WHERE `id` = :id');
		$stmt->bindValue(':old', $oldTimestamp, \PDO::PARAM_STR);
		$stmt->bindValue(':id', strtolower($oldEntry->id), \PDO::PARAM_STR);
		$database->execute($stmt);

		$deleted = $entries->emptyTrash(null, 30);
		expect($deleted)->toBeGreaterThanOrEqual(1);

		// Recently trashed menu AND all of its nodes must remain intact
		$stillTrashedMenu = $entries->get($recentMenuEntry->id);
		expect($stillTrashedMenu)->toBeInstanceOf(EntryItem::class)
			->and($stillTrashedMenu?->hasStatus(EntryItem::STATUS_TRASH))->toBeTrue();

		$retainedNodes = $entries->find(sprintf(
			'type=%s, menu_handle=%s, include=all, limit=50',
			NavigationBlueprints::TYPE_NODES,
			$recentHandle
		));
		expect($retainedNodes->count())->toBe(2);

		// Restoring the menu recovers all original items intact
		expect($entries->restore($recentMenuEntry->id))->toBeTrue();
		$nav->clearCache($recentHandle);
		$restoredTree = $nav->tree($recentHandle, ['noCache' => true]);
		expect($restoredTree->nodes())->toHaveCount(2);
	} finally {
		$nav->deleteMenu($recentHandle, true);
		if ($entries->registry()->has($contentBp)) {
			$entries->purgeTypes([$contentBp]);
		}
		$nav->clearCache();
	}
});

test('19. P0-1 regression: age-filtered Entries::emptyTrash("navigation-menus", 30) purges expired menus without harming recent trashed menus or their nodes', function (): void {
	$wire = wire();
	/** @var Navigation $nav */
	$nav = Navigation::instance($wire);
	$entries = $nav->entries();
	$database = $wire->database;
	$suffix = substr(uniqid('', false), -6);
	$oldHandle = 'p0_menu_old_' . $suffix;
	$recentHandle = 'p0_menu_new_' . $suffix;

	try {
		$oldMenuEntry = $nav->saveMenu([
			'handle' => $oldHandle,
			'title' => 'Old Trashed Menu',
			'maxDepth' => 3,
		]);
		$oldNode = $nav->createNode($oldHandle, [
			'node_type' => 'url',
			'title' => 'Old Menu Node',
			'custom_url' => '/old-menu-node/',
		]);
		$nav->saveNode($oldNode);

		$recentMenuEntry = $nav->saveMenu([
			'handle' => $recentHandle,
			'title' => 'Recent Trashed Menu',
			'maxDepth' => 3,
		]);
		$recentNodeOne = $nav->createNode($recentHandle, [
			'node_type' => 'url',
			'title' => 'Recent Node 1',
			'custom_url' => '/recent-1/',
		]);
		$nav->saveNode($recentNodeOne);
		$recentNodeTwo = $nav->createNode($recentHandle, [
			'node_type' => 'url',
			'title' => 'Recent Node 2',
			'custom_url' => '/recent-2/',
		]);
		$nav->saveNode($recentNodeTwo);

		expect($entries->trash($oldMenuEntry))->toBeTrue()
			->and($entries->trash($recentMenuEntry))->toBeTrue();

		// Backdate only old_menu's modified timestamp by 45 days
		$oldTimestamp = date('Y-m-d H:i:s', time() - (45 * 86400));
		$stmt = $database->prepare('UPDATE `entries_items` SET `modified` = :old WHERE `id` = :id');
		$stmt->bindValue(':old', $oldTimestamp, \PDO::PARAM_STR);
		$stmt->bindValue(':id', strtolower($oldMenuEntry->id), \PDO::PARAM_STR);
		$database->execute($stmt);

		$deleted = $entries->emptyTrash(NavigationBlueprints::TYPE_MENUS, 30);
		expect($deleted)->toBe(1);

		// Old menu and its nodes must be permanently purged
		expect($entries->get($oldMenuEntry->id))->toBeNull();
		$oldRemainingNodes = $entries->find(sprintf(
			'type=%s, menu_handle=%s, include=all, limit=50',
			NavigationBlueprints::TYPE_NODES,
			$oldHandle
		));
		expect($oldRemainingNodes->count())->toBe(0);

		// Recent trashed menu and its nodes must remain intact in Trash
		$keptMenu = $entries->get($recentMenuEntry->id);
		expect($keptMenu)->toBeInstanceOf(EntryItem::class)
			->and($keptMenu?->hasStatus(EntryItem::STATUS_TRASH))->toBeTrue();

		$recentRemainingNodes = $entries->find(sprintf(
			'type=%s, menu_handle=%s, include=all, limit=50',
			NavigationBlueprints::TYPE_NODES,
			$recentHandle
		));
		expect($recentRemainingNodes->count())->toBe(2);
	} finally {
		$nav->deleteMenu($oldHandle, true);
		$nav->deleteMenu($recentHandle, true);
		$nav->clearCache();
	}
});

test('20. Cycle 1 P1-1 regression: trashed published nodes (STATUS_PUBLISHED | STATUS_TRASH) are excluded from tree, render, export, countNodes(false), and orphan deletion', function (): void {
	$wire = wire();
	/** @var Navigation $nav */
	$nav = Navigation::instance($wire);
	$entries = $nav->entries();
	$suffix = substr(uniqid('', false), -6);
	$handle = 'p1_trash_status_' . $suffix;

	try {
		$nav->saveMenu(['handle' => $handle, 'title' => 'Trash Bitmask Menu', 'maxDepth' => 3]);
		$liveNode = $nav->createNode($handle, ['node_type' => 'url', 'title' => 'Live Item', 'custom_url' => '/live/']);
		$nav->saveNode($liveNode);

		$trashedPublished = $nav->createNode($handle, ['node_type' => 'url', 'title' => 'Trashed Published Item', 'custom_url' => '/trashed-pub/']);
		$nav->saveNode($trashedPublished);
		expect($entries->trash($trashedPublished))->toBeTrue();

		// Confirm status has both PUBLISHED (1) and TRASH (8) bits
		$reloadedTrash = $entries->get($trashedPublished->id);
		expect($reloadedTrash?->isTrash())->toBeTrue()
			->and($reloadedTrash?->isUnpublished())->toBeFalse();

		expect($nav->countNodes($handle, false))->toBe(1)
			->and($nav->countNodes($handle, true))->toBe(1);

		$tree = $nav->tree($handle, ['includeHiddenNodes' => true, 'noCache' => true]);
		expect($tree->totalCount())->toBe(1)
			->and($nav->render($handle, ['noCache' => true]))->not->toContain('Trashed Published Item');

		$exported = $nav->export($handle);
		expect($exported['menus'][0]['nodes'] ?? [])->toHaveCount(1);

		// Orphan non-cascade deletion of $liveNode does not promote/touch trashed nodes even when menu is gone
		$trashedChild = $nav->createNode($handle, [
			'parent_node_id' => $liveNode->id,
			'node_type' => 'url',
			'title' => 'Trashed Child',
			'custom_url' => '/trashed-child/',
		]);
		$nav->saveNode($trashedChild);
		expect($entries->trash($trashedChild))->toBeTrue();

		// Delete menu row cleanly while preserving nodes to exercise orphan index path via deleteNode(..., false)
		$menuEntry = $entries->findOne('type=' . NavigationBlueprints::TYPE_MENUS . ', handle=' . $handle . ', include=all');
		expect($menuEntry)->toBeInstanceOf(EntryItem::class);
		$nav->deleteMenu($handle, false);
		$orphanResult = $nav->deleteNode($liveNode->id, false);
		expect($orphanResult)->toBe(1);
		$keptTrashedChild = $entries->get($trashedChild->id);
		expect($keptTrashedChild?->isTrash())->toBeTrue();
	} finally {
		foreach ([$liveNode ?? null, $trashedPublished ?? null, $trashedChild ?? null] as $n) {
			if ($n instanceof EntryItem && $entries->get($n->id) !== null) {
				$entries->delete($n->id);
			}
		}
		$nav->deleteMenu($handle, true);
		$nav->clearCache();
	}
});

test('21. Cycle 1 P1-2/P1-3/P3-2 regression: blocks target_entry_id selector injection & oracle, strips unviewable/sensitive getCustom, and hides restricted fields in toPublicArray()', function (): void {
	$wire = wire();
	/** @var Navigation $nav */
	$nav = Navigation::instance($wire);
	$entries = $nav->entries();
	$suffix = substr(uniqid('', false), -6);
	$handle = 'p1_sec_acl_' . $suffix;
	$hiddenSysBp = 'nav-sys-secret-' . $suffix;
	$restrictedBp = 'nav_p1_priv_' . $suffix;
	$yamlDir = sys_get_temp_dir() . '/pw-nav-sec-' . $suffix;
	@mkdir($yamlDir, 0775, true);
	$yamlFile = $yamlDir . '/' . $handle . '.yaml';

	try {
		file_put_contents($yamlFile, <<<YAML
title: "Sec ACL Menu"
fields:
  badge_text:
    type: text
    label: "Public Badge"
  api_secret:
    type: secret
    label: "API Secret"
  staff_note:
    type: text
    label: "Staff Note"
    viewRoles:
      - superuser
YAML);
		$nav->addPath($yamlDir);

		$entries->register($hiddenSysBp, [
			'title' => 'Hidden Sys Secret',
			'kind' => 'collection',
			'hidden' => true,
			'fields' => ['title' => ['type' => 'text', 'label' => 'Title']],
		], 'collection', true);
		$sysItem = $entries->create($hiddenSysBp, ['title' => 'Top Secret Record']);
		$entries->save($sysItem);

		$entries->register($restrictedBp, [
			'title' => 'Draft Collection',
			'kind' => 'collection',
			'publishable' => true,
			'fields' => ['title' => ['type' => 'text', 'label' => 'Title']],
		], 'collection', false);
		$unpubItem = $entries->create($restrictedBp, ['title' => 'Unpublished Confidential Title']);
		$unpubItem->status = EntryItem::STATUS_UNPUBLISHED;
		$entries->save($unpubItem);

		// 1. P1-2: Selector injection in target_entry_id is rejected before Entries::get() runs
		expect(fn () => $nav->createNode($handle, [
			'node_type' => 'entry',
			'target_entry_type' => '',
			'target_entry_id' => 'type=' . $hiddenSysBp . ', title^=Top, include=all',
		]))->toThrow(WireException::class, 'Invalid target entry identifier.');

		$injNode = $nav->createNode($handle, [
			'node_type' => 'url',
			'title' => 'Safe Before Tamper',
			'custom_url' => '/safe/',
		]);
		$injNode->set('node_type', 'entry');
		$injNode->set('target_entry_type', '');
		$injNode->set('target_entry_id', 'type=' . $hiddenSysBp . ', title^=Top, include=all');
		expect(fn () => $nav->saveNode($injNode))->toThrow(WireException::class, 'Invalid target entry identifier.');

		// Direct save bypassing createNode targeting unpublished entry does not exfiltrate confidential title
		$nodeWithUnpub = $nav->createNode($handle, [
			'node_type' => 'entry',
			'target_entry_type' => $restrictedBp,
			'target_entry_id' => $unpubItem->id,
			'badge_text' => 'Public',
			'api_secret' => 's3cr3t-value',
			'staff_note' => 'Admin Only',
		]);
		// Simulate unprivileged editor saving the node: verify guest/limited user does not hydrate unpublished title
		$prevUser = $wire->user;
		$guest = $wire->users->getGuestUser();
		$wire->users->setCurrentUser($guest);
		try {
			$guestNode = $nav->createNode($handle, [
				'node_type' => 'entry',
				'target_entry_type' => $restrictedBp,
				'target_entry_id' => $unpubItem->id,
			]);
			expect((string) $guestNode->get('title'))->not->toContain('Unpublished Confidential Title');

			// EntryTargetAdapter ignores persisted selector metacharacters cleanly
			$tamperedNode = $nav->createNode($handle, ['node_type' => 'url', 'title' => 'Tampered', 'custom_url' => '/ok/']);
			$tamperedNode->set('node_type', 'entry');
			$tamperedNode->set('target_entry_id', 'type=' . $restrictedBp . ', include=all');
			$adapter = new \Totoglu\Navigation\Resolution\EntryTargetAdapter();
			$ctx = new \Totoglu\Navigation\Resolution\ResolutionContext(
				menu: $nav->menu($handle),
				entries: $entries,
				pages: $wire->pages,
				sanitizer: $wire->sanitizer,
			);
			$resolvedTampered = $adapter->resolve($tamperedNode, $ctx);
			expect($resolvedTampered->visible)->toBeFalse()
				->and($resolvedTampered->entryId)->toBe('');
		} finally {
			$wire->users->setCurrentUser($prevUser);
		}

		// Non-UUID parent_node_id is rejected immediately in createNode()
		expect(fn () => $nav->createNode($handle, [
			'parent_node_id' => 'type=navigation-nodes, limit=1',
			'node_type' => 'url',
			'title' => 'Bad Parent',
			'custom_url' => '/bad/',
		]))->toThrow(WireException::class);

		// 2. P1-3 & P3-2: getCustom() never falls back to backing EntryItem, viewRoles omitted for guests, and toPublicArray() hides sensitive/restricted fields
		$nav->saveNode($nodeWithUnpub);
		$wire->users->setCurrentUser($guest);
		try {
			$liveTree = $nav->tree($handle, ['includeHiddenNodes' => true, 'noCache' => true]);
			$resolved = $liveTree->findById($nodeWithUnpub->id);
			expect($resolved)->not->toBeNull()
				->and($resolved?->getCustom('badge_text'))->toBe('Public')
				->and($resolved?->getCustom('api_secret', 'REDACTED'))->toBe('REDACTED')
				->and($resolved?->getCustom('staff_note', 'HIDDEN'))->toBe('HIDDEN')
				->and($resolved?->getCustom('created_users_id', 'NOPE'))->toBe('NOPE');
		} finally {
			$wire->users->setCurrentUser($prevUser);
		}

		$publicMeta = $nav->menu($handle)?->toPublicArray();
		expect($publicMeta['customFields'] ?? [])->toBe(['badge_text']);
	} finally {
		$nav->deleteMenu($handle, true);
		foreach ([$hiddenSysBp, $restrictedBp] as $bp) {
			if ($entries->registry()->has($bp)) {
				$entries->purgeTypes([$bp]);
			}
		}
		if (is_file($yamlFile)) {
			@unlink($yamlFile);
		}
		if (is_dir($yamlDir)) {
			@rmdir($yamlDir);
		}
		$nav->clearCache();
	}
});

test('22. Cycle 1 P1-4 regression: BreadcrumbBuilder localizes Home, hybrid remainingPages, and ancestor fallback titles under explicit language', function (): void {
	$wire = wire();
	/** @var Navigation $nav */
	$nav = Navigation::instance($wire);
	$languages = $wire->languages;
	$pages = $wire->pages;
	$user = $wire->user;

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

	$home = $pages->get(1);
	$home->of(false);
	$prevHomeTrTitle = $home->hasHook('getLanguageValue()') ? $home->getLanguageValue($secondaryLang, 'title') : '';
	$prevUserLang = $user->language ?? null;
	$suffix = substr(uniqid('', false), -6);
	$handle = 'p1_crumb_lang_' . $suffix;
	$sectionPage = null;
	$childPage = null;

	try {
		if ($languages !== null) {
			$user->language = $languages->getDefault();
		}
		if ($home->hasHook('getLanguageValue()')) {
			$home->setLanguageValue($secondaryLang, 'title', 'Ana Sayfa ' . $suffix);
			$home->save();
		}

		$sectionPage = $pages->add('page', $home, [
			'title' => 'Products ' . $suffix,
			'name' => 'nav-crumb-sec-' . $suffix,
		]);
		$sectionPage->of(false);
		if ($sectionPage->hasHook('getLanguageValue()')) {
			$sectionPage->setLanguageValue($secondaryLang, 'title', 'Urunler ' . $suffix);
			$sectionPage->save();
		}

		$childPage = $pages->add('page', $sectionPage, [
			'title' => 'Yachts ' . $suffix,
			'name' => 'nav-crumb-child-' . $suffix,
		]);
		$childPage->of(false);
		if ($childPage->hasHook('getLanguageValue()')) {
			$childPage->setLanguageValue($secondaryLang, 'title', 'Yatlar ' . $suffix);
			$childPage->save();
		}

		// Menu contains only $sectionPage (not Home, not $childPage) -> BreadcrumbBuilder renders Home + Node + hybrid remainingPage ($childPage)
		$nav->saveMenu(['handle' => $handle, 'title' => 'Localized Breadcrumbs', 'maxDepth' => 3]);
		$secNode = $nav->createNode($handle, [
			'node_type' => 'page',
			'target_page' => (int) $sectionPage->id,
			'override_title' => false,
		]);
		$nav->saveNode($secNode);

		$hybridCrumbs = $nav->breadcrumbs($childPage, ['menu' => $handle, 'language' => $secondaryLang]);
		$hybridTitles = array_map(static fn ($c): string => $c->title, $hybridCrumbs->items());
		expect($hybridTitles)->toBe([
			'Ana Sayfa ' . $suffix,
			'Urunler ' . $suffix,
			'Yatlar ' . $suffix,
		]);

		// Fallback ancestor mode (empty menu / no matching tree) also localizes Home, parent, and current page titles
		$emptyHandle = 'p1_crumb_empty_' . $suffix;
		$nav->saveMenu(['handle' => $emptyHandle, 'title' => 'Empty Menu', 'maxDepth' => 3]);
		$fallbackCrumbs = $nav->breadcrumbs($childPage, ['menu' => $emptyHandle, 'language' => $secondaryLang]);
		$fallbackTitles = array_map(static fn ($c): string => $c->title, $fallbackCrumbs->items());
		expect($fallbackTitles)->toBe([
			'Ana Sayfa ' . $suffix,
			'Urunler ' . $suffix,
			'Yatlar ' . $suffix,
		]);
		$nav->deleteMenu($emptyHandle, true);

		// $user->language remains restored to default after breadcrumbs()
		expect((int) ($user->language?->id ?? 0))->toBe((int) ($languages?->getDefault()?->id ?? 0));
	} finally {
		if ($home->hasHook('getLanguageValue()')) {
			$home->of(false);
			$home->setLanguageValue($secondaryLang, 'title', $prevHomeTrTitle);
			$home->save();
		}
		if ($prevUserLang instanceof Language) {
			$user->language = $prevUserLang;
		}
		$nav->deleteMenu($handle, true);
		if ($childPage instanceof Page && $childPage->id) {
			$pages->delete($childPage, true);
		}
		if ($sectionPage instanceof Page && $sectionPage->id) {
			$pages->delete($sectionPage, true);
		}
		$nav->clearCache();
	}
});

test('23. Cycle 1 P2-1/P2-3 regression: NavigationTreeCache isolates L1 across rolled-back transactions and PageSyncManager coalesces saveMany invalidations', function (): void {
	$wire = wire();
	/** @var Navigation $nav */
	$nav = Navigation::instance($wire);
	$entries = $nav->entries();
	$suffix = substr(uniqid('', false), -6);
	$handle = 'p2_tx_l1_' . $suffix;

	try {
		$nav->saveMenu(['handle' => $handle, 'title' => 'L1 TX Isolation', 'maxDepth' => 3, 'cacheTtl' => 600]);
		$n1 = $nav->createNode($handle, ['node_type' => 'url', 'title' => 'Original Title', 'custom_url' => '/orig/']);
		$nav->saveNode($n1);
		$n2 = $nav->createNode($handle, ['node_type' => 'url', 'title' => 'Second Node', 'custom_url' => '/two/']);
		$nav->saveNode($n2);

		// Populate L1 with original state
		expect($nav->tree($handle, ['currentUrl' => '/'])->findById($n1->id)?->title)->toBe('Original Title');

		// Mutate inside a transaction, resolve tree() inside transaction, then roll back via exception
		try {
			$entries->transaction(function () use ($entries, $n1, $nav, $handle): void {
				$n1->set('title', 'Uncommitted Rolled Back Title');
				$entries->save($n1);
				expect($nav->tree($handle, ['currentUrl' => '/'])->findById($n1->id)?->title)->toBe('Uncommitted Rolled Back Title');
				throw new \RuntimeException('Force rollback');
			});
		} catch (\RuntimeException) {
		}

		// After rollback, L1/L2 must NEVER return the uncommitted rolled-back title
		expect($nav->tree($handle, ['currentUrl' => '/'])->findById($n1->id)?->title)->toBe('Original Title');

		// P2-3: Entries::saveMany coalesces WireCache invalidations into a single pass
		$clearCount = 0;
		$spyId = $nav->addHookAfter('clearCache', static function () use (&$clearCount): void {
			$clearCount++;
		});
		$n1->set('title', 'Bulk Updated 1');
		$n2->set('title', 'Bulk Updated 2');
		$entries->saveMany([$n1, $n2]);
		$nav->removeHook($spyId);
		expect($clearCount)->toBe(1)
			->and($nav->tree($handle, ['currentUrl' => '/'])->findById($n1->id)?->title)->toBe('Bulk Updated 1')
			->and($nav->tree($handle, ['currentUrl' => '/'])->findById($n2->id)?->title)->toBe('Bulk Updated 2');
	} finally {
		$nav->deleteMenu($handle, true);
		$nav->clearCache();
	}
});


test('24. Cycle 1 P2-2/P3-2 regression: STATUS_LOCKED guards menus, sibling/descendant mutations, drawer cascade errors, and ProcessNavigation POST fails closed on unauthorized menu', function (): void {
	$wire = wire();
	/** @var Navigation $nav */
	$nav = Navigation::instance($wire);
	$entries = $nav->entries();
	$suffix = substr(uniqid('', false), -6);
	$lockedMenuHandle = 'p2_locked_m_' . $suffix;
	$parentMenuHandle = 'p2_lock_tree_' . $suffix;
	$vipMenuHandle = 'p2_vip_' . $suffix;
	$openMenuHandle = 'p2_open_' . $suffix;
	$vipRole = null;
	$vipPerm = null;
	$editorUser = null;
	$prevUser = $wire->user;
	$prevMethod = $_SERVER['REQUEST_METHOD'] ?? null;
	$prevPost = $_POST;

	try {
		// 1. Locked menu cannot be saved, deleted, or overwritten via import()
		$lockedMenuEntry = $nav->saveMenu(['handle' => $lockedMenuHandle, 'title' => 'Locked Menu', 'maxDepth' => 3]);
		$lockedMenuEntry->addStatus(EntryItem::STATUS_LOCKED);
		$entries->save($lockedMenuEntry);

		expect(fn () => $nav->saveMenu(['handle' => $lockedMenuHandle, 'title' => 'Tampered Menu']))
			->toThrow(WireException::class, 'locked')
			->and(fn () => $nav->deleteMenu($lockedMenuHandle, true))
			->toThrow(WireException::class, 'locked')
			->and(fn () => $nav->import([
				'version' => 1,
				'menus' => [['menu' => ['handle' => $lockedMenuHandle, 'title' => 'Overwritten'], 'nodes' => []]],
			], 'replace'))->toThrow(WireException::class, 'locked');

		// 2. Unlocked menu containing a locked node cannot be deleted; NodeHierarchyManager guards siblings & descendants
		$nav->saveMenu(['handle' => $parentMenuHandle, 'title' => 'Lock Tree Menu', 'maxDepth' => 4]);
		$unlockedA = $nav->createNode($parentMenuHandle, ['node_type' => 'url', 'title' => 'Unlocked A', 'custom_url' => '/a/']);
		$unlockedA->sort = 0;
		$nav->saveNode($unlockedA);

		$unlockedB = $nav->createNode($parentMenuHandle, ['node_type' => 'url', 'title' => 'Unlocked B', 'custom_url' => '/b/']);
		$unlockedB->sort = 1;
		$nav->saveNode($unlockedB);

		$lockedC = $nav->createNode($parentMenuHandle, ['node_type' => 'url', 'title' => 'Locked C', 'custom_url' => '/c/']);
		$lockedC->sort = 2;
		$lockedC->addStatus(EntryItem::STATUS_LOCKED);
		$nav->saveNode($lockedC);

		// Clearing STATUS_LOCKED in memory on a persisted locked node still fails in saveNode()
		$staleLocked = $entries->get($lockedC->id);
		$staleLocked->removeStatus(EntryItem::STATUS_LOCKED);
		$staleLocked->set('title', 'Unflagged Bypass');
		expect(fn () => $nav->saveNode($staleLocked))->toThrow(WireException::class, 'locked');

		// Delete menu containing a locked node fails atomically without deleting unlocked nodes
		expect(fn () => $nav->deleteMenu($parentMenuHandle, true))->toThrow(WireException::class, 'locked')
			->and($entries->get($unlockedA->id))->not->toBeNull();

		// Moving unlockedA to sort 2 shifts lockedC's sort -> blocked!
		expect(fn () => $nav->moveNode($unlockedA->id, '', 2))->toThrow(WireException::class, 'locked');

		// Unlocked parent with locked descendant blocks both indentNode() (changes descendant node_depth) and drawer delete confirmation
		$parentNode = $nav->createNode($parentMenuHandle, ['node_type' => 'url', 'title' => 'Unlocked Parent', 'custom_url' => '/p/']);
		$parentNode->sort = 3;
		$nav->saveNode($parentNode);
		$lockedChild = $nav->createNode($parentMenuHandle, ['parent_node_id' => $parentNode->id, 'node_type' => 'url', 'title' => 'Locked Child', 'custom_url' => '/p/c/']);
		$lockedChild->addStatus(EntryItem::STATUS_LOCKED);
		$nav->saveNode($lockedChild);

		expect(fn () => $nav->indentNode($parentNode->id))->toThrow(WireException::class, 'locked');

		// NodeEditorFormBuilder returns drawer error instead of crashing on _entries_delete_confirm=1 with locked child
		$menuDef = $nav->menu($parentMenuHandle);
		$bpName = NavigationBlueprints::registerMenuNodeBlueprint($entries, $menuDef);
		/** @var Blueprint $bp */
		$bp = $entries->registry()->get($bpName);
		$builder = new NodeEditorFormBuilder($nav);
		$wire->wire($builder);
		$parentFresh = $entries->get($parentNode->id);
		$form = $builder->buildForm($parentFresh, $bp, $menuDef, false, '');
		$csrfName = (string) $wire->session->CSRF->getTokenName();
		$csrfVal = (string) $wire->session->CSRF->getTokenValue();
		$rawPostData = [$csrfName => $csrfVal, '_entries_delete_confirm' => '1'];
		$postData = new \ProcessWire\WireInputData($rawPostData);
		$wire->wire($postData);
		$_POST = [$csrfName => $csrfVal];
		$wire->input->post->set($csrfName, $csrfVal);
		$drawerRes = $builder->processSubmission($parentFresh, $bp, $form, $menuDef, $postData, false);
		expect($drawerRes['action'] ?? null)->toBe('error')
			->and($drawerRes['errors']['_entries_delete_confirm'] ?? '')->toContain('locked');

		// 3. P3-2: ProcessNavigation POST with unauthorized explicit menu= fails closed instead of falling back to first authorized menu
		$vipPerm = $wire->permissions->add('nav_vip_post_' . $suffix);
		$vipPerm->save();
		$navPerm = $wire->permissions->get('navigation');
		$vipRole = $wire->roles->add('nav_post_editor_' . $suffix);
		$vipRole->addPermission($navPerm);
		$vipRole->save();
		$editorUser = $wire->users->add('nav_post_u_' . $suffix);
		$editorUser->addRole('guest');
		$editorUser->addRole($vipRole);
		$editorUser->save();

		$nav->saveMenu(['handle' => $openMenuHandle, 'title' => 'Open Menu', 'maxDepth' => 3]);
		$nav->saveMenu(['handle' => $vipMenuHandle, 'title' => 'VIP Menu', 'permission' => $vipPerm->name, 'maxDepth' => 3]);

		$wire->users->setCurrentUser($editorUser);
		$process = new ProcessNavigation();
		$wire->wire($process);
		$process->init();

		$cName = (string) $wire->session->CSRF->getTokenName();
		$cVal = (string) $wire->session->CSRF->getTokenValue();
		$_SERVER['REQUEST_METHOD'] = 'POST';
		$_POST = [$cName => $cVal];
		$wire->input->get->removeAll();
		$wire->input->post->removeAll();
		$wire->input->post->set($cName, $cVal);
		$wire->input->post->set('menu', $vipMenuHandle);
		$wire->input->post->set('nav_action', 'saveDrawerNode');
		$wire->input->post->set('node_type', 'link');
		$wire->input->post->set('title', 'Sneaky Cross Menu Node');
		$wire->input->post->set('target_link_present', '1');
		$wire->input->post->set('target_link', json_encode(['type' => 'url', 'url' => '/sneaky/'], JSON_THROW_ON_ERROR));
		$process->execute();

		expect($nav->countNodes($openMenuHandle, true))->toBe(0)
			->and($nav->countNodes($vipMenuHandle, true))->toBe(0);
	} finally {
		$wire->users->setCurrentUser($prevUser);
		$wire->input->get->removeAll();
		$wire->input->post->removeAll();
		$_POST = $prevPost;
		if ($prevMethod === null) {
			unset($_SERVER['REQUEST_METHOD']);
		} else {
			$_SERVER['REQUEST_METHOD'] = $prevMethod;
		}
		foreach ([$lockedMenuHandle, $parentMenuHandle, $vipMenuHandle, $openMenuHandle] as $h) {
			$menuEntry = $entries->findOne('type=' . NavigationBlueprints::TYPE_MENUS . ', handle=' . $h . ', include=all');
			if ($menuEntry instanceof EntryItem && $menuEntry->hasStatus(EntryItem::STATUS_LOCKED)) {
				$menuEntry->removeStatus(EntryItem::STATUS_LOCKED);
				$entries->save($menuEntry);
			}
			foreach ($entries->find('type=' . NavigationBlueprints::TYPE_NODES . ', menu_handle=' . $h . ', include=all, limit=100') as $n) {
				if ($n instanceof EntryItem && $n->hasStatus(EntryItem::STATUS_LOCKED)) {
					$n->removeStatus(EntryItem::STATUS_LOCKED);
					$entries->save($n);
				}
			}
			$nav->deleteMenu($h, true);
		}
		if ($editorUser && $editorUser->id) {
			$wire->users->delete($editorUser);
		}
		if ($vipRole && $vipRole->id) {
			$wire->roles->delete($vipRole);
		}
		if ($vipPerm && $vipPerm->id) {
			$wire->permissions->delete($vipPerm);
		}
		$nav->clearCache();
	}
});

test('25. Cycle 1 P2-5 & P3-4 regression: CLI --menu invalid handle rejects safely and multi-language Porter exportJson/import preserves secondary locales', function (): void {
	$wire = wire();
	/** @var Navigation $nav */
	$nav = Navigation::instance($wire);
	$languages = $wire->languages;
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

	$suffix = substr(uniqid('', false), -6);
	$handle = 'p2_cli_i18n_' . $suffix;

	try {
		$nav->saveMenu(['handle' => $handle, 'title' => 'I18n Porter Menu', 'maxDepth' => 3]);
		$node = $nav->createNode($handle, [
			'node_type' => 'url',
			'title' => [
				'default' => 'Docs EN',
				'values' => ['default' => 'Docs EN', $secondaryLang->name => 'Belgeler TR'],
			],
			'description' => [
				'default' => 'English desc',
				'values' => ['default' => 'English desc', $secondaryLang->name => 'Turkce aciklama'],
			],
			'custom_url' => [
				'default' => '/docs/',
				'values' => ['default' => '/docs/', $secondaryLang->name => '/tr/belgeler/'],
			],
		]);
		$nav->saveNode($node);

		// P2-5: Invalid --menu on navigation:clear and navigation:export must fail with invalid_handle and NOT clear/export all
		$nav->tree($handle, ['currentUrl' => '/']);
		expect($wire->cache->getFor(Navigation::CACHE_NAMESPACE, $handle . ':*'))->not->toBe([]);

		$clearCmd = new NavigationClearCommand();
		$clearOut = new BufferedOutput();
		$clearExit = $clearCmd->run(new ArrayInput(['--menu' => '---', '--json' => true]), $clearOut);
		$clearJson = json_decode($clearOut->fetch(), true, 16, JSON_THROW_ON_ERROR);
		expect($clearExit)->not->toBe(0)
			->and($clearJson['ok'] ?? null)->toBeFalse()
			->and($clearJson['error']['code'] ?? null)->toBe('invalid_handle')
			->and($wire->cache->getFor(Navigation::CACHE_NAMESPACE, $handle . ':*'))->not->toBe([]);

		$exportCmd = new NavigationExportCommand();
		$exportOut = new BufferedOutput();
		$exportExit = $exportCmd->run(new ArrayInput(['--menu' => '!!!', '--stdout' => true, '--json' => true]), $exportOut);
		$exportJson = json_decode($exportOut->fetch(), true, 16, JSON_THROW_ON_ERROR);
		expect($exportExit)->not->toBe(0)
			->and($exportJson['ok'] ?? null)->toBeFalse()
			->and($exportJson['error']['code'] ?? null)->toBe('invalid_handle');

		// Multi-language Porter round-trip preserves secondary locale values across replace import
		$bundleJson = $nav->exportJson($handle);
		$importStats = $nav->import($bundleJson, 'replace');
		expect($importStats['nodes'] ?? 0)->toBe(1);

		$trTree = $nav->tree($handle, ['language' => $secondaryLang, 'noCache' => true]);
		$trNode = $trTree->nodes()[0] ?? null;
		expect($trNode)->not->toBeNull()
			->and($trNode?->title)->toBe('Belgeler TR')
			->and($trNode?->description)->toBe('Turkce aciklama')
			->and($trNode?->url)->toBe('/tr/belgeler/');
	} finally {
		$nav->deleteMenu($handle, true);
		$nav->clearCache();
	}
});

test('26. Cycle 2 P1-1/P1-2/P2-4 regression: entity regex bypasses blocked, EntryTargetAdapter hides non-live restricted entries even with navigation permission, and toPublicArray hides restricted pageIds', function (): void {
	$wire = wire();
	/** @var Navigation $nav */
	$nav = Navigation::instance($wire);
	$entries = $nav->entries();
	$pages = $wire->pages;
	$users = $wire->users;
	$roles = $wire->roles;
	$permissions = $wire->permissions;

	// 1. Semicolon-less decimal+hex-letter, uppercase &#X, and 17+ leading-zero entity bypasses
	expect(NavigationSelectorGuard::sanitizeUrl('javascript&#58alert(1)'))->toBe('#')
		->and(NavigationSelectorGuard::sanitizeUrl('javascript&#58fetch(1)'))->toBe('#')
		->and(NavigationSelectorGuard::sanitizeUrl('javascript&#X3a;alert(1)'))->toBe('#')
		->and(NavigationSelectorGuard::sanitizeUrl('javascript&#X3a(alert)(1)'))->toBe('#')
		->and(NavigationSelectorGuard::sanitizeUrl('javascript&#0000000000000000058alert(1)'))->toBe('#')
		->and(NavigationSelectorGuard::sanitizeUrlSuffix('javascript&#58alert(1)'))->toBe('');

	$suffix = substr(uniqid('', false), -6);
	$handle = 'c2_sec_tree_' . $suffix;
	$bpName = 'c2_priv_col_' . $suffix;
	$roleName = 'c2_nav_only_role_' . $suffix;
	$userName = 'c2_nav_only_user_' . $suffix;
	$prevUser = $users->getCurrentUser();
	$unpubPage = null;
	$createdRole = null;
	$createdUser = null;

	try {
		$nav->saveMenu(['handle' => $handle, 'title' => 'Security Tree Menu', 'maxDepth' => 3]);
		$entries->register($bpName, [
			'title' => 'Private Briefing',
			'kind' => 'collection',
			'hidden' => false,
			'permission' => 'entries-admin',
			'labelField' => 'title',
			'previewUrl' => '/private/{name}/',
			'fields' => ['title' => ['type' => 'text', 'label' => 'Title']],
		], 'collection', true);

		$draftEntry = $entries->create($bpName, [
			'title' => 'Top Secret Unpub Title',
			'name' => 'secret-slug-' . $suffix,
		]);
		$draftEntry->addStatus(EntryItem::STATUS_UNPUBLISHED);
		$entries->save($draftEntry);

		$home = $pages->get(1);
		$unpubPage = $pages->add('page', $home, [
			'title' => 'Hidden Target Page ' . $suffix,
			'name' => 'c2-hidden-target-' . $suffix,
			'status' => Page::statusUnpublished,
		]);
		$pageNode = $nav->createNode($handle, [
			'node_type' => 'page',
			'target_page' => $unpubPage->id,
			'title' => 'Hidden Page Link',
		]);
		$nav->saveNode($pageNode);

		// 2. navigation-only user must NOT see unpublished restricted Entry title or slug even in includeHiddenNodes mode
		$navPerm = $permissions->get('navigation');
		$createdRole = $roles->add($roleName);
		$createdRole->addPermission($navPerm);
		$roles->save($createdRole);
		$createdUser = $users->add($userName);
		$createdUser->addRole('guest');
		$createdUser->addRole($createdRole);
		$users->save($createdUser);

		$users->setCurrentUser($createdUser);
		$entryNode = $nav->createNode($handle, [
			'node_type' => 'entry',
			'target_entry_type' => $bpName,
			'target_entry_id' => $draftEntry->id,
			'title' => '',
			'sync_status' => false,
		]);
		$nav->saveNode($entryNode);
		$adminTree = $nav->tree($handle, ['includeHiddenNodes' => true, 'noCache' => true]);
		$resolvedEntryRow = $adminTree->findById($entryNode->id);
		expect($resolvedEntryRow)->not->toBeNull()
			->and($resolvedEntryRow?->targetPublished)->toBeFalse()
			->and($resolvedEntryRow?->title)->toBe('(Restricted Entry)')
			->and($resolvedEntryRow?->url)->toBe('#');

		// 3. Public JSON representation must NOT leak restricted/unpublished preloaded page IDs
		$publicTree = $nav->tree($handle, ['noCache' => true]);
		$publicArr = $publicTree->toPublicArray();
		expect($publicArr['totalNodes'])->toBe(0)
			->and($publicArr['pageIds'])->toBe([]);
	} finally {
		if ($prevUser && $prevUser->id) {
			$users->setCurrentUser($prevUser);
		}
		$nav->deleteMenu($handle, true);
		if ($entries->registry()->has($bpName)) {
			$entries->purgeTypes([$bpName]);
		}
		if ($unpubPage instanceof Page && $unpubPage->id) {
			$pages->delete($unpubPage, true);
		}
		if ($createdUser && $createdUser->id) {
			$users->delete($createdUser, true);
		}
		if ($createdRole && $createdRole->id) {
			$roles->delete($createdRole, true);
		}
		$nav->clearCache();
	}
});

test('27. Cycle 2 P1-3 & P3-1 regression: NavigationPorter enforces field ACLs on export/import and MenuDefinition::toPublicArray filters nested settings sensitivity/ACL keys', function (): void {
	$wire = wire();
	/** @var Navigation $nav */
	$nav = Navigation::instance($wire);
	$entries = $nav->entries();
	$users = $wire->users;
	$roles = $wire->roles;
	$permissions = $wire->permissions;

	$suffix = substr(uniqid('', false), -6);
	$handle = 'c2_porter_acl_' . $suffix;
	$yamlDir = sys_get_temp_dir() . '/pw-nav-c2-acl-' . $suffix;
	@mkdir($yamlDir, 0775, true);
	$yamlFile = $yamlDir . '/' . $handle . '.yaml';
	$prevUser = $users->getCurrentUser();
	$createdRole = null;
	$createdUser = null;

	try {
		file_put_contents($yamlFile, <<<YAML
title: "Porter ACL Menu"
fields:
  public_badge:
    type: text
    label: "Public Badge"
  finance_note:
    type: text
    label: "Finance Note"
    viewRoles:
      - superuser
    editRoles:
      - superuser
  nested_secret:
    type: text
    label: "Nested Secret"
    settings:
      sensitive: true
  nested_acl:
    type: text
    label: "Nested ACL"
    settings:
      viewRoles:
        - superuser
YAML);
		$nav->addPath($yamlDir);

		// MenuDefinition::toPublicArray() strips nested settings.sensitive and settings.viewRoles
		$menuDef = $nav->menu($handle);
		expect($menuDef)->not->toBeNull();
		$publicMeta = $menuDef?->toPublicArray() ?? [];
		expect($publicMeta['customFields'] ?? [])->toBe(['public_badge']);

		$node = $nav->createNode($handle, [
			'node_type' => 'url',
			'title' => 'ACL Node',
			'custom_url' => '/acl/',
			'public_badge' => 'OpenValue',
			'finance_note' => 'TopSecretFinance',
			'nested_secret' => 'HiddenSecret',
			'nested_acl' => 'RoleOnlyValue',
		]);
		$nav->saveNode($node);

		// Create non-superuser navigation-admin user
		$adminPerm = $permissions->get('navigation-admin');
		$navPerm = $permissions->get('navigation');
		$createdRole = $roles->add('c2_subadmin_role_' . $suffix);
		$createdRole->addPermission($navPerm);
		$createdRole->addPermission($adminPerm);
		$roles->save($createdRole);
		$createdUser = $users->add('c2_subadmin_user_' . $suffix);
		$createdUser->addRole('guest');
		$createdUser->addRole($createdRole);
		$users->save($createdUser);

		$users->setCurrentUser($createdUser);

		// Export must omit viewRoles/sensitive fields for non-superuser navigation-admin
		$exported = $nav->export($handle);
		$exportedFields = $exported['menus'][0]['nodes'][0]['fields'] ?? [];
		expect($exportedFields['public_badge'] ?? null)->toBe('OpenValue')
			->and($exportedFields)->not->toHaveKey('finance_note')
			->and($exportedFields)->not->toHaveKey('nested_secret')
			->and($exportedFields)->not->toHaveKey('nested_acl');

		// Import must ignore unauthorized overwrites to editRoles/viewRoles/sensitive fields
		$nav->import([
			'version' => 1,
			'menus' => [[
				'menu' => ['handle' => $handle, 'title' => 'Porter ACL Menu'],
				'nodes' => [[
					'id' => $node->id,
					'status' => EntryItem::STATUS_PUBLISHED,
					'sort' => 0,
					'fields' => [
						'node_type' => 'url',
						'title' => 'ACL Node Updated',
						'custom_url' => '/acl/',
						'public_badge' => 'NewPublic',
						'finance_note' => 'TamperedFinance',
						'nested_secret' => 'TamperedSecret',
						'nested_acl' => 'TamperedRoleValue',
					],
				]],
			]],
		], 'upsert');

		$reloaded = $entries->get($node->id);
		expect($reloaded?->getUnformatted('public_badge'))->toBe('NewPublic')
			->and($reloaded?->getUnformatted('finance_note'))->toBe('TopSecretFinance')
			->and($reloaded?->getUnformatted('nested_secret'))->toBe('HiddenSecret')
			->and($reloaded?->getUnformatted('nested_acl'))->toBe('RoleOnlyValue');
	} finally {
		if ($prevUser && $prevUser->id) {
			$users->setCurrentUser($prevUser);
		}
		$nav->deleteMenu($handle, true);
		if (is_file($yamlFile)) {
			@unlink($yamlFile);
		}
		if (is_dir($yamlDir)) {
			@rmdir($yamlDir);
		}
		if ($createdUser && $createdUser->id) {
			$users->delete($createdUser, true);
		}
		if ($createdRole && $createdRole->id) {
			$roles->delete($createdRole, true);
		}
		$nav->clearCache();
	}
});

test('28. Cycle 2 P1-1/P1-2/P2-5 (PHP/Sync) regression: PageSyncManager invalidates trashed pages, cleans deleted trashed pages, recovers after throwing saveMany, and batch-invalidates content entries', function (): void {
	$wire = wire();
	/** @var Navigation $nav */
	$nav = Navigation::instance($wire);
	$entries = $nav->entries();
	$pages = $wire->pages;
	$cache = $wire->cache;

	$suffix = substr(uniqid('', false), -6);
	$handle = 'c2_sync_' . $suffix;
	$bpName = 'c2_sync_col_' . $suffix;
	$home = $pages->get(1);
	$tempPage = null;

	try {
		$nav->saveMenu(['handle' => $handle, 'title' => 'Sync Menu', 'maxDepth' => 3, 'cacheTtl' => 3600]);
		$tempPage = $pages->add('page', $home, [
			'title' => 'Trash Sync Page ' . $suffix,
			'name' => 'c2-trash-sync-' . $suffix,
		]);
		$pageNode = $nav->createNode($handle, [
			'node_type' => 'page',
			'target_page' => $tempPage->id,
			'sync_title' => true,
		]);
		$nav->saveNode($pageNode);

		// Populate L2 WireCache
		$tree = $nav->tree($handle, ['currentUrl' => '/']);
		expect($tree->totalCount())->toBe(1)
			->and($cache->getFor(Navigation::CACHE_NAMESPACE, $handle . ':*'))->not->toBe([]);

		// 1. Trashing the content page must invalidate cached menu (even though rootParent becomes Trash id=7)
		$pages->trash($tempPage);
		expect($cache->getFor(Navigation::CACHE_NAMESPACE, $handle . ':*'))->toBe([]);

		// Re-populate cache before deleting the trashed page (emptyTrash path)
		$treeDuringTrash = $nav->tree($handle, ['includeHiddenNodes' => true, 'currentUrl' => '/']);
		$nav->tree($handle, ['currentUrl' => '/']);

		// 2. Permanently deleting a trashed page must fire handlePageDeleted -> unpublish + unlink node
		$tempId = (int) $tempPage->id;
		$pages->delete($tempPage, true);
		$tempPage = null;
		expect($tempId)->toBeGreaterThan(0);
		$afterDelete = $entries->get($pageNode->id);
		$afterTarget = $afterDelete?->get('target_page');
		$afterTargetId = $afterTarget instanceof Page ? (int) $afterTarget->id : (int) $afterTarget;
		expect($afterDelete)->not->toBeNull()
			->and($afterDelete?->isUnpublished())->toBeTrue()
			->and($afterTargetId)->toBe(0);

		// 3. PageSyncManager recovers cleanly after a throwing Entries::saveMany()
		$entries->register($bpName, [
			'title' => 'Batch Content',
			'kind' => 'collection',
			'hidden' => false,
			'fields' => ['title' => ['type' => 'text', 'label' => 'Title']],
		], 'collection', true);
		$itemA = $entries->create($bpName, ['title' => 'Batch A v1']);
		$itemB = $entries->create($bpName, ['title' => 'Batch B v1']);
		$entries->save($itemA);
		$entries->save($itemB);

		$nodeA = $nav->createNode($handle, ['node_type' => 'entry', 'target_entry_type' => $bpName, 'target_entry_id' => $itemA->id, 'sync_title' => true]);
		$nodeB = $nav->createNode($handle, ['node_type' => 'entry', 'target_entry_type' => $bpName, 'target_entry_id' => $itemB->id, 'sync_title' => true]);
		$nav->saveNode($nodeA);
		$nav->saveNode($nodeB);
		$nav->tree($handle, ['currentUrl' => '/']);
		expect($cache->getFor(Navigation::CACHE_NAMESPACE, $handle . ':*'))->not->toBe([]);

		$throwHook = $wire->addHookBefore('Entries::saveReady', static function (\ProcessWire\HookEvent $event) use ($bpName): void {
			$item = $event->arguments(0);
			if ($item instanceof EntryItem && $item->type === $bpName && str_contains((string) $item->get('title'), 'TRIGGER_ABORT')) {
				throw new \RuntimeException('Simulated batch abort');
			}
		});
		try {
			$itemA->set('title', 'TRIGGER_ABORT');
			expect(fn () => $entries->saveMany([$itemA]))->toThrow(\RuntimeException::class, 'Simulated batch abort');
		} finally {
			$wire->removeHook($throwHook);
		}

		// Subsequent standalone Entries::save() must invalidate immediately (depth must NOT be stuck!)
		$nav->tree($handle, ['currentUrl' => '/']);
		expect($cache->getFor(Navigation::CACHE_NAMESPACE, $handle . ':*'))->not->toBe([]);
		$itemB->set('title', 'Batch B v2');
		$entries->save($itemB);
		expect($cache->getFor(Navigation::CACHE_NAMESPACE, $handle . ':*'))->toBe([]);
		expect($nav->tree($handle, ['currentUrl' => '/'])->findById($nodeB->id)?->title)->toBe('Batch B v2');

		// Batch Entries::saveMany() across Generator also invalidates cleanly
		$itemA->set('title', 'Batch A v2');
		$itemB->set('title', 'Batch B v3');
		$gen = (static function () use ($itemA, $itemB): \Generator {
			yield $itemA;
			yield $itemB;
		})();
		$entries->saveMany($gen);
		expect($cache->getFor(Navigation::CACHE_NAMESPACE, $handle . ':*'))->toBe([])
			->and($nav->tree($handle, ['currentUrl' => '/'])->findById($nodeA->id)?->title)->toBe('Batch A v2');
	} finally {
		if ($tempPage instanceof Page && $tempPage->id) {
			$pages->delete($tempPage, true);
		}
		$nav->deleteMenu($handle, true);
		if ($entries->registry()->has($bpName)) {
			$entries->purgeTypes([$bpName]);
		}
		$nav->clearCache();
	}
});

test('29. Cycle 2 P1-3/P1-4 (Registry & Cache) regression: MenuRegistry bypasses L1 cache in rolled-back transactions and NavigationTreeCache isolates synthetic explicit languages', function (): void {
	$wire = wire();
	/** @var Navigation $nav */
	$nav = Navigation::instance($wire);
	$entries = $nav->entries();

	$suffix = substr(uniqid('', false), -6);
	$ghostHandle = 'c2_ghost_menu_' . $suffix;
	$langHandle = 'c2_syn_lang_' . $suffix;
	$home = $wire->pages->get(1);
	$page = null;
	$hookId = null;

	try {
		// 1. Rolled-back transaction must NOT pollute MenuRegistry L1 cache
		expect(function () use ($nav, $entries, $ghostHandle): void {
			$entries->transaction(function () use ($nav, $ghostHandle): void {
				$nav->saveMenu(['handle' => $ghostHandle, 'title' => 'Ghost Menu']);
				// Trigger MenuRegistry::all() while inside transaction
				$nav->menus();
				throw new WireException('Rollback ghost menu');
			});
		})->toThrow(WireException::class, 'Rollback ghost menu');

		expect($nav->menu($ghostHandle))->toBeNull();

		// 2. Unresolved/synthetic explicit language codes ('de' vs 'fr') must NOT share a collapsed langKey='0' cache slot
		$nav->saveMenu(['handle' => $langHandle, 'title' => 'Synthetic Lang Menu', 'maxDepth' => 2, 'cacheTtl' => 3600]);
		$page = $wire->pages->add('page', $home, [
			'title' => 'Lang Item ' . $suffix,
			'name' => 'c2-lang-' . $suffix,
		]);
		$node = $nav->createNode($langHandle, [
			'node_type' => 'page',
			'target_page' => $page->id,
			'title' => 'Lang Item ' . $suffix,
		]);
		$nav->saveNode($node);

		$hookId = $wire->addHookAfter('Page::localUrl', static function (\ProcessWire\HookEvent $event): void {
			$langArg = $event->arguments(0);
			/** @var Page $hookPage */
			$hookPage = $event->object;
			if ($langArg === 'de' || $langArg === 'fr') {
				$event->return = '/' . $langArg . $hookPage->url;
			}
		});

		$deTree = $nav->tree($langHandle, ['language' => 'de']);
		$frTree = $nav->tree($langHandle, ['language' => 'fr']);
		expect($deTree->findByPage($page)?->url)->toBe('/de' . $page->url)
			->and($frTree->findByPage($page)?->url)->toBe('/fr' . $page->url);
	} finally {
		if ($hookId !== null) {
			$wire->removeHook($hookId);
		}
		$nav->deleteMenu($langHandle, true);
		if ($page instanceof Page && $page->id) {
			$wire->pages->delete($page, true);
		}
		$nav->clearCache();
	}
});

test('30. Cycle 2 P1/P2/P3 (React token, Headless principal, defense-in-depth) regression: ProcessNavigation issues presenceToken, NodeEditorFormBuilder locks canMarkSaved, Headless binds principal, and guards fail closed', function (): void {
	$wire = wire();
	/** @var Navigation $nav */
	$nav = Navigation::instance($wire);
	$entries = $nav->entries();
	$users = $wire->users;
	$pages = $wire->pages;
	$input = $wire->input;

	$suffix = substr(uniqid('', false), -6);
	$handle = 'c2_rt_guard_' . $suffix;
	$home = $pages->get(1);
	$restrictedPage = null;
	$editorRole = null;
	$editorUser = null;
	$prevUser = $users->getCurrentUser();
	$prevGetMenu = $input->get->get('menu');

	try {
		$nav->saveMenu(['handle' => $handle, 'title' => 'Runtime Guard Menu', 'maxDepth' => 3]);
		$node = $nav->createNode($handle, [
			'node_type' => 'url',
			'title' => 'Locked Presence Node',
			'custom_url' => '/locked-p/',
		]);
		$node->addStatus(EntryItem::STATUS_LOCKED);
		$nav->saveNode($node);

		// 1. ProcessNavigation emits signed tree presenceKey & presenceToken accepted by React::verifyPresenceToken
		$superuser = $users->get('roles=superuser, sort=id');
		if ($superuser && $superuser->id) {
			$users->setCurrentUser($superuser);
		}
		$process = new ProcessNavigation();
		$wire->wire($process);
		$process->init();
		$input->get->set('menu', $handle);
		$process->execute();
		/** @var \ProcessWire\Inertia $inertia */
		$inertia = $wire->modules->get('Inertia');
		$props = ($inertia->getActiveResponse()?->toPageObject() ?? [])['props'] ?? [];
		$activeMenuProp = is_array($props['activeMenu'] ?? null) ? $props['activeMenu'] : [];
		expect($activeMenuProp['presenceKey'] ?? '')->toBe('navigation:tree:' . $handle)
			->and($activeMenuProp['presenceToken'] ?? '')->not->toBe('')
			->and($activeMenuProp)->not->toHaveKey('icon')
			->and($activeMenuProp)->not->toHaveKey('source')
			->and($props)->not->toHaveKey('authorized');

		$react = React::instance($nav);
		$verifiedPresence = $react->verifyPresenceToken((string) $activeMenuProp['presenceToken']);
		expect($verifiedPresence)->not->toBeNull()
			->and($verifiedPresence['resourceKey'] ?? '')->toBe('navigation:tree:' . $handle);

		// 2. NodeEditorFormBuilder issues canMarkSaved: false for locked nodes
		$menuDef = $nav->menu($handle);
		$bpName = NavigationBlueprints::registerMenuNodeBlueprint($entries, $menuDef);
		/** @var Blueprint $bp */
		$bp = $entries->registry()->get($bpName);
		$formBuilder = new NodeEditorFormBuilder($nav);
		$wire->wire($formBuilder);
		$lockedFresh = $entries->get($node->id);
		$form = $formBuilder->buildForm($lockedFresh, $bp, $menuDef, false, '');
		$serialized = $formBuilder->serializeForm($form, $bp, $lockedFresh, false);
		$formToken = (string) ($serialized['presenceToken'] ?? '');
		$verifiedFormPresence = $formToken !== '' ? $react->verifyPresenceToken($formToken) : null;
		expect($verifiedFormPresence)->not->toBeNull()
			->and($verifiedFormPresence['canMarkSaved'] ?? null)->toBeFalse();

		// 3. NavigationHeadlessProvider::handle() binds context principal (guest principal does not inherit ambient superuser!)
		$restrictedPage = $pages->add('page', $home, [
			'title' => 'Unpublished Headless Principal Test',
			'name' => 'c2-headless-unpub-' . $suffix,
			'status' => Page::statusUnpublished,
		]);
		$node2 = $nav->createNode($handle, [
			'node_type' => 'page',
			'target_page' => $restrictedPage->id,
			'title' => 'Unpublished Target Link',
		]);
		$nav->saveNode($node2);

		$headless = Headless::instance($nav);
		if ($headless instanceof Headless) {
			HeadlessIntegration::attach($nav, $headless);
			$provider = new NavigationHeadlessProvider($nav, $wire->sanitizer);
			$guestPrincipal = new HeadlessPrincipal($users->getGuestUser(), 'public', [], true);
			$res = $provider->handle('/' . $handle, new HeadlessRequest(
				method: 'GET',
				path: '/api/v1/navigation/' . $handle,
			), new TransformationContext(principal: $guestPrincipal));
			expect($res->status)->toBe(200)
				->and($res->data['totalNodes'] ?? null)->toBe(1)
				->and($res->data['pageIds'] ?? null)->toBe([]);
		}

		// 4. Navigation::canEditMenu() fails closed on unknown menu handle & MenuRegistry::addPath() ignores null byte
		$editorRole = $wire->roles->add('c2_min_ed_' . $suffix);
		$editorRole->addPermission($wire->permissions->get('navigation'));
		$wire->roles->save($editorRole);
		$editorUser = $users->add('c2_min_ed_u_' . $suffix);
		$editorUser->addRole('guest');
		$editorUser->addRole($editorRole);
		$users->save($editorUser);

		expect($nav->canEditMenu('nonexistent_menu_' . $suffix, $editorUser))->toBeFalse();
		$registry = new MenuRegistry($entries);
		$wire->wire($registry);
		expect($registry->addPath("/tmp/bad\0path"))->toBeInstanceOf(MenuRegistry::class);
	} finally {
		if ($editorUser && $editorUser->id) {
			$users->delete($editorUser, true);
		}
		if ($editorRole && $editorRole->id) {
			$wire->roles->delete($editorRole, true);
		}
		if ($prevGetMenu === null) {
			$input->get->remove('menu');
		} else {
			$input->get->set('menu', $prevGetMenu);
		}
		if ($prevUser && $prevUser->id) {
			$users->setCurrentUser($prevUser);
		}
		foreach ($entries->find('type=' . NavigationBlueprints::TYPE_NODES . ', menu_handle=' . $handle . ', include=all, limit=50') as $n) {
			if ($n instanceof EntryItem && $n->hasStatus(EntryItem::STATUS_LOCKED)) {
				$n->removeStatus(EntryItem::STATUS_LOCKED);
				$entries->save($n);
			}
		}
		$nav->deleteMenu($handle, true);
		if ($restrictedPage instanceof Page && $restrictedPage->id) {
			$pages->delete($restrictedPage, true);
		}
		$nav->clearCache();
	}
});

test('31. Cycle 3 hardening regression: Porter fields/bounds/depth, lock cascade/rename, Traversable saveMany, Breadcrumb home/includeCurrent, countNodesByMenus, virtual L2 URL, visible filtering, Headless reorder principal, CLI parity', function (): void {
	$wire = wire();
	/** @var Navigation $nav */
	$nav = Navigation::instance($wire);
	$entries = $nav->entries();
	$pages = $wire->pages;
	$users = $wire->users;
	$roles = $wire->roles;
	$permissions = $wire->permissions;

	$suffix = substr(uniqid('', false), -6);
	$yamlHandle = 'c3_yaml_' . $suffix;
	$dbHandle = 'c3_db_' . $suffix;
	$dbEmptyHandle = 'c3_empty_' . $suffix;
	$cascadeHandle = 'c3_casc_' . $suffix;
	$cliHandle = 'c3_cli_' . $suffix;
	$tmpYamlDir = sys_get_temp_dir() . '/pw-nav-c3-' . $suffix;
	@mkdir($tmpYamlDir, 0775, true);
	$yamlFile = $tmpYamlDir . '/' . $yamlHandle . '.yaml';
	$tmpImportJson = sys_get_temp_dir() . '/pw-nav-c3-import-' . $suffix . '.json';
	$prevUser = $users->getCurrentUser();
	$prevPage = $wire->page;
	$prevRequestUri = $_SERVER['REQUEST_URI'] ?? null;
	$tempRoles = [];
	$tempUsers = [];
	$extraPage = null;

	try {
		// 1. NavigationPorter::import() strips untrusted menu.fields, enforces bounds, updates untouched descendant depth & blocks locked descendants
		file_put_contents($yamlFile, <<<YAML
title: "C3 YAML Menu {$suffix}"
maxDepth: 4
cacheTtl: 600
fields:
  tagline:
    type: text
    label: "Tagline"
YAML);
		$nav->addPath($tmpYamlDir);
		$yamlNodeBp = NavigationBlueprints::registerMenuNodeBlueprint($entries, $nav->menu($yamlHandle));
		$lockedYamlNode = $nav->createNode($yamlHandle, [
			'node_type' => 'url',
			'title' => 'Locked YAML Node',
			'custom_url' => '/yaml-locked/',
		]);
		$lockedYamlNode->addStatus(EntryItem::STATUS_LOCKED);
		$nav->saveNode($lockedYamlNode);

		// Supplying fields: [] + replace must NOT bypass locked node inside navigation-node-{handle}
		$forgedReplacePayload = [
			'version' => 1,
			'menus' => [
				[
					'menu' => [
						'handle' => $yamlHandle,
						'title' => 'Hijacked',
						'fields' => [],
					],
					'nodes' => [
						['node_type' => 'url', 'title' => 'Rogue Node', 'custom_url' => '/rogue/'],
					],
				],
			],
		];
		expect(fn () => $nav->import($forgedReplacePayload, 'replace'))->toThrow(WireException::class);

		// Supplying undeclared fields on new menu must not register custom node blueprint or save rogue field
		$untrustedBpHandle = 'c3_untrusted_' . $suffix;
		try {
			$nav->import([
				'version' => 1,
				'menus' => [
					[
						'menu' => [
							'handle' => $untrustedBpHandle,
							'title' => 'Untrusted Import Menu',
							'fields' => ['injected' => ['type' => 'text', 'label' => 'Injected']],
						],
						'nodes' => [
							['node_type' => 'url', 'title' => 'Imported Link', 'custom_url' => '/safe/', 'fields' => ['injected' => 'evil']],
						],
					],
				],
			], 'upsert');
			expect($entries->registry()->has('navigation-node-' . str_replace('_', '-', $untrustedBpHandle)))->toBeFalse();
		} finally {
			$nav->deleteMenu($untrustedBpHandle, true);
		}

		// Import node count bounds
		$tooManyMenus = [];
		for ($m = 0; $m <= NavigationPorter::MAX_IMPORT_MENUS; $m++) {
			$tooManyMenus[] = ['menu' => ['handle' => 'm_' . $m], 'nodes' => []];
		}
		expect(fn () => $nav->import(['version' => 1, 'menus' => $tooManyMenus], 'skip', true))->toThrow(WireException::class);

		// Upsert descendant node_depth recalculation & locked descendant guard
		$nav->saveMenu(['handle' => $dbHandle, 'title' => 'C3 DB Menu', 'maxDepth' => 4]);
		$nav->saveMenu(['handle' => $dbEmptyHandle, 'title' => 'C3 Empty Menu', 'maxDepth' => 3]);
		$nodeX = $nav->createNode($dbHandle, ['node_type' => 'url', 'title' => 'X', 'custom_url' => '/x/']);
		$nav->saveNode($nodeX);
		$nodeA = $nav->createNode($dbHandle, ['node_type' => 'url', 'title' => 'A', 'custom_url' => '/a/']);
		$nav->saveNode($nodeA);
		$nodeB = $nav->createNode($dbHandle, ['node_type' => 'url', 'title' => 'B', 'custom_url' => '/b/', 'parent_node_id' => $nodeA->id]);
		$nav->saveNode($nodeB);
		$nav->import([
			'version' => 1,
			'menus' => [
				[
					'menu' => ['handle' => $dbHandle, 'title' => 'C3 DB Menu', 'maxDepth' => 4],
					'nodes' => [
						['id' => $nodeA->id, 'fields' => ['node_type' => 'url', 'title' => 'A', 'custom_url' => '/a/', 'parent_node_id' => $nodeX->id]],
					],
				],
			],
		], 'upsert');
		$reloadedB = $entries->get($nodeB->id);
		expect((int) $reloadedB?->get('node_depth'))->toBe(2);

		$reloadedB->addStatus(EntryItem::STATUS_LOCKED);
		$entries->save($reloadedB);
		expect(fn () => $nav->import([
			'version' => 1,
			'menus' => [
				[
					'menu' => ['handle' => $dbHandle, 'title' => 'C3 DB Menu', 'maxDepth' => 4],
					'nodes' => [
						['id' => $nodeA->id, 'fields' => ['node_type' => 'url', 'title' => 'A', 'custom_url' => '/a/', 'parent_node_id' => '']],
					],
				],
			],
		], 'upsert'))->toThrow(WireException::class);
		$reloadedB->removeStatus(EntryItem::STATUS_LOCKED);
		$entries->save($reloadedB);

		// 2. MenuRegistry blocks renaming menus containing STATUS_LOCKED nodes + PageSyncManager skips STATUS_LOCKED on direct Entries::delete()
		$nav->saveMenu(['handle' => $cascadeHandle, 'title' => 'Cascade Menu', 'maxDepth' => 3]);
		$cascUnlocked = $nav->createNode($cascadeHandle, ['node_type' => 'url', 'title' => 'Casc Unlocked', 'custom_url' => '/u/']);
		$nav->saveNode($cascUnlocked);
		$cascLocked = $nav->createNode($cascadeHandle, ['node_type' => 'url', 'title' => 'Casc Locked', 'custom_url' => '/l/']);
		$cascLocked->addStatus(EntryItem::STATUS_LOCKED);
		$nav->saveNode($cascLocked);

		$cascadeMenuEntry = $entries->findOne('type=' . NavigationBlueprints::TYPE_MENUS . ', handle=' . $cascadeHandle . ', include=all');
		expect($cascadeMenuEntry)->not->toBeNull();
		expect(fn () => $nav->saveMenu([
			'id' => $cascadeMenuEntry->id,
			'handle' => $cascadeHandle . '_renamed',
			'title' => 'Renamed Blocked',
			'maxDepth' => 3,
		]))->toThrow(WireException::class);

		$entries->delete($cascadeMenuEntry);
		expect($entries->get($cascUnlocked->id))->toBeNull()
			->and($entries->get($cascLocked->id))->not->toBeNull();
		$cascLockedFresh = $entries->get($cascLocked->id);
		if ($cascLockedFresh instanceof EntryItem) {
			$cascLockedFresh->removeStatus(EntryItem::STATUS_LOCKED);
			$entries->save($cascLockedFresh);
			$entries->delete($cascLockedFresh);
		}

		// 3. PageSyncManager materializes non-Generator Traversable (\NoRewindIterator) in saveMany without exhaustion
		$entries->saveMany(new \NoRewindIterator(new \ArrayIterator([$nodeX])));
		expect($entries->get($nodeX->id))->not->toBeNull();

		// 4. NavigationSelectorGuard::resolveViewablePage($pages, null, ...) rejects selector injection
		expect(NavigationSelectorGuard::resolveViewablePage($pages, null, '/, name!=invalid'))->toBeNull();

		// 5. BreadcrumbBuilder single [Home] on id=1 without menu & includeCurrent: false keeps parent clickable
		$home = $pages->get(1);
		$homeCrumbs = $nav->breadcrumbs($home);
		expect($homeCrumbs->count())->toBe(1)
			->and($homeCrumbs->first()?->pageId)->toBe(1);

		$extraPage = $pages->add('page', $home, [
			'title' => 'C3 Subpage ' . $suffix,
			'name' => 'c3-subpage-' . $suffix,
		]);
		$subCrumbs = $nav->breadcrumbs($extraPage, ['includeCurrent' => false]);
		expect($subCrumbs->count())->toBe(1)
			->and($subCrumbs->first()?->isCurrent)->toBeFalse();

		// 6. Navigation::___breadcrumbs(null) with NullPage short-circuits cleanly + countNodesByMenus() parity
		$wire->wire('page', $pages->newNullPage());
		expect($nav->breadcrumbs()->isEmpty())->toBeTrue();
		$wire->wire('page', $home);

		$batchCounts = $nav->countNodesByMenus([$dbHandle, $dbEmptyHandle, $yamlHandle]);
		expect($batchCounts[$dbHandle] ?? -1)->toBe($nav->countNodes($dbHandle, true))
			->and($batchCounts[$dbEmptyHandle] ?? -1)->toBe(0)
			->and($batchCounts[$yamlHandle] ?? -1)->toBe($nav->countNodes($yamlHandle, true));

		// 7. NavigationTreeCache virtual route L2 cache hit preserves active URL matching
		$nav->saveMenu(['handle' => $dbHandle, 'title' => 'C3 DB Menu', 'maxDepth' => 4, 'cacheTtl' => 600]);
		$nav->clearCache($dbHandle);
		$wire->wire('page', $pages->newNullPage());
		$_SERVER['REQUEST_URI'] = '/b/';
		$missTree = $nav->tree($dbHandle, []);
		expect($missTree->activeNode()?->id)->toBe($nodeB->id);
		$hitTree = $nav->tree($dbHandle, []);
		expect($hitTree->activeNode()?->id)->toBe($nodeB->id);
		$wire->wire('page', $home);

		// 8. NavigationTree::toPublicArray() strips invisible nodes & MarkupNavigation omits aria-haspopup when children are all invisible
		$invChild = new NavigationNode(
			id: 'c3-inv-child',
			menuHandle: $dbHandle,
			parentId: 'c3-vis-parent',
			type: 'url',
			title: 'Secret Child',
			url: '/secret-child/',
			depth: 1,
			sort: 0,
			visible: false,
		);
		$visParent = new NavigationNode(
			id: 'c3-vis-parent',
			menuHandle: $dbHandle,
			parentId: '',
			type: 'url',
			title: 'Visible Parent',
			url: '/vis-parent/',
			depth: 0,
			sort: 0,
			visible: true,
			children: [$invChild],
		);
		$invRoot = new NavigationNode(
			id: 'c3-inv-root',
			menuHandle: $dbHandle,
			parentId: '',
			type: 'url',
			title: 'Secret Root',
			url: '/secret-root/',
			depth: 0,
			sort: 1,
			visible: false,
		);
		$sampleTree = new NavigationTree($nav->menu($dbHandle), [$visParent, $invRoot]);
		$publicPayload = $sampleTree->toPublicArray();
		expect($publicPayload['totalRootNodes'])->toBe(1)
			->and($publicPayload['totalNodes'])->toBe(1)
			->and($publicPayload['nodes'][0]['hasChildren'] ?? true)->toBeFalse()
			->and($publicPayload['nodes'][0]['children'] ?? ['x'])->toBe([]);

		$renderedVisible = $nav->markup()->renderTree($sampleTree, ['dropdownAria' => true]);
		expect($renderedVisible)->toContain('Visible Parent')
			->and($renderedVisible)->not->toContain('aria-haspopup');

		// 9. Headless handleReorder binds principal user
		$headless = Headless::instance($nav);
		if ($headless instanceof Headless) {
			HeadlessIntegration::attach($nav, $headless);
			$provider = new NavigationHeadlessProvider($nav, $wire->sanitizer);
			$permAdmin = $permissions->get('navigation-admin');
			$c3Role = $roles->add('c3_hl_role_' . $suffix);
			$c3Role->addPermission($permAdmin);
			$roles->save($c3Role);
			$tempRoles[] = $c3Role;

			$c3User = $users->add('c3_hl_user_' . $suffix);
			$c3User->addRole('guest');
			$c3User->addRole($c3Role);
			$users->save($c3User);
			$tempUsers[] = $c3User;

			// Ambient superuser while Headless principal is c3User
			$principal = new HeadlessPrincipal(user: $c3User, scheme: 'jwt', scopes: ['navigation:write']);
			$reorderRes = $provider->handle("/{$dbHandle}/reorder", new HeadlessRequest(
				method: 'POST',
				path: "/api/v1/navigation/{$dbHandle}/reorder",
				body: [
					'nodes' => [
						['id' => $nodeB->id, 'parent_id' => '', 'sort' => 0],
						['id' => $nodeX->id, 'parent_id' => '', 'sort' => 1],
						['id' => $nodeA->id, 'parent_id' => '', 'sort' => 2],
					],
				],
			), new TransformationContext(principal: $principal));
			expect($reorderRes->status)->toBe(200);
			$reorderedNode = $entries->get($nodeB->id);
			expect((int) $reorderedNode?->modified_users_id)->toBe((int) $c3User->id);
		}

		// 10. CLI commands: export --menu=unknown -> menu_not_found; make:navigation --max-depth=0 -> 1; import human skips
		$exportCmd = new NavigationExportCommand();
		$unknownOut = new BufferedOutput();
		expect($exportCmd->run(new ArrayInput(['--menu' => 'nonexistent_c3_' . $suffix, '--json' => true]), $unknownOut))->toBe(1);
		$unknownJson = json_decode($unknownOut->fetch(), true);
		expect($unknownJson['ok'])->toBeFalse()
			->and($unknownJson['error']['code'] ?? '')->toBe('menu_not_found');

		$makeCmd = new MakeNavigationCommand();
		$depthOut = new BufferedOutput();
		expect($makeCmd->run(new ArrayInput([
			'handle' => $cliHandle,
			'--max-depth' => '0',
			'--db' => true,
			'--json' => true,
		]), $depthOut))->toBe(0);
		expect($nav->menu($cliHandle)?->maxDepth)->toBe(1);

		file_put_contents($tmpImportJson, json_encode([
			'version' => 1,
			'menus' => [
				[
					'menu' => ['handle' => $cliHandle, 'title' => 'Skip Me', 'maxDepth' => 1],
					'nodes' => [
						['id' => $nodeX->id, 'fields' => ['node_type' => 'url', 'title' => 'Skip', 'custom_url' => '/skip/']],
					],
				],
			],
		], JSON_THROW_ON_ERROR));
		$importCmd = new NavigationImportCommand();
		$humanOut = new BufferedOutput();
		expect($importCmd->run(new ArrayInput(['path' => $tmpImportJson, '--mode' => 'skip', '--dry-run' => true]), $humanOut))->toBe(0);
		expect($humanOut->fetch())->toContain('skipped');

		// 11. Cycle 4 hardening checks: partial precomputedCounts preserves sibling counts, BreadcrumbBuilder includeCurrent:false keeps viewable parent of unpublished child, PageSyncManager RAII recovers saveManyDepth on exception & skips locked node on page delete
		$navItemsPartial = NavigationTreePresenter::buildAppShellNavItems(
			$nav,
			'/setup/navigation/',
			$nav->menus(),
			$dbHandle,
			true,
			[$dbHandle => 99]
		);
		$yamlNavItem = array_values(array_filter($navItemsPartial, static fn (array $item): bool => ($item['id'] ?? '') === $yamlHandle));
		expect($yamlNavItem[0]['badge'] ?? '')->toBe((string) $nav->countNodes($yamlHandle, true));

		$unpubChild = $pages->add('page', $extraPage, [
			'title' => 'Unpub C4 Child ' . $suffix,
			'name' => 'unpub-c4-child-' . $suffix,
			'status' => Page::statusUnpublished,
		]);
		try {
			$crumbsUnpubChild = $nav->breadcrumbs($unpubChild, ['includeCurrent' => false]);
			expect($crumbsUnpubChild->count())->toBe(2)
				->and($crumbsUnpubChild->last()?->pageId)->toBe((int) $extraPage->id)
				->and($crumbsUnpubChild->last()?->isCurrent)->toBeFalse();
		} finally {
			$pages->delete($unpubChild, true);
		}

		// RAII scope guard resets saveManyDepth even if Entries::saved throws mid-batch
		$throwHookId = $entries->addHookAfter('saved', static function (\ProcessWire\HookEvent $event): void {
			throw new \RuntimeException('Simulated post-commit listener failure');
		});
		try {
			expect(fn () => $entries->saveMany([$nodeX]))->toThrow(\RuntimeException::class);
		} finally {
			$entries->removeHook($throwHookId);
		}
		// Subsequent saveMany still flushes L2 WireCache cleanly
		$wire->wire('page', $pages->newNullPage());
		$_SERVER['REQUEST_URI'] = '/b/';
		$nav->tree($dbHandle, []);
		$nodeB->set('title', 'B Updated After Unwind');
		$entries->saveMany([$nodeB]);
		$afterUnwindTree = $nav->tree($dbHandle, []);
		expect($afterUnwindTree->findById($nodeB->id)?->title)->toBe('B Updated After Unwind');
		$wire->wire('page', $home);

		// PageSyncManager::handlePageDeleted skips STATUS_LOCKED node
		$delTargetPage = $pages->add('page', $home, [
			'title' => 'Locked Sync Target ' . $suffix,
			'name' => 'locked-sync-target-' . $suffix,
		]);
		$lockedPageNode = $nav->createNode($dbHandle, [
			'node_type' => 'page',
			'target_page' => $delTargetPage->id,
			'title' => 'Locked Page Node',
			'sync_status' => true,
		]);
		$lockedPageNode->addStatus(EntryItem::STATUS_LOCKED);
		$delTargetPageId = (int) $delTargetPage->id;
		$nav->saveNode($lockedPageNode);
		$pages->delete($delTargetPage, true);
		$reloadedLockedPageNode = $entries->get($lockedPageNode->id);
		expect($reloadedLockedPageNode instanceof EntryItem ? \Totoglu\Navigation\Resolution\PageTargetAdapter::extractPageId($reloadedLockedPageNode) : 0)->toBe($delTargetPageId)
			->and($reloadedLockedPageNode?->isPublished())->toBeTrue();
		if ($reloadedLockedPageNode instanceof EntryItem) {
			$reloadedLockedPageNode->removeStatus(EntryItem::STATUS_LOCKED);
			$entries->save($reloadedLockedPageNode);
			$entries->delete($reloadedLockedPageNode);
		}

		// 12. Cycle 5 hardening checks: subfield FORBIDDEN_SORT_FIELDS guard + NavigationTreeCache mid-saveMany global L2 bypass & entry key L2 bypass
		expect(NavigationSelectorGuard::sanitizeSortField('author.email'))->toBe('sort')
			->and(NavigationSelectorGuard::sanitizeSortField('owner.pass'))->toBe('sort')
			->and(NavigationSelectorGuard::sanitizeSortField('parent.tfa_type'))->toBe('sort');

		$c5Cache = new \Totoglu\Navigation\Cache\NavigationTreeCache();
		$wire->wire($c5Cache);
		$c5Cache->invalidateMemoryOnly(null);
		$c5Cache->flushPendingWireCache();
		$reflAll = new \ReflectionProperty($c5Cache, 'memoryInvalidatedAll');
		expect($reflAll->getValue($c5Cache))->toBeTrue();
		$c5Cache->clear();
		expect($reflAll->getValue($c5Cache))->toBeFalse();

		$reflEntryKeys = new \ReflectionProperty($c5Cache, 'memoryInvalidatedEntryKeys');
		$c5Cache->invalidateEntryMemoryOnly(['article:demo-slug']);
		$c5Cache->flushPendingWireCache();
		expect($reflEntryKeys->getValue($c5Cache))->toHaveKey('article:demo-slug');
		$c5Cache->invalidateForEntryKeys(['article:demo-slug']);
		expect($reflEntryKeys->getValue($c5Cache))->not->toHaveKey('article:demo-slug');

		$priorityMethod = new \ReflectionMethod(\Totoglu\Navigation\Resolution\TreeBuilder::class, 'entryPreloadPriority');
		$treeBuilderProbe = new \Totoglu\Navigation\Resolution\TreeBuilder($entries);
		$visibleLiveEntry = new EntryItem();
		$visibleLiveEntry->status = EntryItem::STATUS_PUBLISHED;
		$hiddenLiveEntry = new EntryItem();
		$hiddenLiveEntry->status = EntryItem::STATUS_PUBLISHED | EntryItem::STATUS_HIDDEN;
		$draftEntry = new EntryItem();
		$draftEntry->status = EntryItem::STATUS_UNPUBLISHED;
		expect($priorityMethod->invoke($treeBuilderProbe, $visibleLiveEntry))
			->toBeGreaterThan($priorityMethod->invoke($treeBuilderProbe, $hiddenLiveEntry))
			->and($priorityMethod->invoke($treeBuilderProbe, $hiddenLiveEntry))
			->toBeGreaterThan($priorityMethod->invoke($treeBuilderProbe, $draftEntry));
	} finally {
		$wire->wire('page', $prevPage);
		if ($prevRequestUri === null) {
			unset($_SERVER['REQUEST_URI']);
		} else {
			$_SERVER['REQUEST_URI'] = $prevRequestUri;
		}
		if ($prevUser && $prevUser->id) {
			$users->setCurrentUser($prevUser);
		}
		foreach ([$yamlHandle, $dbHandle, $dbEmptyHandle, $cascadeHandle, $cliHandle] as $cleanupHandle) {
			foreach (['navigation-nodes', 'navigation-node-' . str_replace('_', '-', $cleanupHandle)] as $cleanupType) {
				if (!$entries->registry()->has($cleanupType)) {
					continue;
				}
				foreach ($entries->find("type={$cleanupType}, menu_handle={$cleanupHandle}, include=all, limit=100") as $n) {
					if ($n instanceof EntryItem && $n->hasStatus(EntryItem::STATUS_LOCKED)) {
						$n->removeStatus(EntryItem::STATUS_LOCKED);
						$entries->save($n);
					}
				}
			}
			$nav->deleteMenu($cleanupHandle, true);
		}
		if ($extraPage instanceof Page && $extraPage->id) {
			$pages->delete($extraPage, true);
		}
		foreach ($tempUsers as $u) {
			if ($u && $u->id) {
				$users->delete($u, true);
			}
		}
		foreach ($tempRoles as $r) {
			if ($r && $r->id) {
				$roles->delete($r, true);
			}
		}
		if (is_file($yamlFile)) {
			@unlink($yamlFile);
		}
		if (is_dir($tmpYamlDir)) {
			@rmdir($tmpYamlDir);
		}
		if (is_file($tmpImportJson)) {
			@unlink($tmpImportJson);
		}
		$nav->clearCache();
	}
});

test('17. P3-1: navigationHooks pull-discovery normalizes specs, pulls lazy listeners on first hookable call, and resets cleanly', function (): void {
	$wire = wire();
	$origModules = $wire->modules;
	$hookIds = [];
	$listenerCalled = 0;

	$spyModules = new class($origModules) extends \ProcessWire\Modules {
		/** @var array<int|string, array<string, mixed>> */
		public array $extraInfo = [];
		/** @var array<string, \ProcessWire\Module> */
		public array $extraModules = [];
		/** @var array<string, int> */
		public array $pullCounts = [];

		public function __construct(private readonly \ProcessWire\Modules $delegate) {}

		public function getModuleInfo($class, array $options = [])
		{
			if ($class === '*') {
				$base = $this->delegate->getModuleInfo('*', $options);
				if (!is_array($base)) {
					$base = [];
				}
				foreach ($this->extraInfo as $id => $info) {
					$base[$id] = $info;
				}

				return $base;
			}
			foreach ($this->extraInfo as $info) {
				if (($info['name'] ?? '') === $class) {
					return $info;
				}
			}

			return $this->delegate->getModuleInfo($class, $options);
		}

		public function isInstalled($class)
		{
			if (is_string($class) && isset($this->extraModules[$class])) {
				return true;
			}
			if ($class === 'NavPullUninstalledModule') {
				return false;
			}

			return $this->delegate->isInstalled($class);
		}

		public function getModule($key, array $options = [])
		{
			if (is_string($key) && isset($this->extraModules[$key])) {
				$this->pullCounts[$key] = ($this->pullCounts[$key] ?? 0) + 1;
				$mod = $this->extraModules[$key];
				if (method_exists($mod, 'init')) {
					$mod->init();
				}

				return $mod;
			}

			return $this->delegate->getModule($key, $options);
		}
	};

	$isolatedNav = new Navigation();
	$wire->wire($isolatedNav);

	$wildcardMod = new class($wire, $isolatedNav, $hookIds, $listenerCalled) extends \ProcessWire\WireData implements \ProcessWire\Module {
		private bool $inited = false;
		public function __construct(
			private readonly \ProcessWire\ProcessWire $pw,
			private readonly Navigation $nav,
			private array &$hookIds,
			private int &$listenerCalled,
		) {
			parent::__construct();
			$this->pw->wire($this);
		}
		public function init(): void
		{
			if ($this->inited) {
				return;
			}
			$this->inited = true;
			$this->hookIds[] = (string) $this->nav->addHookAfter('panelOptions', function (\ProcessWire\HookEvent $event): void {
				$this->listenerCalled++;
				$opts = is_array($event->return) ? $event->return : [];
				$opts['lazy_panel'] = 'Lazy Panel';
				$event->return = $opts;
			});
		}
	};

	$arrayMod = new class extends \ProcessWire\WireData implements \ProcessWire\Module {
		public function init(): void {}
	};

	$spyModules->extraInfo = [
		999801 => [
			'name' => 'NavPullWildcardStub',
			'navigationHooks' => true,
		],
		999802 => [
			'name' => 'NavPullStringStub',
			'navigationHooks' => 'panelOptions',
		],
		999803 => [
			'name' => 'NavPullArrayStub',
			'navigationHooks' => ['ProcessWire\\Navigation::___tree', 'Navigation::dispatchEvent'],
		],
		999804 => [
			'name' => 'Navigation',
			'navigationHooks' => true,
		],
		999805 => [
			'name' => 'NavPullUninstalledModule',
			'navigationHooks' => true,
		],
	];
	$spyModules->extraModules = [
		'NavPullWildcardStub' => $wildcardMod,
		'NavPullStringStub' => $arrayMod,
		'NavPullArrayStub' => $arrayMod,
	];

	try {
		$wire->fuel->remove('modules');
		$wire->fuel->set('modules', $spyModules);
		$isolatedNav->wired();

		$discovered = $isolatedNav->discoverPullModules();
		expect($discovered)->toHaveKeys(['NavPullWildcardStub', 'NavPullStringStub', 'NavPullArrayStub'])
			->and($discovered['NavPullWildcardStub'])->toBeTrue()
			->and($discovered['NavPullStringStub'])->toBe(['Navigation::panelOptions'])
			->and($discovered['NavPullArrayStub'])->toBe(['Navigation::tree', 'Navigation::dispatchEvent'])
			->and($discovered)->not->toHaveKey('Navigation')
			->and($discovered)->not->toHaveKey('NavPullUninstalledModule');

		// Calling hookable panelOptions() on first invocation pulls lazy listener BEFORE WireHooks::runHooks() executes
		$menu = MenuDefinition::fromArray('pull_probe', ['title' => 'Pull Probe']);
		$firstOpts = $isolatedNav->panelOptions($menu);
		expect($firstOpts)->toHaveKey('lazy_panel')
			->and($listenerCalled)->toBe(1)
			->and($spyModules->pullCounts['NavPullWildcardStub'] ?? 0)->toBe(1)
			->and($spyModules->pullCounts['NavPullStringStub'] ?? 0)->toBe(1)
			->and($spyModules->pullCounts['NavPullArrayStub'] ?? 0)->toBe(0);

		// Repeated call is idempotent (no duplicate module loads)
		$secondOpts = $isolatedNav->panelOptions($menu);
		expect($secondOpts)->toHaveKey('lazy_panel')
			->and($listenerCalled)->toBe(2)
			->and($spyModules->pullCounts['NavPullWildcardStub'] ?? 0)->toBe(1)
			->and($spyModules->pullCounts['NavPullStringStub'] ?? 0)->toBe(1);

		// resetPullDiscoveryCache() clears memoized index & pulled-target guards
		$isolatedNav->resetPullDiscoveryCache();
		$isolatedNav->pullHookModulesForTarget('Navigation::dispatchEvent');
		expect($spyModules->pullCounts['NavPullArrayStub'] ?? 0)->toBe(1);
	} finally {
		foreach ($hookIds as $hid) {
			$isolatedNav->removeHook($hid);
		}
		$wire->fuel->remove('modules');
		$wire->fuel->set('modules', $origModules, true);
		Navigation::instance($wire)->wired();
	}
});
