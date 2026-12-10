<?php

declare(strict_types=1);

namespace Totoglu\Navigation\Hierarchy;

use ProcessWire\Entries;
use ProcessWire\InputfieldReactLink;
use ProcessWire\Page;
use ProcessWire\Wire;
use ProcessWire\WireException;
use Totoglu\Entries\Entity\EntryItem;
use Totoglu\Entries\Entity\Uuid;
use Totoglu\Entries\Language\EntryLanguageValue;
use Totoglu\Entries\Schema\Blueprint;
use Totoglu\Entries\Support\EntriesAccessPolicy;
use Totoglu\Navigation\Entity\MenuDefinition;
use Totoglu\Navigation\Entity\NodeType;
use Totoglu\Navigation\Entity\PassiveKind;
use Totoglu\Navigation\Resolution\PageTargetAdapter;
use Totoglu\Navigation\Schema\NavigationBlueprints;
use Totoglu\Navigation\Security\NavigationSelectorGuard;

/**
 * Pure mapper and validator translating between virtual UI `InputfieldReactLink` payloads,
 * untrusted external node fields, and canonical indexed `navigation-nodes` fields.
 */
final class NodePayloadMapper extends Wire
{
	public function __construct(
		private readonly Entries $entries,
	) {
		parent::__construct();
		if (!$this->wire()) {
			$this->entries->wire($this);
		}
	}

