<?php

declare(strict_types=1);

namespace Totoglu\Navigation\Support;

use ProcessWire\Inputfield;
use ProcessWire\InputfieldFieldset;
use ProcessWire\InputfieldForm;
use ProcessWire\InputfieldHidden;
use ProcessWire\InputfieldRadios;
use ProcessWire\InputfieldReactLink;
use ProcessWire\InputfieldSelect;
use ProcessWire\InputfieldSubmit;
use ProcessWire\Navigation;
use ProcessWire\React;
use ProcessWire\Wire;
use ProcessWire\WireData;
use ProcessWire\WireException;
use ProcessWire\WireInputData;
use Totoglu\Entries\Entity\EntryItem;
use Totoglu\Entries\Entity\Uuid;
use Totoglu\Entries\Language\EntryLanguageValue;
use Totoglu\Entries\Schema\Blueprint;
use Totoglu\Entries\Support\EntriesAccessPolicy;
use Totoglu\Navigation\Entity\MenuDefinition;
use Totoglu\Navigation\Entity\NavigationTree;
use Totoglu\Navigation\Entity\NodeType;
use Totoglu\Navigation\Entity\PassiveKind;
use Totoglu\Navigation\Hierarchy\NodePayloadMapper;
use Totoglu\Navigation\Resolution\PageTargetAdapter;
use Totoglu\Navigation\Schema\NavigationBlueprints;
use Totoglu\Navigation\Security\NavigationSelectorGuard;

/**
 * Canonical drawer form builder and input populator for Navigation node creation and editing.
 *
 * Powers the Workspace right-side `Sheet` drawer (`ProcessNavigationDrawerNodeForm`), projecting
 * unified `EntryEditorTabs` (`Content` and `Settings` with bottom Danger Zone `_entries_delete_confirm` modal on saved items) over single-column controls
 * with segmented type selection, virtual `InputfieldReactLink` hydration, searchable comboboxes,
 * and collapsible sections.
 */
final class NodeEditorFormBuilder extends Wire
{
	/**
	 * Backing blueprint fields omitted from direct rendering because `node_type` (`segmented`),
	 * `parent_node_id` (`combobox`), and `panel_handle` (`combobox`) manage their UI controls directly.
	 *
	 * @var list<string>
	 */
	private const array HIDDEN_UI_TARGET_FIELDS = [
		'menu_handle',
		'parent_node_id',
		'node_depth',
		'node_type',
		'panel_handle',
		'passive_kind',
		'target_entry_type',
		'target_entry_id',
		'custom_url',
		'url_suffix',
	];

	public function __construct(
		private readonly Navigation $navigation,
	) {
		parent::__construct();
		if (!$this->wire()) {
			$this->navigation->wire($this);
		}
	}

