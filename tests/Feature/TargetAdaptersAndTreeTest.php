<?php // __(file-not-translatable)

declare(strict_types=1);

use ProcessWire\Page;
use Totoglu\Navigation\Entity\MenuDefinition;
use Totoglu\Navigation\Resolution\BreadcrumbBuilder;
use Totoglu\Navigation\Resolution\TreeBuilder;
use Totoglu\Navigation\Schema\NavigationBlueprints;
use Totoglu\Navigation\Security\NavigationSelectorGuard;
use function ProcessWire\bootNavigationForTesting;
use function ProcessWire\wire;

require_once dirname(__DIR__) . '/bootstrap.php';

beforeEach(function (): void {
	$entries = bootNavigationForTesting();
	NavigationBlueprints::register($entries, true);

	$existing = $entries->find(sprintf(
		'type=%s, menu_handle=test_nav, include=all',
		NavigationBlueprints::TYPE_NODES
	));
	if ($existing->count() > 0) {
		$entries->deleteMany($existing);
	}
});

afterEach(function (): void {
	$users = wire('users');
	$superUser = $users->get((int) wire('config')->superUserPageID);
	if ($superUser && $superUser->id) {
		$users->setCurrentUser($superUser);
	}

	$entries = wire('entries');
	$existing = $entries->find(sprintf(
		'type=%s, menu_handle=test_nav, include=all',
		NavigationBlueprints::TYPE_NODES
	));
	if ($existing->count() > 0) {
		$entries->deleteMany($existing);
	}
	$sysMenus = $entries->find(sprintf(
		'type=%s, handle^=secret_sys_menu, include=all',
		NavigationBlueprints::TYPE_MENUS
	));
	if ($sysMenus->count() > 0) {
		$entries->deleteMany($sysMenus);
	}

	$pages = wire('pages');
	foreach ($pages->find('name^=nav-test-page-, include=all, sort=-id') as $testPage) {
		if ($testPage instanceof Page && $testPage->id > 1) {
			$pages->delete($testPage, true);
		}
	}
});