	/**
	 * Single write seam enforcing schema-allowed fields, status bitmask clamping,
	 * target viewability and hidden/internal blueprint restrictions, URL/selector/attribute
	 * sanitization, and fallback titles without persisting virtual `target_link` state.
	 *
	 * @param (callable(string): bool)|null $customTypeChecker
	 */
	public function normalizeAndValidateNode(
		EntryItem $node,
		MenuDefinition $menu,
		bool $applyFallbackTitle = true,
		?callable $customTypeChecker = null,
	): void {
		$allowedFields = array_fill_keys(
			array_keys(NavigationSelectorGuard::filterAllowedNodeFields(
				array_fill_keys([...NavigationBlueprints::baseNodeFieldNames(), ...array_keys($menu->fields)], true),
				$menu
			)),
			true
		);
		foreach (array_keys($node->getArray()) as $fieldKey) {
			if (!isset($allowedFields[$fieldKey])) {
				$node->remove($fieldKey);
			}
		}

		$lockBit = $node->status & EntryItem::STATUS_LOCKED;
		$unpublishedMask = EntryItem::STATUS_PUBLISHED | EntryItem::STATUS_UNPUBLISHED;
		$node->status = ((($node->status & (EntryItem::STATUS_UNPUBLISHED | EntryItem::STATUS_HIDDEN)) !== 0)
			? $unpublishedMask
			: EntryItem::STATUS_PUBLISHED) | $lockBit;

		$rawNodeType = strtolower(trim(NavigationSelectorGuard::scalarInput($node->get('node_type'))));
		$builtInNodeType = NodeType::tryFromInput($rawNodeType);
		$nodeType = null;

		if (
			$builtInNodeType === null
			&& $rawNodeType !== ''
			&& preg_match('/^[a-z][a-z0-9_-]{0,63}$/', $rawNodeType) === 1
			&& $customTypeChecker !== null
			&& $customTypeChecker($rawNodeType)
		) {
			$node->set('node_type', $rawNodeType);
		} else {
			$nodeType = $builtInNodeType ?? NodeType::Page;
			$node->set('node_type', $nodeType->value);
		}

		$resolvedPage = null;
		$resolvedEntry = null;

		if ($nodeType === NodeType::Page || $nodeType === NodeType::Children) {
			$resolvedPage = $this->resolveAndAssignPageTarget($node);
		} elseif ($nodeType === NodeType::Entry) {
			$resolvedEntry = $this->resolveAndAssignEntryTarget($node);
		}

		$this->sanitizeCustomUrl($node, $nodeType);

		if ($node->get('url_suffix') !== null) {
			$node->set('url_suffix', NavigationSelectorGuard::sanitizeUrlSuffix((string) $node->get('url_suffix')));
		}

		if ($node->get('children_sort_field') !== null) {
			$node->set('children_sort_field', NavigationSelectorGuard::sanitizeSortField((string) $node->get('children_sort_field')));
		}

		if ($node->get('children_sort_dir') !== null) {
			$node->set('children_sort_dir', NavigationSelectorGuard::sanitizeSortDirection((string) $node->get('children_sort_dir')));
		}

		$rawLimit = $node->get('children_limit');
		if ($rawLimit !== null && $rawLimit !== '') {
			$node->set('children_limit', is_numeric($rawLimit) ? max(1, min(100, (int) $rawLimit)) : 25);
		}

		if ($node->get('children_inline') !== null) {
			$node->set('children_inline', NavigationSelectorGuard::toBool($node->get('children_inline')));
		}

		if ($node->get('passive_kind') !== null) {
			$node->set('passive_kind', PassiveKind::fromInput($node->get('passive_kind'))->value);
		}

		if ($node->getUnformatted('icon') !== null) {
			$node->set('icon', NavigationSelectorGuard::sanitizeIconName($node->getUnformatted('icon')));
		}

		if ($node->getUnformatted('panel_handle') !== null) {
			$node->set('panel_handle', NavigationSelectorGuard::sanitizePanelHandle($node->getUnformatted('panel_handle')));
		}

		$rawDescVal = $node->getUnformatted('description');
		if (is_array($rawDescVal)) {
			$rawDescVal = EntryLanguageValue::importFromArray($rawDescVal);
			$this->wire($rawDescVal);
			$node->set('description', $rawDescVal);
		}

		if ($node->get('item_classes') !== null) {
			$node->set('item_classes', implode(' ', NavigationSelectorGuard::parseCssClasses($node->get('item_classes'))));
		}
		if ($node->get('link_classes') !== null) {
			$node->set('link_classes', implode(' ', NavigationSelectorGuard::parseCssClasses($node->get('link_classes'))));
		}

		if ($node->getUnformatted('custom_attributes') !== null) {
			$node->set('custom_attributes', NavigationSelectorGuard::sanitizeKeyValueAttributes($node->getUnformatted('custom_attributes')));
		}

		foreach ($menu->fields as $customKey => $customDef) {
			if (!is_array($customDef) || empty($customDef['useLanguages'])) {
				continue;
			}
			$rawCustomVal = $node->getUnformatted($customKey);
			if (is_array($rawCustomVal)) {
				$hydratedCustom = EntryLanguageValue::importFromArray($rawCustomVal);
				$this->wire($hydratedCustom);
				$node->set($customKey, $hydratedCustom);
			}
		}

		$this->normalizeTitle($node, $nodeType, $resolvedPage, $resolvedEntry, $applyFallbackTitle);
	}

