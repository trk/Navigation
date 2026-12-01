<?php // __(file-not-translatable)

declare(strict_types=1);

use ProcessWire\Headless;
use ProcessWire\Navigation;
use ProcessWire\ProcessNavigation;
use ProcessWire\WireCSRFException;
use ProcessWire\WireException;
use Symfony\Component\Console\Input\ArrayInput;
use Symfony\Component\Console\Output\BufferedOutput;
use Totoglu\Entries\Entity\EntryItem;
use Totoglu\Headless\Auth\HeadlessPrincipal;
use Totoglu\Headless\Context\TransformationContext;
use Totoglu\Headless\Http\HeadlessRequest;
use Totoglu\Navigation\Commands\MakeNavigationCommand;
use Totoglu\Navigation\Commands\NavigationImportCommand;
use Totoglu\Navigation\Entity\MenuDefinition;
use Totoglu\Navigation\Integration\Headless\NavigationHeadlessProvider;
use Totoglu\Navigation\Schema\NavigationBlueprints;
use Totoglu\Navigation\Security\NavigationSelectorGuard;
use Totoglu\Navigation\Support\CommandFileHelper;
use function ProcessWire\bootNavigationForTesting;
use function ProcessWire\wire;

require_once dirname(__DIR__) . '/bootstrap.php';

beforeEach(function (): void {
	bootNavigationForTesting();
});

