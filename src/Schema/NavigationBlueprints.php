<?php

declare(strict_types=1);

namespace Totoglu\Navigation\Schema;

use ProcessWire\Entries;
use ProcessWire\Inertia;
use Totoglu\Entries\Entity\EntryItem;
use Totoglu\Entries\Schema\Blueprint;
use Totoglu\Navigation\Entity\MenuDefinition;
use Totoglu\Navigation\Security\NavigationSelectorGuard;
use function ProcessWire\__;

/**
 * Registers hidden Entries blueprints (`navigation-menus`, `navigation-nodes`,
 * and per-menu `navigation-node-{handle}`) for Navigation storage and FormBuilder forms.
 */
final class NavigationBlueprints
{
	public const TYPE_MENUS = 'navigation-menus';
	public const TYPE_NODES = 'navigation-nodes';
	public const NODE_TYPE_PREFIX = 'navigation-node-';

	public static function isNavigationType(string $type): bool
	{
		return $type === self::TYPE_MENUS || self::isNodeType($type);
	}

	public static function isInternalSystemType(Entries $entries, string $type): bool
	{
		$normalized = strtolower(trim($type));
		if ($normalized === '') {
			return false;
		}
		if (self::isNavigationType($normalized)) {
			return true;
		}
		$blueprint = $entries->registry()->get($normalized);

		return $blueprint !== null && $blueprint->hidden;
	}

	public static function isNodeType(string $type): bool
	{
		return $type === self::TYPE_NODES
			|| preg_match('/^navigation-node-[a-z0-9_\-]+$/', $type) === 1;
	}

	/**
	 * Return registered Entries node blueprint names for a single `$menu` or across `$menus`.
	 *
	 * @param array<string, MenuDefinition> $menus
	 * @return list<string>
	 */
	public static function registeredNodeTypes(Entries $entries, ?MenuDefinition $menu = null, array $menus = []): array
	{
		$candidates = [self::TYPE_NODES];
		if ($menu !== null) {
			$candidates[] = $menu->nodeBlueprintName();
		}
		foreach ($menus as $menuDef) {
			$candidates[] = $menuDef->nodeBlueprintName();
		}

		$registered = [];
		$registry = $entries->registry();
		foreach (array_unique($candidates) as $nodeType) {
			if ($registry->has($nodeType)) {
				$registered[] = $nodeType;
			}
		}

		return $registered;
	}

	/**
	 * Return the canonical list of base field names on `navigation-nodes`.
	 *
	 * @return list<string>
	 */
	public static function baseNodeFieldNames(): array
	{
		return array_values(array_map('strval', array_keys(self::nodesBlueprintDefinition()['fields'])));
	}

	/**
	 * Register the base `navigation-menus` and `navigation-nodes` blueprints.
	 */
	public static function register(Entries $entries, bool $force = false): void
	{
		Inertia::withoutEntityEncoding(static function () use ($entries, $force): void {
			self::registerSchemas($entries, $force);
		});
	}

	private static function registerSchemas(Entries $entries, bool $force = false): void
	{
		$registry = $entries->registry();

		if ($force || !$registry->get(self::TYPE_MENUS) instanceof Blueprint) {
			$registry->register(
				self::TYPE_MENUS,
				self::menusBlueprintDefinition(),
				'collection',
				true
			);
		}

		if ($force || !$registry->get(self::TYPE_NODES) instanceof Blueprint) {
			$registry->register(
				self::TYPE_NODES,
				self::nodesBlueprintDefinition(),
				'collection',
				true
			);
		}
	}

	/**
	 * Register a menu-specific node blueprint (`navigation-node-{handle}`) when the menu defines custom fields.
	 */
	public static function registerMenuNodeBlueprint(Entries $entries, MenuDefinition $menu, bool $force = false): string
	{
		$bpName = $menu->nodeBlueprintName();
		if ($bpName === self::TYPE_NODES) {
			self::register($entries, $force);
			return self::TYPE_NODES;
		}

		Inertia::withoutEntityEncoding(static function () use ($entries, $menu, $bpName, $force): void {
			$registry = $entries->registry();
			if ($force || !$registry->get($bpName) instanceof Blueprint) {
				$definition = self::nodesBlueprintDefinition($menu->fields, $menu->title);
				$registry->register($bpName, $definition, 'collection', true);
			}
		});

		return $bpName;
	}