	/**
	 * Hydrate a virtual `InputfieldReactLink` payload from canonical node fields.
	 *
	 * @return array<string, mixed>
	 */
	public static function hydrateLinkFieldFromNode(EntryItem $node): array
	{
		$nodeType = NodeType::tryFromInput($node->get('node_type')) ?? NodeType::Page;
		if (!$nodeType->isLinkLike()) {
			return InputfieldReactLink::normalizeValue(null, 'page');
		}

		$rawSuffix = NavigationSelectorGuard::sanitizeUrlSuffix((string) ($node->get('url_suffix') ?? ''));
		$query = '';
		$anchor = '';
		if ($rawSuffix !== '') {
			$withoutHash = $rawSuffix;
			if (str_contains($rawSuffix, '#')) {
				[$withoutHash, $anchor] = explode('#', $rawSuffix, 2);
			}
			if (str_starts_with($withoutHash, '?')) {
				$query = substr($withoutHash, 1);
			}
		}

		$target = (bool) $node->get('open_new_tab') ? '_blank' : '_self';
		$sanitizedAttrs = NavigationSelectorGuard::sanitizeAttributes($node->getUnformatted('custom_attributes'));
		$rel = $sanitizedAttrs['rel'] ?? '';

		if ($nodeType === NodeType::Page) {
			return InputfieldReactLink::normalizeValue([
				'type' => 'page',
				'pageId' => PageTargetAdapter::extractPageId($node),
				'query' => $query,
				'anchor' => $anchor,
				'target' => $target,
				'rel' => $rel,
			], 'page');
		}

		if ($nodeType === NodeType::Entry) {
			return InputfieldReactLink::normalizeValue([
				'type' => 'entry',
				'resourceType' => trim((string) $node->get('target_entry_type')),
				'resourceId' => trim((string) $node->get('target_entry_id')),
				'query' => $query,
				'anchor' => $anchor,
				'target' => $target,
				'rel' => $rel,
			], 'entry');
		}

		$rawCustomUrl = $node->getUnformatted('custom_url');
		$rawUrl = $rawCustomUrl instanceof EntryLanguageValue
			? trim($rawCustomUrl->getLanguageValue('default'))
			: trim((string) ($rawCustomUrl ?? ''));

		if (stripos($rawUrl, 'mailto:') === 0) {
			$mailBody = substr($rawUrl, 7);
			$mailQuery = $query;
			if (str_contains($mailBody, '?')) {
				[$mailBody, $mailQuery] = explode('?', $mailBody, 2);
			}
			return InputfieldReactLink::normalizeValue([
				'type' => 'email',
				'url' => $mailBody,
				'query' => $mailQuery,
				'target' => $target,
				'rel' => $rel,
			], 'email');
		}

		if (stripos($rawUrl, 'tel:') === 0) {
			return InputfieldReactLink::normalizeValue([
				'type' => 'tel',
				'url' => substr($rawUrl, 4),
				'target' => $target,
				'rel' => $rel,
			], 'tel');
		}

		if ($rawUrl === '' || $rawUrl === '#') {
			return InputfieldReactLink::normalizeValue([
				'type' => 'url',
				'url' => '',
				'query' => $query,
				'anchor' => $anchor,
				'target' => $target,
				'rel' => $rel,
			], 'url');
		}

		$baseUrl = $rawUrl;
		$urlQuery = $query;
		$urlAnchor = $anchor;

		if (!str_starts_with($baseUrl, '#')) {
			if (str_contains($baseUrl, '#')) {
				[$baseUrl, $rawHash] = explode('#', $baseUrl, 2);
				if ($urlAnchor === '') {
					$urlAnchor = $rawHash;
				}
			}
			if (str_contains($baseUrl, '?')) {
				[$beforeQ, $rawQ] = explode('?', $baseUrl, 2);
				if ($beforeQ !== '') {
					$baseUrl = $beforeQ;
					if ($urlQuery === '') {
						$urlQuery = $rawQ;
					}
				}
			}
		}

		return InputfieldReactLink::normalizeValue([
			'type' => 'url',
			'url' => $baseUrl === '#' ? '' : $baseUrl,
			'query' => $urlQuery,
			'anchor' => $urlAnchor,
			'target' => $target,
			'rel' => $rel,
		], 'url');
	}