	/**
	 * Build a configured single-column `InputfieldForm` for creating or editing a navigation node `EntryItem`.
	 *
	 * @param array{
	 *   formId?: string,
	 *   actionUrl?: string,
	 *   uploadBaseUrl?: string,
	 *   includeDelete?: bool,
	 *   tree?: ?NavigationTree
	 * } $options
	 */
	public function buildForm(
		EntryItem $item,
		Blueprint $blueprint,
		MenuDefinition $menu,
		bool $isNew,
		string $defaultParentId = '',
		array $options = [],
	): InputfieldForm {
		$entries = $this->navigation->entries();
		$modules = $this->wire()->modules;
		$includeDelete = (bool) ($options['includeDelete'] ?? true);
		$formId = (string) ($options['formId'] ?? 'ProcessNavigationDrawerNodeForm');
		$actionUrl = (string) ($options['actionUrl'] ?? './');
		$uploadBaseUrl = trim((string) ($options['uploadBaseUrl'] ?? $actionUrl));
		$preloadedTree = ($options['tree'] ?? null) instanceof NavigationTree ? $options['tree'] : null;

		$uiMode = self::resolveUiMode($item);
		$normLink = $this->resolveHydratedEntryLinkValue(
			NodePayloadMapper::hydrateLinkFieldFromNode($item),
			$entries
		);

		/** @var InputfieldForm $form */
		$form = $modules->get('InputfieldForm');
		$form->attr('id+name', $formId);
		$form->action = $actionUrl;
		$form->method = 'post';

		$isLocked = $blueprint->locked || (!$isNew && $item->hasStatus(EntryItem::STATUS_LOCKED));
		$wrapper = $entries->forms()->buildInputfields(
			$item,
			$blueprint,
			'',
			$isLocked,
			$uploadBaseUrl !== '' ? ['uploadBaseUrl' => $uploadBaseUrl] : []
		);

		foreach (self::HIDDEN_UI_TARGET_FIELDS as $hiddenFieldName) {
			$existingChild = $wrapper->getChildByName($hiddenFieldName);
			if ($existingChild instanceof Inputfield) {
				$wrapper->remove($existingChild);
			}
		}

		/** @var InputfieldRadios|null $nodeTypeRadios */
		$nodeTypeRadios = $modules->get('InputfieldRadios');
		if (!$nodeTypeRadios instanceof InputfieldRadios) {
			$nodeTypeRadios = new InputfieldRadios();
			$this->wire($nodeTypeRadios);
		}
		$nodeTypeRadios->attr('id+name', 'node_type');
		$nodeTypeRadios->attr('data-rw-control', 'segmented');
		$nodeTypeRadios->set('rwControl', 'segmented');
		$nodeTypeRadios->label = $this->_('Item Type');
		$nodeTypeRadios->description = $this->_('Choose whether this item links to a destination, lists child pages, or displays a static label or divider.');
		$nodeTypeRadios->icon = 'list-details';
		$nodeTypeRadios->required = true;
		$nodeTypeRadios->columnWidth = 100;
		$builtInUiModes = ['link', 'children', 'heading', 'divider', 'text'];
		$typeOptions = [
			'link' => $this->_('Link'),
			'children' => $this->_('Page Children'),
			'heading' => $this->_('Heading'),
			'divider' => $this->_('Divider'),
			'text' => $this->_('Text'),
		];
		$segmentedOptions = [
			['value' => 'link', 'icon' => 'link'],
			['value' => 'children', 'icon' => 'sitemap'],
			['value' => 'heading', 'icon' => 'heading'],
			['value' => 'divider', 'icon' => 'separator-horizontal'],
			['value' => 'text', 'icon' => 'file-text'],
		];
		if (!$isNew && !in_array($uiMode, $builtInUiModes, true)) {
			$typeOptions[$uiMode] = $uiMode;
			$segmentedOptions[] = ['value' => $uiMode, 'icon' => 'code'];
		}
		$nodeTypeRadios->addOptions($typeOptions);
		$nodeTypeRadios->set('segmentedOptions', $segmentedOptions);
		$nodeTypeRadios->val($uiMode);
		if ($isLocked) {
			self::lockInputfield($nodeTypeRadios);
		}
		$form->add($nodeTypeRadios);

		$parentSelect = $this->buildParentSelect($menu, $item, $isNew, $defaultParentId, $preloadedTree);
		if ($isLocked) {
			self::lockInputfield($parentSelect);
		}

		$primaryFieldNames = [
			'title',
			'target_link',
			'target_page',
			'children_sort_field',
			'children_sort_dir',
			'children_limit',
			'children_inline',
		];
		$displayFieldNames = [
			'icon',
			'description',
		];
		$advancedFieldNames = [
			'override_title',
			'sync_status',
			'open_new_tab',
			'item_classes',
			'link_classes',
			'custom_attributes',
		];

		$knownNames = array_merge($primaryFieldNames, $displayFieldNames, $advancedFieldNames);
		/** @var array<string, Inputfield> $fieldsByName */
		$fieldsByName = [];
		/** @var list<Inputfield> $customFields */
		$customFields = [];

		/** @var InputfieldReactLink $linkField */
		$linkField = $modules->get('InputfieldReactLink');
		$linkField->attr('id+name', 'target_link');
		$linkField->label = $this->_('Link Target');
		$linkField->description = $this->_('Select a page, entry, URL, email, or phone number, and configure link options.');
		$linkField->icon = 'link';
		$linkField->columnWidth = 100;
		$linkField->showIf = 'node_type=link';
		$linkField->set('maxlength', 0);
		$linkField->removeAttr('maxlength');
		$linkField->linkTypes = ['page', 'entry', 'url', 'email', 'tel'];
		$linkField->defaultType = 'page';
		$linkField->enableLabel = false;
		$linkField->enableAriaLabel = false;
		$linkField->enableTarget = true;
		$linkField->enableRel = true;
		$linkField->enableAnchor = true;
		$linkField->enableQuery = true;
		$linkField->readOnly = $isLocked;
		$linkField->attr('data-rw-control', 'link');
		$linkField->set('rwControl', 'link');
		$linkField->set('linkConfig', [
			'types' => ['page', 'entry', 'url', 'email', 'tel'],
			'defaultType' => 'page',
			'enableLabel' => false,
			'enableAriaLabel' => false,
			'enableTarget' => true,
			'enableRel' => true,
			'enableAnchor' => true,
			'enableQuery' => true,
			'typeLabels' => [
				'entry' => $this->_('Content Entry'),
			],
		]);
		$linkField->set('linkValue', $normLink);
		$linkField->setAttribute('value', $normLink);
		$fieldsByName['target_link'] = $linkField;

		foreach ($wrapper->children() as $child) {
			if (!$child instanceof Inputfield) {
				continue;
			}
			$child->columnWidth = 100;
			$rawChildName = $child->attr('name');
			$childName = is_scalar($rawChildName) ? (string) $rawChildName : '';
			if (in_array($childName, $knownNames, true)) {
				$fieldsByName[$childName] = $child;
			} else {
				$customFields[] = $child;
			}
		}

		if (isset($fieldsByName['title'])) {
			$fieldsByName['title']->showIf = 'node_type!=divider';
			$fieldsByName['title']->requiredIf = 'node_type=heading|text';
		}
		foreach (['target_page', 'children_sort_field', 'children_sort_dir', 'children_limit', 'children_inline'] as $childrenFieldName) {
			if (isset($fieldsByName[$childrenFieldName])) {
				$fieldsByName[$childrenFieldName]->showIf = 'node_type=children';
				if ($childrenFieldName === 'target_page') {
					$fieldsByName[$childrenFieldName]->requiredIf = 'node_type=children';
				}
			}
		}
		if (isset($fieldsByName['target_page']) && !$this->wire()->user->hasPermission('page-edit')) {
			$fieldsByName['target_page']->set('inputfield', 'InputfieldSelect');
		}

		foreach ($primaryFieldNames as $pName) {
			if (isset($fieldsByName[$pName])) {
				$form->add($fieldsByName[$pName]);
			}
		}

		$form->add($parentSelect);

		$panelSelect = $this->buildPanelSelect($menu, $item);
		if ($panelSelect !== null) {
			if ($isLocked) {
				self::lockInputfield($panelSelect);
			}
			$form->add($panelSelect);
		}

		$hasDisplayValues = NavigationSelectorGuard::sanitizeIconName($item->getUnformatted('icon')) !== ''
			|| !self::isMultiLangValueEmpty($item->getUnformatted('description'));

		/** @var InputfieldFieldset $displaySection */
		$displaySection = $modules->get('InputfieldFieldset');
		$displaySection->attr('id+name', 'nav_section_display');
		$displaySection->label = $this->_('Display & Icon');
		$displaySection->icon = 'icons';
		$displaySection->columnWidth = 100;
		$displaySection->showIf = 'node_type!=divider';
		$displaySection->collapsed = $hasDisplayValues ? Inputfield::collapsedNo : Inputfield::collapsedYes;
		foreach ($displayFieldNames as $dName) {
			if (isset($fieldsByName[$dName])) {
				$displaySection->add($fieldsByName[$dName]);
			}
		}
		$form->add($displaySection);

		if ($customFields !== []) {
			/** @var InputfieldFieldset $customSection */
			$customSection = $modules->get('InputfieldFieldset');
			$customSection->attr('id+name', 'nav_section_custom');
			$customSection->label = $this->_('Custom Fields');
			$customSection->icon = 'sparkles';
			$customSection->columnWidth = 100;
			$customSection->collapsed = Inputfield::collapsedNo;
			foreach ($customFields as $customField) {
				$customField->columnWidth = 100;
				$customSection->add($customField);
			}
			$form->add($customSection);
		}

		/** @var InputfieldFieldset $advancedSection */
		$advancedSection = $modules->get('InputfieldFieldset');
		$advancedSection->attr('id+name', 'nav_section_advanced');
		$advancedSection->label = $this->_('Advanced');
		$advancedSection->icon = 'adjustments-horizontal';
		$advancedSection->columnWidth = 100;
		$advancedSection->collapsed = Inputfield::collapsedYes;
		foreach ($advancedFieldNames as $aName) {
			if (!isset($fieldsByName[$aName])) {
				continue;
			}
			$aField = $fieldsByName[$aName];
			$aField->columnWidth = 100;
			if ($aName === 'override_title' || $aName === 'sync_status' || $aName === 'link_classes') {
				$aField->showIf = 'node_type=link|children';
			} elseif ($aName === 'open_new_tab') {
				$aField->showIf = 'node_type=children';
			} elseif ($aName === 'custom_attributes') {
				$aField->showIf = 'node_type!=divider';
				$aField->set('keyPattern', NavigationSelectorGuard::ALLOWED_ATTRIBUTE_PATTERN);
				$aField->set('keyPatternMessage', $this->_('Only id, class, title, target, rel, lang, hreflang, download, aria-*, and safe data-* attributes are allowed.'));
			}
			$advancedSection->add($aField);
		}
		$form->add($advancedSection);

		/** @var InputfieldHidden $menuHidden */
		$menuHidden = $modules->get('InputfieldHidden');
		$menuHidden->attr('name', 'menu');
		$menuHidden->val($menu->handle);
		$form->add($menuHidden);

		/** @var InputfieldHidden $actionHidden */
		$actionHidden = $modules->get('InputfieldHidden');
		$actionHidden->attr('name', 'nav_action');
		$actionHidden->val('saveDrawerNode');
		$form->add($actionHidden);

		/** @var InputfieldHidden $idHidden */
		$idHidden = $modules->get('InputfieldHidden');
		$idHidden->attr('name', 'nav_node_id');
		$idHidden->val($isNew ? '' : $item->id);
		$form->add($idHidden);

		if ($isNew) {
			/** @var InputfieldHidden $draftHidden */
			$draftHidden = $modules->get('InputfieldHidden');
			$draftHidden->attr('name', '_entries_draft_id');
			$draftHidden->val($item->id);
			$form->add($draftHidden);
		}

		$extraInfo = [
			[
				'label' => $this->_('Menu'),
				'value' => $menu->handle,
				'mono' => true,
			],
		];
		if (!$isNew) {
			$extraInfo[] = [
				'label' => $this->_('Type'),
				'value' => (string) ($item->getUnformatted('node_type') ?: NodeType::Page->value),
				'mono' => true,
			];
		}

		$entries->editor()->attachEditorTabs($form, $item, $blueprint, [
			'isNew' => $isNew,
			'isSingle' => false,
			'sluggable' => false,
			'revisions' => false,
			'deletable' => !$isNew && $includeDelete,
			'canEdit' => true,
			'canDelete' => !$isNew && $includeDelete,
			'canPublish' => true,
			'showReferences' => false,
			'contentTitle' => $this->_('Content'),
			'extraInfo' => $extraInfo,
		]);

		$statusField = $form->getChildByName('_entries_item_status');
		if ($statusField instanceof InputfieldSelect) {
			$statusField->removeOption((string) (EntryItem::STATUS_PUBLISHED | EntryItem::STATUS_HIDDEN));
			$statusField->removeOption((string) (EntryItem::STATUS_PUBLISHED | EntryItem::STATUS_TRASH));
		}

		/** @var InputfieldSubmit $submit */
		$submit = $modules->get('InputfieldSubmit');
		$submit->attr('id+name', 'submit_save_node');
		$submit->val($this->_('Save Item'));
		$form->add($submit);

		return $form;
	}

