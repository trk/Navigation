<?php

declare(strict_types=1);

namespace Totoglu\Navigation\Resolution;

use ProcessWire\Language;
use ProcessWire\NullPage;
use ProcessWire\Page;
use ProcessWire\Wire;
use Totoglu\Navigation\Entity\BreadcrumbItem;
use Totoglu\Navigation\Entity\NavigationBreadcrumbs;
use Totoglu\Navigation\Entity\NavigationNode;
use Totoglu\Navigation\Entity\NavigationTree;
use Totoglu\Navigation\Security\NavigationSelectorGuard;

/**
 * Resolves `NavigationBreadcrumbs` from a `NavigationTree` active trail or falls back to
 * ProcessWire's `$page->parents()` hierarchy.
 */
final class BreadcrumbBuilder extends Wire
{
	/**
	 * Build a breadcrumb trail for `$page`.
	 *
	 * @param list<NavigationTree> $trees Candidate navigation trees to inspect for a matching node trail
	 * @param array{prependHome?: bool, homeLabel?: string, includeCurrent?: bool, language?: Page|int|string|null} $options
	 * @param list<Page>|null $precomputedParents
	 */
	public function build(?Page $page = null, array $trees = [], array $options = [], ?array $precomputedParents = null): NavigationBreadcrumbs
	{
		$wire = $this->wire() ?? $page?->wire() ?? \ProcessWire\ProcessWire::getCurrentInstance();
		if ($wire === null) {
			return new NavigationBreadcrumbs([], '');
		}
		if (!$this->wire()) {
			$wire->wire($this);
		}

		$pages = $wire->pages;
		$config = $wire->config;
		$baseUrl = '';
		if ($config->httpHost) {
			$baseUrl = ($config->https ? 'https://' : 'http://') . $config->httpHost;
		}

		$currentPage = $page ?? $wire->page;
		if (!$currentPage instanceof Page || $currentPage instanceof NullPage || !$currentPage->id) {
			return new NavigationBreadcrumbs([], $baseUrl);
		}

		$rawLang = $options['language'] ?? $wire->user->language ?? null;
		$language = ($rawLang instanceof Page || is_int($rawLang) || is_string($rawLang)) ? $rawLang : null;
		$user = $wire->user;
		$targetLang = ResolutionContext::resolveLanguage($wire, $options['language'] ?? null, $user->language ?? null);
		$urlLang = $targetLang ?? $language;

		$prependHome = (bool) ($options['prependHome'] ?? true);
		$includeCurrent = (bool) ($options['includeCurrent'] ?? true);
		$homePage = $pages->get(1);
		$explicitHomeLabel = isset($options['homeLabel']) && is_string($options['homeLabel']) && trim($options['homeLabel']) !== ''
			? trim($options['homeLabel'])
			: '';

		$prevUserLang = $user->language ?? null;
		$shouldRestoreLang = $targetLang !== null
			&& (!$prevUserLang instanceof Language || (int) $prevUserLang->id !== (int) $targetLang->id);
		if ($shouldRestoreLang) {
			$user->language = $targetLang;
		}

		try {
			$defaultHomeTitle = $this->_('Home');
			$homeTitle = $explicitHomeLabel !== ''
				? $explicitHomeLabel
				: ($homePage instanceof Page && $homePage->id ? NavigationSelectorGuard::decodePageTitle($homePage, $defaultHomeTitle, $targetLang) : $defaultHomeTitle);
			$homeUrl = $homePage instanceof Page && $homePage->id ? ResolutionContext::resolvePageUrl($homePage, $urlLang) : '/';

			$items = [];

			// 1. Attempt to resolve trail from candidate NavigationTrees
			$matchedTreeTrail = $this->resolveFromTrees($currentPage, $trees, $precomputedParents);

			if ($matchedTreeTrail !== null) {
				[$nodeChain, $remainingPages] = $matchedTreeTrail;

				if ($prependHome) {
					$firstNode = $nodeChain[0] ?? null;
					$firstIsHome = $firstNode instanceof NavigationNode
						&& ($firstNode->pageId === 1 || $firstNode->url === '/' || $firstNode->url === $homeUrl);

					if (!$firstIsHome) {
						$items[] = new BreadcrumbItem(
							title: $homeTitle,
							url: $homeUrl,
							isCurrent: (int) $currentPage->id === 1,
							pageId: 1,
						);
					}
				}

				foreach ($nodeChain as $node) {
					if ($node->isDivider()) {
						continue;
					}
					$items[] = new BreadcrumbItem(
						title: $node->title,
						url: $node->url !== '' ? $node->url : '#',
						isCurrent: false,
						pageId: $node->pageId,
						nodeId: $node->id,
					);
				}

				foreach ($remainingPages as $remPage) {
					if (!$this->isAllowedBreadcrumbPage($remPage)) {
						continue;
					}
					$items[] = new BreadcrumbItem(
						title: NavigationSelectorGuard::decodePageTitle($remPage, '', $targetLang),
						url: ResolutionContext::resolvePageUrl($remPage, $urlLang),
						isCurrent: false,
						pageId: (int) $remPage->id,
					);
				}
			} else {
				// 2. Fallback to ProcessWire $currentPage->parents() + $currentPage
				$items = $this->buildFromPageAncestors($currentPage, $prependHome, $homeTitle, $homeUrl, $urlLang, $targetLang, $precomputedParents);
			}
		} finally {
			if ($shouldRestoreLang && $prevUserLang instanceof Language) {
				$user->language = $prevUserLang;
			}
		}

		if ($items === []) {
			return new NavigationBreadcrumbs([], $baseUrl);
		}

		// Mark last item as current (or strip it when includeCurrent is false)
		if (!$includeCurrent && count($items) > 0) {
			$lastItem = $items[count($items) - 1];
			if ($lastItem->pageId === (int) $currentPage->id) {
				array_pop($items);
			}
		}

		$lastIndex = count($items) - 1;
		$finalItems = [];
		foreach ($items as $idx => $item) {
			$finalItems[] = new BreadcrumbItem(
				title: $item->title,
				url: $item->url,
				isCurrent: $includeCurrent && $idx === $lastIndex,
				pageId: $item->pageId,
				nodeId: $item->nodeId,
			);
		}

		return new NavigationBreadcrumbs($finalItems, $baseUrl);
	}