test('NavigationSelectorGuard sanitizes dangerous URLs, suffixes, CSS classes, and privilege-escalating selectors', function (): void {
	expect(NavigationSelectorGuard::sanitizeUrl('javascript:alert(1)'))->toBe('#')
		->and(NavigationSelectorGuard::sanitizeUrl('  data:text/html,<script>alert(1)</script> '))->toBe('#')
		->and(NavigationSelectorGuard::sanitizeUrl('vbscript:msgbox(1)'))->toBe('#')
		->and(NavigationSelectorGuard::sanitizeUrl('https://totoglu.com/charters'))->toBe('https://totoglu.com/charters')
		->and(NavigationSelectorGuard::sanitizeUrlSuffix('?season=high#rates'))->toBe('?season=high#rates')
		->and(NavigationSelectorGuard::sanitizeUrlSuffix('section-1'))->toBe('#section-1')
		->and(NavigationSelectorGuard::sanitizeUrlSuffix('javascript:alert(1)'))->toBe('');

	$classes = NavigationSelectorGuard::parseCssClasses('uk-nav-item "onclick=alert(1)" text-sm/6');
	expect($classes)->toContain('uk-nav-item')
		->and($classes)->toContain('text-sm/6');

	$compiled = NavigationSelectorGuard::compileChildrenSelector(
		10,
		15,
		'-title',
		'desc',
		false
	);

	expect($compiled)->toContain('parent_id=10')
		->and($compiled)->toContain('sort=-title')
		->and($compiled)->toContain('limit=15')
		->and($compiled)->toContain('has_parent!=2|7')
		->and($compiled)->toContain('template!=admin|user|role|permission|language');

	expect(NavigationSelectorGuard::compileChildrenSelector(0))->toBe('')
		->and(NavigationSelectorGuard::compileChildrenSelector(2))->toBe('')
		->and(NavigationSelectorGuard::compileChildrenSelector(7))->toBe('');

	// Sort field sanitization blocks dangerous/control fields and invalid syntax while permitting custom field names
	expect(NavigationSelectorGuard::sanitizeSortField('  -created  '))->toBe('created')
		->and(NavigationSelectorGuard::sanitizeSortField('+published'))->toBe('published')
		->and(NavigationSelectorGuard::sanitizeSortField('pass'))->toBe('sort')
		->and(NavigationSelectorGuard::sanitizeSortField('roles'))->toBe('sort')
		->and(NavigationSelectorGuard::sanitizeSortField('include=all'))->toBe('sort')
		->and(NavigationSelectorGuard::sanitizeSortField('check_access'))->toBe('sort')
		->and(NavigationSelectorGuard::sanitizeSortField('status'))->toBe('sort')
		->and(NavigationSelectorGuard::sanitizeSortField('title, include=all'))->toBe('sort')
		->and(NavigationSelectorGuard::sanitizeSortField('price'))->toBe('price')
		->and(NavigationSelectorGuard::sanitizeSortField('category.title'))->toBe('category.title')
		->and(NavigationSelectorGuard::sanitizeSortDirection('DESC'))->toBe('desc')
		->and(NavigationSelectorGuard::sanitizeSortDirection('invalid'))->toBe('asc');

	$fieldsApi = wire('fields');
	expect(NavigationSelectorGuard::resolveChildrenSortField('modified', $fieldsApi))->toBe('modified')
		->and(NavigationSelectorGuard::resolveChildrenSortField('nonexistent_field_xyz', $fieldsApi))->toBe('sort');

	$randomCompiled = NavigationSelectorGuard::compileChildrenSelector(10, 500, 'random', 'desc', false);
	expect($randomCompiled)->toContain('sort=random')
		->and($randomCompiled)->toContain('limit=100');

	$sanitizedAttrs = NavigationSelectorGuard::sanitizeAttributes([
		'onclick' => 'alert(1)',
		'ONMOUSEOVER' => 'evil()',
		'hx-on:click' => 'alert(1)',
		'hx-get' => '/evil',
		'data-hx-post' => '/evil',
		'x-on:click' => 'alert(1)',
		'data-x-on:click' => 'alert(1)',
		'@click' => 'alert(1)',
		':href' => 'javascript:alert(1)',
		'v-on:click' => 'alert(1)',
		'x-html' => 'evilHtml',
		'formaction' => '/hijack',
		'href' => 'javascript:alert(1)',
		'style' => 'background:url(javascript:alert(1))',
		'class' => 'custom-link',
		'id' => 'nav-cta',
		'title' => 'Book Now',
		'target' => '_blank',
		'rel' => 'nofollow',
		'lang' => 'en',
		'hreflang' => 'en-US',
		'download' => 'brochure.pdf',
		'data-track' => 'cta-header',
		'aria-controls' => 'mega-drawer',
	]);
	expect($sanitizedAttrs)->toBe([
		'class' => 'custom-link',
		'id' => 'nav-cta',
		'title' => 'Book Now',
		'target' => '_blank',
		'rel' => 'nofollow',
		'lang' => 'en',
		'hreflang' => 'en-US',
		'download' => 'brochure.pdf',
		'data-track' => 'cta-header',
		'aria-controls' => 'mega-drawer',
	]);
});