	/**
	 * Serialize an `InputfieldForm` built by `buildForm()` for `ReactWorkspace/SchemaForm`.
	 *
	 * @param array<string, string> $errors
	 * @return array<string, mixed>
	 */
	public function serializeForm(
		InputfieldForm $form,
		Blueprint $blueprint,
		EntryItem $item,
		bool $isNew,
		array $errors = [],
	): array {
		$entries = $this->navigation->entries();
		$workspace = React::instance($this->navigation);
		$entries->forms()->renderReady($form, $blueprint);
		$isLocked = $blueprint->locked || (!$isNew && $item->hasStatus(EntryItem::STATUS_LOCKED));

		return $workspace->serializeForm($form, [
			'errors' => $errors,
			'dirtyGuard' => !$isLocked,
			'canMarkSaved' => !$isLocked,
			'presenceKey' => (!$isNew && trim((string) $item->id) !== '') ? ('entry:' . $blueprint->name . ':' . $item->id) : '',
		]);
	}

	/**
	 * Process a POST form submission for creating, saving, unlocking, or deleting a navigation node.
	 *
	 * @param array{afterAction?: string} $options
	 * @return array{action: 'saved'|'deleted'|'unlocked'|'error', errors: array<string, string>, message: string}
	 */
	public function processSubmission(
		EntryItem $item,
		Blueprint $blueprint,
		InputfieldForm $form,
		MenuDefinition $menu,
		WireInputData $post,
		bool $isNew,
		array $options = [],
	): array {
		$entries = $this->navigation->entries();
		$afterAction = (string) ($options['afterAction'] ?? '');

		if (!$isNew && NavigationSelectorGuard::scalarInput($post->get('_entries_delete_confirm')) === '1') {
			if (!$entries->can($blueprint, 'delete') || !$entries->canMutateItem($item, 'delete')) {
				return [
					'action' => 'error',
					'errors' => ['_entries_delete_confirm' => $this->_('You do not have permission to delete this record.')],
					'message' => '',
				];
			}
			if ($blueprint->locked || $item->hasStatus(EntryItem::STATUS_LOCKED)) {
				return [
					'action' => 'error',
					'errors' => ['_entries_delete_confirm' => $this->_('Locked records cannot be deleted.')],
					'message' => '',
				];
			}

			try {
				$this->navigation->deleteNode($item->id, true);
			} catch (\Throwable $e) {
				$errMsg = $this->formatPersistenceError($e, 'deleteNode', $this->_('Failed to delete navigation item. Please try again.'));
				return [
					'action' => 'error',
					'errors' => [
						'_entries_delete_confirm' => $errMsg,
						'_form' => $errMsg,
					],
					'message' => '',
				];
			}

			return [
				'action' => 'deleted',
				'errors' => [],
				'message' => $this->_('Deleted navigation item.'),
			];
		}

		$tabResult = $entries->editor()->handleEditorTabsPost($item, $blueprint, $form, $post, [
			'isNew' => $isNew,
			'isSingle' => false,
			'sluggable' => false,
			'revisions' => false,
			'deletable' => false,
			'canEdit' => true,
			'canDelete' => false,
			'canPublish' => true,
			'afterAction' => $afterAction,
		]);
		if ($tabResult['handled']) {
			if (($tabResult['action'] ?? '') === 'unlocked') {
				return [
					'action' => 'unlocked',
					'errors' => [],
					'message' => (string) ($tabResult['message'] ?? ''),
				];
			}

			$errMsg = (string) ($tabResult['error'] ?? '');
			return [
				'action' => 'error',
				'errors' => $errMsg !== '' ? ['_form' => $errMsg] : [],
				'message' => '',
			];
		}

		$errors = $this->populateFromInput($item, $blueprint, $form, $menu, $post);
		if ($errors === []) {
			try {
				$saved = $this->navigation->saveNode($item);
				if (!$saved) {
					return [
						'action' => 'error',
						'errors' => ['_form' => $this->_('Failed to save navigation item. Please try again.')],
						'message' => '',
					];
				}
				return [
					'action' => 'saved',
					'errors' => [],
					'message' => $this->_('Saved navigation item.'),
				];
			} catch (\Throwable $e) {
				return [
					'action' => 'error',
					'errors' => ['_form' => $this->formatPersistenceError($e, 'saveNode', $this->_('Failed to save navigation item. Please try again.'))],
					'message' => '',
				];
			}
		}

		return [
			'action' => 'error',
			'errors' => $errors,
			'message' => '',
		];
	}