	/**
	 * Project an `InputfieldReactLink` payload onto the node's canonical indexed target fields
	 * without leaving transient `target_link` state attached to the saved item.
	 */
	public static function applyLinkFieldToNode(EntryItem $node, mixed $rawLink): void
	{
		$norm = InputfieldReactLink::normalizeValue($rawLink, 'page');
		$suffix = '';
		if ($norm['query'] !== '') {
			$suffix .= '?' . ltrim($norm['query'], '?&');
		}
		if ($norm['anchor'] !== '') {
			$suffix .= '#' . ltrim($norm['anchor'], '#');
		}

		$node->set('open_new_tab', $norm['target'] === '_blank');

		$attrs = NavigationSelectorGuard::sanitizeAttributes($node->getUnformatted('custom_attributes'));
		if ($norm['rel'] !== '') {
			$attrs['rel'] = $norm['rel'];
		} else {
			unset($attrs['rel']);
		}
		$node->set('custom_attributes', NavigationSelectorGuard::sanitizeKeyValueAttributes($attrs));

		switch ($norm['type']) {
			case 'page':
				$node->set('node_type', NodeType::Page->value);
				$node->set('target_page', $norm['pageId']);
				$node->set('url_suffix', $suffix);
				break;

			case 'entry':
				$node->set('node_type', NodeType::Entry->value);
				$node->set('target_entry_type', $norm['resourceType']);
				$node->set('target_entry_id', $norm['resourceId']);
				$node->set('url_suffix', $suffix);
				break;

			case 'email':
				$node->set('node_type', NodeType::Url->value);
				$cleanMail = trim((string) preg_replace('/^mailto:/i', '', $norm['url']));
				$href = $cleanMail !== ''
					? ('mailto:' . $cleanMail . ($norm['query'] !== '' ? '?' . ltrim($norm['query'], '?') : ''))
					: '#';
				self::assignCustomUrlValue($node, $href);
				$node->set('url_suffix', '');
				break;

			case 'tel':
				$node->set('node_type', NodeType::Url->value);
				$dial = (string) preg_replace('/[^0-9+]/', '', (string) preg_replace('/^tel:/i', '', $norm['url']));
				self::assignCustomUrlValue($node, $dial !== '' ? ('tel:' . $dial) : '#');
				$node->set('url_suffix', '');
				break;

			case 'url':
			default:
				$node->set('node_type', NodeType::Url->value);
				if ($norm['url'] !== '') {
					$combined = str_starts_with($norm['url'], '#')
						? $norm['url']
						: self::appendQueryAndAnchor($norm['url'], $norm['query'], $norm['anchor']);
				} elseif ($norm['anchor'] !== '') {
					$combined = '#' . ltrim($norm['anchor'], '#');
				} else {
					$combined = '#';
				}
				self::assignCustomUrlValue($node, $combined);
				$node->set('url_suffix', '');
				break;
		}
	}

	private function resolveAndAssignPageTarget(EntryItem $node): ?Page
	{
		$rawTarget = $node->getUnformatted('target_page');
		$extractedId = PageTargetAdapter::extractPageIdFromValue($rawTarget);
		$candidate = null;
		if ($extractedId > 0) {
			$candidate = $extractedId;
		} elseif (is_string($rawTarget)) {
			$trimmedCandidate = trim($rawTarget);
			if ($trimmedCandidate !== '' && $trimmedCandidate !== '0' && !is_numeric($trimmedCandidate)) {
				$candidate = $trimmedCandidate;
			}
		}

		if ($candidate === null) {
			$node->set('target_page', 0);
			return null;
		}

		$resolvedPage = NavigationSelectorGuard::resolveViewablePage($this->wire()->pages, $this->wire()->sanitizer, $candidate);
		if ($resolvedPage === null) {
			throw new WireException($this->_('Target page does not exist or is not viewable.'));
		}
		$node->set('target_page', (int) $resolvedPage->id);

		return $resolvedPage;
	}

