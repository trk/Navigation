<?php

declare(strict_types=1);

namespace Totoglu\Navigation\Resolution;

use Totoglu\Entries\Entity\EntryItem;
use Totoglu\Entries\Entity\Uuid;
use Totoglu\Entries\Schema\Blueprint;
use Totoglu\Entries\Schema\FieldSensitivityPolicy;
use Totoglu\Entries\Support\EntriesAccessPolicy;
use Totoglu\Navigation\Contracts\NodeTargetResolverInterface;
use Totoglu\Navigation\Schema\NavigationBlueprints;
use Totoglu\Navigation\Security\NavigationSelectorGuard;

use function ProcessWire\__;

/**
 * Resolves navigation nodes linked to a `Entries` `EntryItem` (`node_type = 'entry'`).
 */
final class EntryTargetAdapter implements NodeTargetResolverInterface
{
	public function supports(string $nodeType): bool
	{
		return $nodeType === 'entry';
	}

	public function resolve(EntryItem $rawNode, ResolutionContext $context): ResolvedTarget
	{
		$entryType = trim((string) $rawNode->get('target_entry_type'));
		$entryIdOrSlug = trim((string) $rawNode->get('target_entry_id'));
		$nodeTitle = trim((string) $rawNode->get('title'));
		$overrideTitle = (bool) $rawNode->get('override_title');
		$syncStatus = $rawNode->get('sync_status') === null ? true : (bool) $rawNode->get('sync_status');
		$suffix = NavigationSelectorGuard::sanitizeUrlSuffix((string) $rawNode->get('url_suffix'));

		if ($entryIdOrSlug === '') {
			return new ResolvedTarget(
				title: $nodeTitle !== '' ? $nodeTitle : ResolvedTarget::text(__('(Unlinked Entry)', __FILE__)),
				url: '#',
				visible: false,
				targetPublished: false,
				entryId: '',
				entryType: $entryType,
			);
		}

		if ($entryType !== '' && NavigationBlueprints::isInternalSystemType($context->entries, $entryType)) {
			return new ResolvedTarget(
				title: $nodeTitle !== '' ? $nodeTitle : ResolvedTarget::text(__('(Restricted Entry)', __FILE__)),
				url: '#',
				visible: false,
				targetPublished: false,
				entryId: '',
				entryType: '',
			);
		}

		if (strpbrk($entryIdOrSlug, '=<>%*^$~|,') !== false) {
			return new ResolvedTarget(
				title: $nodeTitle !== '' ? $nodeTitle : ResolvedTarget::text(__('(Invalid Entry Target)', __FILE__)),
				url: '#',
				visible: false,
				targetPublished: false,
				entryId: '',
				entryType: '',
			);
		}

		$targetEntry = null;
		if (Uuid::isValid($entryIdOrSlug)) {
			$lookupUuid = strtolower($entryIdOrSlug);
			$targetEntry = $context->preloadedEntries[$lookupUuid]
				?? (isset($context->queriedEntryKeys[$lookupUuid]) ? null : $context->entries->get($entryIdOrSlug));
		} elseif ($entryType !== '') {
			$cleanType = $context->sanitizer->name($entryType);
			if ($cleanType !== '' && !NavigationBlueprints::isInternalSystemType($context->entries, $cleanType)) {
				$pairKey = strtolower($cleanType) . ':' . strtolower($entryIdOrSlug);
				if (isset($context->preloadedEntries[$pairKey])) {
					$targetEntry = $context->preloadedEntries[$pairKey];
				} elseif (!isset($context->queriedEntryKeys[$pairKey])) {
					$safeType = $context->sanitizer->selectorValue($cleanType);
					$safeSlug = $context->sanitizer->selectorValue($entryIdOrSlug);
					$targetEntry = $context->entries->findOne("type={$safeType}, name={$safeSlug}, status=live");
					if (!$targetEntry instanceof EntryItem || $targetEntry->isNull()) {
						$targetEntry = $context->entries->findOne("type={$safeType}, name={$safeSlug}, status!=trash, include=all");
					}
				}
			}
		}

		if ($targetEntry instanceof EntryItem && !$targetEntry->isNull() && $entryType !== '' && strtolower($targetEntry->type) !== strtolower($entryType)) {
			return new ResolvedTarget(
				title: $nodeTitle !== '' ? $nodeTitle : ResolvedTarget::text(__('(Invalid Entry Target)', __FILE__)),
				url: '#',
				visible: false,
				targetPublished: false,
				entryId: '',
				entryType: $entryType,
			);
		}

		if (!$targetEntry instanceof EntryItem || $targetEntry->isNull() || $targetEntry->hasStatus(EntryItem::STATUS_TRASH)) {
			$missingLabel = Uuid::isValid($entryIdOrSlug)
				? ResolvedTarget::text(__('(Deleted Entry)', __FILE__))
				: sprintf(ResolvedTarget::text(__('(Missing Entry: %s)', __FILE__)), $entryIdOrSlug);

			return new ResolvedTarget(
				title: $nodeTitle !== '' ? $nodeTitle : $missingLabel,
				url: '#',
				visible: false,
				targetPublished: false,
				entryId: $entryIdOrSlug,
				entryType: $entryType,
			);
		}

		if (NavigationBlueprints::isInternalSystemType($context->entries, $targetEntry->type)) {
			return new ResolvedTarget(
				title: $nodeTitle !== '' ? $nodeTitle : ResolvedTarget::text(__('(Restricted Entry)', __FILE__)),
				url: '#',
				visible: false,
				targetPublished: false,
				entryId: '',
				entryType: '',
			);
		}

		if ($targetEntry->kind !== 'collection' || (int) $targetEntry->page_id > 0 || $targetEntry->depth > 0) {
			return new ResolvedTarget(
				title: $nodeTitle !== '' ? $nodeTitle : ResolvedTarget::text(__('(Restricted Entry)', __FILE__)),
				url: '#',
				visible: false,
				targetPublished: false,
				entryId: '',
				entryType: '',
			);
		}

		$isLive = $targetEntry->isLive();
		$user = $context->entries->wire()->user;
		$blueprint = $context->entries->registry()->get($targetEntry->type);
		$canViewBlueprint = $blueprint instanceof Blueprint
			&& EntriesAccessPolicy::canAccessEmbeddedBlueprint($blueprint, $user, 'view', $context->entries);
		$canViewNonLive = (int) $user->id > 0
			&& !$user->isGuest()
			&& $context->entries->can($targetEntry->type, 'view', $user);

		if (!$canViewBlueprint || (!$isLive && !$canViewNonLive)) {
			return new ResolvedTarget(
				title: $nodeTitle !== '' ? $nodeTitle : ResolvedTarget::text(__('(Restricted Entry)', __FILE__)),
				url: '#',
				visible: false,
				targetPublished: false,
				entryId: $targetEntry->id,
				entryType: $targetEntry->type,
			);
		}

		$isHiddenAllowed = $context->includeHiddenPages || !$targetEntry->isHidden();
		$targetOk = $isLive && $isHiddenAllowed;
		$rawEntryTitle = trim($targetEntry->title());
		$entryTitle = ($rawEntryTitle !== '' && !Uuid::isValid($rawEntryTitle) && strcasecmp($rawEntryTitle, $targetEntry->id) !== 0)
			? $rawEntryTitle
			: '';
		$entrySlug = trim((string) $targetEntry->name);
		$slugFallback = ($entrySlug !== '' && !Uuid::isValid($entrySlug)) ? $entrySlug : ResolvedTarget::text(__('(Untitled Entry)', __FILE__));

		if ($syncStatus && !$targetOk && !$context->includeHiddenNodes) {
			$hiddenFallback = $nodeTitle !== ''
				? $nodeTitle
				: ($entryTitle !== '' ? $entryTitle : $slugFallback);

			return new ResolvedTarget(
				title: $hiddenFallback,
				url: '#',
				visible: false,
				targetPublished: $isLive,
				entryId: $targetEntry->id,
				entryType: $targetEntry->type,
			);
		}

		$resolvedTitle = ($overrideTitle && $nodeTitle !== '')
			? $nodeTitle
			: ($entryTitle !== '' ? $entryTitle : $nodeTitle);

		$formattedPreview = $blueprint !== null ? $blueprint->formatPreviewUrl($targetEntry) : '';
		$slugField = $blueprint?->fields['slug'] ?? null;
		$rawSlug = ($slugField === null || (!FieldSensitivityPolicy::isSensitive($slugField) && $slugField->isViewableBy($user)))
			? $targetEntry->get('slug')
			: null;
		$slugSegment = (is_scalar($rawSlug) || $rawSlug instanceof \Stringable) && trim((string) $rawSlug) !== ''
			? (string) $rawSlug
			: ($targetEntry->name ?: $targetEntry->id);
		$previewUrl = $formattedPreview !== ''
			? $formattedPreview
			: '/' . rawurlencode($targetEntry->type) . '/' . rawurlencode((string) $slugSegment) . '/';

		$safePreviewUrl = NavigationSelectorGuard::sanitizeUrl($previewUrl);
		$combinedUrl = ($suffix !== '' && str_starts_with($suffix, '/') && str_ends_with($safePreviewUrl, '/'))
			? rtrim($safePreviewUrl, '/') . $suffix
			: $safePreviewUrl . $suffix;
		$resolvedUrl = NavigationSelectorGuard::sanitizeUrl($combinedUrl);

		return new ResolvedTarget(
			title: $resolvedTitle !== '' ? $resolvedTitle : $slugFallback,
			url: $resolvedUrl !== '' ? $resolvedUrl : '#',
			visible: $syncStatus ? $targetOk : true,
			targetPublished: $isLive,
			entryId: $targetEntry->id,
			entryType: $targetEntry->type,
		);
	}
}