test('Security hardening: SYSTEM_KEYS containment, FieldSensitivityPolicy export redaction, L1 user cache isolation, and semicolon-less entity bypass', function (): void {
	$wire = wire();
	/** @var Navigation $nav */
	$nav = Navigation::instance($wire);
	$entries = $nav->entries();
	$users = $wire->users;
	$roles = $wire->roles;
	$permissions = $wire->permissions;
	$prevUser = $users->getCurrentUser();

	$suffix = substr(uniqid('', false), -6);
	$menuHandle = 'sec_hard_' . $suffix;
	$tmpYamlDir = sys_get_temp_dir() . '/pw-nav-sec-' . $suffix;
	@mkdir($tmpYamlDir, 0775, true);
	$yamlFile = $tmpYamlDir . '/' . $menuHandle . '.yaml';
	$tempRoles = [];
	$tempUsers = [];
	$tempPerms = [];
	$restrictedBp = null;

	try {
		// 1. YAML custom field merge blocks all EntryItem::SYSTEM_KEYS (status, parent_id, type, created_users_id)
		file_put_contents($yamlFile, <<<YAML
title: "Security Menu {$suffix}"
maxDepth: 3
cacheTtl: 600
fields:
  status:
    type: text
    label: "Forged System Key"
  parent_id:
    type: text
    label: "Forged Parent ID"
  api_secret:
    type: text
    sensitive: true
    label: "Secret Note"
  badge_label:
    type: text
    label: "Public Badge"
YAML);
		$nav->addPath($tmpYamlDir);
		$menuDef = $nav->menu($menuHandle);
		expect($menuDef)->not->toBeNull();

		$bpName = NavigationBlueprints::registerMenuNodeBlueprint($entries, $menuDef);
		$bp = $entries->registry()->get($bpName);
		expect($bp)->not->toBeNull()
			->and($bp->fields)->not->toHaveKey('status')
			->and($bp->fields)->not->toHaveKey('parent_id')
			->and($bp->fields)->toHaveKey('api_secret')
			->and($bp->fields)->toHaveKey('badge_label');

		// 2. Navigation::createNode() ignores injected EntryItem::SYSTEM_KEYS
		$nodeWithSystemKeys = $nav->createNode($menuHandle, [
			'node_type' => 'url',
			'title' => 'Safe Node',
			'custom_url' => '/safe/',
			'type' => 'forged-type',
			'kind' => 'block',
			'page_id' => 999,
			'created_users_id' => 99999,
			'api_secret' => 'do-not-export-me',
			'badge_label' => 'Featured',
		]);
		$nav->saveNode($nodeWithSystemKeys);
		expect($nodeWithSystemKeys->type)->toBe($bpName)
			->and($nodeWithSystemKeys->kind)->toBe('collection')
			->and($nodeWithSystemKeys->page_id)->toBe(0);

		// 3. FieldSensitivityPolicy::isSensitive() custom fields are redacted from NavigationPorter::export()
		$exported = $nav->export($menuHandle);
		$exportedFields = $exported['menus'][0]['nodes'][0]['fields'] ?? [];
		expect($exportedFields)->not->toHaveKey('api_secret')
			->and($exportedFields)->toHaveKey('badge_label')
			->and($exportedFields['badge_label'] ?? null)->toBe('Featured');
		expect($nav->exportJson($menuHandle))->not->toContain('do-not-export-me');

		// 4. NavigationPorter::import() ignores malicious SYSTEM_KEYS keys without throwing or mutating record classification
		$importedTargetHandle = 'sec_import_' . $suffix;
		try {
			$importStats = $nav->import([
				'version' => 1,
				'menus' => [
					[
						'menu' => [
							'handle' => $importedTargetHandle,
							'title' => 'Imported Isolated Menu',
							'maxDepth' => 2,
						],
						'nodes' => [
							[
								'id' => '01950000-0000-7000-8000-000000000801',
								'status' => EntryItem::STATUS_PUBLISHED,
								'sort' => 0,
								'fields' => [
									'id' => '01950000-0000-7000-8000-000000000999',
									'type' => 'system-entry-type',
									'kind' => 'single',
									'parent_id' => '01950000-0000-7000-8000-000000000888',
									'root_id' => '01950000-0000-7000-8000-000000000777',
									'page_id' => 42,
									'node_type' => 'url',
									'title' => 'Sanitized Import Row',
									'custom_url' => '/sanitized-import/',
								],
							],
						],
					],
				],
			], 'replace');
			expect($importStats['nodes'])->toBe(1);
			$reloadedImport = $entries->get('01950000-0000-7000-8000-000000000801');
			expect($reloadedImport)->not->toBeNull()
				->and($reloadedImport->type)->toBe(NavigationBlueprints::TYPE_NODES)
				->and($reloadedImport->kind)->toBe('collection')
				->and($reloadedImport->parent_id)->toBeNull()
				->and($reloadedImport->page_id)->toBe(0);
		} finally {
			$nav->deleteMenu($importedTargetHandle, true);
		}

		// 5. L1 NavigationTreeCache isolates users with different roles & auth state
		$restrictedBp = 'sec_secret_bp_' . $suffix;
		$entries->register($restrictedBp, [
			'title' => 'Secret Collection',
			'kind' => 'collection',
			'hidden' => false,
			'permission' => 'entries-admin',
			'previewUrl' => '/secret/{name}/',
			'fields' => ['title' => ['type' => 'text', 'label' => 'Title']],
		], 'collection', false);
		$secretEntry = $entries->create($restrictedBp, ['title' => 'Top Secret Entry']);
		$secretEntry->addStatus(EntryItem::STATUS_UNPUBLISHED);
		$entries->save($secretEntry);

		$entryNode = $nav->createNode($menuHandle, [
			'node_type' => 'entry',
			'target_entry_type' => $restrictedBp,
			'target_entry_id' => $secretEntry->id,
			'override_title' => false,
			'sync_status' => false,
		]);
		$nav->saveNode($entryNode);

		$roleA = $roles->add('nav-sec-role-a-' . $suffix);
		$roles->save($roleA);
		$tempRoles[] = $roleA;
		$userB = $users->add('nav-sec-user-b-' . $suffix);
		$userB->pass = 'TempPass123!@#';
		$userB->addRole($roleA);
		$users->save($userB);
		$tempUsers[] = $userB;

		$adminTree = $nav->tree($menuHandle, ['currentUrl' => '/']);
		expect($adminTree->findById($entryNode->id))->not->toBeNull();

		// Switch to restricted userB -> in-process L1 cache must NOT serve adminTree containing the restricted entry
		$users->setCurrentUser($userB);
		$userBTree = $nav->tree($menuHandle, ['currentUrl' => '/']);
		expect($userBTree->findById($entryNode->id))->toBeNull();

		// Switch to guest -> L1 cache must also remain isolated
		$users->setCurrentUser($users->get('guest'));
		$guestTree = $nav->tree($menuHandle, ['currentUrl' => '/']);
		expect($guestTree->findById($entryNode->id))->toBeNull();

		// 6. Semicolon-less zero-padded entities (>= 9 leading zeros) are blocked cleanly
		expect(NavigationSelectorGuard::sanitizeUrl('&#0000000000106avascript:alert(1)'))->toBe('#')
			->and(NavigationSelectorGuard::sanitizeUrl('&#x00000000006a;avascript:alert(1)'))->toBe('#')
			->and(NavigationSelectorGuard::sanitizeUrl('&#0000000000000106&#97;vascript:alert(1)'))->toBe('#');
	} finally {
		$nav->deleteMenu($menuHandle, true);
		if (is_file($yamlFile)) {
			@unlink($yamlFile);
		}
		if (is_dir($tmpYamlDir)) {
			@rmdir($tmpYamlDir);
		}
		$nav->clearCache();
		if ($prevUser && $prevUser->id) {
			$users->setCurrentUser($prevUser);
		}
		if (is_string($restrictedBp) && $entries->registry()->has($restrictedBp)) {
			$entries->purgeTypes([$restrictedBp]);
		}
		foreach ($tempUsers as $u) {
			if ($u && $u->id) {
				$users->delete($u);
			}
		}
		foreach ($tempRoles as $r) {
			if ($r && $r->id) {
				$roles->delete($r);
			}
		}
		foreach ($tempPerms as $p) {
			if ($p && $p->id) {
				$permissions->delete($p);
			}
		}
	}
});

