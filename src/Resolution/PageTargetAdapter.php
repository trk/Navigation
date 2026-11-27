<?php

declare(strict_types=1);

namespace Totoglu\Navigation\Resolution;

use ProcessWire\NullPage;
use ProcessWire\Page;
use ProcessWire\PageArray;
use Totoglu\Entries\Entity\EntryItem;
use Totoglu\Navigation\Contracts\NodeTargetResolverInterface;
use Totoglu\Navigation\Security\NavigationSelectorGuard;

use function ProcessWire\__;

/**
 * Resolves navigation nodes linked to a ProcessWire `Page` (`node_type = 'page'`).
 */
final class PageTargetAdapter implements NodeTargetResolverInterface
{
	public function supports(string $nodeType): bool
	{
		return $nodeType === 'page';
	}

	/**
	 * Extract the raw target Page ID from an `EntryItem` without triggering a database query.
	 */
	public static function extractPageId(EntryItem $rawNode): int
	{
		return self::extractPageIdFromValue($rawNode->getUnformatted('target_page'));
	}

	/**
	 * Extract a non-negative ProcessWire `Page` ID from canonical `int`, `Page`, `PageArray`, or digit string values.
	 */
	public static function extractPageIdFromValue(mixed $raw): int
	{
		if (is_int($raw)) {
			return max(0, $raw);
		}
		if ($raw instanceof Page && !$raw instanceof NullPage) {
			return max(0, (int) $raw->id);
		}
		if ($raw instanceof PageArray) {
			$first = $raw->first();
			return $first instanceof Page && !$first instanceof NullPage ? max(0, (int) $first->id) : 0;
		}
		if (is_string($raw)) {
			$trimmed = trim($raw);
			if ($trimmed !== '' && strlen($trimmed) <= 24 && ctype_digit($trimmed)) {
				return (int) $trimmed;
			}
		}

		return 0;
	}

	public function resolve(EntryItem $rawNode, ResolutionContext $context): ResolvedTarget
	{
		$pageId = self::extractPageId($rawNode);

		$nodeTitle = trim((string) $rawNode->get('title'));
		$overrideTitle = (bool) $rawNode->get('override_title');
		$syncStatus = $rawNode->get('sync_status') === null ? true : (bool) $rawNode->get('sync_status');
		$suffix = NavigationSelectorGuard::sanitizeUrlSuffix((string) $rawNode->get('url_suffix'));

		if ($pageId <= 0) {
			return new ResolvedTarget(
				title: $nodeTitle !== '' ? $nodeTitle : ResolvedTarget::text(__('(Unlinked Page)', __FILE__)),
				url: '#',
				visible: false,
				targetPublished: false,
				pageId: 0,
			);
		}

		$page = $context->preloadedPages[$pageId]
			?? (isset($context->queriedPageIds[$pageId]) ? null : $context->pages->get($pageId));
		if (!$page instanceof Page || $page instanceof NullPage || !$page->id || $page->isTrash()) {
			return new ResolvedTarget(
				title: $nodeTitle !== '' ? $nodeTitle : sprintf(ResolvedTarget::text(__('(Missing Page #%d)', __FILE__)), $pageId),
				url: '#',
				visible: false,
				targetPublished: false,
				pageId: $pageId,
			);
		}

		$isViewable = NavigationSelectorGuard::isAllowedNavigationPage($page, $context->pages->wire()->config)
			&& $page->viewable(false);

		if (!$isViewable) {
			return new ResolvedTarget(
				title: $nodeTitle !== '' ? $nodeTitle : sprintf(ResolvedTarget::text(__('(Restricted Page #%d)', __FILE__)), (int) $page->id),
				url: '#',
				visible: false,
				targetPublished: false,
				pageId: (int) $page->id,
			);
		}

		$isPublished = !$page->isUnpublished();
		$isHiddenAllowed = $context->includeHiddenPages || !$page->isHidden();
		$targetOk = $isPublished && $isHiddenAllowed;

		$pageTitle = NavigationSelectorGuard::decodePageTitle($page);
		$resolvedTitle = ($overrideTitle && $nodeTitle !== '')
			? $nodeTitle
			: ($pageTitle !== '' ? $pageTitle : $nodeTitle);

		$baseUrl = $context->pageUrl($page);
		$combinedUrl = ($suffix !== '' && str_starts_with($suffix, '/') && str_ends_with($baseUrl, '/'))
			? rtrim($baseUrl, '/') . $suffix
			: $baseUrl . $suffix;
		$resolvedUrl = NavigationSelectorGuard::sanitizeUrl($combinedUrl);

		return new ResolvedTarget(
			title: $resolvedTitle !== '' ? $resolvedTitle : $page->name,
			url: $resolvedUrl !== '' ? $resolvedUrl : '/',
			visible: $syncStatus ? $targetOk : true,
			targetPublished: $isPublished,
			pageId: (int) $page->id,
		);
	}
}