	/**
	 * Build fallback breadcrumbs from `$currentPage->parents()` while skipping trashed,
	 * unpublished, forbidden-template, and unviewable ancestors.
	 *
	 * @param list<Page>|null $precomputedParents
	 * @return list<BreadcrumbItem>
	 */
	private function buildFromPageAncestors(
		Page $currentPage,
		bool $prependHome,
		string $homeTitle,
		string $homeUrl,
		Page|int|string|null $language,
		?Language $targetLang = null,
		?array $precomputedParents = null,
	): array {
		$items = [];
		$homePage = $this->wire()->pages->get(1);
		if ($precomputedParents !== null) {
			$parents = $precomputedParents;
			if ($prependHome && (int) $currentPage->id !== 1 && $homePage instanceof Page && $homePage->id === 1 && $this->isAllowedBreadcrumbPage($homePage)) {
				array_unshift($parents, $homePage);
			}
		} else {
			$parents = $currentPage->parents();
		}

		foreach ($parents as $parent) {
			if (!$parent instanceof Page || !$this->isAllowedBreadcrumbPage($parent)) {
				continue;
			}
			if ((int) $parent->id === 1 && !$prependHome) {
				continue;
			}
			$title = (int) $parent->id === 1
				? $homeTitle
				: NavigationSelectorGuard::decodePageTitle($parent, '', $targetLang);
			$url = (int) $parent->id === 1
				? $homeUrl
				: ResolutionContext::resolvePageUrl($parent, $language);
			$items[] = new BreadcrumbItem(
				title: $title,
				url: $url,
				isCurrent: false,
				pageId: (int) $parent->id,
			);
		}

		if ($this->isAllowedBreadcrumbPage($currentPage) && ((int) $currentPage->id !== 1 || $prependHome)) {
			$items[] = new BreadcrumbItem(
				title: (int) $currentPage->id === 1
					? $homeTitle
					: NavigationSelectorGuard::decodePageTitle($currentPage, '', $targetLang),
				url: (int) $currentPage->id === 1
					? $homeUrl
					: ResolutionContext::resolvePageUrl($currentPage, $language),
				isCurrent: true,
				pageId: (int) $currentPage->id,
			);
		}

		return $items;
	}

	/**
	 * Determine whether `$tree` contains `$currentPage` or any allowed ancestor page.
	 *
	 * @param list<Page>|null $precomputedParents
	 */
	public function treeContainsTrail(?Page $currentPage, NavigationTree $tree, ?array $precomputedParents = null): bool
	{
		if (!$currentPage instanceof Page || $currentPage instanceof NullPage || !$currentPage->id) {
			return false;
		}
		if ($tree->findByPage((int) $currentPage->id) !== null) {
			return true;
		}

		foreach (($precomputedParents ?? $this->allowedBreadcrumbParents($currentPage)) as $parent) {
			if ($tree->findByPage((int) $parent->id) !== null) {
				return true;
			}
		}

		return false;
	}

	/**
	 * @return list<Page>
	 */
	public function allowedBreadcrumbParents(Page $currentPage): array
	{
		$parents = [];
		foreach ($currentPage->parents() as $parent) {
			if ($parent instanceof Page && $parent->id > 1 && $this->isAllowedBreadcrumbPage($parent)) {
				$parents[] = $parent;
			}
		}

		return $parents;
	}

	private function isAllowedBreadcrumbPage(Page $candidate): bool
	{
		if (!NavigationSelectorGuard::isAllowedNavigationPage($candidate, $this->wire()->config)) {
			return false;
		}
		if ($candidate->isUnpublished()) {
			return false;
		}
		if (!$candidate->viewable(false)) {
			return false;
		}

		return true;
	}

	/**
	 * @param list<NavigationTree> $trees
	 * @param list<Page>|null $precomputedParents
	 * @return array{0: list<NavigationNode>, 1: list<Page>}|null
	 */
	private function resolveFromTrees(Page $currentPage, array $trees, ?array $precomputedParents = null): ?array
	{
		$currentPageId = (int) $currentPage->id;
		$parents = $precomputedParents;

		foreach ($trees as $tree) {
			// Direct match on currentPage
			$directNode = $tree->findByPage($currentPageId);
			if ($directNode !== null) {
				return [[...$directNode->ancestors(), $directNode], []];
			}

			// Match on closest ancestor page in the tree
			$parents ??= $this->allowedBreadcrumbParents($currentPage);

			for ($i = count($parents) - 1; $i >= 0; $i--) {
				$ancestorPage = $parents[$i];
				$ancestorNode = $tree->findByPage((int) $ancestorPage->id);
				if ($ancestorNode !== null) {
					$remainingPages = array_slice($parents, $i + 1);
					if ($this->isAllowedBreadcrumbPage($currentPage)) {
						$remainingPages[] = $currentPage;
					}
					return [[...$ancestorNode->ancestors(), $ancestorNode], $remainingPages];
				}
			}
		}

		return null;
	}
}