test('Security hardening: STATUS_LOCKED blocks cascade delete, CLI CSRF/AJAX enforcement, Headless 404/403 fail-closed, and CLI/FS safety', function (): void {
	$wire = wire();
	/** @var Navigation $nav */
	$nav = Navigation::instance($wire);
	$entries = $nav->entries();
	$input = $wire->input;
	$session = $wire->session;
	$config = $wire->config;
	$prevProtectCsrf = (bool) $config->protectCSRF;
	$prevMethod = $_SERVER['REQUEST_METHOD'] ?? null;

	$suffix = substr(uniqid('', false), -6);
	$menuHandle = 'sec_ops_' . $suffix;
	$tmpDir = '';
	$targetFile = '';
	$symlinkFile = '';
	$oversizeFile = '';

	try {
		$nav->saveMenu([
			'handle' => $menuHandle,
			'title' => 'Locked Ops Menu ' . $suffix,
			'maxDepth' => 3,
		]);

		// 1. STATUS_LOCKED descendant blocks cascade deleteNode($parent->id, true)
		$parent = $nav->createNode($menuHandle, ['node_type' => 'url', 'title' => 'Unlocked Parent', 'custom_url' => '/parent/']);
		$nav->saveNode($parent);
		$lockedChild = $nav->createNode($menuHandle, ['parent_node_id' => $parent->id, 'node_type' => 'url', 'title' => 'Locked Child', 'custom_url' => '/child/']);
		$lockedChild->addStatus(EntryItem::STATUS_LOCKED);
		$nav->saveNode($lockedChild);

		expect(fn () => $nav->deleteNode($parent->id, true))->toThrow(WireException::class)
			->and($entries->get($parent->id))->not->toBeNull()
			->and($entries->get($lockedChild->id))->not->toBeNull();

		// Unlocking child lets cascade delete succeed
		$lockedChild->removeStatus(EntryItem::STATUS_LOCKED);
		$entries->save($lockedChild);
		expect($nav->deleteNode($parent->id, true))->toBe(2);

		// 2. CLI POST without CSRF token throws WireCSRFException on execute() and executeEditMenu()
		$config->protectCSRF = true;
		$process = new ProcessNavigation();
		$wire->wire($process);
		$process->init();

		$_SERVER['REQUEST_METHOD'] = 'POST';
		$_POST = [];
		$input->post->removeAll();
		$input->get->set('menu', $menuHandle);
		$input->post->set('nav_action', 'queryRefresh');
		expect(fn () => $process->execute())->toThrow(WireCSRFException::class);

		$input->get->remove('menu');
		$input->get->set('handle', $menuHandle);
		$input->post->set('submit_save_menu', '1');
		$input->post->set('title', 'CSRF Bypass Attempt');
		expect(fn () => $process->executeEditMenu())->toThrow(WireCSRFException::class);

		// GET ?InputfieldFileAjax=1 does NOT execute AJAX upload JSON handler (renders normal Workspace page)
		$input->post->removeAll();
		$_POST = [];
		unset($_SERVER['REQUEST_METHOD']);
		$input->get->remove('handle');
		$input->get->set('menu', $menuHandle);
		$input->get->set('InputfieldFileAjax', '1');
		$getAjaxHtml = $process->execute();
		expect($getAjaxHtml)->toContain('Navigation/Workspace');
		$input->get->remove('InputfieldFileAjax');
		$input->get->remove('menu');

		// 3. Headless extra trailing segment returns 404 & unauthenticated / unprivileged principals fail closed with 401 / 403
		$headless = Headless::instance($nav);
		if ($headless instanceof Headless) {
			\Totoglu\Navigation\Integration\Headless\Integration::attach($nav, $headless);
			$provider = new NavigationHeadlessProvider($nav, $wire->sanitizer);
			$emptyCtx = new TransformationContext(principal: null);
			$failClosedRes = $provider->handle("/{$menuHandle}/reorder", new HeadlessRequest(
				method: 'POST',
				path: "/api/v1/navigation/{$menuHandle}/reorder",
				body: ['nodes' => [['id' => '01950000-0000-7000-8000-000000000001']]],
			), $emptyCtx);
			expect($failClosedRes->status)->toBe(401);

			$writePrincipal = new HeadlessPrincipal(user: $wire->users->get('roles=superuser'), scheme: 'jwt', scopes: ['navigation:write']);
			$guestWriteCtx = new TransformationContext(
				principal: new HeadlessPrincipal(user: $wire->users->getGuestUser(), scheme: 'pat', scopes: ['navigation:write']),
			);
			$guestWriteRes = $provider->handle("/{$menuHandle}/reorder", new HeadlessRequest(
				method: 'POST',
				path: "/api/v1/navigation/{$menuHandle}/reorder",
				body: ['nodes' => [['id' => '01950000-0000-7000-8000-000000000001']]],
			), $guestWriteCtx);
			expect($guestWriteRes->status)->toBe(403);

			$extraSegRes = $provider->handle("/{$menuHandle}/breadcrumbs/extra", new HeadlessRequest(
				method: 'GET',
				path: "/api/v1/navigation/{$menuHandle}/breadcrumbs/extra",
			), new TransformationContext(principal: $writePrincipal));
			expect($extraSegRes->status)->toBe(404);
		}

		// 4. make:navigation --db requires --force to update an existing DB menu
		$makeCmd = new MakeNavigationCommand();
		$noForceOut = new BufferedOutput();
		expect($makeCmd->run(new ArrayInput([
			'handle' => $menuHandle,
			'--title' => 'Overwrite Attempt',
			'--db' => true,
			'--json' => true,
		]), $noForceOut))->toBe(1);
		$noForceJson = json_decode($noForceOut->fetch(), true);
		expect($noForceJson['ok'])->toBeFalse()
			->and($noForceJson['error']['code'] ?? '')->toBe('menu_exists');

		$forceOut = new BufferedOutput();
		expect($makeCmd->run(new ArrayInput([
			'handle' => $menuHandle,
			'--title' => 'Forced DB Title',
			'--db' => true,
			'--force' => true,
			'--json' => true,
		]), $forceOut))->toBe(0);
		expect($nav->menu($menuHandle)?->title)->toBe('Forced DB Title');

		// 5. CommandFileHelper::atomicWriteFile rejects symlink target + NavigationImportCommand rejects oversized files
		$tmpDir = sys_get_temp_dir() . '/nav_sec_fs_' . $suffix;
		mkdir($tmpDir, 0775, true);
		$targetFile = $tmpDir . '/real.txt';
		$symlinkFile = $tmpDir . '/link.yaml';
		$oversizeFile = $tmpDir . '/huge.json';
		file_put_contents($targetFile, 'original');
		@symlink($targetFile, $symlinkFile);
		if (is_link($symlinkFile)) {
			expect(CommandFileHelper::atomicWriteFile($nav, $symlinkFile, 'overwritten'))->toBeFalse()
				->and((string) file_get_contents($targetFile))->toBe('original');
		}
		file_put_contents($oversizeFile, str_repeat('a', \Totoglu\Navigation\Transfer\NavigationPorter::MAX_IMPORT_BYTES + 128));
		$importCmd = new NavigationImportCommand();
		$oversizeOut = new BufferedOutput();
		expect($importCmd->run(new ArrayInput(['path' => $oversizeFile, '--json' => true]), $oversizeOut))->toBe(1);
		$oversizeJson = json_decode($oversizeOut->fetch(), true);
		expect($oversizeJson['ok'])->toBeFalse()
			->and($oversizeJson['error']['code'] ?? '')->toBe('import_failed');
	} finally {
		if ($symlinkFile !== '' && (is_link($symlinkFile) || is_file($symlinkFile))) {
			@unlink($symlinkFile);
		}
		if ($targetFile !== '' && is_file($targetFile)) {
			@unlink($targetFile);
		}
		if ($oversizeFile !== '' && is_file($oversizeFile)) {
			@unlink($oversizeFile);
		}
		if ($tmpDir !== '' && is_dir($tmpDir)) {
			@rmdir($tmpDir);
		}
		$config->protectCSRF = $prevProtectCsrf;
		$input->post->removeAll();
		$_POST = [];
		foreach (['menu', 'id', 'handle', 'InputfieldFileAjax'] as $k) {
			$input->get->remove($k);
		}
		if ($prevMethod === null) {
			unset($_SERVER['REQUEST_METHOD']);
		} else {
			$_SERVER['REQUEST_METHOD'] = $prevMethod;
		}
		$nav->deleteMenu($menuHandle, true);
		$session->CSRF->resetToken();
	}
});

