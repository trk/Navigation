<?php

declare(strict_types=1);

namespace ProcessWire;

use Totoglu\Entries\Bridge\DualSourceEditorSpec;
use Totoglu\Entries\Bridge\RecordSourceConfig;
use Totoglu\Entries\Entity\EntryItem;
use Totoglu\Entries\Entity\Uuid;
use Totoglu\Entries\Input\EntryFormSubmission;
use Totoglu\Entries\Schema\Blueprint;
use Totoglu\Navigation\Entity\MenuDefinition;
use Totoglu\Navigation\Entity\NodeType;
use Totoglu\Navigation\Entity\PassiveKind;
use Totoglu\Navigation\Schema\NavigationBlueprints;
use Totoglu\Navigation\Security\NavigationSelectorGuard;
use Totoglu\Navigation\Support\NavigationTreePresenter;
use Totoglu\Navigation\Support\NodeEditorFormBuilder;
use Totoglu\Navigation\Transfer\NavigationPorter;
use Totoglu\React\Icon\IconManager;
use Totoglu\React\Inertia\ProcessReact;

/**
 * Admin interface for managing Navigation menus, hierarchical nodes, and JSON import/export (`Setup > Navigation`).
 *
 * Renders the React 19 + Inertia v3 `Navigation/Workspace` SPA (with inline `Sheet` node drawer and
 * JSON Import `Dialog`) and delegates menu creation/settings (`edit-menu/`) to `Entries/RecordEditor`.
 *
 * @method array<string, mixed> translations()
 */
class ProcessNavigation extends ProcessReact implements Module
{
	/** @var array<string, mixed> */
	private array $drawerExtraI18nProps = [];
	/**
	 * ProcessWire `permissionMethod` callback allowing users with either `navigation` or `navigation-admin`.
	 *
	 * @param array<string, mixed> $data
	 */
	public static function checkAccess(array $data): bool
	{
		$user = $data['user'] ?? null;
		if (!$user instanceof User || !$user->id || $user->isGuest()) {
			return false;
		}

		return $user->isSuperuser()
			|| $user->hasPermission('navigation')
			|| $user->hasPermission('navigation-admin');
	}

	/**
	 * Share canonical `React` workspace context and `Entries` companion i18n catalogs across all Inertia responses.
	 *
	 * @return array<string, mixed>
	 */
	public function inertiaShared(): array
	{
		return array_merge(
			parent::inertiaShared(),
			Entries::requireInstance($this)->companionI18nProps()
		);
	}

	public function init(): void
	{
		parent::init();

		Navigation::instance($this);
		IconManager::registerAdminIcons(Navigation::ADMIN_ICONS);
		$isInertiaOrAjax = (bool) $this->wire()->config->ajax
			|| $this->inertia()->request->isInertia();
		if (!$isInertiaOrAjax) {
			try {
				$this->react()->icons()->ensureAdminCss();
			} catch (\Throwable) {
			}
		}
	}

	/**
	 * @return list<string>
	 */
	public function getModuleScriptAssets(bool $includeEntriesAssets = true): array
	{
		return $this->navigationService()->getModuleScriptAssets($includeEntriesAssets);
	}

	/**
	 * @return list<string>
	 */
	public function getModuleStyleAssets(bool $includeEntriesAssets = true): array
	{
		return $this->navigationService()->getModuleStyleAssets($includeEntriesAssets);
	}

	/**
	 * Return static UI translations for the Navigation React workspace.
	 *
	 * @return array<string, array<string, string>>
	 */
	public function ___translations(): array
	{
		return Inertia::withoutEntityEncoding(fn(): array => [
			'workspace' => [
				'title' => $this->_('Navigation'),
				'maxDepthBadge' => $this->_('Max depth {depth}'),
				'validationError' => $this->_('Validation Error'),
				'completed' => $this->_('Completed'),
				'emptyMenusTitle' => $this->_('No Navigation Menus'),
				'emptyMenusDescription' => $this->_('Create your first navigation menu to manage header, footer, or sidebar links.'),
				'dismiss' => $this->_('Dismiss'),
				'networkError' => $this->_('Unable to reach the server. Please check your connection and try again.'),
			],
			'sidebar' => [
				'menus' => $this->_('Menus'),
				'manage' => $this->_('Manage'),
			],
			'actions' => [
				'refresh' => $this->_('Refresh'),
				'import' => $this->_('Import'),
				'importJson' => $this->_('Import JSON'),
				'exportAll' => $this->_('Export All'),
				'newMenu' => $this->_('New Menu'),
				'createFirstMenu' => $this->_('Create First Menu'),
				'clearCache' => $this->_('Clear Cache'),
				'exportJson' => $this->_('Export JSON'),
				'menuSettings' => $this->_('Menu Settings'),
				'addItem' => $this->_('Add Item'),
				'actions' => $this->_('Actions'),
				'addLink' => $this->_('Add Link'),
				'addPageChildren' => $this->_('Add Page Children'),
				'addHeading' => $this->_('Add Heading'),
				'addDivider' => $this->_('Add Divider'),
				'addText' => $this->_('Add Text'),
			],
			'drawer' => [
				'addTitle' => $this->_('Add Item to {menu}'),
				'editTitle' => $this->_('Edit Navigation Item'),
				'subtitle' => $this->_('Menu: {title} ({handle})'),
			],
			'tree' => [
				'emptyTitle' => $this->_('No menu items yet'),
				'emptyDescription' => $this->_('Click Add Item above to add your first navigation item.'),
				'itemsCount' => $this->_('{count} item(s)'),
				'edit' => $this->_('Edit'),
				'addChildItem' => $this->_('Add Child Item'),
				'hideItem' => $this->_('Hide Item'),
				'showItem' => $this->_('Show Item'),
				'duplicate' => $this->_('Duplicate'),
				'delete' => $this->_('Delete'),
				'dragHint' => $this->_('Drag vertically to reorder, horizontally to nest, or press Space + Arrow keys'),
				'hidden' => $this->_('Hidden'),
				'locked' => $this->_('Locked'),
				'targetHidden' => $this->_('Target Unpublished'),
				'panelBadge' => $this->_('Panel: {handle}'),
				'moveOutTitle' => $this->_('Move out one level'),
				'moveOutAria' => $this->_('Move {title} out one level'),
				'indentTitle' => $this->_('Move under previous item'),
				'indentAria' => $this->_('Indent {title}'),
				'actionsForAria' => $this->_('Actions for {title}'),
				'levelSr' => $this->_('Level {level}: '),
				'typePage' => $this->_('Page'),
				'typeUrl' => $this->_('URL'),
				'typeEntry' => $this->_('Entry'),
				'typeChildren' => $this->_('Page Children'),
				'typeHeading' => $this->_('Heading'),
				'typeDivider' => $this->_('Divider'),
				'typeText' => $this->_('Text'),
			],
			'dialogs' => [
				'deleteItemTitle' => $this->_('Delete Navigation Item?'),
				'deleteItemNamedTitle' => $this->_('Delete "{title}"?'),
				'deleteItemDescription' => $this->_('This will permanently delete this navigation item and any child items nested under it.'),
				'deleteItemConfirm' => $this->_('Delete Item'),
				'importTitle' => $this->_('Import Navigation JSON'),
				'importSubtitle' => $this->_('Restore or migrate menu definitions and hierarchical node trees.'),
				'importStrategyLabel' => $this->_('Import Strategy'),
				'importStrategyUpsert' => $this->_('Upsert: Merge and update matching items without deleting existing ones'),
				'importStrategyReplace' => $this->_('Replace: Clear existing items in imported menus before importing'),
				'importStrategySkip' => $this->_('Skip: Import only new menus and items, keeping existing ones unchanged'),
				'importJsonLabel' => $this->_('Navigation Data (JSON)'),
				'importJsonDescription' => $this->_('Paste exported Navigation JSON or select a .json file from disk.'),
				'importJsonPlaceholder' => $this->_('{"version":1,"menus":[...]}'),
				'importConfirm' => $this->_('Import Navigation'),
				'importing' => $this->_('Importing…'),
				'importEmptyError' => $this->_('Please paste a JSON payload to import.'),
				'cancel' => $this->_('Cancel'),
				'discardChangesTitle' => $this->_('Discard unsaved changes?'),
				'discardChangesDescription' => $this->_('You have unsaved changes in this navigation item. Closing now will discard them.'),
				'discardChangesConfirm' => $this->_('Discard Changes'),
			],
			'editor' => [
				'loadJsonFile' => $this->_('Load JSON File'),
				'loadJsonDescription' => $this->_('Select an exported .json file to fill the import data automatically.'),
				'fileTooLarge' => $this->_('Selected JSON file exceeds the 10 MB maximum size limit.'),
				'fileReadError' => $this->_('Unable to read the selected JSON file. Please try again.'),
			],
		]);
	}