test('NavigationSelectorGuard enforces strict URL scheme allowlist, HTML entity decoding, suffix hardening, and Page Children sort hardening', function (): void {
	// HTML-entity-encoded and whitespace/control-char obfuscated schemes must be blocked
	expect(NavigationSelectorGuard::sanitizeUrl('&#x6a;avascript:alert(1)'))->toBe('#')
		->and(NavigationSelectorGuard::sanitizeUrl('&#106;&#97;vascript:alert(1)'))->toBe('#')
		->and(NavigationSelectorGuard::sanitizeUrl('&#x26;#x6a;avascript:alert(1)'))->toBe('#')
		->and(NavigationSelectorGuard::sanitizeUrl('jav&#x09;ascript:alert(1)'))->toBe('#')
		->and(NavigationSelectorGuard::sanitizeUrl("jav\t\nascript:alert(1)"))->toBe('#')
		->and(NavigationSelectorGuard::sanitizeUrl('//evil.com/phish'))->toBe('#')
		->and(NavigationSelectorGuard::sanitizeUrl('&#x2f;&#x2f;evil.com/phish'))->toBe('#')
		->and(NavigationSelectorGuard::sanitizeUrl('/\\evil.com/phish'))->toBe('#')
		->and(NavigationSelectorGuard::sanitizeUrl('ftp://files.example.com/a.zip'))->toBe('#')
		->and(NavigationSelectorGuard::sanitizeUrl('file:///etc/passwd'))->toBe('#')
		->and(NavigationSelectorGuard::sanitizeUrl('customscheme:payload'))->toBe('#');

	// Allowed URL forms: #anchor, single-slash /path, relative path without colon, http, https, mailto, tel
	expect(NavigationSelectorGuard::sanitizeUrl('#pricing'))->toBe('#pricing')
		->and(NavigationSelectorGuard::sanitizeUrl('/charters/gulet/'))->toBe('/charters/gulet/')
		->and(NavigationSelectorGuard::sanitizeUrl('charters/gulet'))->toBe('charters/gulet')
		->and(NavigationSelectorGuard::sanitizeUrl('http://example.com/fleet'))->toBe('http://example.com/fleet')
		->and(NavigationSelectorGuard::sanitizeUrl('https://example.com/fleet?tab=1:2'))->toBe('https://example.com/fleet?tab=1:2')
		->and(NavigationSelectorGuard::sanitizeUrl('mailto:booking@example.com'))->toBe('mailto:booking@example.com')
		->and(NavigationSelectorGuard::sanitizeUrl('tel:+905551112233'))->toBe('tel:+905551112233');

	// Suffix hardening: decode entities, strip control/whitespace, block protocol-relative //
	expect(NavigationSelectorGuard::sanitizeUrlSuffix('//evil.com'))->toBe('')
		->and(NavigationSelectorGuard::sanitizeUrlSuffix('&#x2f;&#x2f;evil.com'))->toBe('')
		->and(NavigationSelectorGuard::sanitizeUrlSuffix('&#x6a;avascript:alert(1)'))->toBe('')
		->and(NavigationSelectorGuard::sanitizeUrlSuffix("?tab=specs\t#deck"))->toBe('?tab=specs#deck');

	// Malicious or blocked sort clauses fallback safely to `sort` and strip injection vectors
	$hardened = NavigationSelectorGuard::compileChildrenSelector(
		1,
		999,
		'title=[include=all]',
		'asc',
		false
	);
	expect($hardened)->toContain('parent_id=1')
		->and($hardened)->toContain('sort=sort')
		->and($hardened)->toContain('limit=100')
		->and($hardened)->not->toContain('[')
		->and($hardened)->not->toContain('include=all');
});