	/**
	 * Populate `$item` from submitted POST data across the five UI modes (`link`, `children`, `heading`, `divider`, `text`).
	 *
	 * @param WireInputData|array<string, mixed> $postData
	 * @return array<string, string> Field validation errors keyed by field name
	 */
	public function populateFromInput(
		EntryItem $item,
		Blueprint $blueprint,
		InputfieldForm $form,
		MenuDefinition $menu,
		WireInputData|array $postData,
	): array {
		$entries = $this->navigation->entries();
		if ($postData instanceof WireInputData) {
			$inputData = $postData;
		} else {
			$rawArr = $postData;
			$inputData = new WireInputData($rawArr);
			$this->wire($inputData);
		}
		$rawSubmitted = $inputData->getArray();
		$prevAttrs = NavigationSelectorGuard::sanitizeAttributes($item->getUnformatted('custom_attributes'));
		$existingCustomType = strtolower(trim(NavigationSelectorGuard::scalarInput($item->getUnformatted('node_type'))));
		$errors = $entries->forms()->populateItemFromInput($item, $blueprint, $form, $inputData);

		$readPost = static fn (string $key): mixed => $rawSubmitted[$key] ?? null;
		$readScalar = static function (string $key) use ($rawSubmitted): ?string {
			$val = $rawSubmitted[$key] ?? null;
			return is_scalar($val) ? (string) $val : null;
		};

		$item->set('menu_handle', $menu->handle);
		$candidateParentId = trim($readScalar('parent_node_id') ?? '');
		$parentSelect = $form->getChildByName('parent_node_id');
		if (
			$candidateParentId === ''
			|| !Uuid::isValid($candidateParentId)
			|| ($parentSelect instanceof InputfieldSelect && !$parentSelect->isOption($candidateParentId))
		) {
			$newParentId = '';
		} else {
			$newParentId = $candidateParentId;
		}
		$item->set('parent_node_id', $newParentId);

		if ($readPost('icon') !== null) {
			$item->set('icon', NavigationSelectorGuard::sanitizeIconName($readPost('icon')));
		}

		$rawPostedMode = strtolower(trim($readScalar('node_type') ?? ''));
		unset($errors['node_type'], $errors['passive_kind']);

		if ($rawPostedMode === PassiveKind::Divider->value) {
			$item->set('panel_handle', '');
		} elseif ($readPost('panel_handle') !== null) {
			$item->set(
				'panel_handle',
				$newParentId === ''
					? NavigationSelectorGuard::sanitizePanelHandle($readPost('panel_handle'))
					: ''
			);
		}

		$rawTitleVal = $item->getUnformatted('title');
		$effectiveTitle = $rawTitleVal instanceof EntryLanguageValue
			? trim($rawTitleVal->getLanguageValue('default'))
			: trim((string) ($rawTitleVal ?? $item->get('title') ?? ''));

		if ($effectiveTitle === '') {
			unset($errors['title']);
		}

		if (in_array($rawPostedMode, PassiveKind::values(), true)) {
			$item->set('node_type', NodeType::Passive->value);
			$item->set('passive_kind', $rawPostedMode);
			unset($errors['target_link'], $errors['target_page']);

			if ($rawPostedMode !== PassiveKind::Divider->value && $effectiveTitle === '') {
				$errors['title'] = $this->_('Please enter a label for this heading or text item.');
			}
		} elseif ($rawPostedMode === NodeType::Children->value) {
			$item->set('node_type', NodeType::Children->value);
			unset($errors['target_link'], $errors['target_page']);

			$rawPostedTargetPage = $readPost('target_page');
			if ($rawPostedTargetPage !== null) {
				$parentPageId = PageTargetAdapter::extractPageIdFromValue($rawPostedTargetPage);
			} else {
				$parentPageId = PageTargetAdapter::extractPageId($item);
			}
			$item->set('target_page', $parentPageId);

			if ($parentPageId <= 0) {
				$errors['target_page'] = $this->_('Please select a parent page.');
			}

			$postedSortField = $readScalar('children_sort_field');
			if ($postedSortField !== null) {
				$item->set('children_sort_field', NavigationSelectorGuard::sanitizeSortField($postedSortField));
			} else {
				$item->set('children_sort_field', NavigationSelectorGuard::sanitizeSortField((string) ($item->get('children_sort_field') ?: 'sort')));
			}

			$postedSortDir = $readScalar('children_sort_dir');
			if ($postedSortDir !== null) {
				$item->set('children_sort_dir', NavigationSelectorGuard::sanitizeSortDirection($postedSortDir));
			} else {
				$item->set('children_sort_dir', NavigationSelectorGuard::sanitizeSortDirection((string) ($item->get('children_sort_dir') ?: 'asc')));
			}

			$postedLimit = $readScalar('children_limit');
			if ($postedLimit !== null && $postedLimit !== '') {
				$item->set('children_limit', max(1, min(100, (int) $postedLimit)));
			}

			$item->set('children_inline', NavigationSelectorGuard::toBool($readPost('children_inline')));

			$rawOpenNewTab = $readPost('open_new_tab');
			if ($rawOpenNewTab !== null) {
				$item->set('open_new_tab', NavigationSelectorGuard::toBool($rawOpenNewTab));
			}
		} elseif (
			$rawPostedMode !== ''
			&& $rawPostedMode === $existingCustomType
			&& NodeType::tryFromInput($rawPostedMode) === null
			&& !in_array($rawPostedMode, ['link', 'children', 'heading', 'divider', 'text'], true)
			&& preg_match('/^[a-z][a-z0-9_-]{0,63}$/', $rawPostedMode) === 1
		) {
			$item->set('node_type', $rawPostedMode);
			unset($errors['target_link'], $errors['target_page']);
		} else {
			unset($errors['target_link'], $errors['target_page']);
			$rawLink = $readPost('target_link') ?? NodePayloadMapper::hydrateLinkFieldFromNode($item);
			$normLink = InputfieldReactLink::normalizeValue($rawLink, 'page');
			$postedAttrs = NavigationSelectorGuard::sanitizeAttributes($item->getUnformatted('custom_attributes'));
			foreach (['rel'] as $attrKey) {
				$prevVal = $prevAttrs[$attrKey] ?? '';
				$postedVal = $postedAttrs[$attrKey] ?? '';
				$popoverVal = is_string($normLink[$attrKey] ?? null) ? trim($normLink[$attrKey]) : '';
				if ($popoverVal === $prevVal && $postedVal !== $prevVal) {
					$normLink[$attrKey] = $postedVal;
				}
			}
			NodePayloadMapper::applyLinkFieldToNode($item, $normLink);

			if (InputfieldReactLink::isEmptyValue($normLink) && $effectiveTitle === '') {
				$errors['target_link'] = $this->_('Please select a link target or enter a menu label.');
			}
		}

		if (!in_array($rawPostedMode, PassiveKind::values(), true)) {
			foreach (['override_title', 'sync_status'] as $toggleField) {
				$rawToggle = $readPost($toggleField);
				if ($rawToggle !== null) {
					$item->set($toggleField, NavigationSelectorGuard::toBool($rawToggle));
				}
			}
		}

		return $errors;
	}