	/**
	 * Main dashboard route (`setup/navigation/`).
	 */
	public function ___execute(): string
	{
		return Inertia::withoutEntityEncoding(fn(): string => $this->handleExecute());
	}

	private function handleExecute(): string
	{
		$this->assertViewPermission();

		$nav = $this->navigationService();
		$entries = $nav->entries();
		$this->drawerExtraI18nProps = [];
		$input = $this->wire()->input;
		$rootUrl = $this->resolveAdminProcessRootUrl();
		$isDemo = (bool) $this->wire()->config->demo;

		$rawMenuGet = NavigationSelectorGuard::scalarInput($input->get('menu'));
		$rawMenuPost = NavigationSelectorGuard::scalarInput($input->post('menu'));
		$requestedMenu = MenuDefinition::normalizeHandle($rawMenuGet !== '' ? $rawMenuGet : $rawMenuPost);
		$menus = $nav->manageableMenus();
		$firstMenuHandle = $menus !== [] ? (string) array_key_first($menus) : '';
		$isWriteRequest = $input->requestMethod('POST') || $this->isAjaxUploadRequest($input);
		if ($requestedMenu !== '' && isset($menus[$requestedMenu])) {
			$activeMenu = $requestedMenu;
		} elseif ($isWriteRequest && $requestedMenu !== '') {
			$activeMenu = '';
		} else {
			$activeMenu = $firstMenuHandle;
		}
		$activeMenuDef = $activeMenu !== '' ? $nav->menu($activeMenu) : null;

		if ($this->isAjaxUploadRequest($input)) {
			if ($activeMenuDef === null || !$nav->canEditMenu($activeMenuDef)) {
				throw new WirePermissionException($this->_('You do not have permission to edit this navigation menu.'));
			}
			$this->validateCsrf();
			if ($isDemo) {
				return $this->emitDemoAjaxUploadError();
			}

			return $this->handleNodeAjaxUpload($nav, $activeMenuDef, $input);
		}

		$this->headline($this->_('Navigation'));
		$this->resetBreadcrumbsToNavRoot($rootUrl);
		if ($activeMenuDef !== null && $activeMenuDef->handle !== $firstMenuHandle) {
			$this->breadcrumb(
				$rootUrl . '?menu=' . rawurlencode($activeMenuDef->handle),
				$activeMenuDef->title
			);
		}

		$flashMessage = '';
		$flashError = '';
		$importError = '';
		$forceNoCache = false;
		$importDialogOpen = !$input->requestMethod('POST')
			&& !$isDemo
			&& $nav->canAdminister()
			&& NavigationSelectorGuard::scalarInput($input->get('import')) === '1';
		$nodeDrawer = null;

		$isModal = $this->isModalRequest($input);
		if ($input->requestMethod('POST')) {
			$action = trim(NavigationSelectorGuard::scalarInput($input->post('nav_action')));
			if ($action !== '') {
				$this->validateCsrf();
				$state = [
					'flashMessage' => '',
					'flashError' => '',
					'importError' => '',
					'importOpen' => false,
					'noCache' => false,
					'nodeDrawer' => null,
					'savedKeys' => [],
					'reloadMenus' => false,
				];
				$this->dispatchWorkspaceAction($action, $activeMenuDef, $rootUrl, $isDemo, $state, $isModal);
				$flashMessage = $state['flashMessage'];
				$flashError = $state['flashError'];
				$importError = $state['importError'];
				$forceNoCache = $state['noCache'];
				$nodeDrawer = $state['nodeDrawer'];
				if ($state['importOpen']) {
					$importDialogOpen = true;
				}
				if ($state['reloadMenus']) {
					$menus = $nav->manageableMenus();
					$firstMenuHandle = $menus !== [] ? (string) array_key_first($menus) : '';
					$activeMenu = ($requestedMenu !== '' && isset($menus[$requestedMenu])) ? $requestedMenu : $firstMenuHandle;
					$activeMenuDef = $activeMenu !== '' ? $nav->menu($activeMenu) : null;
				}
				if ($state['savedKeys'] !== []) {
					$react = $this->react();
					foreach (array_unique($state['savedKeys']) as $resourceKey) {
						$react->notifyResourceSaved($resourceKey);
					}
				}
			}
		}

		$isDemo = (bool) $this->wire()->config->demo;
		$canAdmin = !$isDemo && $nav->canAdminister();
		$canEdit = !$isDemo && $activeMenuDef !== null && $nav->canEditMenu($activeMenuDef);
		$resolvedTree = $activeMenuDef !== null
			? $nav->tree($activeMenuDef->handle, [
				'includeHiddenNodes' => true,
				'includeHiddenPages' => true,
				'noCache' => $forceNoCache,
			])
			: null;

		$nodes = ($activeMenuDef !== null && $resolvedTree !== null)
			? NavigationTreePresenter::serializeTreeBranch($resolvedTree->nodes(), $activeMenuDef, $canEdit)
			: [];

		$createNodeForm = null;
		if ($canEdit && $activeMenuDef !== null && $resolvedTree !== null) {
			$bpName = NavigationBlueprints::registerMenuNodeBlueprint($entries, $activeMenuDef);
			$blueprint = $entries->registry()->get($bpName);
			if ($blueprint instanceof Blueprint) {
				$newItem = $entries->create($bpName, [
					'menu_handle' => $activeMenuDef->handle,
					'node_type' => NodeType::Page->value,
				]);
				$formBuilder = new NodeEditorFormBuilder($nav);
				$this->wire($formBuilder);
				$createFormAction = self::appendModalQuery($rootUrl . '?menu=' . rawurlencode($activeMenuDef->handle), $isModal);
				$builtCreateForm = $formBuilder->buildForm($newItem, $blueprint, $activeMenuDef, true, '', [
					'includeDelete' => false,
					'actionUrl' => $createFormAction,
					'uploadBaseUrl' => $createFormAction,
					'tree' => $resolvedTree,
				]);
				$createIslandAssets = $entries->formPipeline()->collectIslandAssets($builtCreateForm);
				$config = $this->wire()->config;
				foreach ($this->react()->resolveInertiaScriptAssets($createIslandAssets['scriptAssets']) as $createJsUrl) {
					$config->scripts->add($createJsUrl);
				}
				foreach ($this->react()->resolveInertiaStyleAssets($createIslandAssets['styleAssets']) as $createCssUrl) {
					$config->styles->add($createCssUrl);
				}
				$createNodeForm = $formBuilder->serializeForm($builtCreateForm, $blueprint, $newItem, true);
			}
		}

		$menuTabs = NavigationTreePresenter::buildMenuTabs($nav, $rootUrl, $menus);
		if ($isModal) {
			foreach ($menuTabs as &$menuTab) {
				$menuTab['url'] = self::appendModalQuery($menuTab['url'], true);
			}
			unset($menuTab);
		}

		$treePresenceKey = ($canEdit && $activeMenuDef !== null)
			? ('navigation:tree:' . $activeMenuDef->handle)
			: '';
		$treePresenceToken = $treePresenceKey !== ''
			? $this->react()->issuePresenceToken($treePresenceKey, true)
			: '';

		$props = [
			'title' => $this->_('Navigation'),
			'isModal' => $isModal,
			'canAdmin' => $canAdmin,
			'canEdit' => $canEdit,
			'baseUrl' => $rootUrl,
			'menus' => $menuTabs,
			'activeMenu' => $activeMenuDef !== null ? [
				'handle' => $activeMenuDef->handle,
				'title' => $activeMenuDef->title,
				'description' => $activeMenuDef->description,
				'maxDepth' => $activeMenuDef->maxDepth,
				'presenceKey' => $treePresenceKey,
				'presenceToken' => $treePresenceToken,
				'actionUrl' => self::appendModalQuery($rootUrl . '?menu=' . rawurlencode($activeMenuDef->handle), $isModal),
				'editMenuUrl' => self::appendModalQuery($rootUrl . 'edit-menu/?handle=' . rawurlencode($activeMenuDef->handle), $isModal),
				'exportMenuUrl' => $rootUrl . 'export/?menu=' . rawurlencode($activeMenuDef->handle),
			] : null,
			'nodes' => $nodes,
			'createNodeForm' => $createNodeForm,
			'nodeDrawer' => $nodeDrawer,
			'flashMessage' => $flashMessage,
			'flashError' => $flashError,
			'importError' => $importError,
			'initialImportOpen' => $importDialogOpen,
			'urls' => [
				'newMenu' => self::appendModalQuery($rootUrl . 'edit-menu/', $isModal),
				'exportAll' => $rootUrl . 'export/',
			],
		];

		if ($this->drawerExtraI18nProps !== []) {
			$props = array_merge($this->drawerExtraI18nProps, $props);
		}

		return (string) $this->inertiaRender('Navigation/Workspace', $props);
	}

