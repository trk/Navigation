<?php

declare(strict_types=1);

namespace Totoglu\Navigation\Resolution;

use Totoglu\Entries\Entity\EntryItem;
use Totoglu\Entries\Entity\Uuid;
use Totoglu\Navigation\Contracts\NodeTargetResolverInterface;
use Totoglu\Navigation\Schema\NavigationBlueprints;
use Totoglu\Navigation\Security\NavigationSelectorGuard;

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
				title: $nodeTitle !== '' ? $nodeTitle : '(Unlinked Entry)',
				url: '#',
				visible: false,
				targetPublished: false,
				entryId: '',
				entryType: $entryType,
			);
		}

		if ($entryType !== '' && NavigationBlueprints::isInternalSystemType($context->entries, $entryType)) {
			return new ResolvedTarget(
				title: $nodeTitle !== '' ? $nodeTitle : '(Restricted Entry)',
				url: '#',
				visible: false,
				targetPublished: false,
				entryId: '',
				entryType: '',
			);
		}

		$targetEntry = $context->preloadedEntries[strtolower($entryIdOrSlug)] ?? $context->entries->get($entryIdOrSlug);
		if ((!$targetEntry instanceof EntryItem || $targetEntry->isNull()) && $entryType !== '') {
			$safeType = $context->sanitizer->selectorValue($entryType);
			$safeSlug = $context->sanitizer->selectorValue($entryIdOrSlug);
			$targetEntry = $context->entries->findOne("type={$safeType}, name={$safeSlug}, include=all");
		}

		if (!$targetEntry instanceof EntryItem || $targetEntry->isNull() || $targetEntry->hasStatus(EntryItem::STATUS_TRASH)) {
			$missingLabel = Uuid::isValid($entryIdOrSlug)
				? '(Deleted Entry)'
				: sprintf('(Missing Entry: %s)', $entryIdOrSlug);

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
				title: $nodeTitle !== '' ? $nodeTitle : '(Restricted Entry)',
				url: '#',
				visible: false,
				targetPublished: false,
				entryId: '',
				entryType: '',
			);
		}

		$isLive = $targetEntry->isLive();
		$user = $context->entries->wire()->user;
		$canViewNonLive = (int) $user->id > 0
			&& !$user->isGuest()
			&& (
				$context->entries->can($targetEntry->type, 'view', $user)
				|| ($context->includeHiddenNodes && ($user->hasPermission('navigation') || $user->hasPermission('navigation-admin')))
			);

		if (!$isLive && !$canViewNonLive) {
			return new ResolvedTarget(
				title: $nodeTitle !== '' ? $nodeTitle : '(Restricted Entry)',
				url: '#',
				visible: false,
				targetPublished: false,
				entryId: $targetEntry->id,
				entryType: $targetEntry->type,
			);
		}

		$isHiddenAllowed = $context->includeHiddenPages || !$targetEntry->isHidden();
		$targetOk = $isLive && $isHiddenAllowed;
		$entryTitle = trim($targetEntry->title());
		$entrySlug = trim((string) $targetEntry->name);
		$slugFallback = ($entrySlug !== '' && !Uuid::isValid($entrySlug)) ? $entrySlug : '(Untitled Entry)';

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

		$blueprint = $targetEntry->getBlueprint() ?? $context->entries->registry()->get($targetEntry->type);
		$formattedPreview = $blueprint !== null ? $blueprint->formatPreviewUrl($targetEntry) : '';
		$previewUrl = $formattedPreview !== ''
			? $formattedPreview
			: '/' . rawurlencode($targetEntry->type) . '/' . rawurlencode((string) ($targetEntry->get('slug') ?: $targetEntry->name ?: $targetEntry->id)) . '/';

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