test('Target adapters enforce guest non-disclosure when sync_status is false, EntryTargetAdapter enforces isLive and blocks internal/hidden blueprints, and BreadcrumbBuilder skips restricted ancestors', function (): void {
	$entries = wire('entries');
	$pages = wire('pages');
	$users = wire('users');
	$home = $pages->get(1);
	$tplName = 'page';

	$unpubPage = $pages->new([
		'template' => $tplName,
		'parent' => $home,
		'name' => 'nav-test-page-unpub-guest-' . uniqid(),
		'title' => 'Confidential Draft Charter',
	]);
	$unpubPage->addStatus(Page::statusUnpublished);
	$pages->save($unpubPage);

	$publishedChildUnderUnpub = $pages->new([
		'template' => $tplName,
		'parent' => $unpubPage,
		'name' => 'nav-test-page-child-under-unpub-' . uniqid(),
		'title' => 'Public Subpage With Entities &amp; Quotes',
	]);
	$pages->save($publishedChildUnderUnpub);

	$hiddenPage = $pages->new([
		'template' => $tplName,
		'parent' => $home,
		'name' => 'nav-test-page-hidden-sel-' . uniqid(),
		'title' => 'Hidden Selector Page',
	]);
	$hiddenPage->addStatus(Page::statusHidden);
	$pages->save($hiddenPage);

	// Node 1: sync_status = false pointing to unpublished page (must NOT disclose to guest)
	$syncFalseUnpubNode = $entries->create(NavigationBlueprints::TYPE_NODES, [
		'menu_handle' => 'test_nav',
		'parent_node_id' => '',
		'node_depth' => 0,
		'node_type' => 'page',
		'target_page' => $unpubPage->id,
		'sync_status' => false,
	]);
	$syncFalseUnpubNode->sort = 0;
	$entries->save($syncFalseUnpubNode);

	// Node 2: sync_status = false pointing to system admin page id=2 (must NEVER be visible even for superuser)
	$adminPageNode = $entries->create(NavigationBlueprints::TYPE_NODES, [
		'menu_handle' => 'test_nav',
		'parent_node_id' => '',
		'node_depth' => 0,
		'node_type' => 'page',
		'target_page' => 2,
		'sync_status' => false,
	]);
	$adminPageNode->sort = 1;
	$entries->save($adminPageNode);

	// Register test content blueprint & create future-scheduled, hidden, and internal/hidden entries
	$entries->register('nav_test_live_bp', [
		'title' => 'Live Test Blueprint',
		'kind' => 'collection',
		'hidden' => false,
		'labelField' => 'title',
		'previewUrl' => '/live-items/{name}/',
		'fields' => [
			'title' => ['type' => 'text', 'label' => 'Title'],
		],
	], 'collection', true);

	$futureEntry = $entries->create('nav_test_live_bp', [
		'title' => 'Future Embargoed Yacht',
		'name' => 'future-embargoed-yacht-' . uniqid(),
	]);
	$futureEntry->publish_from = time() + 86400;
	$entries->save($futureEntry);

	$hiddenEntry = $entries->create('nav_test_live_bp', [
		'title' => 'Hidden Internal Yacht',
		'name' => 'hidden-internal-yacht-' . uniqid(),
	]);
	$hiddenEntry->status = $hiddenEntry->status | \Totoglu\Entries\Entity\EntryItem::STATUS_HIDDEN;
	$entries->save($hiddenEntry);

	// Node 3: Entry node pointing to future-scheduled entry with sync_status = true
	$futureEntryNode = $entries->create(NavigationBlueprints::TYPE_NODES, [
		'menu_handle' => 'test_nav',
		'parent_node_id' => '',
		'node_depth' => 0,
		'node_type' => 'entry',
		'target_entry_type' => 'nav_test_live_bp',
		'target_entry_id' => $futureEntry->id,
		'sync_status' => true,
	]);
	$futureEntryNode->sort = 2;
	$entries->save($futureEntryNode);

	$draftEntry = $entries->create('nav_test_live_bp', [
		'title' => 'Confidential Draft Yacht',
		'name' => 'confidential-draft-yacht-' . uniqid(),
	]);
	$draftEntry->addStatus(\Totoglu\Entries\Entity\EntryItem::STATUS_UNPUBLISHED);
	$entries->save($draftEntry);

	// Node 3b: Entry node pointing to unpublished entry with sync_status = false (must NOT disclose to guest)
	$draftSyncFalseEntryNode = $entries->create(NavigationBlueprints::TYPE_NODES, [
		'menu_handle' => 'test_nav',
		'parent_node_id' => '',
		'node_depth' => 0,
		'node_type' => 'entry',
		'target_entry_type' => 'nav_test_live_bp',
		'target_entry_id' => $draftEntry->id,
		'sync_status' => false,
	]);
	$draftSyncFalseEntryNode->sort = 2;
	$entries->save($draftSyncFalseEntryNode);

	// Node 4: Entry node pointing to hidden entry with sync_status = true
	$hiddenEntryNode = $entries->create(NavigationBlueprints::TYPE_NODES, [
		'menu_handle' => 'test_nav',
		'parent_node_id' => '',
		'node_depth' => 0,
		'node_type' => 'entry',
		'target_entry_type' => 'nav_test_live_bp',
		'target_entry_id' => $hiddenEntry->id,
		'sync_status' => true,
	]);
	$hiddenEntryNode->sort = 3;
	$entries->save($hiddenEntryNode);

	// Node 5: Entry node pointing to internal/hidden blueprint item
	$systemMenuRecord = $entries->create(NavigationBlueprints::TYPE_MENUS, [
		'handle' => 'secret_sys_menu_' . uniqid(),
		'title' => 'Internal System Menu Record',
	]);
	$entries->save($systemMenuRecord);

	$wireSystemEntryNode = $entries->create(NavigationBlueprints::TYPE_NODES, [
		'menu_handle' => 'test_nav',
		'parent_node_id' => '',
		'node_depth' => 0,
		'node_type' => 'entry',
		'target_entry_type' => NavigationBlueprints::TYPE_MENUS,
		'target_entry_id' => $systemMenuRecord->id,
		'sync_status' => false,
	]);
	$wireSystemEntryNode->sort = 4;
	$entries->save($wireSystemEntryNode);

	// Node 6: Page Children node under parentId='' with stale stored node_depth=5 >= maxDepth=2 (live traversal depth=0 must win, and hidden/unpublished pages excluded)
	$branchParent = $pages->new([
		'template' => $tplName,
		'parent' => $home,
		'name' => 'nav-test-page-branch-parent-' . uniqid(),
		'title' => 'Dynamic Root',
	]);
	$pages->save($branchParent);

	$hiddenBranchChild = $pages->new([
		'template' => $tplName,
		'parent' => $branchParent,
		'name' => 'nav-test-page-hidden-branch-' . uniqid(),
		'title' => 'Hidden Selector Page',
	]);
	$hiddenBranchChild->addStatus(Page::statusHidden);
	$pages->save($hiddenBranchChild);

	$childrenNode = $entries->create(NavigationBlueprints::TYPE_NODES, [
		'menu_handle' => 'test_nav',
		'parent_node_id' => '',
		'node_depth' => 5,
		'node_type' => 'children',
		'title' => 'Dynamic Root',
		'target_page' => $branchParent->id,
		'children_limit' => 10,
		'children_inline' => true,
	]);
	$childrenNode->sort = 5;
	$entries->save($childrenNode);

	$menu = MenuDefinition::fromArray('test_nav', [
		'title' => 'Security Test Menu',
		'maxDepth' => 2,
		'includeHiddenPages' => false,
	]);

	$previousUser = wire('user');
	$guestUser = $users->getGuestUser();

	try {
		$users->setCurrentUser($guestUser);

		$treeBuilder = new TreeBuilder($entries);
		$guestTree = $treeBuilder->build($menu);
		expect($guestTree->count())->toBe(0);

		// Breadcrumb fallback for $publishedChildUnderUnpub must skip the unpublished parent and decode HTML entities
		$breadcrumbBuilder = new BreadcrumbBuilder();
		$crumbs = $breadcrumbBuilder->build($publishedChildUnderUnpub, []);
		$crumbTitles = array_map(static fn ($item): string => $item->title, $crumbItems = $crumbs->items());
		expect($crumbItems)->not->toBeEmpty()
			->and($crumbTitles)->not->toContain('Confidential Draft Charter')
			->and($crumbTitles)->toContain('Public Subpage With Entities & Quotes');

		if ($previousUser) {
			$users->setCurrentUser($previousUser);
		}

		// Even as superuser, admin page id=2, internal/hidden entries, future entries, and hidden entries (when includeHiddenPages=false) are excluded
		$superDefaultTree = (new TreeBuilder($entries))->build($menu, ['includeHiddenPages' => false]);
		$superDefaultTitles = array_map(static fn ($n): string => $n->title, $superDefaultTree->flatten());
		expect($superDefaultTitles)->not->toContain('Internal System Menu Record')
			->and($superDefaultTitles)->not->toContain('Future Embargoed Yacht')
			->and($superDefaultTitles)->not->toContain('Hidden Internal Yacht')
			->and($superDefaultTitles)->not->toContain('Hidden Selector Page');

		// When includeHiddenPages=true, live traversal depth=0 allows selector expansion and hidden entry/page resolution
		$superTree = (new TreeBuilder($entries))->build($menu, ['includeHiddenPages' => true]);
		$superTitles = array_map(static fn ($n): string => $n->title, $superTree->flatten());
		expect($superTitles)->not->toContain('Internal System Menu Record')
			->and($superTitles)->not->toContain('Future Embargoed Yacht')
			->and($superTitles)->toContain('Confidential Draft Yacht')
			->and($superTitles)->toContain('Hidden Internal Yacht')
			->and($superTitles)->toContain('Hidden Selector Page');

		// In admin workspace mode (includeHiddenNodes=true), sync_status=true non-live entry resolves real title with targetPublished=false
		$adminTree = (new TreeBuilder($entries))->build($menu, ['includeHiddenNodes' => true]);
		$futureAdminNode = $adminTree->findById($futureEntryNode->id);
		expect($futureAdminNode)->not->toBeNull()
			->and($futureAdminNode?->title)->toBe('Future Embargoed Yacht')
			->and($futureAdminNode?->targetPublished)->toBeFalse();
	} finally {
		$superUser = $users->get((int) wire('config')->superUserPageID);
		if ($superUser && $superUser->id) {
			$users->setCurrentUser($superUser);
		}
		foreach ($entries->find('type=nav_test_live_bp, include=all') as $leftover) {
			$entries->delete($leftover, true);
		}
		$entries->delete($systemMenuRecord, true);
		$entries->registry()->unregister('nav_test_live_bp');
		foreach ([$hiddenBranchChild, $branchParent, $publishedChildUnderUnpub, $unpubPage, $hiddenPage] as $cleanupPage) {
			if ($cleanupPage instanceof Page && $cleanupPage->id > 1) {
				$pages->delete($cleanupPage, true);
			}
		}
		if ($previousUser) {
			$users->setCurrentUser($previousUser);
		}
	}
});