	private function resolveAndAssignEntryTarget(EntryItem $node): ?EntryItem
	{
		$targetEntryType = trim((string) $node->get('target_entry_type'));
		$targetEntryId = trim((string) $node->get('target_entry_id'));

		if ($targetEntryType !== '' && NavigationBlueprints::isInternalSystemType($this->entries, $targetEntryType)) {
			throw new WireException($this->_('Internal system blueprints cannot be linked as navigation items.'));
		}

		if ($targetEntryId === '') {
			return null;
		}

		if (strpbrk($targetEntryId, '=<>%*^$~|,') !== false) {
			throw new WireException($this->_('Invalid target entry identifier.'));
		}

		if (NavigationBlueprints::isInternalSystemType($this->entries, $targetEntryId)) {
			throw new WireException($this->_('Internal system blueprints cannot be linked as navigation items.'));
		}

		$candidateEntry = null;
		$sanitizer = $this->wire()->sanitizer;
		if (Uuid::isValid($targetEntryId)) {
			$candidateEntry = $this->entries->get($targetEntryId);
		} elseif ($targetEntryType !== '') {
			$cleanType = $sanitizer->name($targetEntryType);
			if ($cleanType === '' || NavigationBlueprints::isInternalSystemType($this->entries, $cleanType)) {
				throw new WireException($this->_('Internal system blueprints cannot be linked as navigation items.'));
			}
			$safeType = $sanitizer->selectorValue($cleanType);
			$safeRef = $sanitizer->selectorValue($targetEntryId);
			try {
				$candidateEntry = $this->entries->findOne("type={$safeType}, name={$safeRef}, status=live");
				if (!$candidateEntry instanceof EntryItem || $candidateEntry->isNull()) {
					$candidateEntry = $this->entries->findOne("type={$safeType}, name={$safeRef}, status!=trash, include=all");
				}
			} catch (\Throwable $e) {
				if (!(bool) $this->wire()->config->demo) {
					$this->wire()->log->error(sprintf(
						"Navigation: Entry lookup failed for '%s:%s': %s",
						$targetEntryType,
						$targetEntryId,
						$e->getMessage()
					));
				}
				$candidateEntry = null;
			}
		}

		if ($candidateEntry instanceof EntryItem && !$candidateEntry->isNull() && !$candidateEntry->hasStatus(EntryItem::STATUS_TRASH)) {
			if (NavigationBlueprints::isInternalSystemType($this->entries, $candidateEntry->type)) {
				throw new WireException($this->_('Internal system blueprints cannot be linked as navigation items.'));
			}
			if ($candidateEntry->kind !== 'collection' || (int) $candidateEntry->page_id > 0 || $candidateEntry->depth > 0) {
				throw new WireException($this->_('Only standalone collection entries can be linked as navigation items.'));
			}
			if ($targetEntryType !== '' && strtolower($candidateEntry->type) !== strtolower($targetEntryType)) {
				throw new WireException($this->_('Target entry does not match target entry type.'));
			}

			$user = $this->wire()->user;
			$blueprint = $this->entries->registry()->get($candidateEntry->type);
			$canViewBlueprint = $blueprint instanceof Blueprint
				&& EntriesAccessPolicy::canAccessEmbeddedBlueprint($blueprint, $user, 'view', $this->entries);
			if (
				$canViewBlueprint
				&& ($candidateEntry->isLive() || ($user->id > 0 && !$user->isGuest() && $this->entries->can($candidateEntry->type, 'view', $user)))
			) {
				return $candidateEntry;
			}

			return null;
		}

		return null;
	}

	private function sanitizeCustomUrl(EntryItem $node, ?NodeType $nodeType): void
	{
		$rawCustomUrl = $node->getUnformatted('custom_url');
		if (is_array($rawCustomUrl)) {
			$rawCustomUrl = EntryLanguageValue::importFromArray($rawCustomUrl);
			$this->wire($rawCustomUrl);
		}
		if ($rawCustomUrl instanceof EntryLanguageValue) {
			$exported = $rawCustomUrl->exportToArray();
			foreach ($exported['values'] as $localeKey => $localeUrl) {
				$trimmedLocaleUrl = trim((string) $localeUrl);
				if ($trimmedLocaleUrl !== '') {
					$rawCustomUrl->setLanguageValue($localeKey, NavigationSelectorGuard::sanitizeUrl($trimmedLocaleUrl));
				}
			}
			if ($nodeType === NodeType::Url && trim($rawCustomUrl->getLanguageValue('default')) === '') {
				$rawCustomUrl->setLanguageValue('default', '#');
			}
			$node->set('custom_url', $rawCustomUrl);
			return;
		}

		$trimmedUrl = trim((string) ($rawCustomUrl ?? ''));
		if ($trimmedUrl !== '') {
			$node->set('custom_url', NavigationSelectorGuard::sanitizeUrl($trimmedUrl));
		} elseif ($nodeType === NodeType::Url) {
			$node->set('custom_url', '#');
		}
	}