	/**
	 * Create or edit a navigation menu schema (`setup/navigation/edit-menu/?handle=...` or `?id=...`)
	 * using `Entries` `DualSourceRecordEditor` (`Entries/RecordEditor`).
	 */
	public function ___executeEditMenu(): string
	{
		return Inertia::withoutEntityEncoding(fn(): string => $this->handleEditMenu());
	}

	private function handleEditMenu(): string
	{
		$this->assertAdminPermission();

		$nav = $this->navigationService();
		$entries = $nav->entries();
		$input = $this->wire()->input;
		$sanitizer = $this->wire()->sanitizer;
		$rootUrl = $this->resolveAdminProcessRootUrl();

		$blueprint = $entries->registry()->get(NavigationBlueprints::TYPE_MENUS);
		if ($blueprint === null) {
			NavigationBlueprints::register($entries, true);
			$blueprint = $entries->registry()->get(NavigationBlueprints::TYPE_MENUS);
		}
		if (!$blueprint instanceof Blueprint) {
			throw new WireException($this->_('Navigation menu blueprint is not registered.'));
		}

		$requestedId = strtolower(trim(NavigationSelectorGuard::scalarInput($input->get('id'))));
		$requestedHandle = MenuDefinition::normalizeHandle(NavigationSelectorGuard::scalarInput($input->get('handle')));

		$item = null;
		$existingDef = null;

		if ($requestedId !== '') {
			if (!Uuid::isValid($requestedId)) {
				throw new WirePermissionException($this->_('Requested navigation menu was not found.'));
			}
			$foundById = $entries->get($requestedId);
			if (
				!$foundById instanceof EntryItem
				|| $foundById->isNull()
				|| $foundById->type !== NavigationBlueprints::TYPE_MENUS
				|| $foundById->kind !== 'collection'
				|| $foundById->depth !== 0
				|| $foundById->page_id !== 0
			) {
				throw new WirePermissionException($this->_('Requested navigation menu was not found.'));
			}
			$item = $foundById;
			$foundHandle = MenuDefinition::normalizeHandle((string) $foundById->getUnformatted('handle'));
			$existingDef = $foundHandle !== '' ? $nav->menu($foundHandle) : null;
		} elseif ($requestedHandle !== '') {
			$existingDef = $nav->menu($requestedHandle);
			$safeHandle = $sanitizer->selectorValue($requestedHandle);
			$foundByHandle = $safeHandle !== ''
				? $entries->findOne('type=' . NavigationBlueprints::TYPE_MENUS . ', include=all, handle=' . $safeHandle)
				: null;
			if ($foundByHandle instanceof EntryItem && !$foundByHandle->isNull()) {
				$item = $foundByHandle;
			} elseif ($existingDef !== null) {
				$item = $entries->create(NavigationBlueprints::TYPE_MENUS, $existingDef->toEntrySeedArray());
				$item->name = $existingDef->handle;
				$item->set('title', $existingDef->title);
			} else {
				throw new WirePermissionException($this->_('Requested navigation menu was not found.'));
			}
		} else {
			$item = $entries->create(NavigationBlueprints::TYPE_MENUS, [
				'max_depth' => 3,
				'cache_ttl' => 3600,
				'include_hidden_pages' => false,
				'icon' => 'menu-2',
			]);
		}

		$isDemo = (bool) $this->wire()->config->demo;
		if ($this->isAjaxUploadRequest($input) && $isDemo) {
			$this->validateCsrf();
			return $this->emitDemoAjaxUploadError();
		}

		$isPersisted = $item->id !== '' && $item->created > 0;
		$isNew = !$isPersisted && $existingDef === null;
		if ($isNew && $isDemo) {
			throw new WirePermissionException('Creating navigation menus is disabled in demo mode.');
		}
		$activeHandle = $existingDef->handle ?? '';

		$headline = $isNew
			? $this->_('Create Navigation Menu')
			: sprintf($this->_('Menu Settings: %s'), $existingDef ? $existingDef->title : (string) $item->get('title'));

		$this->headline($headline);
		$this->resetBreadcrumbsToNavRoot($rootUrl);
		if ($existingDef !== null) {
			$this->breadcrumb($rootUrl . '?menu=' . rawurlencode($existingDef->handle), $existingDef->title);
		}

		$menus = $nav->manageableMenus();
		$menuCounts = $nav->countNodesByMenus($menus);

		$menuExtraInfo = [];
		$activeMenuNodeCount = null;
		if ($existingDef !== null) {
			$activeMenuNodeCount = $menuCounts[$existingDef->handle] ?? $nav->countNodes($existingDef->handle);
			$menuExtraInfo[] = [
				'label' => $this->_('Handle'),
				'value' => $existingDef->handle,
				'mono' => true,
			];
			$menuExtraInfo[] = [
				'label' => $this->_('Items'),
				'value' => (string) $activeMenuNodeCount,
				'mono' => true,
			];
			$menuExtraInfo[] = [
				'label' => $this->_('Source'),
				'value' => $existingDef->isFileBacked() ? 'YAML' : 'DB',
				'mono' => true,
			];
		}

		$menuDeletable = $isPersisted && ($existingDef === null || !$existingDef->isFileBacked());
		$revisionsEnabled = $isPersisted && $blueprint->revisions > 0;

		$sharedWorkspace = [
			'sections' => NavigationTreePresenter::buildAppShellNavSections(
				$nav,
				$rootUrl,
				$menus,
				$activeHandle !== '' ? $activeHandle : 'edit-menu',
				!$isDemo,
				$menuCounts
			),
			'navItems' => NavigationTreePresenter::buildAppShellNavItems(
				$nav,
				$rootUrl,
				$menus,
				$activeHandle !== '' ? $activeHandle : 'edit-menu',
				!$isDemo,
				$menuCounts
			),
			'activeNav' => $activeHandle !== '' ? ('menu:' . $activeHandle) : 'edit-menu',
		];

		$isModal = $this->isModalRequest($input);
		$editBaseUrl = $rootUrl . 'edit-menu/';
		$entryCreateUrl = self::appendModalQuery(
			$existingDef !== null
				? ($editBaseUrl . '?handle=' . rawurlencode($existingDef->handle))
				: $editBaseUrl,
			$isModal
		);
		$backHref = self::appendModalQuery(
			$existingDef !== null
				? ($rootUrl . '?menu=' . rawurlencode($existingDef->handle))
				: $rootUrl,
			$isModal
		);

		$spec = new DualSourceEditorSpec(
			source: new RecordSourceConfig(
				mode: 'entry',
				entryBlueprint: NavigationBlueprints::TYPE_MENUS,
			),
			recordId: $isPersisted ? $item->id : '',
			isCreate: !$isPersisted,
			baseUrl: $entryCreateUrl,
			returnUrl: $backHref,
			entryEditUrlPattern: self::appendModalQuery($editBaseUrl . '?id={id}', $isModal),
			entryCreateUrl: self::appendModalQuery($editBaseUrl, $isModal),
			workspace: $sharedWorkspace,
			header: [
				'title' => $headline,
				'subtitle' => $existingDef?->isFileBacked()
					? $this->_('Defined in site/navigation/ YAML file — saving creates a database override.')
					: $this->_('Configure menu depth, cache duration, hidden page visibility, and edit permission.'),
				'badgeLabel' => $existingDef !== null ? $existingDef->handle : $this->_('New Menu'),
				'icon' => $existingDef?->icon ?: 'menu-2',
				'backHref' => $backHref,
				'backLabel' => $this->_('Back to Tree'),
			],
			editorOptions: array_filter([
				'formId' => 'ProcessNavigationMenuForm',
				'action' => ($existingDef !== null && !$isPersisted) ? $entryCreateUrl : null,
				'uploadBaseUrl' => ($existingDef !== null && !$isPersisted) ? $entryCreateUrl : null,
				'submitName' => 'submit_save_menu',
				'submitLabel' => $this->_('Save Menu'),
				'submitClass' => 'ui-priority-primary pw-head-button',
				'canEdit' => !$isDemo,
				'canView' => true,
				'validateCsrf' => (bool) $this->wire()->config->protectCSRF,
				'dirtyGuard' => !$isDemo,
				'surface' => 'card',
				'editorTabs' => [
					'isNew' => !$isPersisted,
					'isSingle' => false,
					'sluggable' => false,
					'settings' => true,
					'revisions' => $revisionsEnabled,
					'deletable' => $menuDeletable && !$isDemo,
					'canEdit' => !$isDemo,
					'canDelete' => !$isDemo && $menuDeletable,
					'canPublish' => !$isDemo,
					'showReferences' => false,
					'contentTitle' => $this->_('Menu Configuration'),
					'extraInfo' => $menuExtraInfo,
				],
			], static fn(mixed $v): bool => $v !== null),
			persistence: [
				'load' => static fn(): EntryItem => $item,
				'beforeSave' => function (EntryItem $targetItem) use ($nav, $existingDef): void {
					if ((bool) $this->wire()->config->demo) {
						throw new WireException($this->_('State-changing actions are disabled in demo mode.'));
					}
					if ($targetItem->hasStatus(EntryItem::STATUS_TRASH)) {
						throw new WireException($this->_('Navigation menus cannot be moved to Trash. Use Delete in the Danger Zone instead.'));
					}
					$rawPermission = $targetItem->get('permission');
					$rawPermissionStr = is_scalar($rawPermission) ? trim((string) $rawPermission) : '';
					if ($rawPermissionStr !== '' && NavigationSelectorGuard::sanitizePermissionName($rawPermissionStr) === '') {
						throw new WireException($this->_('Menu permission must be a valid non-numeric ProcessWire permission name.'));
					}
					$normalizedHandle = MenuDefinition::normalizeHandle(
						(string) ($targetItem->get('handle') ?: $targetItem->get('title'))
					);
					if ($normalizedHandle === '') {
						throw new WireException($this->_('Menu handle is required.'));
					}
					if ($existingDef !== null && $existingDef->isFileBacked() && $normalizedHandle !== $existingDef->handle) {
						throw new WireException($this->_('File-backed menu handles cannot be renamed here.'));
					}
					$existingTarget = $nav->menu($normalizedHandle);
					if ($existingTarget !== null && ($existingDef === null || $existingTarget->handle !== $existingDef->handle)) {
						throw new WireException($this->_('A navigation menu with this handle already exists.'));
					}
					$targetItem->name = $normalizedHandle;
					$targetItem->set('handle', $normalizedHandle);
				},
				'save' => function (EntryItem $targetItem) use ($nav, $existingDef): bool {
					$def = MenuDefinition::fromEntryItem($targetItem, $existingDef);
					if ($def === null) {
						throw new WireException($this->_('Menu handle is required.'));
					}
					try {
						$saved = $nav->saveMenu($def, [
							'status' => $targetItem->status,
							'revisionNote' => $targetItem->getRevisionNote(),
							'expectedModified' => $targetItem->getExpectedModified(),
						]);
					} catch (\Throwable $e) {
						if (NavigationSelectorGuard::isInternalException($e)) {
							throw new WireException(
								$this->formatActionError($e, 'saveMenu', $this->_('Failed to save navigation menu. Please try again.')),
								0,
								$e
							);
						}
						throw $e;
					}
					$targetItem->id = $saved->id;
					$targetItem->name = $saved->name;
					$targetItem->created = $saved->created;
					$targetItem->modified = $saved->modified;

					return true;
				},
				'afterSave' => function (EntryItem $targetItem) use ($existingDef): void {
					$savedHandle = MenuDefinition::normalizeHandle((string) $targetItem->get('handle'));
					$react = $this->react();
					if ($existingDef !== null && $savedHandle !== '' && $existingDef->handle !== $savedHandle) {
						$react->notifyResourceSaved('navigation:menu:' . $existingDef->handle);
						$react->notifyResourceSaved('navigation:tree:' . $existingDef->handle);
					}
					if ($savedHandle !== '') {
						$react->notifyResourceSaved('navigation:menu:' . $savedHandle);
						$react->notifyResourceSaved('navigation:tree:' . $savedHandle);
					}
				},
				'delete' => function (EntryItem $targetItem) use ($nav, $existingDef): bool {
					if ((bool) $this->wire()->config->demo) {
						throw new WireException($this->_('State-changing actions are disabled in demo mode.'));
					}
					$deleteHandle = MenuDefinition::normalizeHandle(
						(string) ($targetItem->get('handle') ?: $existingDef?->handle ?: '')
					);
					if ($deleteHandle === '') {
						return false;
					}
					try {
						$deleted = $nav->deleteMenu($deleteHandle, true);
					} catch (\Throwable $e) {
						if (NavigationSelectorGuard::isInternalException($e)) {
							throw new WireException(
								$this->formatActionError($e, 'deleteMenu', $this->_('Failed to delete navigation menu. Please try again.')),
								0,
								$e
							);
						}
						throw $e;
					}
					if ($deleted) {
						$react = $this->react();
						$react->notifyResourceSaved('navigation:menu:' . $deleteHandle);
						$react->notifyResourceSaved('navigation:tree:' . $deleteHandle);
					}

					return $deleted;
				},
				'afterMutate' => function (EntryFormSubmission $sub) use ($nav, $activeHandle): void {
					if ($sub->action !== 'restored' && $sub->action !== 'unlocked') {
						return;
					}
					$h = MenuDefinition::normalizeHandle((string) ($sub->item->get('handle') ?: $activeHandle));
					$nav->clearCache($h !== '' ? $h : null);
					if ($h !== '') {
						$react = $this->react();
						$react->notifyResourceSaved('navigation:menu:' . $h);
						$react->notifyResourceSaved('navigation:tree:' . $h);
					}
				},
			],
		);

		if ($isDemo && $input->requestMethod('POST')) {
			$this->validateCsrf();
			$this->error($this->_('State-changing actions are disabled in demo mode.'));
			$getInput = $this->wire(new WireInput());
			$getInput->get->setArray($input->get->getArray());
			$getInput->post->removeAll();
			$prevRequestMethod = $_SERVER['REQUEST_METHOD'] ?? null;
			$_SERVER['REQUEST_METHOD'] = 'GET';
			try {
				return $this->renderMenuRecordEditor($spec, $entries, $getInput, $isModal);
			} finally {
				if ($prevRequestMethod === null) {
					unset($_SERVER['REQUEST_METHOD']);
				} else {
					$_SERVER['REQUEST_METHOD'] = $prevRequestMethod;
				}
			}
		}

		return $this->renderMenuRecordEditor($spec, $entries, $input, $isModal);
	}

