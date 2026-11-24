<?php // __(file-not-translatable)

declare(strict_types=1);

use ProcessWire\HookEvent;
use ProcessWire\Navigation;
use Totoglu\Entries\Language\EntryLanguageValue;
use Totoglu\Navigation\Entity\MenuDefinition;
use Totoglu\Navigation\Entity\NavigationNode;
use Totoglu\Navigation\Schema\NavigationBlueprints;
use Totoglu\Navigation\Security\NavigationSelectorGuard;
use Totoglu\Navigation\Support\NavigationTreePresenter;
use Totoglu\Navigation\Support\NodeEditorFormBuilder;
use function ProcessWire\bootNavigationForTesting;
use function ProcessWire\wire;

require_once dirname(__DIR__) . '/bootstrap.php';

test('supports multi-language node descriptions, sanitized root-only panel handles, and hookable panelOptions seam', function (): void {
	$entries = bootNavigationForTesting();
	$wire = wire();
	/** @var Navigation $nav */
	$nav = Navigation::instance($wire);
	NavigationBlueprints::register($entries, true);

	$suffix = substr(uniqid('', false), -6);
	$menuHandle = 'nav_panel_seam_' . $suffix;
	$hookId = null;

	try {
		// 1. NavigationSelectorGuard::sanitizePanelHandle validation
		expect(NavigationSelectorGuard::sanitizePanelHandle('Mega_Menu-1'))->toBe('mega_menu-1')
			->and(NavigationSelectorGuard::sanitizePanelHandle('  living-panel  '))->toBe('living-panel')
			->and(NavigationSelectorGuard::sanitizePanelHandle('-invalid'))->toBe('')
			->and(NavigationSelectorGuard::sanitizePanelHandle('bad/slash'))->toBe('')
			->and(NavigationSelectorGuard::sanitizePanelHandle(str_repeat('a', 65)))->toBe('')
			->and(NavigationSelectorGuard::sanitizePanelHandle(['not-scalar']))->toBe('');

		$nav->saveMenu([
			'handle' => $menuHandle,
			'title' => 'Municipal Menu ' . $suffix,
			'maxDepth' => 3,
		]);

		// 2. Multi-language description + root panel_handle persistence & EntryLanguageValue hydration
		$mlDesc = EntryLanguageValue::importFromArray([
			'default' => 'Explore our interactive map to discover city services.',
			'tr' => 'Belediye hizmetlerini harita üzerinden keşfedin.',
		]);

		$rootNode = $nav->createNode($menuHandle, [
			'title' => 'Living in City',
			'description' => $mlDesc,
			'panel_handle' => '  LIVING_PANEL  ',
			'node_type' => 'url',
			'url' => '/living/',
			'icon' => 'map-pin',
		]);
		$nav->saveNode($rootNode);

		// Child node stores a panel handle in array data, which TreeBuilder suppresses at runtime (depth >= 1)
		$childNode = $nav->createNode($menuHandle, [
			'parent_node_id' => $rootNode->id,
			'title' => 'Interactive Map',
			'description' => [
				'default' => 'Find parks and libraries nearby.',
				'tr' => 'Yakındaki park ve kütüphaneleri bulun.',
			],
			'panel_handle' => 'should_not_expose_at_child_depth',
			'node_type' => 'url',
			'url' => '/living/map/',
		]);
		$nav->saveNode($childNode);

		$defaultLang = $wire->languages?->getDefault();
		$trLang = $wire->languages?->get('tr');

		$defaultTree = $nav->tree($menuHandle, ['language' => $defaultLang, 'noCache' => true]);
		$resolvedRoot = $defaultTree->findById($rootNode->id);
		$resolvedChild = $defaultTree->findById($childNode->id);

		expect($resolvedRoot)->toBeInstanceOf(NavigationNode::class)
			->and($resolvedRoot?->description)->toBe('Explore our interactive map to discover city services.')
			->and($resolvedRoot?->panelHandle)->toBe('living_panel')
			->and($resolvedChild)->toBeInstanceOf(NavigationNode::class)
			->and($resolvedChild?->description)->toBe('Find parks and libraries nearby.')
			->and($resolvedChild?->panelHandle)->toBe('');

		if ($trLang && $trLang->id) {
			$trTree = $nav->tree($menuHandle, ['language' => $trLang, 'noCache' => true]);
			$trRoot = $trTree->findById($rootNode->id);
			$trChild = $trTree->findById($childNode->id);
			expect($trRoot?->description)->toBe('Belediye hizmetlerini harita üzerinden keşfedin.')
				->and($trChild?->description)->toBe('Yakındaki park ve kütüphaneleri bulun.');
		}

		// 3. NavigationNode serialization round-trip & Headless schema/TS output
		$asArray = $resolvedRoot?->toArray() ?? [];
		expect($asArray['description'] ?? null)->toBe('Explore our interactive map to discover city services.')
			->and($asArray['panelHandle'] ?? null)->toBe('living_panel');

		$rehydrated = NavigationNode::fromArray($asArray);
		expect($rehydrated->description)->toBe('Explore our interactive map to discover city services.')
			->and($rehydrated->panelHandle)->toBe('living_panel');

		if (class_exists(\Totoglu\Navigation\Integration\Headless\NavigationHeadlessProvider::class)) {
			$headlessProvider = new \Totoglu\Navigation\Integration\Headless\NavigationHeadlessProvider($nav, $wire->sanitizer);
			$schema = $headlessProvider->componentSchemas();
			expect($schema['NavigationNode']['properties'] ?? [])
				->toHaveKeys(['description', 'panelHandle']);
			$ts = (string) $headlessProvider->typeScript('navigation');
			expect($ts)->toContain('description: string;')
				->and($ts)->toContain('panelHandle: string;');
		}

		// 4. NavigationTreePresenter tree row serialization includes panelHandle on root only (and omits description)
		$menuDef = $nav->menu($menuHandle);
		expect($menuDef)->toBeInstanceOf(MenuDefinition::class);
		$wsTree = $nav->tree($menuHandle, [
			'includeHiddenNodes' => true,
			'includeHiddenPages' => true,
			'noCache' => true,
		]);
		$wsRows = NavigationTreePresenter::serializeTreeBranch($wsTree->nodes(), $menuDef, true);
		$wsRootRow = $wsRows[0] ?? [];
		expect($wsRootRow['panelHandle'] ?? null)->toBe('living_panel')
			->and($wsRootRow)->not->toHaveKey('description')
			->and($wsRootRow['children'][0]['panelHandle'] ?? null)->toBe('');

		// 5. Porter JSON export/import preserves multi-language descriptions and panel_handle
		$exportedJson = $nav->exportJson($menuHandle);
		expect($exportedJson)->toContain('living_panel')
			->and($exportedJson)->toContain('Explore our interactive map to discover city services.');

		// 6. NodeEditorFormBuilder panel_handle visibility:
		//    - Hidden when panelOptions() returns [] AND item has no stored handle
		//    - Visible with missing/inactive fallback when item already has a stored handle
		//    - Visible with hooked options + showIf='parent_node_id=' when panelOptions() returns options
		$bpName = NavigationBlueprints::registerMenuNodeBlueprint($entries, $menuDef);
		$blueprint = $entries->registry()->get($bpName);
		expect($blueprint)->not->toBeNull();

		$formBuilder = new NodeEditorFormBuilder($nav);
		$wire->wire($formBuilder);

		// Remove any existing external panel provider hooks in this isolated check by testing a fresh child item first
		$freshItemNoPanel = $entries->create($bpName, [
			'menu_handle' => $menuHandle,
			'parent_node_id' => '',
			'node_type' => 'url',
			'title' => 'Plain Item',
			'custom_url' => '/plain/',
		]);
		$hookId = $nav->addHookAfter('Navigation::panelOptions', static function (HookEvent $event): void {
			$event->return = [];
		}, ['priority' => 9999]);
		$formNoProvider = $formBuilder->buildForm($freshItemNoPanel, $blueprint, $menuDef, true, '');
		expect($formNoProvider->getChildByName('panel_handle'))->toBeNull()
			->and($formNoProvider->getChildByName('description'))->not->toBeNull();

		// Stored handle without provider still renders missing/inactive option so editor sees it
		$storedRootEntry = $entries->get($rootNode->id);
		expect($storedRootEntry)->not->toBeNull();
		$formMissingOption = $formBuilder->buildForm($storedRootEntry, $blueprint, $menuDef, false, '');
		$missingField = $formMissingOption->getChildByName('panel_handle');
		expect($missingField)->not->toBeNull();
		$missingOptions = method_exists($missingField, 'getOptions') ? $missingField->getOptions() : [];
		expect($missingOptions)->toHaveKey('living_panel')
			->and($missingOptions['living_panel'])->toContain('Inactive / Missing');
		$nav->removeHook($hookId);
		$hookId = null;

		// Hooked panelOptions() renders Select with showIf='parent_node_id=' and clears panel_handle when posted with parent
		$hookId = $nav->addHookAfter('Navigation::panelOptions', static function (HookEvent $event): void {
			$event->return = [
				'city_living_mega' => 'City Living (city_living_mega)',
				'news_events_mega' => 'News & Events (news_events_mega)',
			];
		}, ['priority' => 9999]);
		$formWithProvider = $formBuilder->buildForm($freshItemNoPanel, $blueprint, $menuDef, true, '');
		$panelSelect = $formWithProvider->getChildByName('panel_handle');
		expect($panelSelect)->not->toBeNull()
			->and($panelSelect->get('rwControl'))->toBe('combobox')
			->and($panelSelect->getSetting('clearable'))->toBeTrue()
			->and((string) $panelSelect->getSetting('showIf'))->toBe('parent_node_id=, node_type!=divider');
		$providerOptions = method_exists($panelSelect, 'getOptions') ? $panelSelect->getOptions() : [];
		expect($providerOptions)->toHaveKeys(['', 'city_living_mega', 'news_events_mega']);
		$serializedPanelForm = $formBuilder->serializeForm($formWithProvider, $blueprint, $freshItemNoPanel, true);
		$findFieldByName = static function (array $nodes, string $targetName) use (&$findFieldByName): ?array {
			foreach ($nodes as $node) {
				if (!is_array($node)) {
					continue;
				}
				if (($node['name'] ?? null) === $targetName) {
					return $node;
				}
				foreach (['fields', 'tabs'] as $nestedKey) {
					if (isset($node[$nestedKey]) && is_array($node[$nestedKey])) {
						$found = $findFieldByName($node[$nestedKey], $targetName);
						if ($found !== null) {
							return $found;
						}
					}
				}
			}
			return null;
		};
		$panelSchemaField = $findFieldByName(
			array_merge($serializedPanelForm['fields'] ?? [], $serializedPanelForm['tabs'] ?? []),
			'panel_handle'
		);
		expect($panelSchemaField)->not->toBeNull()
			->and($panelSchemaField['type'] ?? null)->toBe('combobox');

		// Submitting with non-empty parent_node_id clears panel_handle even if tampered POST includes it
		$csrf = $wire->session->CSRF;
		$csrfName = (string) $csrf->getTokenName();
		$csrfValue = (string) $csrf->getTokenValue();
		$prevMethod = $_SERVER['REQUEST_METHOD'] ?? null;
		$_SERVER['REQUEST_METHOD'] = 'POST';
		$_POST[$csrfName] = $csrfValue;
		$wire->input->post->set($csrfName, $csrfValue);
		try {
			$errorsRoot = $formBuilder->populateFromInput($freshItemNoPanel, $blueprint, $formWithProvider, $menuDef, [
				$csrfName => $csrfValue,
				'parent_node_id' => '',
				'node_type' => 'link',
				'title' => 'Posted Root',
				'target_link_present' => '1',
				'target_link' => json_encode(['type' => 'url', 'url' => '/posted-root/'], JSON_THROW_ON_ERROR),
				'panel_handle' => 'city_living_mega',
			]);
			expect($errorsRoot)->toBe([])
				->and($freshItemNoPanel->getUnformatted('panel_handle'))->toBe('city_living_mega');

			// Re-read token in case single-use rotated
			$csrfValue2 = (string) $csrf->getTokenValue();
			$_POST[$csrfName] = $csrfValue2;
			$wire->input->post->set($csrfName, $csrfValue2);

			$errorsChild = $formBuilder->populateFromInput($freshItemNoPanel, $blueprint, $formWithProvider, $menuDef, [
				$csrfName => $csrfValue2,
				'parent_node_id' => $rootNode->id,
				'node_type' => 'link',
				'title' => 'Posted Child',
				'target_link_present' => '1',
				'target_link' => json_encode(['type' => 'url', 'url' => '/posted-child/'], JSON_THROW_ON_ERROR),
				'panel_handle' => 'city_living_mega',
			]);
			expect($errorsChild)->toBe([])
				->and($freshItemNoPanel->getUnformatted('panel_handle'))->toBe('');
		} finally {
			if ($prevMethod === null) {
				unset($_SERVER['REQUEST_METHOD']);
			} else {
				$_SERVER['REQUEST_METHOD'] = $prevMethod;
			}
			unset($_POST[$csrfName]);
			$wire->input->post->remove($csrfName);
		}
	} finally {
		if ($hookId !== null) {
			$nav->removeHook($hookId);
		}
		try {
			$nav->deleteMenu($menuHandle, true);
		} catch (\Throwable) {
		}
		$nav->clearCache($menuHandle);
	}
});