	private function buildParentSelect(
		MenuDefinition $menu,
		EntryItem $item,
		bool $isNew,
		string $defaultParentId,
		?NavigationTree $preloadedTree = null,
	): InputfieldSelect {
		$modules = $this->wire()->modules;
		$rootLevelLabel = $this->_('— Root Level —');
		/** @var InputfieldSelect $parentSelect */
		$parentSelect = $modules->get('InputfieldSelect');
		$parentSelect->attr('name', 'parent_node_id');
		$parentSelect->attr('data-rw-control', 'combobox');
		$parentSelect->attr('placeholder', $rootLevelLabel);
		$parentSelect->set('rwControl', 'combobox');
		$parentSelect->set('clearable', true);
		$parentSelect->label = $this->_('Parent Item');
		$parentSelect->description = $this->_('Place this item at the top level or nest it under an existing menu item.');
		$parentSelect->icon = 'sitemap';
		$parentSelect->columnWidth = 100;
		$parentSelect->addOption('', $rootLevelLabel);

		$tree = $preloadedTree ?? $this->navigation->tree($menu->handle, [
			'includeHiddenNodes' => true,
			'includeHiddenPages' => true,
			'noCache' => false,
		]);

		$excludedParentIds = [];
		$itemSubtreeSpan = 0;
		if (!$isNew && trim((string) $item->id) !== '') {
			$excludedParentIds[strtolower($item->id)] = true;
			$existingNodeInTree = $tree->findById($item->id);
			if ($existingNodeInTree !== null) {
				$baseDepth = $existingNodeInTree->depth;
				$collectDescendants = static function (array $children) use (&$collectDescendants, &$excludedParentIds, &$itemSubtreeSpan, $baseDepth): void {
					foreach ($children as $childNode) {
						if ($childNode->entryItem() === null) {
							continue;
						}
						$excludedParentIds[strtolower($childNode->id)] = true;
						$span = $childNode->depth - $baseDepth;
						if ($span > $itemSubtreeSpan) {
							$itemSubtreeSpan = $span;
						}
						if ($childNode->hasChildren()) {
							$collectDescendants($childNode->children());
						}
					}
				};
				$collectDescendants($existingNodeInTree->children());
			}
		}

		foreach ($tree->flatten() as $candidate) {
			if ($candidate->entryItem() === null || !Uuid::isValid($candidate->id)) {
				continue;
			}
			if (isset($excludedParentIds[strtolower($candidate->id)])) {
				continue;
			}
			if ($candidate->depth + 1 + $itemSubtreeSpan >= $menu->maxDepth || $candidate->isDivider()) {
				continue;
			}
			$prefix = str_repeat('— ', $candidate->depth);
			$parentSelect->addOption($candidate->id, $prefix . $candidate->title);
		}
		$parentSelect->val((string) ($item->get('parent_node_id') ?: $defaultParentId));

		return $parentSelect;
	}