	/**
	 * Render `Entries/RecordEditor` for menu settings, stripping full `AppShell` workspace chrome
	 * (`inlineSingle: true`, `modal: true`, no `workspace` prop) when `$isModal` (`?modal=1`) is active.
	 */
	private function renderMenuRecordEditor(DualSourceEditorSpec $spec, Entries $entries, WireInput $input, bool $isModal): string
	{
		if (!$isModal) {
			return $entries->recordEditor()->render($spec, $this, $input);
		}

		$result = $entries->recordEditor()->handle($spec, $input);

		if ($result->isUpload()) {
			if (PHP_SAPI !== 'cli' && !headers_sent()) {
				header('Content-Type: ' . (string) ($result->ajaxPayload['contentType'] ?? 'application/json; charset=utf-8'));
				header('X-Content-Type-Options: nosniff');
				header('Cache-Control: private, no-store');
			}

			return (string) ($result->ajaxPayload['json'] ?? '[]');
		}

		if ($result->isRedirect()) {
			if ($result->message !== '') {
				$this->message($result->message);
			}
			if ($result->error !== '') {
				$this->warning($result->error);
			}
			$this->wire()->session->redirect(self::appendModalQuery($result->redirectUrl, true));

			return '';
		}

		if ($result->error !== '') {
			$this->error($result->error);
		} elseif ($result->message !== '') {
			$this->message($result->message);
		}

		$props = array_merge($entries->companionI18nProps(), $result->inertiaProps ?? []);
		$props['inlineSingle'] = true;
		$props['modal'] = true;
		unset($props['workspace']);

		$config = $this->wire()->config;
		$react = $this->react();
		$styles = $entries->getEditorStyleAssets();
		$extraStyles = isset($props['styleAssets']) && is_array($props['styleAssets'])
			? $props['styleAssets']
			: [];
		foreach ($extraStyles as $extraStyle) {
			if (is_string($extraStyle)) {
				$cleanStyle = trim($extraStyle);
				if ($cleanStyle !== '' && !in_array($cleanStyle, $styles, true)) {
					$styles[] = $cleanStyle;
				}
			}
		}
		foreach ($react->resolveInertiaStyleAssets($styles) as $cssUrl) {
			$config->styles->add($cssUrl);
		}
		$scripts = $entries->getEditorScriptAssets();
		$extraScripts = isset($props['scriptAssets']) && is_array($props['scriptAssets'])
			? $props['scriptAssets']
			: [];
		foreach ($extraScripts as $extra) {
			if (is_string($extra)) {
				$cleanExtra = trim($extra);
				if ($cleanExtra !== '' && !in_array($cleanExtra, $scripts, true)) {
					$scripts[] = $cleanExtra;
				}
			}
		}
		foreach ($react->resolveInertiaScriptAssets($scripts) as $jsUrl) {
			$config->scripts->add($jsUrl);
		}

		return (string) $this->inertiaRender('Entries/RecordEditor', $props);
	}