test('TreeBuilder resolves all 5 adapters (page, url, entry, passive, children), filters unpublished targets, and computes active trails and breadcrumbs', function (): void {
	$entries = wire('entries');
	$pages = wire('pages');
	$home = $pages->get(1);
	$tplName = 'page';

	$parentPage = $pages->new([
		'template' => $tplName,
		'parent' => $home,
		'name' => 'nav-test-page-services-' . uniqid(),
		'title' => 'Yacht Services',
	]);
	$pages->save($parentPage);

	$childPage = $pages->new([
		'template' => $tplName,
		'parent' => $parentPage,
		'name' => 'nav-test-page-maintenance-' . uniqid(),
		'title' => 'Hull Maintenance',
	]);
	$pages->save($childPage);

	$secondChildPage = $pages->new([
		'template' => $tplName,
		'parent' => $parentPage,
		'name' => 'nav-test-page-charter-' . uniqid(),
		'title' => 'Alpha Chartering',
	]);
	$pages->save($secondChildPage);

	$unpubPage = $pages->new([
		'template' => $tplName,
		'parent' => $home,
		'name' => 'nav-test-page-secret-' . uniqid(),
		'title' => 'Secret Draft Page',
	]);
	$unpubPage->addStatus(Page::statusUnpublished);
	$pages->save($unpubPage);

	$unpubChildUnderParent = $pages->new([
		'template' => $tplName,
		'parent' => $parentPage,
		'name' => 'nav-test-page-unpub-child-' . uniqid(),
		'title' => 'Draft Service Package',
	]);
	$unpubChildUnderParent->addStatus(Page::statusUnpublished);
	$pages->save($unpubChildUnderParent);

	// 1. Root Page Node (inherits title "Yacht Services" + appends ?ref=menu; keyPattern blocks unsafe attribute keys at schema level)
	$unsafeAttrNode = $entries->create(NavigationBlueprints::TYPE_NODES, [
		'menu_handle' => 'test_nav',
		'parent_node_id' => '',
		'node_depth' => 0,
		'node_type' => 'page',
		'target_page' => $parentPage->id,
		'custom_attributes' => [
			['key' => 'onclick', 'value' => 'evil()'],
		],
	]);
	expect(fn () => $entries->save($unsafeAttrNode))->toThrow(\ProcessWire\WireException::class);

	$rootPageNode = $entries->create(NavigationBlueprints::TYPE_NODES, [
		'menu_handle' => 'test_nav',
		'parent_node_id' => '',
		'node_depth' => 0,
		'node_type' => 'page',
		'title' => '',
		'override_title' => false,
		'target_page' => $parentPage->id,
		'url_suffix' => '?ref=menu',
		'sync_status' => true,
		'item_classes' => 'nav-root',
		'custom_attributes' => [
			['key' => 'data-section', 'value' => 'services'],
		],
	]);
	$rootPageNode->sort = 0;
	$entries->save($rootPageNode);
	expect(NavigationSelectorGuard::sanitizeAttributes([
		['key' => 'data-section', 'value' => 'services'],
		['key' => 'onclick', 'value' => 'evil()'],
	]))->toBe(['data-section' => 'services']);

	// 2. Child URL Node under Root Page Node
	$childUrlNode = $entries->create(NavigationBlueprints::TYPE_NODES, [
		'menu_handle' => 'test_nav',
		'parent_node_id' => $rootPageNode->id,
		'node_depth' => 1,
		'node_type' => 'url',
		'title' => 'External Partner',
		'custom_url' => 'https://example.org/partner',
		'open_new_tab' => true,
	]);
	$childUrlNode->sort = 0;
	$entries->save($childUrlNode);

	// 3. Unpublished Target Page Node (should be hidden when sync_status = true)
	$hiddenPageNode = $entries->create(NavigationBlueprints::TYPE_NODES, [
		'menu_handle' => 'test_nav',
		'parent_node_id' => '',
		'node_depth' => 0,
		'node_type' => 'page',
		'target_page' => $unpubPage->id,
		'sync_status' => true,
	]);
	$hiddenPageNode->sort = 1;
	$entries->save($hiddenPageNode);

	// 4. Passive Divider Node
	$dividerNode = $entries->create(NavigationBlueprints::TYPE_NODES, [
		'menu_handle' => 'test_nav',
		'parent_node_id' => '',
		'node_depth' => 0,
		'node_type' => 'passive',
		'passive_kind' => 'divider',
	]);
	$dividerNode->sort = 2;
	$entries->save($dividerNode);

	// 5. Dynamic Page Children Node expanding child pages under $parentPage sorted descending by title
	$childrenNode = $entries->create(NavigationBlueprints::TYPE_NODES, [
		'menu_handle' => 'test_nav',
		'parent_node_id' => '',
		'node_depth' => 0,
		'node_type' => 'children',
		'title' => 'Service Catalog',
		'override_title' => true,
		'target_page' => $parentPage->id,
		'children_sort_field' => 'title',
		'children_sort_dir' => 'desc',
		'children_limit' => 5,
		'children_inline' => false,
	]);
	$childrenNode->sort = 3;
	$entries->save($childrenNode);

	// 6. Entries Item Node (`node_type = 'entry'`)
	$entries->register('nav_test_entries_bp', [
		'title' => 'Test Entries Blueprint',
		'kind' => 'collection',
		'hidden' => false,
		'labelField' => 'title',
		'previewUrl' => '/items/{name}/',
		'fields' => [
			'title' => ['type' => 'text', 'label' => 'Title'],
		],
	], 'collection', true);

	$targetEntry = $entries->create('nav_test_entries_bp', [
		'title' => 'Gulet Charter Entry',
		'name' => 'gulet-charter-entry',
	]);
	$entries->save($targetEntry);

	$entryNode = $entries->create(NavigationBlueprints::TYPE_NODES, [
		'menu_handle' => 'test_nav',
		'parent_node_id' => '',
		'node_depth' => 0,
		'node_type' => 'entry',
		'target_entry_type' => 'nav_test_entries_bp',
		'target_entry_id' => $targetEntry->id,
		'url_suffix' => '#details',
	]);
	$entryNode->sort = 4;
	$entries->save($entryNode);

	$menu = MenuDefinition::fromArray('test_nav', [
		'title' => 'Test Navigation',
		'maxDepth' => 3,
	]);

	$treeBuilder = new TreeBuilder($entries);
	$tree = $treeBuilder->build($menu, [
		'currentPage' => $childPage,
		'httpHost' => 'localhost',
	]);

	try {
		// Hidden unpublished page node should be excluded from live tree (4 visible root nodes)
		expect($tree->count())->toBe(4);

		$nodes = $tree->nodes();
		expect($nodes[0]->title)->toBe('Yacht Services')
			->and($nodes[0]->url)->toBe($parentPage->url . '?ref=menu')
			->and($nodes[0]->isActiveTrail())->toBeTrue()
			->and($nodes[0]->attributes)->toHaveKey('data-section', 'services')
			->and($nodes[0]->attributes)->not->toHaveKey('onclick')
			->and($nodes[0]->children())->toHaveCount(1)
			->and($nodes[0]->children()[0]->isExternal)->toBeTrue()
			->and($nodes[0]->children()[0]->openNewTab)->toBeTrue();

		expect($nodes[1]->isDivider())->toBeTrue();

		expect($nodes[2]->type)->toBe('children')
			->and($nodes[2]->url)->toBe($parentPage->url)
			->and($nodes[2]->children())->toHaveCount(2)
			->and($nodes[2]->children()[0]->title)->toBe('Hull Maintenance')
			->and($nodes[2]->children()[1]->title)->toBe('Alpha Chartering')
			->and($nodes[2]->children()[0]->isActive())->toBeTrue()
			->and($nodes[2]->isActiveTrail())->toBeTrue();

		expect($nodes[3]->type)->toBe('entry')
			->and($nodes[3]->title)->toBe('Gulet Charter Entry')
			->and($nodes[3]->url)->toBe('/items/gulet-charter-entry/#details');

		// Breadcrumb resolution from the tree for $childPage
		$breadcrumbBuilder = new BreadcrumbBuilder();
		$breadcrumbs = $breadcrumbBuilder->build($childPage, [$tree]);

		expect($breadcrumbs->count())->toBe(3)
			->and($breadcrumbs->items()[1]->title)->toBe('Service Catalog')
			->and($breadcrumbs->last()?->title)->toBe('Hull Maintenance')
			->and($breadcrumbs->last()?->isCurrent)->toBeTrue();

		// sync_status = false on an entry node resolves URL/title and stays visible when entry is hidden/unpublished (unless trashed)
		$targetEntry->status = $targetEntry->status | \Totoglu\Entries\Entity\EntryItem::STATUS_UNPUBLISHED;
		$entries->save($targetEntry);

		$unsyncedEntryNode = $entries->create(NavigationBlueprints::TYPE_NODES, [
			'menu_handle' => 'test_nav',
			'parent_node_id' => '',
			'node_depth' => 0,
			'node_type' => 'entry',
			'target_entry_type' => 'nav_test_entries_bp',
			'target_entry_id' => $targetEntry->id,
			'sync_status' => false,
		]);
		$unsyncedEntryNode->sort = 5;
		$entries->save($unsyncedEntryNode);

		$treeAfterUnsync = (new TreeBuilder($entries))->build($menu);
		$resolvedUnsynced = $treeAfterUnsync->findById($unsyncedEntryNode->id);
		expect($resolvedUnsynced)->not->toBeNull()
			->and($resolvedUnsynced->visible)->toBeTrue()
			->and($resolvedUnsynced->title)->toBe('Gulet Charter Entry')
			->and($resolvedUnsynced->url)->toBe('/items/gulet-charter-entry/')
			->and($treeAfterUnsync->findById($entryNode->id))->toBeNull();
	} finally {
		$entries->delete($targetEntry);
		$entries->registry()->unregister('nav_test_entries_bp');
		foreach ([$unpubChildUnderParent, $secondChildPage, $childPage, $parentPage, $unpubPage] as $cleanupPage) {
			if ($cleanupPage instanceof Page && $cleanupPage->id > 1) {
				$pages->delete($cleanupPage, true);
			}
		}
	}
});