	private function buildPanelSelect(MenuDefinition $menu, EntryItem $item): ?InputfieldSelect
	{
		$rawPanelOptions = $this->navigation->panelOptions($menu);
		$panelOptions = [];
		foreach ($rawPanelOptions as $pKey => $pLabel) {
			$cleanPanelKey = NavigationSelectorGuard::sanitizePanelHandle($pKey);
			if ($cleanPanelKey === '' || !is_scalar($pLabel)) {
				continue;
			}
			$cleanPanelLabel = trim((string) $pLabel);
			if ($cleanPanelLabel !== '') {
				$panelOptions[$cleanPanelKey] = $cleanPanelLabel;
			}
		}
		$currentPanel = NavigationSelectorGuard::sanitizePanelHandle($item->getUnformatted('panel_handle'));
		if ($panelOptions === [] && $currentPanel === '') {
			return null;
		}

		$noneLabel = $this->_('— None (Standard Dropdown) —');
		/** @var InputfieldSelect $panelSelect */
		$panelSelect = $this->wire()->modules->get('InputfieldSelect');
		$panelSelect->attr('name', 'panel_handle');
		$panelSelect->attr('data-rw-control', 'combobox');
		$panelSelect->attr('placeholder', $noneLabel);
		$panelSelect->set('rwControl', 'combobox');
		$panelSelect->set('clearable', true);
		$panelSelect->label = $this->_('Attached Panel');
		$panelSelect->description = $this->_('Optional panel layout opened by this top-level navigation item.');
		$panelSelect->icon = 'layout-grid';
		$panelSelect->columnWidth = 100;
		$panelSelect->showIf = 'parent_node_id=, node_type!=divider';
		$panelSelect->addOption('', $noneLabel);
		foreach ($panelOptions as $pHandle => $pLabel) {
			$panelSelect->addOption($pHandle, $pLabel);
		}
		if ($currentPanel !== '' && !array_key_exists($currentPanel, $panelOptions)) {
			$panelSelect->addOption($currentPanel, sprintf($this->_('%s (Inactive / Missing)'), $currentPanel));
		}
		$panelSelect->val($currentPanel);

		return $panelSelect;
	}