	private function isModalRequest(WireInput $input): bool
	{
		return NavigationSelectorGuard::scalarInput($input->get('modal')) === '1'
			|| NavigationSelectorGuard::scalarInput($input->post('_rw_modal')) === '1';
	}

	private static function appendModalQuery(string $url, bool $isModal): string
	{
		if (!$isModal || $url === '' || preg_match('/(?:^|[?&])modal=1(?:&|$)/', $url) === 1) {
			return $url;
		}

		return $url . (str_contains($url, '?') ? '&' : '?') . 'modal=1';
	}

	/**
	 * Export one or all menus as a downloadable JSON file (`setup/navigation/export/?menu=...`).
	 */
	public function ___executeExport(): string
	{
		$this->assertAdminPermission();
		if ((bool) $this->wire()->config->demo) {
			throw new WirePermissionException('Export operations are disabled in demo mode.');
		}
		$nav = $this->navigationService();
		$menuHandle = MenuDefinition::normalizeHandle(NavigationSelectorGuard::scalarInput($this->wire()->input->get('menu')));

		$json = $nav->exportJson($menuHandle !== '' ? $menuHandle : null);
		$filename = $menuHandle !== ''
			? "navigation-{$menuHandle}.json"
			: 'navigation-all.json';

		if (PHP_SAPI !== 'cli' && !headers_sent()) {
			header('Content-Type: application/json; charset=utf-8');
			header('X-Content-Type-Options: nosniff');
			header('Cache-Control: private, no-store');
			header('Content-Disposition: attachment; filename="' . $filename . '"');
			echo $json;
			exit(0);
		}

		return $json;
	}

	/**
	 * Admin dropdown navigation JSON (`Setup > Navigation > [Menus...]`).
	 *
	 * @param array<string, mixed> $options
	 * @return string|array<string, mixed>
	 */
	public function ___executeNavJSON(array $options = []): string|array
	{
		return Inertia::withoutEntityEncoding(function () use ($options): string|array {
			$this->assertViewPermission();
			$nav = $this->navigationService();
			$menus = $nav->manageableMenus();
			$counts = $nav->countNodesByMenus($menus);
			$items = [];
			foreach ($menus as $menu) {
				$items[] = [
					'url' => '?menu=' . rawurlencode($menu->handle),
					'label' => $menu->title,
					'badge' => (string) ($counts[$menu->handle] ?? 0),
					'icon' => $menu->icon ?: 'menu-2',
					'fallbackIcon' => 'menu-2',
					'dynamicIcon' => true,
				];
			}

			if ($items === []) {
				$items[] = [
					'url' => '',
					'label' => $this->_('Overview'),
					'icon' => 'layout-dashboard',
				];
			}

			$canAdmin = $nav->canAdminister() && !(bool) $this->wire()->config->demo;
			if ($canAdmin) {
				$items[] = [
					'url' => '?import=1',
					'label' => $this->_('Import'),
					'icon' => 'upload',
					'separator' => true,
				];
			}

			$navOptions = $options;
			if ($canAdmin) {
				$navOptions['add'] = 'edit-menu/';
				$navOptions['addLabel'] = $this->_('New Menu');
				$navOptions['addIcon'] = 'circle-plus';
			} else {
				$navOptions['add'] = null;
			}

			return $this->buildAdminNavJSON($items, $navOptions);
		});
	}