test('P1-1: enforces standalone collection boundaries, blueprint view ACL, and sensitive title/slug redaction on entry targets', function (): void {
	$wire = wire();
	/** @var Navigation $nav */
	$nav = Navigation::instance($wire);
	$entries = $nav->entries();
	$users = $wire->users;
	$roles = $wire->roles;
	$permissions = $wire->permissions;

	$suffix = substr(uniqid('', false), -6);
	$menuHandle = 'p1_entry_acl_' . $suffix;
	$blockBp = 'nav_p1_block_' . $suffix;
	$pubBp = 'nav_p1_pub_' . $suffix;
	$aclBp = 'nav_p1_acl_' . $suffix;
	$sensBp = 'nav_p1_sens_' . $suffix;
	$memberRoleName = 'nav_member_role_' . $suffix;
	$memberUserName = 'nav_member_user_' . $suffix;
	$otherUserName = 'nav_other_user_' . $suffix;

	$prevUser = $users->getCurrentUser();
	$memberRole = null;
	$memberUser = null;
	$otherUser = null;
	$createdEntries = [];

	try {
		$nav->saveMenu(['handle' => $menuHandle, 'title' => 'P1 Entry ACL Menu', 'maxDepth' => 3]);

		$memberRole = $roles->add($memberRoleName);
		$roles->save($memberRole);

		$guestRole = $roles->getGuestRole();
		$memberUser = $users->add($memberUserName);
		$memberUser->addRole($guestRole);
		$memberUser->addRole($memberRole);
		$users->save($memberUser);

		$otherUser = $users->add($otherUserName);
		$otherUser->addRole($guestRole);
		$users->save($otherUser);

		$entries->register($blockBp, [
			'title' => 'P1 Block Blueprint',
			'kind' => 'block',
			'hidden' => false,
			'fields' => ['title' => ['type' => 'text', 'label' => 'Title']],
		], 'block', false);
		$entries->register($pubBp, [
			'title' => 'P1 Public Collection',
			'kind' => 'collection',
			'hierarchical' => true,
			'hidden' => false,
			'fields' => ['title' => ['type' => 'text', 'label' => 'Title']],
		], 'collection', false);
		$entries->register($aclBp, [
			'title' => 'P1 Restricted Collection',
			'kind' => 'collection',
			'hidden' => false,
			'roles' => [$memberRoleName],
			'fields' => [
				'title' => ['type' => 'text', 'label' => 'Title'],
				'slug' => ['type' => 'text', 'label' => 'Slug'],
			],
		], 'collection', false);
		$entries->register($sensBp, [
			'title' => 'P1 Sensitive Collection',
			'kind' => 'collection',
			'hidden' => false,
			'fields' => [
				'title' => ['type' => 'text', 'label' => 'Title', 'sensitive' => true],
				'slug' => ['type' => 'text', 'label' => 'Slug', 'sensitive' => true],
			],
		], 'collection', false);

		// 1. Non-standalone entries (kind='block' with page_id > 0, and nested depth > 0) are rejected on write & hidden on resolve
		$blockEntry = $entries->create($blockBp, ['title' => 'Embedded Page Secret Block']);
		$blockEntry->kind = 'block';
		$blockEntry->page_id = 1;
		$blockEntry->depth = 0;
		$blockEntry->status = EntryItem::STATUS_PUBLISHED;
		$entries->save($blockEntry);
		$createdEntries[] = $blockEntry;

		$parentCol = $entries->create($pubBp, ['title' => 'Parent Collection Item']);
		$parentCol->status = EntryItem::STATUS_UNPUBLISHED;
		$entries->save($parentCol);
		$createdEntries[] = $parentCol;

		$nestedCol = $entries->create($pubBp, [
			'title' => 'Nested Child Entry',
			'parent_id' => $parentCol->id,
		]);
		$nestedCol->status = EntryItem::STATUS_PUBLISHED;
		$entries->save($nestedCol);
		$stmtDepth = $wire->database->prepare('UPDATE `entries_items` SET `depth` = 1 WHERE `id` = :id');
		$stmtDepth->bindValue(':id', $nestedCol->id, \PDO::PARAM_STR);
		$wire->database->execute($stmtDepth);
		$nestedCol = $entries->findOne("type={$pubBp}, id={$nestedCol->id}, include=all");
		$createdEntries[] = $nestedCol;
		expect($nestedCol)->not->toBeNull()
			->and($nestedCol->depth)->toBeGreaterThan(0);

		expect(fn() => $nav->createNode($menuHandle, [
			'node_type' => 'entry',
			'target_entry_type' => $blockBp,
			'target_entry_id' => $blockEntry->id,
			'title' => 'Leak Block',
		]))->toThrow(WireException::class);

		expect(fn() => $nav->createNode($menuHandle, [
			'node_type' => 'entry',
			'target_entry_type' => $pubBp,
			'target_entry_id' => $nestedCol->id,
			'title' => 'Leak Nested',
		]))->toThrow(WireException::class);

		$bypassBlockNode = $entries->create(NavigationBlueprints::TYPE_NODES, [
			'menu_handle' => $menuHandle,
			'node_type' => 'entry',
			'target_entry_type' => $blockBp,
			'target_entry_id' => $blockEntry->id,
			'title' => '',
			'sync_status' => true,
		]);
		$entries->save($bypassBlockNode);

		$bypassNestedNode = $entries->create(NavigationBlueprints::TYPE_NODES, [
			'menu_handle' => $menuHandle,
			'node_type' => 'entry',
			'target_entry_type' => $pubBp,
			'target_entry_id' => $nestedCol->id,
			'title' => '',
			'sync_status' => true,
		]);
		$entries->save($bypassNestedNode);

		$resolvedEmbeddedTree = $nav->tree($menuHandle, ['includeHiddenNodes' => true, 'noCache' => true]);
		$blockResolved = $resolvedEmbeddedTree->findById($bypassBlockNode->id);
		$nestedResolved = $resolvedEmbeddedTree->findById($bypassNestedNode->id);
		expect($blockResolved)->not->toBeNull()
			->and($blockResolved->visible)->toBeFalse()
			->and($blockResolved->targetPublished)->toBeFalse()
			->and($blockResolved->url)->toBe('#')
			->and($nestedResolved)->not->toBeNull()
			->and($nestedResolved->visible)->toBeFalse()
			->and($nestedResolved->targetPublished)->toBeFalse()
			->and($nestedResolved->url)->toBe('#');

		// 2. Live entry on role-restricted blueprint is hidden from unauthorized non-superuser & Headless public callers
		$vipEntry = $entries->create($aclBp, [
			'title' => 'VIP Exclusive Deck',
			'slug' => 'vip-exclusive',
			'name' => 'vip-exclusive',
			'status' => EntryItem::STATUS_PUBLISHED,
		]);
		$entries->save($vipEntry);
		$createdEntries[] = $vipEntry;

		$vipNode = $nav->createNode($menuHandle, [
			'node_type' => 'entry',
			'target_entry_type' => $aclBp,
			'target_entry_id' => $vipEntry->id,
			'title' => 'VIP Navigation Label',
			'override_title' => false,
		]);
		$nav->saveNode($vipNode);

		// Sensitive title + slug fields are redacted from auto-populated title & fallback URL
		$sensEntry = $entries->create($sensBp, [
			'title' => 'Classified Vault Title',
			'slug' => 'classified-secret-slug',
			'name' => 'public-safe-handle',
			'status' => EntryItem::STATUS_PUBLISHED,
		]);
		$entries->save($sensEntry);
		$createdEntries[] = $sensEntry;

		$sensNode = $nav->createNode($menuHandle, [
			'node_type' => 'entry',
			'target_entry_type' => $sensBp,
			'target_entry_id' => $sensEntry->id,
			'title' => '',
			'override_title' => false,
		]);
		$nav->saveNode($sensNode);

		expect((string) $sensNode->get('title'))->not->toContain('Classified Vault Title')
			->and((string) $sensNode->get('title'))->toBe('public-safe-handle');

		$sensTree = $nav->tree($menuHandle, ['includeHiddenNodes' => true, 'noCache' => true]);
		$sensResolved = $sensTree->findById($sensNode->id);
		expect($sensResolved)->not->toBeNull()
			->and($sensResolved->visible)->toBeTrue()
			->and($sensResolved->url)->toContain('public-safe-handle')
			->and($sensResolved->url)->not->toContain('classified-secret-slug');

		// Unauthorized non-superuser sees hidden VIP node (visible=false, url='#') both directly and via Headless
		$users->setCurrentUser($otherUser);
		$otherTree = $nav->tree($menuHandle, ['includeHiddenNodes' => true, 'noCache' => true]);
		$otherVip = $otherTree->findById($vipNode->id);
		expect($otherVip)->not->toBeNull()
			->and($otherVip->visible)->toBeFalse()
			->and($otherVip->targetPublished)->toBeFalse()
			->and($otherVip->url)->toBe('#');

		$headless = Headless::instance($wire);
		$provider = new NavigationHeadlessProvider($nav, $wire->sanitizer);
		$unprivPrincipal = new HeadlessPrincipal(
			user: $otherUser,
			scheme: 'jwt',
			scopes: ['navigation:read'],
		);
		$unprivCtx = new TransformationContext(
			principal: $unprivPrincipal,
		);
		$headlessRes = $provider->handle($menuHandle, new HeadlessRequest('GET', '/api/v1/navigation/' . $menuHandle), $unprivCtx);
		expect($headlessRes->status)->toBe(200);
		$headlessJson = json_encode($headlessRes->data, JSON_THROW_ON_ERROR);
		expect($headlessJson)->not->toContain('vip-exclusive');

		// Authorized member receives the visible VIP entry
		$users->setCurrentUser($memberUser);
		$memberTree = $nav->tree($menuHandle, ['noCache' => true]);
		$memberVip = $memberTree->findById($vipNode->id);
		expect($memberVip)->not->toBeNull()
			->and($memberVip->visible)->toBeTrue()
			->and($memberVip->url)->toContain('vip-exclusive');
	} finally {
		if ($prevUser && $prevUser->id) {
			$users->setCurrentUser($prevUser);
		}
		$nav->deleteMenu($menuHandle, true);
		foreach ($createdEntries as $eItem) {
			if ($eItem instanceof EntryItem && $eItem->id !== '') {
				$entries->delete($eItem);
			}
		}
		foreach ([$blockBp, $pubBp, $aclBp, $sensBp] as $bpSlug) {
			if ($entries->registry()->has($bpSlug)) {
				$entries->purgeTypes([$bpSlug]);
			}
		}
		if ($memberUser && $memberUser->id) {
			$users->delete($memberUser, true);
		}
		if ($otherUser && $otherUser->id) {
			$users->delete($otherUser, true);
		}
		if ($memberRole && $memberRole->id) {
			$roles->delete($memberRole, true);
		}
		$nav->clearCache();
	}
});