	/**
	 * Schema definition for `navigation-menus`.
	 *
	 * @return array<string, mixed>
	 */
	public static function menusBlueprintDefinition(): array
	{
		return [
			'title' => __('Navigation Menus', __FILE__),
			'kind' => 'collection',
			'hidden' => true,
			'permission' => 'navigation|navigation-admin',
			'permissions' => [
				'create' => 'navigation-admin',
				'edit' => 'navigation-admin',
				'delete' => 'navigation-admin',
			],
			'drafts' => false,
			'revisions' => 10,
			'sluggable' => false,
			'layouts' => ['table'],
			'icon' => 'sitemap',
			'labelField' => 'title',
			'iconField' => 'icon',
			'subtitleField' => 'handle',
			'columns' => ['icon', 'title', 'handle', 'max_depth', 'cache_ttl'],
			'columnLabels' => [
				'icon' => __('Icon', __FILE__),
				'title' => __('Title', __FILE__),
				'handle' => __('Handle', __FILE__),
				'max_depth' => __('Depth', __FILE__),
				'cache_ttl' => __('Cache (s)', __FILE__),
			],
			'sort' => 'sort',
			'unique' => [['handle']],
			'fields' => [
				'title' => [
					'type' => 'text',
					'label' => __('Menu Title', __FILE__),
					'description' => __('Display name shown in the admin (e.g. Main Header).', __FILE__),
					'icon' => 'typography',
					'required' => true,
					'maxLength' => 160,
					'index' => true,
					'columnWidth' => 50,
				],
				'handle' => [
					'type' => 'slug',
					'label' => __('Menu Handle', __FILE__),
					'description' => __('Short identifier used in templates (e.g. main, footer).', __FILE__),
					'icon' => 'hash',
					'required' => true,
					'maxLength' => 64,
					'index' => true,
					'columnWidth' => 50,
				],
				'description' => [
					'type' => 'textarea',
					'label' => __('Description', __FILE__),
					'description' => __('Optional note about where this menu appears on the site.', __FILE__),
					'icon' => 'align-left',
					'rows' => 2,
				],
				'icon' => [
					'type' => 'icon',
					'label' => __('Icon', __FILE__),
					'description' => __('Optional icon displayed for this menu.', __FILE__),
					'icon' => 'icons',
					'default' => 'menu-2',
					'allowCustomization' => false,
					'allowVariant' => true,
					'previewSize' => 20,
					'columnWidth' => 33,
				],
				'max_depth' => [
					'type' => 'range',
					'label' => __('Max Depth', __FILE__),
					'description' => __('Maximum submenu levels allowed (1 = flat, up to 10).', __FILE__),
					'icon' => 'binary-tree-2',
					'default' => 3,
					'min' => 1,
					'max' => 10,
					'step' => 1,
					'columnWidth' => 33,
				],
				'cache_ttl' => [
					'type' => 'integer',
					'label' => __('Cache Duration', __FILE__),
					'description' => __('Cache duration in seconds (0 = disabled).', __FILE__),
					'icon' => 'clock',
					'default' => 3600,
					'min' => 0,
					'suffix' => 's',
					'columnWidth' => 34,
				],
				'include_hidden_pages' => [
					'type' => 'toggle',
					'label' => __('Include Hidden Pages', __FILE__),
					'description' => __('Show links to hidden pages in this menu.', __FILE__),
					'icon' => 'eye',
					'default' => false,
					'columnWidth' => 50,
				],
				'permission' => [
					'type' => 'm2o',
					'resource' => 'permission',
					'valueField' => 'name',
					'widget' => 'autocomplete',
					'allowCustom' => true,
					'label' => __('Edit Permission', __FILE__),
					'description' => __('Optional permission required to edit items in this menu.', __FILE__),
					'icon' => 'lock',
					'columnWidth' => 50,
				],
			],
		];
	}