	/**
	 * Execute a validated POST action inside the Navigation workspace.
	 *
	 * @param array{
	 *   flashMessage: string,
	 *   flashError: string,
	 *   importError: string,
	 *   importOpen: bool,
	 *   noCache: bool,
	 *   nodeDrawer: ?array<string, mixed>,
	 *   savedKeys: list<string>,
	 *   reloadMenus: bool
	 * } $state
	 */
	private function dispatchWorkspaceAction(
		string $action,
		?MenuDefinition $activeMenuDef,
		string $rootUrl,
		bool $isDemo,
		array &$state,
		bool $isModal = false,
	): void {
		$nav = $this->navigationService();
		$entries = $nav->entries();
		$input = $this->wire()->input;

		if ($action === 'importJson') {
			$this->assertAdminPermission();
			if ($isDemo) {
				$demoMsg = $this->_('State-changing actions are disabled in demo mode.');
				$state['importError'] = $demoMsg;
				$state['flashError'] = $demoMsg;
				$state['importOpen'] = true;
				return;
			}

			$rawJson = trim(NavigationSelectorGuard::scalarInput($input->post('import_json')));
			$mode = strtolower(trim(NavigationSelectorGuard::scalarInput($input->post('import_mode')))) ?: 'upsert';
			if ($rawJson === '') {
				$state['importError'] = $this->_('Please paste a JSON payload to import.');
				$state['importOpen'] = true;
				return;
			}
			if (strlen($rawJson) > NavigationPorter::MAX_IMPORT_BYTES) {
				$state['importError'] = $this->_('Import JSON payload exceeds the 10 MB maximum size limit.');
				$state['importOpen'] = true;
				return;
			}

			try {
				$stats = $nav->import($rawJson, $mode);
				$state['flashMessage'] = sprintf(
					$this->_('Imported %d menu(s), %d node(s) (%d skipped).'),
					$stats['menus'],
					$stats['nodes'],
					$stats['skipped']
				);
				$state['noCache'] = true;
				$state['reloadMenus'] = true;
				$state['savedKeys'][] = 'navigation:menus';
				if ($activeMenuDef !== null) {
					$state['savedKeys'][] = 'navigation:tree:' . $activeMenuDef->handle;
				}
			} catch (\Throwable $e) {
				$state['importError'] = $this->formatActionError($e, 'importJson', $this->_('Failed to import navigation JSON. Please try again.'));
				$state['importOpen'] = true;
			}

			return;
		}

		if ($action === 'closeNodeDrawer') {
			return;
		}

		if ($action === 'queryRefresh') {
			if ($activeMenuDef === null) {
				$state['flashError'] = $this->_('No active navigation menu selected.');
				return;
			}
			$state['noCache'] = true;
			$state['flashMessage'] = $this->_('Navigation tree refreshed.');
			return;
		}

		if ($activeMenuDef === null || !$nav->canEditMenu($activeMenuDef)) {
			$state['flashError'] = $this->_('You do not have permission to edit this navigation menu.');
			return;
		}

		if ($action === 'openCreateNode' || str_starts_with($action, 'openCreateNode:')) {
			if ($isDemo) {
				$state['flashError'] = $this->_('State-changing actions are disabled in demo mode.');
				return;
			}
			$rawParentSuffix = str_contains($action, ':') ? substr($action, strlen('openCreateNode:')) : '';
			$parentId = strtolower(trim($rawParentSuffix !== '' ? $rawParentSuffix : NavigationSelectorGuard::scalarInput($input->post('nav_parent_id'))));
			$mode = strtolower(trim(NavigationSelectorGuard::scalarInput($input->post('nav_drawer_mode'))));
			$state['nodeDrawer'] = $this->buildCreateDrawerState($activeMenuDef, $rootUrl, $mode, $parentId, $isModal);
			return;
		}

		if (str_starts_with($action, 'openEditNode:')) {
			$nodeId = strtolower(trim(substr($action, strlen('openEditNode:'))));
			$item = $this->resolveOwnedMenuNode($entries, $activeMenuDef, $nodeId);
			if ($item === null) {
				$state['flashError'] = $this->_('Target navigation item was not found in this menu.');
				return;
			}
			$state['noCache'] = true;
			$state['nodeDrawer'] = $this->buildEditDrawerState($activeMenuDef, $item, $rootUrl, $isModal);
			return;
		}

		if ($isDemo) {
			$state['flashError'] = $this->_('State-changing actions are disabled in demo mode.');
			return;
		}

		if ($action === 'clearMenuCache') {
			$nav->clearCache($activeMenuDef->handle);
			$state['noCache'] = true;
			$state['flashMessage'] = sprintf($this->_('Cleared cache for "%s".'), $activeMenuDef->title);
			return;
		}

		if ($action === 'saveDrawerNode') {
			$this->handleSaveDrawerNodeAction($activeMenuDef, $rootUrl, $state, $isModal);
			return;
		}

		if ($action === 'reorderTree') {
			$rawOrderJson = NavigationSelectorGuard::scalarInput($input->post('nav_tree_order_json'));
			if ($rawOrderJson === '' || strlen($rawOrderJson) > NavigationPorter::MAX_IMPORT_BYTES) {
				$state['flashError'] = $this->_('Invalid tree reorder payload.');
				return;
			}
			try {
				$decoded = json_decode($rawOrderJson, true, 16, JSON_THROW_ON_ERROR);
			} catch (\JsonException) {
				$state['flashError'] = $this->_('Invalid tree reorder payload.');
				return;
			}
			if (!is_array($decoded) || $decoded === []) {
				$state['flashError'] = $this->_('Invalid tree reorder payload.');
				return;
			}
			try {
				$nav->reorderTree($activeMenuDef->handle, $decoded);
				$state['noCache'] = true;
				$state['flashMessage'] = $this->_('Navigation tree order updated.');
				$state['savedKeys'][] = 'navigation:tree:' . $activeMenuDef->handle;
			} catch (\Throwable $e) {
				$state['flashError'] = $this->formatActionError($e, 'reorderTree', $this->_('Failed to reorder navigation items. Please try again.'));
			}
			return;
		}

		if (str_starts_with($action, 'indent:')) {
			$item = $this->resolveOwnedMenuNode($entries, $activeMenuDef, substr($action, strlen('indent:')));
			if ($item === null) {
				$state['flashError'] = $this->_('Target navigation item was not found in this menu.');
				return;
			}
			try {
				if ($nav->indentNode($item->id)) {
					$state['noCache'] = true;
					$state['flashMessage'] = $this->_('Navigation item indented.');
					$state['savedKeys'][] = 'navigation:tree:' . $activeMenuDef->handle;
				} else {
					$state['flashError'] = $this->_('This item cannot be indented further.');
				}
			} catch (\Throwable $e) {
				$state['flashError'] = $this->formatActionError($e, 'indent', $this->_('Failed to indent navigation item. Please try again.'));
			}
			return;
		}

		if (str_starts_with($action, 'outdent:')) {
			$item = $this->resolveOwnedMenuNode($entries, $activeMenuDef, substr($action, strlen('outdent:')));
			if ($item === null) {
				$state['flashError'] = $this->_('Target navigation item was not found in this menu.');
				return;
			}
			try {
				if ($nav->outdentNode($item->id)) {
					$state['noCache'] = true;
					$state['flashMessage'] = $this->_('Navigation item moved out one level.');
					$state['savedKeys'][] = 'navigation:tree:' . $activeMenuDef->handle;
				} else {
					$state['flashError'] = $this->_('This item is already at root level.');
				}
			} catch (\Throwable $e) {
				$state['flashError'] = $this->formatActionError($e, 'outdent', $this->_('Failed to move navigation item out one level. Please try again.'));
			}
			return;
		}

		if (str_starts_with($action, 'moveUp:') || str_starts_with($action, 'moveDown:')) {
			$isUp = str_starts_with($action, 'moveUp:');
			$nodeId = substr($action, $isUp ? strlen('moveUp:') : strlen('moveDown:'));
			$item = $this->resolveOwnedMenuNode($entries, $activeMenuDef, $nodeId);
			if ($item === null) {
				$state['flashError'] = $this->_('Target navigation item was not found in this menu.');
				return;
			}
			try {
				if ($nav->moveNodeSibling($item->id, $isUp ? -1 : 1)) {
					$state['noCache'] = true;
					$state['flashMessage'] = $this->_('Navigation item moved.');
					$state['savedKeys'][] = 'navigation:tree:' . $activeMenuDef->handle;
				}
			} catch (\Throwable $e) {
				$state['flashError'] = $this->formatActionError($e, $isUp ? 'moveUp' : 'moveDown', $this->_('Failed to move navigation item. Please try again.'));
			}
			return;
		}

		if (str_starts_with($action, 'toggleNode:')) {
			$item = $this->resolveOwnedMenuNode($entries, $activeMenuDef, substr($action, strlen('toggleNode:')));
			if ($item === null) {
				$state['flashError'] = $this->_('Target navigation item was not found in this menu.');
				return;
			}
			if ($item->hasStatus(EntryItem::STATUS_LOCKED)) {
				$state['flashError'] = $this->_('Locked navigation items cannot be modified.');
				return;
			}
			$item->status = $item->isUnpublished()
				? EntryItem::STATUS_PUBLISHED
				: (EntryItem::STATUS_PUBLISHED | EntryItem::STATUS_UNPUBLISHED);
			try {
				$saved = $nav->saveNode($item);
			} catch (\Throwable $e) {
				$state['flashError'] = $this->formatActionError($e, 'toggleNode', $this->_('Failed to update navigation item visibility.'));
				return;
			}
			if (!$saved) {
				$state['flashError'] = $this->_('Failed to update navigation item visibility.');
				return;
			}
			$state['noCache'] = true;
			$state['flashMessage'] = $item->isUnpublished()
				? $this->_('Navigation item hidden from frontend menus.')
				: $this->_('Navigation item published.');
			$state['savedKeys'][] = 'navigation:tree:' . $activeMenuDef->handle;
			$state['savedKeys'][] = 'entry:' . $item->type . ':' . $item->id;
			return;
		}

		if (str_starts_with($action, 'duplicateNode:')) {
			$item = $this->resolveOwnedMenuNode($entries, $activeMenuDef, substr($action, strlen('duplicateNode:')));
			if ($item === null) {
				$state['flashError'] = $this->_('Target navigation item was not found in this menu.');
				return;
			}
			try {
				$copy = $nav->duplicateNode($item->id);
				if ($copy instanceof EntryItem) {
					$state['noCache'] = true;
					$state['flashMessage'] = sprintf($this->_('Duplicated navigation item "%s".'), (string) $copy->get('title'));
					$state['savedKeys'][] = 'navigation:tree:' . $activeMenuDef->handle;
				}
			} catch (\Throwable $e) {
				$state['flashError'] = $this->formatActionError($e, 'duplicateNode', $this->_('Failed to duplicate navigation item. Please try again.'));
			}
			return;
		}

		if (str_starts_with($action, 'deleteNode:')) {
			$item = $this->resolveOwnedMenuNode($entries, $activeMenuDef, substr($action, strlen('deleteNode:')));
			if ($item === null) {
				$state['flashError'] = $this->_('Target navigation item was not found in this menu.');
				return;
			}
			try {
				$deleted = $nav->deleteNode($item->id, true);
				if ($deleted > 0) {
					$state['noCache'] = true;
					$state['flashMessage'] = sprintf($this->_('Deleted %d navigation item(s).'), $deleted);
					$state['savedKeys'][] = 'navigation:tree:' . $activeMenuDef->handle;
				}
			} catch (\Throwable $e) {
				$state['flashError'] = $this->formatActionError($e, 'deleteNode', $this->_('Failed to delete navigation item. Please try again.'));
			}
		}
	}

