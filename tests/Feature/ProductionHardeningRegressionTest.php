<?php // __(file-not-translatable)

declare(strict_types=1);

use ProcessWire\Entries;
use ProcessWire\Headless;
use ProcessWire\Navigation;
use ProcessWire\Page;
use ProcessWire\ProcessNavigation;
use ProcessWire\React;
use ProcessWire\WireCache;
use ProcessWire\WireException;
use ProcessWire\WirePermissionException;
use Totoglu\Entries\Entity\EntryItem;
use Totoglu\Entries\Entity\Uuid;
use Totoglu\Entries\Media\EntryFilesManager;
use Totoglu\Entries\Schema\Blueprint;
use Totoglu\Headless\Auth\HeadlessPrincipal;
use Totoglu\Headless\Context\TransformationContext;
use Totoglu\Headless\Http\HeadlessRequest;
use Totoglu\Navigation\Entity\MenuDefinition;
use Totoglu\Navigation\Integration\Headless\Integration as HeadlessIntegration;
use Totoglu\Navigation\Integration\Headless\NavigationHeadlessProvider;
use Totoglu\Navigation\Schema\NavigationBlueprints;
use Totoglu\Navigation\Support\NavigationTreePresenter;
use Totoglu\Navigation\Support\NodeEditorFormBuilder;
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
			['type' => 'entry', 'entryType' => $contentBp, 'entryId' => $contentItem->id],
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
		expect(Navigation::getModuleInfo()['autoload'])->toBeTrue();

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

		// 3. reorderTree() succeeds WITHOUT resaving unchanged locked node (modified stays untouched)
		$lockedBeforeMod = (int) $entries->get($lockedNode->id)?->modified;
		sleep(1);
		$extraNode = $nav->createNode($handle, ['node_type' => 'url', 'title' => 'Extra Node', 'custom_url' => '/extra/']);
		$extraNode->sort = 2;
		$nav->saveNode($extraNode);

		$reordered = $nav->reorderTree($handle, [
			['id' => $lockedNode->id, 'parent_id' => '', 'sort' => 0],
			['id' => $extraNode->id, 'parent_id' => '', 'sort' => 1],
			['id' => $adjacentNode->id, 'parent_id' => '', 'sort' => 2],
		]);
		expect($reordered)->toBe(2)
			->and((int) $entries->get($lockedNode->id)?->modified)->toBe($lockedBeforeMod);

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

		$readIndexExpirations = static function () use ($database): array {
			$pageKey = Navigation::CACHE_NAMESPACE . '____menu_page_index';
			$entryKey = Navigation::CACHE_NAMESPACE . '____menu_entry_index';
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

		$initialExpirations = $readIndexExpirations();
		expect($initialExpirations)->toHaveKey(Navigation::CACHE_NAMESPACE . '____menu_page_index', WireCache::expireNever)
			->and($initialExpirations)->toHaveKey(Navigation::CACHE_NAMESPACE . '____menu_entry_index', WireCache::expireNever);

		// Clearing another menu re-writes shared indexes and must also preserve WireCache::expireNever
		$nav->clearCache($secondaryHandle);
		$afterDeleteExpirations = $readIndexExpirations();
		expect($afterDeleteExpirations)->toHaveKey(Navigation::CACHE_NAMESPACE . '____menu_page_index', WireCache::expireNever)
			->and($afterDeleteExpirations)->toHaveKey(Navigation::CACHE_NAMESPACE . '____menu_entry_index', WireCache::expireNever);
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
