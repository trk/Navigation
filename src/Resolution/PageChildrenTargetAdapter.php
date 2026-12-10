<?php

declare(strict_types=1);

namespace Totoglu\Navigation\Resolution;

use ProcessWire\NullPage;
use ProcessWire\Page;
use Totoglu\Entries\Entity\EntryItem;
use Totoglu\Navigation\Contracts\NodeTargetResolverInterface;
use Totoglu\Navigation\Entity\NavigationNode;
use Totoglu\Navigation\Security\NavigationSelectorGuard;

use function ProcessWire\__;

/**
 * Resolves `Page Children` nodes (`node_type = 'children'`) into parent link metadata and expanded child `NavigationNode` items.
 */
final class PageChildrenTargetAdapter implements NodeTargetResolverInterface
{
	public function supports(string $nodeType): bool
	{
		return $nodeType === 'children';
	}

	public function resolve(EntryItem $rawNode, ResolutionContext $context): ResolvedTarget
	{
		$parentPageId = PageTargetAdapter::extractPageId($rawNode);
		$nodeTitle = trim((string) $rawNode->get('title'));
		$overrideTitle = (bool) $rawNode->get('override_title');
		$syncStatus = $rawNode->get('sync_status') === null ? true : (bool) $rawNode->get('sync_status');
		$isInline = (bool) $rawNode->get('children_inline');

		if ($parentPageId <= 0) {
			return new ResolvedTarget(
				title: $nodeTitle !== '' ? $nodeTitle : ResolvedTarget::text(__('(Unlinked Page)', __FILE__)),
				url: '#',
				visible: false,
				targetPublished: false,
				isPassive: $isInline,
				passiveKind: $isInline ? 'inline' : '',
				pageId: 0,
			);
		}

		$parentPage = $context->preloadedPages[$parentPageId]
			?? (isset($context->queriedPageIds[$parentPageId]) ? null : $context->pages->get($parentPageId));
		if (
			!$parentPage instanceof Page
			|| $parentPage instanceof NullPage
			|| !$parentPage->id
			|| $parentPage->isTrash()
			|| $parentPage->hasStatus(Page::statusDeleted)
		) {
			return new ResolvedTarget(
				title: $nodeTitle !== '' ? $nodeTitle : sprintf(ResolvedTarget::text(__('(Missing Page #%d)', __FILE__)), $parentPageId),
				url: '#',
				visible: false,
				targetPublished: false,
				isPassive: $isInline,
				passiveKind: $isInline ? 'inline' : '',
				pageId: $parentPageId,
			);
		}

		$config = $context->pages->wire()->config;
		$isViewable = NavigationSelectorGuard::isAllowedNavigationPage($parentPage, $config)
			&& $parentPage->viewable(false);
		if (!$isViewable) {
			return new ResolvedTarget(
				title: $nodeTitle !== '' ? $nodeTitle : sprintf(ResolvedTarget::text(__('(Restricted Page #%d)', __FILE__)), (int) $parentPage->id),
				url: '#',
				visible: false,
				targetPublished: false,
				isPassive: $isInline,
				passiveKind: $isInline ? 'inline' : '',
				pageId: (int) $parentPage->id,
			);
		}

		$isPublished = !$parentPage->isUnpublished();
		$isHiddenAllowed = $context->includeHiddenPages || !$parentPage->isHidden();
		$parentOk = $isPublished && $isHiddenAllowed;

		$pageTitle = NavigationSelectorGuard::decodePageTitle($parentPage);
		$resolvedTitle = ($overrideTitle && $nodeTitle !== '')
			? $nodeTitle
			: ($pageTitle !== '' ? $pageTitle : $nodeTitle);
		if ($resolvedTitle === '') {
			$resolvedTitle = (string) $parentPage->name;
		}

		$childDepth = $isInline ? $context->depth : $context->depth + 1;
		$childParentId = $isInline ? strtolower(trim((string) $rawNode->get('parent_node_id'))) : $rawNode->id;
		$limit = (int) ($rawNode->get('children_limit') ?: 10);
		$sortField = (string) ($rawNode->get('children_sort_field') ?: 'sort');
		$sortDir = (string) ($rawNode->get('children_sort_dir') ?: 'asc');

		$dynamicChildren = [];
		if ((!$syncStatus || $parentOk) && $childDepth < $context->menu->maxDepth) {
			$safeSelector = NavigationSelectorGuard::compileChildrenSelector(
				(int) $parentPage->id,
				$limit,
				$sortField,
				$sortDir,
				$context->includeHiddenPages,
				$config,
				$context->pages->wire()->fields,
			);

			if ($safeSelector !== '') {
				try {
					$matchedPages = $context->pages->find($safeSelector, ['cache' => false]);
					$sortIdx = 0;
					foreach ($matchedPages as $matchedPage) {
						if (!$matchedPage instanceof Page || !NavigationSelectorGuard::isAllowedNavigationPage($matchedPage, $config)) {
							continue;
						}
						if ($matchedPage->isUnpublished() || $matchedPage->isTrash() || $matchedPage->hasStatus(Page::statusDeleted)) {
							continue;
						}
						if (!$context->includeHiddenPages && $matchedPage->isHidden()) {
							continue;
						}
						if (!$matchedPage->viewable(false)) {
							continue;
						}

						$childTitle = NavigationSelectorGuard::decodePageTitle($matchedPage);

						$dynamicChildren[] = new NavigationNode(
							id: $rawNode->id . '-page-' . $matchedPage->id,
							menuHandle: $context->menu->handle,
							parentId: $childParentId,
							type: 'page',
							title: $childTitle !== '' ? $childTitle : (string) $matchedPage->name,
							url: $context->pageUrl($matchedPage),
							depth: $childDepth,
							sort: $sortIdx++,
							openNewTab: (bool) $rawNode->get('open_new_tab'),
							pageId: (int) $matchedPage->id,
							visible: true,
							targetPublished: true,
						);
					}
				} catch (\Throwable $e) {
					if (!(bool) $context->entries->wire()->config->demo) {
						$context->entries->wire()->log->error(sprintf(
							'Navigation PageChildrenTargetAdapter failed on menu "%s" (node %s): %s',
							$context->menu->handle,
							$rawNode->id,
							$e->getMessage()
						));
					}
				}
			}
		}

		$parentVisible = $syncStatus ? $parentOk : true;
		if ($isInline) {
			return new ResolvedTarget(
				title: $resolvedTitle,
				url: '',
				visible: $parentVisible && ($dynamicChildren !== [] || $context->includeHiddenNodes),
				targetPublished: $isPublished,
				isPassive: true,
				passiveKind: 'inline',
				pageId: (int) $parentPage->id,
				dynamicChildren: $dynamicChildren,
			);
		}

		$resolvedUrl = NavigationSelectorGuard::sanitizeUrl($context->pageUrl($parentPage));

		return new ResolvedTarget(
			title: $resolvedTitle,
			url: $resolvedUrl !== '' ? $resolvedUrl : '/',
			visible: $parentVisible,
			targetPublished: $isPublished,
			isPassive: false,
			passiveKind: '',
			pageId: (int) $parentPage->id,
			dynamicChildren: $dynamicChildren,
		);
	}
}