	/**
	 * @param array{
	 *   flashMessage: string,
	 *   flashError: string,
	 *   importError: string,
	 *   importOpen: bool,
	 *   noCache: bool,
	 *   nodeDrawer: ?array<string, mixed>,
	 *   savedKeys: list<string>,
	 *   reloadMenus: bool
	 * } $state
	 */
	private function handleSaveDrawerNodeAction(MenuDefinition $menu, string $rootUrl, array &$state, bool $isModal = false): void
	{
		$nav = $this->navigationService();
		$entries = $nav->entries();
		$input = $this->wire()->input;

		$bpName = NavigationBlueprints::registerMenuNodeBlueprint($entries, $menu);
		$blueprint = $entries->registry()->get($bpName);
		if (!$blueprint instanceof Blueprint) {
			$state['flashError'] = $this->_('Navigation node blueprint is not registered.');
			return;
		}

		$rawNodeId = strtolower(trim(NavigationSelectorGuard::scalarInput($input->post('nav_node_id'))));
		$isNew = $rawNodeId === '';
		if (!$isNew) {
			$item = $this->resolveOwnedMenuNode($entries, $menu, $rawNodeId);
			if ($item === null) {
				$state['flashError'] = $this->_('Target navigation item was not found in this menu.');
				return;
			}
		} else {
			$submittedDraftId = NavigationSelectorGuard::scalarInput($input->post('_entries_draft_id'));
			$item = $entries->formPipeline()->resolveDraftNewItem($blueprint->name, $submittedDraftId);
			$item->set('menu_handle', $menu->handle);
			if (trim((string) $item->getUnformatted('node_type')) === '') {
				$item->set('node_type', NodeType::Page->value);
			}
		}

		$formBuilder = new NodeEditorFormBuilder($nav);
		$this->wire($formBuilder);
		$actionUrl = self::appendModalQuery($rootUrl . '?menu=' . rawurlencode($menu->handle), $isModal);
		$form = $formBuilder->buildForm($item, $blueprint, $menu, $isNew, '', [
			'actionUrl' => $actionUrl,
			'uploadBaseUrl' => $actionUrl,
		]);

		$result = $formBuilder->processSubmission($item, $blueprint, $form, $menu, $input->post, $isNew, [
			'afterAction' => NavigationSelectorGuard::scalarInput($input->post('_action_value')),
		]);

		if ($result['action'] === 'saved') {
			$state['noCache'] = true;
			$state['flashMessage'] = $result['message'];
			$state['nodeDrawer'] = null;
			$state['savedKeys'][] = 'navigation:tree:' . $menu->handle;
			$state['savedKeys'][] = 'entry:' . $blueprint->name . ':' . $item->id;
			return;
		}

		if ($result['action'] === 'deleted') {
			$state['noCache'] = true;
			$state['flashMessage'] = $result['message'];
			$state['nodeDrawer'] = null;
			$state['savedKeys'][] = 'navigation:tree:' . $menu->handle;
			return;
		}

		if ($result['action'] === 'unlocked') {
			$state['noCache'] = true;
			$state['flashMessage'] = $result['message'];
			$state['nodeDrawer'] = $this->buildEditDrawerState($menu, $item, $rootUrl, $isModal);
			$state['savedKeys'][] = 'navigation:tree:' . $menu->handle;
			$state['savedKeys'][] = 'entry:' . $blueprint->name . ':' . $item->id;
			return;
		}

		$state['flashError'] = $result['errors']['_form'] ?? $this->_('Please fix the highlighted errors before saving.');
		$newParentId = trim((string) ($item->get('parent_node_id') ?? ''));
		$rebuiltForm = $formBuilder->buildForm($item, $blueprint, $menu, $isNew, $newParentId, [
			'actionUrl' => $actionUrl,
			'uploadBaseUrl' => $actionUrl,
		]);
		$state['nodeDrawer'] = [
			'open' => true,
			'isNew' => $isNew,
			'nodeId' => $isNew ? '' : $item->id,
			'title' => $isNew
				? sprintf($this->_('Add Item to %s'), $menu->title)
				: $this->_('Edit Navigation Item'),
			'subtitle' => sprintf($this->_('Menu: %s (%s)'), $menu->title, $menu->handle),
			'form' => $formBuilder->serializeForm($rebuiltForm, $blueprint, $item, $isNew, $result['errors']),
		];
	}

	/**
	 * @return array<string, mixed>
	 */
	private function buildCreateDrawerState(MenuDefinition $menu, string $rootUrl, string $mode, string $parentId, bool $isModal = false): array
	{
		$nav = $this->navigationService();
		$entries = $nav->entries();
		$bpName = NavigationBlueprints::registerMenuNodeBlueprint($entries, $menu);
		$blueprint = $entries->registry()->get($bpName);
		if (!$blueprint instanceof Blueprint) {
			return ['open' => false];
		}

		$seed = ['menu_handle' => $menu->handle];
		if (in_array($mode, PassiveKind::values(), true)) {
			$seed['node_type'] = NodeType::Passive->value;
			$seed['passive_kind'] = $mode;
		} elseif ($mode === NodeType::Children->value) {
			$seed['node_type'] = NodeType::Children->value;
		} else {
			$seed['node_type'] = NodeType::Page->value;
		}

		$validParentId = '';
		if ($parentId !== '' && $this->resolveOwnedMenuNode($entries, $menu, $parentId) !== null) {
			$validParentId = $parentId;
			$seed['parent_node_id'] = $validParentId;
		}

		$item = $entries->create($bpName, $seed);
		$formBuilder = new NodeEditorFormBuilder($nav);
		$this->wire($formBuilder);
		$actionUrl = self::appendModalQuery($rootUrl . '?menu=' . rawurlencode($menu->handle), $isModal);
		$form = $formBuilder->buildForm($item, $blueprint, $menu, true, $validParentId, [
			'includeDelete' => false,
			'actionUrl' => $actionUrl,
			'uploadBaseUrl' => $actionUrl,
		]);
		$islandAssets = $entries->formPipeline()->collectIslandAssets($form);
		$config = $this->wire()->config;
		foreach ($this->react()->resolveInertiaScriptAssets($islandAssets['scriptAssets']) as $extJsUrl) {
			$config->scripts->add($extJsUrl);
		}
		foreach ($this->react()->resolveInertiaStyleAssets($islandAssets['styleAssets']) as $extCssUrl) {
			$config->styles->add($extCssUrl);
		}

		return [
			'open' => true,
			'isNew' => true,
			'nodeId' => '',
			'title' => sprintf($this->_('Add Item to %s'), $menu->title),
			'subtitle' => sprintf($this->_('Menu: %s (%s)'), $menu->title, $menu->handle),
			'form' => $formBuilder->serializeForm($form, $blueprint, $item, true),
			'scriptAssets' => $islandAssets['scriptAssets'],
			'styleAssets' => $islandAssets['styleAssets'],
		];
	}

	/**
	 * @return array<string, mixed>
	 */
	private function buildEditDrawerState(MenuDefinition $menu, EntryItem $item, string $rootUrl, bool $isModal = false): array
	{
		$nav = $this->navigationService();
		$entries = $nav->entries();
		$bpName = NavigationBlueprints::registerMenuNodeBlueprint($entries, $menu);
		$blueprint = $entries->registry()->get($bpName);
		if (!$blueprint instanceof Blueprint) {
			return ['open' => false];
		}

		$formBuilder = new NodeEditorFormBuilder($nav);
		$this->wire($formBuilder);
		$actionUrl = self::appendModalQuery($rootUrl . '?menu=' . rawurlencode($menu->handle), $isModal);
		$form = $formBuilder->buildForm($item, $blueprint, $menu, false, '', [
			'actionUrl' => $actionUrl,
			'uploadBaseUrl' => $actionUrl,
		]);
		$serializedForm = $formBuilder->serializeForm($form, $blueprint, $item, false);

		$pipeline = $entries->formPipeline();
		$islandAssets = $pipeline->collectIslandAssets($form);
		$extSpec = new \Totoglu\Entries\Bridge\DualSourceEditorSpec(
			source: new \Totoglu\Entries\Bridge\RecordSourceConfig(mode: 'entry', entryBlueprint: $bpName),
			recordId: $item->id,
			isCreate: false,
			baseUrl: $actionUrl,
			returnUrl: $actionUrl,
			entryEditUrlPattern: $actionUrl,
			entryCreateUrl: $actionUrl,
			modal: $isModal,
		);
		$config = $this->wire()->config;
		$extResolved = $pipeline->resolveEditorExtensions($extSpec, [
			'mode' => 'entry',
			'isCreate' => false,
			'item' => $item,
			'blueprint' => $blueprint,
			'readOnly' => (bool) $config->demo || !$nav->canEditMenu($menu),
		]);
		$jsAfter = $config->js('InertiaShared');
		if (is_array($jsAfter)) {
			foreach ($jsAfter as $sharedKey => $sharedValue) {
				if (is_string($sharedKey) && str_starts_with($sharedKey, 'i18n.') && $sharedKey !== 'i18n.core') {
					$this->drawerExtraI18nProps[$sharedKey] = $sharedValue;
				}
			}
		}
		$pipeline->mergeExtensionTabs($serializedForm, $extResolved['extensions']);

		$mergedScripts = array_values(array_unique(array_merge($islandAssets['scriptAssets'], $extResolved['scriptAssets'])));
		$mergedStyles = array_values(array_unique(array_merge($islandAssets['styleAssets'], $extResolved['styleAssets'])));
		foreach ($this->react()->resolveInertiaScriptAssets($mergedScripts) as $extJsUrl) {
			$config->scripts->add($extJsUrl);
		}
		foreach ($this->react()->resolveInertiaStyleAssets($mergedStyles) as $extCssUrl) {
			$config->styles->add($extCssUrl);
		}

		return [
			'open' => true,
			'isNew' => false,
			'nodeId' => $item->id,
			'title' => $this->_('Edit Navigation Item'),
			'subtitle' => sprintf($this->_('Menu: %s (%s)'), $menu->title, $menu->handle),
			'form' => $serializedForm,
			'scriptAssets' => $mergedScripts,
			'styleAssets' => $mergedStyles,
		];
	}