	private static function lockInputfield(Inputfield $field): void
	{
		$field->attr('disabled', 'disabled');
		$field->set('disabled', true);
		$field->set('locked', true);
	}

	private static function resolveUiMode(EntryItem $item): string
	{
		$rawType = strtolower(trim(NavigationSelectorGuard::scalarInput($item->getUnformatted('node_type'))));
		if (
			$rawType !== ''
			&& NodeType::tryFromInput($rawType) === null
			&& preg_match('/^[a-z][a-z0-9_-]{0,63}$/', $rawType) === 1
		) {
			return $rawType;
		}

		$nodeType = NodeType::tryFromInput($rawType) ?? NodeType::Page;
		if ($nodeType === NodeType::Children) {
			return NodeType::Children->value;
		}
		if ($nodeType === NodeType::Passive) {
			return PassiveKind::fromInput($item->get('passive_kind'))->value;
		}

		return 'link';
	}

	private static function isMultiLangValueEmpty(mixed $raw): bool
	{
		if ($raw instanceof EntryLanguageValue) {
			$exported = $raw->exportToArray();
			$values = is_array($exported['values'] ?? null) ? $exported['values'] : [];
			foreach ($values as $val) {
				if (is_scalar($val) && trim((string) $val) !== '') {
					return false;
				}
			}

			return true;
		}
		if (is_array($raw)) {
			$values = is_array($raw['values'] ?? null) ? $raw['values'] : $raw;
			foreach ($values as $val) {
				if (is_scalar($val) && trim((string) $val) !== '') {
					return false;
				}
			}

			return true;
		}

		return !is_scalar($raw) || trim((string) $raw) === '';
	}