test('Pass 1 audit locks: fail-closed invalid menu permission, unregistered entry blueprint ACL, menu trash block, URL authority/sort ACL, Headless null-page isolation, and drawer status options', function (): void {
	$entries = bootNavigationForTesting();
	$pw = wire();
	/** @var \ProcessWire\Navigation $nav */
	$nav = $pw->navigation;
	$roles = $pw->roles;
	$users = $pw->users;
	$permissions = $pw->permissions;
	$fields = $pw->fields;
	$suffix = substr(bin2hex(random_bytes(3)), 0, 6);

	$prevUser = $pw->user;
	$prevPage = $pw->page;
	$navOnlyRole = null;
	$navOnlyUser = null;
	$restrictedField = null;
	$menuHandle = "audit_sec_{$suffix}";
	$orphanBp = "nav_orphan_bp_{$suffix}";
	$orphanEntryId = '';

	try {
		// 1. P1-1: MenuDefinition::fromArray() with numeric/invalid permission fails CLOSED in canEditMenu() and saveMenu() rejects it
		$navPerm = $permissions->get('navigation') ?: $permissions->add('navigation');
		if (!$navPerm->id) {
			$permissions->save($navPerm);
		}
		$navOnlyRole = $roles->add("nav_only_role_{$suffix}");
		$navOnlyRole->addPermission('page-view');
		$navOnlyRole->addPermission($navPerm);
		$roles->save($navOnlyRole);

		$navOnlyUser = $users->add("nav_only_user_{$suffix}");
		$navOnlyUser->pass = 'Str0ngPass!_' . $suffix;
		$navOnlyUser->addRole($navOnlyRole);
		$users->save($navOnlyUser);

		$hydratedNumericPerm = \Totoglu\Navigation\Entity\MenuDefinition::fromArray('num_perm', ['permission' => '29']);
		$hydratedInvalidPerm = \Totoglu\Navigation\Entity\MenuDefinition::fromArray('bad_perm', ['permission' => 'billing.edit']);
		expect($hydratedNumericPerm->permission)->toBe('')
			->and($hydratedNumericPerm->hasInvalidPermission)->toBeTrue()
			->and($nav->canEditMenu($hydratedNumericPerm, $navOnlyUser))->toBeFalse()
			->and($hydratedInvalidPerm->hasInvalidPermission)->toBeTrue()
			->and($nav->canEditMenu($hydratedInvalidPerm, $navOnlyUser))->toBeFalse();

		expect(static fn() => $nav->saveMenu(['handle' => $menuHandle, 'title' => 'Bad Perm', 'permission' => '29']))
			->toThrow(\ProcessWire\WireException::class);

		// 2. P1-3: MenuRegistry::saveMenu() rejects STATUS_TRASH so menus cannot be orphaned
		$nav->saveMenu(['handle' => $menuHandle, 'title' => 'Audit Sec Menu']);
		expect(static fn() => $nav->saveMenu(
			['handle' => $menuHandle, 'title' => 'Audit Sec Menu'],
			['status' => \Totoglu\Entries\Entity\EntryItem::STATUS_PUBLISHED | \Totoglu\Entries\Entity\EntryItem::STATUS_TRASH]
		))->toThrow(\ProcessWire\WireException::class);
		expect($nav->menu($menuHandle))->not->toBeNull();

		// 3. P1-2: Unregistered entry blueprint fails CLOSED in EntryTargetAdapter
		$entries->registry()->register($orphanBp, [
			'title' => 'Orphan Blueprint',
			'kind' => 'collection',
			'hidden' => false,
			'fields' => ['title' => ['type' => 'text', 'label' => 'Title']],
		], 'collection', true);
		$orphanEntry = $entries->create($orphanBp, ['title' => 'Orphan Target']);
		$entries->save($orphanEntry);
		$orphanEntryId = $orphanEntry->id;

		$entryNode = $nav->createNode($menuHandle, [
			'title' => 'Orphan Entry Link',
			'node_type' => 'entry',
			'target_entry_type' => $orphanBp,
			'target_entry_id' => $orphanEntryId,
		]);
		$nav->saveNode($entryNode);

		// Unregister blueprint from registry -> EntryTargetAdapter must fail closed (omitted from guest tree)
		$entries->registry()->unregister($orphanBp);
		$users->setCurrentUser($users->getGuestUser());
		$treeAfterUnreg = $nav->tree($menuHandle, ['noCache' => true]);
		expect($treeAfterUnreg->findById($entryNode->id))->toBeNull();
		$users->setCurrentUser($prevUser);

		// 4. P2-1: NavigationSelectorGuard::sanitizeUrl() blocks authority backslash, userinfo @, and encoded /\
		expect(\Totoglu\Navigation\Security\NavigationSelectorGuard::sanitizeUrl('https://evil.com\\@trusted.com/'))->toBe('#')
			->and(\Totoglu\Navigation\Security\NavigationSelectorGuard::sanitizeUrl('https://trusted.com@evil.com/'))->toBe('#')
			->and(\Totoglu\Navigation\Security\NavigationSelectorGuard::sanitizeUrl('https://user:pass@example.com/'))->toBe('#')
			->and(\Totoglu\Navigation\Security\NavigationSelectorGuard::sanitizeUrl('&#47;\\evil.com'))->toBe('#')
			->and(\Totoglu\Navigation\Security\NavigationSelectorGuard::sanitizeUrl('https://example.com/path?email=a@b'))->toBe('https://example.com/path?email=a@b');

		// 5. P2-3: resolveChildrenSortField() blocks role-restricted Field::useRoles fields for non-viewable users
		$restrictedField = new \ProcessWire\Field();
		$restrictedField->type = $pw->modules->get('FieldtypeInteger');
		$restrictedField->name = "nav_secret_sort_{$suffix}";
		$restrictedField->useRoles = true;
		$restrictedField->viewRoles = [$roles->get('superuser')->id];
		$fields->save($restrictedField);

		$users->setCurrentUser($users->getGuestUser());
		expect(\Totoglu\Navigation\Security\NavigationSelectorGuard::resolveChildrenSortField($restrictedField->name, $fields))->toBe('sort');
		$users->setCurrentUser($prevUser);
		expect(\Totoglu\Navigation\Security\NavigationSelectorGuard::resolveChildrenSortField($restrictedField->name, $fields))->toBe($restrictedField->name);

		// 6. P2-6: Node drawer Settings tab hides Hidden (5) & Trash (9), and NodePayloadMapper maps STATUS_HIDDEN to unpublished
		$builder = new \Totoglu\Navigation\Support\NodeEditorFormBuilder($nav);
		$pw->wire($builder);
		$menuDef = $nav->menu($menuHandle);
		expect($menuDef)->not->toBeNull();
		$nodeBp = $entries->registry()->get($menuDef->nodeBlueprintName());
		expect($nodeBp)->not->toBeNull();
		$drawerForm = $builder->buildForm($entryNode, $nodeBp, $menuDef, false);
		$statusInput = $drawerForm->getChildByName('_entries_item_status');
		expect($statusInput)->toBeInstanceOf(\ProcessWire\InputfieldSelect::class);
		$statusOptions = array_keys($statusInput->getOptions());
		expect($statusOptions)->not->toContain((string) (\Totoglu\Entries\Entity\EntryItem::STATUS_PUBLISHED | \Totoglu\Entries\Entity\EntryItem::STATUS_HIDDEN))
			->and($statusOptions)->not->toContain((string) (\Totoglu\Entries\Entity\EntryItem::STATUS_PUBLISHED | \Totoglu\Entries\Entity\EntryItem::STATUS_TRASH));

		$hiddenNode = $nav->createNode($menuHandle, [
			'title' => 'Hidden Status Node',
			'node_type' => 'url',
			'custom_url' => '/hidden-test/',
		]);
		$hiddenNode->status = \Totoglu\Entries\Entity\EntryItem::STATUS_PUBLISHED | \Totoglu\Entries\Entity\EntryItem::STATUS_HIDDEN;
		$nav->saveNode($hiddenNode);
		$reloadedHidden = $entries->get($hiddenNode->id);
		expect($reloadedHidden)->not->toBeNull()
			->and($reloadedHidden->isUnpublished())->toBeTrue();

		// 7. P2-2: Headless /breadcrumbs and /{handle} do not leak ambient $wire->page when page_id is forbidden
		if ($pw->modules->isInstalled('Headless')) {
			$pw->modules->get('Headless');
			$pw->wire('page', $pw->pages->get(1));
			$provider = new \Totoglu\Navigation\Integration\Headless\NavigationHeadlessProvider($nav);
			$ctx = new \Totoglu\Headless\Context\TransformationContext();
			$req = new \Totoglu\Headless\Http\HeadlessRequest('GET', '/navigation/breadcrumbs', ['page_id' => '2']);
			$res = $provider->handle('breadcrumbs', $req, $ctx);
			expect($res->status)->toBe(200)
				->and($res->data['breadcrumbs'] ?? null)->toBe([]);
		}

		// 8. P3: Navigation::getModuleInfo()['entriesHooks'] includes Entries::save
		$info = \ProcessWire\Navigation::getModuleInfo();
		expect($info['entriesHooks'] ?? [])->toContain('Entries::save');
	} finally {
		$pw->wire('page', $prevPage);
		if ($prevUser && $prevUser->id) {
			$users->setCurrentUser($prevUser);
		}
		$nav->deleteMenu($menuHandle, true);
		if ($orphanEntryId !== '') {
			$entries->delete($orphanEntryId);
		}
		$entries->purgeTypes([$orphanBp]);
		if ($restrictedField instanceof \ProcessWire\Field && $restrictedField->id) {
			$fields->delete($restrictedField);
		}
		if ($navOnlyUser && $navOnlyUser->id) {
			$users->delete($navOnlyUser, true);
		}
		if ($navOnlyRole && $navOnlyRole->id) {
			$roles->delete($navOnlyRole);
		}
		$nav->clearCache();
	}
});