	private function resolveOwnedMenuNode(Entries $entries, MenuDefinition $menu, string $rawNodeId): ?EntryItem
	{
		$nodeId = strtolower(trim($rawNodeId));
		if ($nodeId === '' || !Uuid::isValid($nodeId)) {
			return null;
		}
		$item = $entries->get($nodeId);
		if (
			!$item instanceof EntryItem
			|| $item->isNull()
			|| !NavigationBlueprints::isNodeType($item->type)
			|| MenuDefinition::normalizeHandle((string) $item->get('menu_handle')) !== $menu->handle
		) {
			return null;
		}

		return $item;
	}

	private function isAjaxUploadRequest(WireInput $input): bool
	{
		if (!$input->requestMethod('POST')) {
			return false;
		}

		return NavigationSelectorGuard::scalarInput($input->get('InputfieldFileAjax')) === '1'
			|| NavigationSelectorGuard::scalarInput($input->post('InputfieldFileAjax')) === '1';
	}

	/**
	 * Handle HTML5 AJAX file/image uploads (`InputfieldFileAjax=1`) for custom YAML fields on a navigation node.
	 */
	private function handleNodeAjaxUpload(Navigation $nav, MenuDefinition $menu, WireInput $input): string
	{
		$entries = $nav->entries();
		$bpName = NavigationBlueprints::registerMenuNodeBlueprint($entries, $menu);
		$blueprint = $entries->registry()->get($bpName);
		if (!$blueprint instanceof Blueprint) {
			throw new WireException($this->_('Navigation node blueprint is not registered.'));
		}

		$uploadItem = null;
		$requestedId = '';
		foreach ([
			$input->get('entries_upload_uuid'),
			$input->get('id'),
			$input->post('id'),
			$input->post('nav_node_id'),
		] as $candidateId) {
			$scalarId = strtolower(trim(NavigationSelectorGuard::scalarInput($candidateId)));
			if ($scalarId !== '') {
				$requestedId = $scalarId;
				break;
			}
		}

		if ($requestedId !== '' && Uuid::isValid($requestedId) && !Uuid::isPlaceholder($requestedId)) {
			$existingTarget = $entries->get($requestedId);
			if ($existingTarget instanceof EntryItem && !$existingTarget->isNull()) {
				if (NavigationBlueprints::isNodeType($existingTarget->type)) {
					if (MenuDefinition::normalizeHandle((string) $existingTarget->get('menu_handle')) !== $menu->handle) {
						throw new WirePermissionException($this->_('Upload target does not belong to the active navigation menu.'));
					}
					$uploadItem = $existingTarget;
				} elseif ($existingTarget->kind === 'block' && $existingTarget->root_id !== '') {
					$rootNode = $entries->get($existingTarget->root_id);
					if (
						!$rootNode instanceof EntryItem
						|| $rootNode->isNull()
						|| !NavigationBlueprints::isNodeType($rootNode->type)
						|| MenuDefinition::normalizeHandle((string) $rootNode->get('menu_handle')) !== $menu->handle
					) {
						throw new WirePermissionException($this->_('Upload target does not belong to the active navigation menu.'));
					}
					$uploadItem = $rootNode;
				} else {
					throw new WirePermissionException($this->_('Upload target does not belong to the active navigation menu.'));
				}
			}
		}

		if (!$uploadItem instanceof EntryItem) {
			$uploadItem = $entries->create($blueprint->name, ['menu_handle' => $menu->handle]);
		}

		$ajax = $entries->formPipeline()->handleAjaxUpload($uploadItem, $blueprint, $input, [
			'canEdit' => true,
			'validateCsrf' => false,
		]);

		return $this->emitAjaxUploadResponse($ajax ?? [
			'json' => '[]',
			'contentType' => 'application/json; charset=utf-8',
			'payload' => [],
		]);
	}

	private function emitDemoAjaxUploadError(): string
	{
		$payload = [['error' => true, 'message' => $this->_('State-changing actions are disabled in demo mode.')]];
		$json = (string) json_encode($payload, Inertia::JSON_HTML_SAFE_FLAGS);

		return $this->emitAjaxUploadResponse([
			'json' => $json,
			'contentType' => 'application/json; charset=utf-8',
			'payload' => $payload,
		]);
	}

	/**
	 * @param array{json: string, contentType: string, payload: array<mixed>} $ajax
	 */
	private function emitAjaxUploadResponse(array $ajax): string
	{
		if (PHP_SAPI !== 'cli' && !headers_sent()) {
			header('Content-Type: ' . $ajax['contentType']);
			header('X-Content-Type-Options: nosniff');
			header('Cache-Control: private, no-store');
		}

		return $ajax['json'];
	}

	private function validateCsrf(): void
	{
		if ((bool) $this->wire()->config->protectCSRF) {
			$this->wire()->session->CSRF->validate();
		}
	}

	private function assertViewPermission(): void
	{
		$user = $this->wire()->user;
		if (
			!$user->id
			|| $user->isGuest()
			|| (
				!$user->isSuperuser()
				&& !$user->hasPermission('navigation')
				&& !$user->hasPermission('navigation-admin')
			)
		) {
			throw new WirePermissionException($this->_('You do not have permission to view this navigation workspace.'));
		}
	}

	private function assertAdminPermission(): void
	{
		if (!$this->navigationService()->canAdminister()) {
			throw new WirePermissionException($this->_('You do not have permission to manage navigation schemas.'));
		}
	}

	private function formatActionError(\Throwable $e, string $action, string $fallback): string
	{
		if (NavigationSelectorGuard::isInternalException($e)) {
			if (!(bool) $this->wire()->config->demo) {
				$this->wire()->log->save('navigation', sprintf(
					'Action %s failed: [%s] %s',
					$action,
					$e::class,
					$e->getMessage()
				));
			}
			if (!(bool) $this->wire()->config->debug) {
				return $fallback;
			}
		}

		$msg = trim($e->getMessage());

		return $msg !== '' ? $msg : $fallback;
	}

	private function navigationService(): Navigation
	{
		return Navigation::instance($this);
	}

	private function resetBreadcrumbsToNavRoot(string $rootUrl): void
	{
		$breadcrumbs = $this->wire()->breadcrumbs;
		if ($breadcrumbs !== null) {
			$breadcrumbs->removeAll();
		}
		$this->breadcrumb($rootUrl, $this->_('Navigation'));
	}

	/**
	 * @param string $headline
	 */
	public function headline($headline): self
	{
		parent::headline(html_entity_decode((string) $headline, ENT_QUOTES | ENT_HTML5, 'UTF-8'));
		return $this;
	}

	/**
	 * @param string $href
	 * @param string $label
	 */
	public function ___breadcrumb($href, $label = ''): self
	{
		if ($this->wire()->breadcrumbs === null) {
			$this->wire('breadcrumbs', $this->wire(new Breadcrumbs()));
		}

		parent::___breadcrumb($href, html_entity_decode((string) $label, ENT_QUOTES | ENT_HTML5, 'UTF-8'));
		return $this;
	}
}