	private function normalizeTitle(
		EntryItem $node,
		?NodeType $nodeType,
		?Page $resolvedPage,
		?EntryItem $resolvedEntry,
		bool $applyFallbackTitle,
	): void {
		$rawTitleVal = $node->getUnformatted('title');
		if (is_array($rawTitleVal)) {
			$rawTitleVal = EntryLanguageValue::importFromArray($rawTitleVal);
			$this->wire($rawTitleVal);
			$node->set('title', $rawTitleVal);
		}

		$currentTitle = $rawTitleVal instanceof EntryLanguageValue
			? trim($rawTitleVal->getLanguageValue('default'))
			: trim((string) ($rawTitleVal ?? $node->get('title') ?? ''));
		if ($currentTitle !== '') {
			return;
		}

		$resolvedTitle = '';
		if (($nodeType === NodeType::Page || $nodeType === NodeType::Children) && $resolvedPage instanceof Page) {
			$resolvedTitle = NavigationSelectorGuard::decodePageTitle($resolvedPage);
		} elseif ($nodeType === NodeType::Entry && $resolvedEntry instanceof EntryItem) {
			$entryTitle = trim($resolvedEntry->title());
			if ($entryTitle !== '' && !Uuid::isValid($entryTitle) && strcasecmp($entryTitle, $resolvedEntry->id) !== 0) {
				$resolvedTitle = $entryTitle;
			} else {
				$entryName = trim((string) $resolvedEntry->name);
				$resolvedTitle = ($entryName !== '' && !Uuid::isValid($entryName)) ? $entryName : '';
			}
		} elseif ($applyFallbackTitle && $nodeType !== null) {
			$resolvedTitle = match ($nodeType) {
				NodeType::Url => $this->resolveUrlFallbackTitle($node),
				NodeType::Passive => '---',
				NodeType::Children => $this->_('Page Children'),
				NodeType::Entry => '',
				NodeType::Page => $this->_('(Unlinked Page)'),
			};
		}

		if ($resolvedTitle === '') {
			return;
		}

		if ($rawTitleVal instanceof EntryLanguageValue) {
			$rawTitleVal->setLanguageValue('default', $resolvedTitle);
			$node->set('title', $rawTitleVal);
		} else {
			$node->set('title', $resolvedTitle);
		}
	}

	private function resolveUrlFallbackTitle(EntryItem $node): string
	{
		$rawUrlAfterSanitize = $node->getUnformatted('custom_url');
		$safeUrl = $rawUrlAfterSanitize instanceof EntryLanguageValue
			? trim($rawUrlAfterSanitize->getLanguageValue('default'))
			: trim((string) ($rawUrlAfterSanitize ?? ''));

		return $safeUrl !== '' ? $safeUrl : $this->_('Link');
	}

	private static function assignCustomUrlValue(EntryItem $node, string $defaultValue): void
	{
		$existing = $node->getUnformatted('custom_url');
		if ($existing instanceof EntryLanguageValue) {
			$existing->setLanguageValue('default', $defaultValue);
			$node->trackChange('custom_url');
			$node->set('custom_url', $existing);
			return;
		}

		$node->set('custom_url', $defaultValue);
	}

	private static function appendQueryAndAnchor(string $baseHref, string $query, string $anchor): string
	{
		if ($baseHref === '') {
			return '';
		}

		$existingAnchor = '';
		$baseWithoutHash = $baseHref;
		if (str_contains($baseHref, '#')) {
			[$baseWithoutHash, $existingAnchor] = explode('#', $baseHref, 2);
		}

		$cleanQuery = ltrim(trim($query), '?&');
		if ($cleanQuery !== '') {
			$cleanQuery = (string) preg_replace('/[\x00-\x20\x7F]+/', '', $cleanQuery);
			if ($cleanQuery !== '') {
				$sep = str_contains($baseWithoutHash, '?') ? '&' : '?';
				$baseWithoutHash .= $sep . $cleanQuery;
			}
		}

		$cleanAnchor = ltrim(trim($anchor), '#');
		$cleanAnchor = (string) preg_replace('/[^a-zA-Z0-9_\-.:]/', '', $cleanAnchor);
		$finalAnchor = $cleanAnchor !== '' ? $cleanAnchor : $existingAnchor;

		return $finalAnchor !== ''
			? $baseWithoutHash . '#' . $finalAnchor
			: $baseWithoutHash;
	}
}