	/**
	 * Schema definition for `navigation-nodes` (and custom menu node blueprints).
	 *
	 * @param array<string, mixed> $customFields
	 * @return array<string, mixed>
	 */
	public static function nodesBlueprintDefinition(array $customFields = [], string $menuTitle = ''): array
	{
		$baseFields = [
			'menu_handle' => [
				'type' => 'text',
				'label' => __('Menu Handle', __FILE__),
				'description' => __('Target menu handle this node belongs to (e.g. main, footer).', __FILE__),
				'required' => true,
				'index' => true,
				'columnWidth' => 100,
			],
			'parent_node_id' => [
				'type' => 'text',
				'label' => __('Parent Item', __FILE__),
				'description' => __('Parent item for nested links (leave blank for top level).', __FILE__),
				'index' => true,
				'default' => '',
				'columnWidth' => 100,
			],
			'node_depth' => [
				'type' => 'integer',
				'label' => __('Node Depth', __FILE__),
				'description' => __('Nesting level calculated automatically from the parent item.', __FILE__),
				'index' => true,
				'default' => 0,
				'min' => 0,
				'max' => 10,
				'columnWidth' => 100,
			],
			'node_type' => [
				'type' => 'select',
				'label' => __('Item Type', __FILE__),
				'description' => __('How this navigation item behaves in the menu.', __FILE__),
				'icon' => 'category',
				'required' => true,
				'index' => true,
				'default' => 'page',
				'options' => [
					'page' => __('ProcessWire Page', __FILE__),
					'url' => __('Custom URL', __FILE__),
					'entry' => __('Content Entry', __FILE__),
					'children' => __('Page Children', __FILE__),
					'passive' => __('Passive Item', __FILE__),
				],
				'columnWidth' => 100,
			],
			'title' => [
				'type' => 'text',
				'label' => __('Label', __FILE__),
				'description' => __('Leave blank on Page, Entry, or Page Children items to use the target title.', __FILE__),
				'icon' => 'typography',
				'useLanguages' => true,
				'inheritLanguage' => true,
				'index' => true,
				'columnWidth' => 100,
			],
			'icon' => [
				'type' => 'icon',
				'label' => __('Item Icon', __FILE__),
				'description' => __('Optional icon displayed alongside this menu item.', __FILE__),
				'icon' => 'icons',
				'allowCustomization' => false,
				'allowVariant' => true,
				'previewSize' => 20,
				'columnWidth' => 100,
			],
			'description' => [
				'type' => 'textarea',
				'label' => __('Description', __FILE__),
				'description' => __('Optional short summary displayed in rich menus and directory cards.', __FILE__),
				'icon' => 'align-left',
				'rows' => 2,
				'useLanguages' => true,
				'inheritLanguage' => true,
				'columnWidth' => 100,
			],
			'panel_handle' => [
				'type' => 'text',
				'label' => __('Attached Panel', __FILE__),
				'description' => __('Optional panel handle attached to a top-level menu item.', __FILE__),
				'icon' => 'layout-grid',
				'index' => true,
				'default' => '',
				'columnWidth' => 100,
			],
			'override_title' => [
				'type' => 'toggle',
				'label' => __('Force Custom Title Override', __FILE__),
				'description' => __('Use the custom node label above instead of the live Page or Entry title.', __FILE__),
				'icon' => 'pencil',
				'default' => false,
				'showIf' => 'node_type=link|page|url|entry|children',
				'columnWidth' => 100,
			],
			'sync_status' => [
				'type' => 'toggle',
				'label' => __('Sync With Target Status', __FILE__),
				'description' => __('Automatically hide this node when the linked Page or Entry is unpublished or trashed.', __FILE__),
				'icon' => 'refresh',
				'default' => true,
				'showIf' => 'node_type=link|page|url|entry|children',
				'columnWidth' => 100,
			],
			'target_page' => [
				'type' => 'page',
				'label' => __('Parent Page', __FILE__),
				'description' => __('Select the page whose child pages will be listed automatically.', __FILE__),
				'icon' => 'sitemap',
				'derefAs' => 1,
				'widget' => 'treeselect',
				'index' => true,
				'showIf' => 'node_type=children',
				'requiredIf' => 'node_type=children',
				'columnWidth' => 100,
			],
			'target_entry_type' => [
				'type' => 'm2o',
				'resource' => 'blueprint',
				'valueField' => 'name',
				'widget' => 'select',
				'allowCustom' => true,
				'label' => __('Target Blueprint Type', __FILE__),
				'description' => __('Optional entry type (e.g. yachts, articles).', __FILE__),
				'showIf' => 'node_type=entry',
				'columnWidth' => 100,
			],
			'target_entry_id' => [
				'type' => 'm2o',
				'resource' => 'entry',
				'valueField' => 'id',
				'dependsOn' => 'target_entry_type',
				'widget' => 'autocomplete',
				'allowCustom' => true,
				'label' => __('Target Entry', __FILE__),
				'description' => __('Select or enter the name of the target content entry.', __FILE__),
				'index' => true,
				'showIf' => 'node_type=entry',
				'requiredIf' => 'node_type=entry',
				'columnWidth' => 100,
			],
			'custom_url' => [
				'type' => 'text',
				'label' => __('Custom URL', __FILE__),
				'description' => __('Supports https://, /relative-path, #anchor, mailto:, and tel:.', __FILE__),
				'useLanguages' => true,
				'inheritLanguage' => true,
				'showIf' => 'node_type=url',
				'requiredIf' => 'node_type=url',
				'columnWidth' => 100,
			],
			'url_suffix' => [
				'type' => 'text',
				'label' => __('URL Suffix', __FILE__),
				'description' => __('Optional ?query=1#section appended to the resolved Page or Entry URL.', __FILE__),
				'showIf' => 'node_type=page|entry',
				'columnWidth' => 100,
			],
			'passive_kind' => [
				'type' => 'select',
				'label' => __('Passive Style', __FILE__),
				'description' => __('Choose how non-link items render in the menu.', __FILE__),
				'icon' => 'separator-horizontal',
				'default' => 'heading',
				'options' => [
					'heading' => __('Heading', __FILE__),
					'divider' => __('Divider', __FILE__),
					'text' => __('Text', __FILE__),
				],
				'showIf' => 'node_type=passive',
				'columnWidth' => 100,
			],
			'children_sort_field' => [
				'type' => 'combobox',
				'label' => __('Sort Field', __FILE__),
				'description' => __('Field used to order child pages (e.g. sort, title, created, or modified).', __FILE__),
				'icon' => 'arrows-sort',
				'default' => 'sort',
				'placeholder' => 'sort',
				'allowCustom' => true,
				'clearable' => false,
				'options' => [
					'sort' => __('Manual Sort Order (sort)', __FILE__),
					'title' => __('Title (title)', __FILE__),
					'name' => __('Page Name (name)', __FILE__),
					'created' => __('Created Date (created)', __FILE__),
					'modified' => __('Modified Date (modified)', __FILE__),
					'published' => __('Published Date (published)', __FILE__),
					'id' => __('Page ID (id)', __FILE__),
					'random' => __('Random (random)', __FILE__),
				],
				'showIf' => 'node_type=children',
				'columnWidth' => 100,
			],
			'children_sort_dir' => [
				'type' => 'segmented',
				'label' => __('Sort Direction', __FILE__),
				'description' => __('Order child pages from lowest to highest or highest to lowest.', __FILE__),
				'icon' => 'arrows-up-down',
				'default' => 'asc',
				'options' => [
					['value' => 'asc', 'label' => __('Ascending', __FILE__), 'icon' => 'arrow-up'],
					['value' => 'desc', 'label' => __('Descending', __FILE__), 'icon' => 'arrow-down'],
				],
				'showIf' => 'node_type=children',
				'columnWidth' => 100,
			],
			'children_limit' => [
				'type' => 'range',
				'label' => __('Max Items', __FILE__),
				'description' => __('Maximum number of child pages to include.', __FILE__),
				'icon' => 'stack-2',
				'default' => 10,
				'min' => 1,
				'max' => 100,
				'step' => 1,
				'showIf' => 'node_type=children',
				'columnWidth' => 100,
			],
			'children_inline' => [
				'type' => 'toggle',
				'label' => __('Expand Inline', __FILE__),
				'description' => __('Insert child pages directly at the current menu level instead of nesting them under the parent page link.', __FILE__),
				'icon' => 'list-tree',
				'default' => false,
				'showIf' => 'node_type=children',
				'columnWidth' => 100,
			],
			'open_new_tab' => [
				'type' => 'toggle',
				'label' => __('Open in New Tab', __FILE__),
				'description' => __('Open this link in a new browser tab.', __FILE__),
				'icon' => 'external-link',
				'default' => false,
				'columnWidth' => 100,
			],
			'item_classes' => [
				'type' => 'tags',
				'label' => __('Item CSS Classes', __FILE__),
				'description' => __('Optional space-separated classes on the menu item.', __FILE__),
				'delimiter' => ' ',
				'allowCustom' => true,
				'icon' => 'code',
				'columnWidth' => 100,
			],
			'link_classes' => [
				'type' => 'tags',
				'label' => __('Link CSS Classes', __FILE__),
				'description' => __('Optional space-separated classes on the link.', __FILE__),
				'delimiter' => ' ',
				'allowCustom' => true,
				'icon' => 'code',
				'columnWidth' => 100,
			],
			'custom_attributes' => [
				'type' => 'keyvalue',
				'label' => __('Custom HTML Attributes', __FILE__),
				'description' => __('Optional key/value attributes on the link (e.g. data-mega, aria-controls).', __FILE__),
				'icon' => 'brackets-contain',
				'keyLabel' => __('Attribute', __FILE__),
				'valueLabel' => __('Value', __FILE__),
				'keyPlaceholder' => 'data-mega',
				'valuePlaceholder' => 'products',
				'keyPattern' => NavigationSelectorGuard::ALLOWED_ATTRIBUTE_PATTERN,
				'keyPatternMessage' => __('Only id, class, title, target, rel, lang, hreflang, download, aria-*, and safe data-* attributes are allowed.', __FILE__),
				'maxItems' => 32,
				'columnWidth' => 100,
			],
		];

		$systemKeysLookup = array_flip(EntryItem::SYSTEM_KEYS);
		foreach ($customFields as $fieldName => $fieldSpec) {
			if (!is_string($fieldName) || $fieldName === '' || isset($baseFields[$fieldName]) || isset($systemKeysLookup[$fieldName])) {
				continue;
			}
			$baseFields[$fieldName] = $fieldSpec;
		}

		$nodesLabelFormat = __('Navigation Nodes (%s)', __FILE__);
		return [
			'title' => $menuTitle !== '' && is_string($nodesLabelFormat)
				? sprintf($nodesLabelFormat, $menuTitle)
				: __('Navigation Nodes', __FILE__),
			'kind' => 'collection',
			'hidden' => true,
			'permission' => 'navigation|navigation-admin',
			'permissions' => [
				'create' => 'navigation|navigation-admin',
				'edit' => 'navigation|navigation-admin',
				'delete' => 'navigation|navigation-admin',
			],
			'drafts' => false,
			'revisions' => 10,
			'sluggable' => false,
			'layouts' => ['table'],
			'icon' => 'list-tree',
			'labelField' => 'title',
			'iconField' => 'icon',
			'subtitleField' => 'menu_handle',
			'columns' => ['icon', 'title', 'node_type', 'menu_handle', 'node_depth'],
			'columnLabels' => [
				'icon' => __('Icon', __FILE__),
				'title' => __('Title', __FILE__),
				'node_type' => __('Type', __FILE__),
				'menu_handle' => __('Menu', __FILE__),
				'node_depth' => __('Depth', __FILE__),
			],
			'sort' => 'sort',
			'fields' => $baseFields,
		];
	}
}