test('EntryTargetAdapter restricts non-live entries on frontend trees to users with blueprint view permission', function (): void {
	$entries = wire('entries');
	$users = wire('users');
	$roles = wire('roles');
	$permissions = wire('permissions');
	$previousUser = wire('user');

	$suffix = substr(uniqid('', false), -6);
	$bpName = 'nav_test_rbac_' . $suffix;
	$roleName = 'nav_rbac_role_' . $suffix;
	$userName = 'nav_rbac_user_' . $suffix;
	$createdRole = null;
	$createdUser = null;

	try {
		$entries->register($bpName, [
			'title' => 'Restricted Entries',
			'kind' => 'collection',
			'hidden' => false,
			'permission' => 'entries-admin',
			'labelField' => 'title',
			'previewUrl' => '/restricted/{name}/',
			'fields' => [
				'title' => ['type' => 'text', 'label' => 'Title'],
			],
		], 'collection', true);

		$draftEntry = $entries->create($bpName, [
			'title' => 'Confidential Draft Blueprint Item',
			'name' => 'confidential-rbac-' . $suffix,
		]);
		$draftEntry->addStatus(\Totoglu\Entries\Entity\EntryItem::STATUS_UNPUBLISHED);
		$entries->save($draftEntry);

		$entryNode = $entries->create(NavigationBlueprints::TYPE_NODES, [
			'menu_handle' => 'test_nav',
			'parent_node_id' => '',
			'node_depth' => 0,
			'node_type' => 'entry',
			'target_entry_type' => $bpName,
			'target_entry_id' => $draftEntry->id,
			'sync_status' => false,
		]);
		$entries->save($entryNode);

		$navPerm = $permissions->get('navigation');
		expect($navPerm && $navPerm->id)->toBeTrue();

		$createdRole = $roles->add($roleName);
		$createdRole->addPermission($navPerm);
		$roles->save($createdRole);

		$createdUser = $users->add($userName);
		$createdUser->addRole($createdRole);
		$users->save($createdUser);

		$users->setCurrentUser($createdUser);

		$menu = MenuDefinition::fromArray('test_nav', [
			'title' => 'RBAC Scope Menu',
			'maxDepth' => 2,
		]);
		$treeBuilder = new TreeBuilder($entries);

		// Frontend rendering must NOT expose non-live entries from blueprints the user cannot view
		$frontendTree = $treeBuilder->build($menu, ['includeHiddenNodes' => false]);
		expect($frontendTree->findById($entryNode->id))->toBeNull();

		// Admin workspace preview (includeHiddenNodes=true) may still display the node row for navigation editors
		$workspaceTree = $treeBuilder->build($menu, ['includeHiddenNodes' => true]);
		$adminRow = $workspaceTree->findById($entryNode->id);
		expect($adminRow)->not->toBeNull()
			->and($adminRow?->targetPublished)->toBeFalse();
	} finally {
		if ($previousUser) {
			$users->setCurrentUser($previousUser);
		}
		if ($createdUser && $createdUser->id) {
			$users->delete($createdUser, true);
		}
		if ($createdRole && $createdRole->id) {
			$roles->delete($createdRole, true);
		}
		foreach ($entries->find("type={$bpName}, include=all") as $leftover) {
			$entries->delete($leftover, true);
		}
		$entries->registry()->unregister($bpName);
	}
});