	/**
	 * Resolve slug-based `entry` targets to their canonical UUID before `InputfieldReactLink` hydration
	 * so `FormSchemaSerializer` can populate `linkConfig.selectedTarget` on initial render.
	 *
	 * @param array<string, mixed> $normLink
	 * @return array<string, mixed>
	 */
	private function resolveHydratedEntryLinkValue(array $normLink, \ProcessWire\Entries $entries): array
	{
		$type = isset($normLink['type']) && is_string($normLink['type']) ? strtolower(trim($normLink['type'])) : '';
		$resourceType = isset($normLink['resourceType']) && is_string($normLink['resourceType']) ? trim($normLink['resourceType']) : '';
		$resourceId = isset($normLink['resourceId']) && is_string($normLink['resourceId']) ? trim($normLink['resourceId']) : '';

		if ($type !== 'entry' || $resourceType === '' || $resourceId === '' || Uuid::isValid($resourceId)) {
			return $normLink;
		}
		if (strpbrk($resourceId, '=<>%*^$~|,') !== false || NavigationBlueprints::isInternalSystemType($entries, $resourceType)) {
			return $normLink;
		}

		$sanitizer = $this->wire()->sanitizer;
		$cleanType = $sanitizer->name($resourceType);
		if ($cleanType === '' || NavigationBlueprints::isInternalSystemType($entries, $cleanType)) {
			return $normLink;
		}

		$safeType = $sanitizer->selectorValue($cleanType);
		$safeSlug = $sanitizer->selectorValue($resourceId);
		try {
			$resolved = $entries->findOne("type={$safeType}, name={$safeSlug}, status=live");
			if (!$resolved instanceof EntryItem || $resolved->isNull()) {
				$resolved = $entries->findOne("type={$safeType}, name={$safeSlug}, status!=trash, include=all");
			}
		} catch (\Throwable) {
			return $normLink;
		}

		if (
			!$resolved instanceof EntryItem
			|| $resolved->isNull()
			|| $resolved->hasStatus(EntryItem::STATUS_TRASH)
			|| NavigationBlueprints::isInternalSystemType($entries, $resolved->type)
			|| $resolved->kind !== 'collection'
			|| (int) $resolved->page_id > 0
			|| $resolved->depth > 0
		) {
			return $normLink;
		}

		$user = $this->wire()->user;
		$blueprint = $entries->registry()->get($resolved->type);
		$canViewBlueprint = $blueprint instanceof Blueprint
			&& EntriesAccessPolicy::canAccessEmbeddedBlueprint($blueprint, $user, 'view', $entries);
		if (!$canViewBlueprint) {
			return $normLink;
		}
		if (!$resolved->isLive() && ($user->id <= 0 || $user->isGuest() || !$entries->can($resolved->type, 'view', $user))) {
			return $normLink;
		}

		$normLink['resourceType'] = $resolved->type;
		$normLink['resourceId'] = $resolved->id;

		return $normLink;
	}

	private function formatPersistenceError(\Throwable $e, string $action, string $fallback): string
	{
		if (NavigationSelectorGuard::isInternalException($e)) {
			if (!(bool) $this->wire()->config->demo) {
				$this->wire()->log->save('navigation', sprintf(
					'NodeEditorFormBuilder %s failed: [%s] %s',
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
}
