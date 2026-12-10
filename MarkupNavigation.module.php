<?php

declare(strict_types=1);

namespace ProcessWire;

use Totoglu\Navigation\Entity\NavigationBreadcrumbs;
use Totoglu\Navigation\Entity\NavigationNode;
use Totoglu\Navigation\Entity\NavigationTree;
use Totoglu\Navigation\Security\NavigationSelectorGuard;

/**
 * Frontend HTML and Schema.org JSON-LD rendering module for `Navigation` trees and breadcrumbs.
 *
 * @method string renderTree(NavigationTree $tree, array<string, mixed> $options = [])
 * @method string renderBreadcrumbs(NavigationBreadcrumbs $breadcrumbs, array<string, mixed> $options = [])
 * @method string renderJsonLd(NavigationBreadcrumbs $breadcrumbs)
 */
class MarkupNavigation extends WireData implements Module
{
	/**
	 * Render a `NavigationTree` into semantic `<nav>` / `<ul>` / `<li>` HTML markup.
	 *
	 * @param array{
	 *   preset?: 'default'|'uikit'|'tailwind'|'plain',
	 *   navTag?: string,
	 *   navClass?: string,
	 *   ariaLabel?: string,
	 *   listClass?: string,
	 *   subListClass?: string,
	 *   itemClass?: string,
	 *   activeClass?: string,
	 *   activeTrailClass?: string,
	 *   parentClass?: string,
	 *   linkClass?: string,
	 *   activeLinkClass?: string,
	 *   headingClass?: string,
	 *   dividerClass?: string,
	 *   dropdownAria?: bool,
	 *   renderIcons?: bool,
	 *   iconSize?: int,
	 *   iconClass?: string,
	 *   maxDepth?: int,
	 *   itemCallback?: callable(NavigationNode, string, int): string
	 * } $options
	 */
	public function ___renderTree(NavigationTree $tree, array $options = []): string
	{
		if ($tree->isEmpty()) {
			return '';
		}

		$preset = $this->resolvePresetDefaults((string) ($options['preset'] ?? 'default'));
		$cfg = array_merge($preset, $options);

		$maxDepth = isset($cfg['maxDepth']) && is_numeric($cfg['maxDepth']) && (int) $cfg['maxDepth'] > 0
			? (int) $cfg['maxDepth']
			: $tree->menu->maxDepth;

		$listHtml = $this->renderNodeList($tree->nodes(), 0, $maxDepth, $cfg);
		if ($listHtml === '') {
			return '';
		}

		$rawNavTag = strtolower(trim((string) ($cfg['navTag'] ?? 'nav')));
		if ($rawNavTag === '') {
			return $listHtml;
		}
		$allowedTags = ['nav', 'div', 'aside', 'header', 'footer', 'section'];
		$navTag = in_array($rawNavTag, $allowedTags, true) ? $rawNavTag : 'nav';

		$navClass = $this->esc((string) ($cfg['navClass'] ?? ''));
		$hasExplicitAriaLabel = array_key_exists('ariaLabel', $options)
			&& is_string($options['ariaLabel'])
			&& trim($options['ariaLabel']) !== '';
		$rawAriaLabel = $navTag === 'div'
			? ($hasExplicitAriaLabel ? $options['ariaLabel'] : '')
			: (string) ($cfg['ariaLabel'] ?? $tree->menu->title);
		$ariaLabel = $this->esc($rawAriaLabel);
		$classAttr = $navClass !== '' ? " class=\"{$navClass}\"" : '';
		$roleAttr = ($navTag === 'div' && $ariaLabel !== '') ? ' role="navigation"' : '';
		$ariaAttr = $ariaLabel !== '' ? " aria-label=\"{$ariaLabel}\"" : '';

		return "<{$navTag}{$classAttr}{$roleAttr}{$ariaAttr}>{$listHtml}</{$navTag}>";
	}

	/**
	 * Render `NavigationBreadcrumbs` into accessible `<nav aria-label="Breadcrumb"><ol>...</ol></nav>` HTML
	 * (and optional Schema.org `BreadcrumbList` JSON-LD script).
	 *
	 * @param array{
	 *   navClass?: string,
	 *   ariaLabel?: string,
	 *   listClass?: string,
	 *   itemClass?: string,
	 *   activeClass?: string,
	 *   linkClass?: string,
	 *   separator?: string,
	 *   schemaJsonLd?: bool
	 * } $options
	 */
	public function ___renderBreadcrumbs(NavigationBreadcrumbs $breadcrumbs, array $options = []): string
	{
		if ($breadcrumbs->isEmpty()) {
			return '';
		}

		$navClass = $this->esc((string) ($options['navClass'] ?? 'nav-breadcrumbs'));
		$ariaLabel = $this->esc((string) ($options['ariaLabel'] ?? $this->_('Breadcrumb')));
		$listClass = $this->esc((string) ($options['listClass'] ?? 'nav-breadcrumb-list'));
		$itemClass = (string) ($options['itemClass'] ?? 'nav-breadcrumb-item');
		$activeClass = (string) ($options['activeClass'] ?? 'is-active');
		$linkClass = $this->esc((string) ($options['linkClass'] ?? 'nav-breadcrumb-link'));
		$separator = (string) ($options['separator'] ?? '');
		$withJsonLd = (bool) ($options['schemaJsonLd'] ?? false);

		$itemsHtml = '';
		$items = $breadcrumbs->items();
		$total = count($items);

		foreach ($items as $idx => $item) {
			$classes = array_filter([$itemClass, $item->isCurrent ? $activeClass : '']);
			$liClassAttr = $classes !== [] ? ' class="' . $this->esc(implode(' ', $classes)) . '"' : '';
			$title = $this->esc($item->title);
			$url = $this->esc(NavigationSelectorGuard::sanitizeUrl($item->url));

			if ($item->isCurrent) {
				$inner = "<span aria-current=\"page\">{$title}</span>";
			} else {
				$aClassAttr = $linkClass !== '' ? " class=\"{$linkClass}\"" : '';
				$inner = "<a href=\"{$url}\"{$aClassAttr}>{$title}</a>";
			}

			if ($separator !== '' && $idx < $total - 1) {
				$inner .= '<span class="nav-breadcrumb-sep" aria-hidden="true">' . $this->esc($separator) . '</span>';
			}

			$itemsHtml .= "<li{$liClassAttr}>{$inner}</li>";
		}

		$navClassAttr = $navClass !== '' ? " class=\"{$navClass}\"" : '';
		$olClassAttr = $listClass !== '' ? " class=\"{$listClass}\"" : '';

		$html = "<nav{$navClassAttr} aria-label=\"{$ariaLabel}\"><ol{$olClassAttr}>{$itemsHtml}</ol></nav>";
		if ($withJsonLd) {
			$html .= $this->renderJsonLd($breadcrumbs);
		}

		return $html;
	}

	/**
	 * Render Schema.org `BreadcrumbList` JSON-LD `<script type="application/ld+json">` tag.
	 */
	public function ___renderJsonLd(NavigationBreadcrumbs $breadcrumbs): string
	{
		if ($breadcrumbs->isEmpty()) {
			return '';
		}

		$schema = $breadcrumbs->toSchemaOrg();
		if (empty($schema['itemListElement'])) {
			return '';
		}
		$json = json_encode($schema, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE | JSON_HEX_TAG | JSON_HEX_AMP | JSON_HEX_APOS | JSON_HEX_QUOT);
		if ($json === false) {
			return '';
		}

		return '<script type="application/ld+json">' . $json . '</script>';
	}

	/**
	 * @param list<NavigationNode> $nodes
	 * @param array<string, mixed> $cfg
	 */
	private function renderNodeList(array $nodes, int $depth, int $maxDepth, array $cfg): string
	{
		if ($nodes === [] || $depth >= $maxDepth) {
			return '';
		}

		$ulClass = $depth === 0
			? (string) ($cfg['listClass'] ?? '')
			: (string) ($cfg['subListClass'] ?? '');

		$ulClassAttr = $ulClass !== '' ? ' class="' . $this->esc($ulClass) . '"' : '';
		$rows = '';

		foreach ($nodes as $node) {
			if (!$node->visible) {
				continue;
			}
			$rows .= $this->renderNodeItem($node, $depth, $maxDepth, $cfg);
		}

		if ($rows === '') {
			return '';
		}

		return "<ul{$ulClassAttr}>{$rows}</ul>";
	}

	/**
	 * @param array<string, mixed> $cfg
	 */
	private function renderNodeItem(NavigationNode $node, int $depth, int $maxDepth, array $cfg): string
	{
		if ($node->isDivider()) {
			$divClass = $this->esc(trim(implode(' ', array_filter([
				(string) ($cfg['dividerClass'] ?? 'nav-divider'),
				...$node->itemClasses,
			]))));
			$divClassAttr = $divClass !== '' ? " class=\"{$divClass}\"" : '';
			return "<li{$divClassAttr} aria-hidden=\"true\"><span role=\"separator\"></span></li>";
		}

		$hasChildren = ($depth + 1 < $maxDepth) && $this->hasVisibleChild($node);

		$liClasses = array_filter([
			(string) ($cfg['itemClass'] ?? ''),
			...$node->itemClasses,
			$node->isActive() ? (string) ($cfg['activeClass'] ?? '') : '',
			$node->isActiveTrail() ? (string) ($cfg['activeTrailClass'] ?? '') : '',
			$hasChildren ? (string) ($cfg['parentClass'] ?? '') : '',
		]);
		$liClassAttr = $liClasses !== []
			? ' class="' . $this->esc(implode(' ', array_unique($liClasses))) . '"'
			: '';

		$sanitizedNodeAttrs = NavigationSelectorGuard::sanitizeAttributes($node->attributes);
		$customLinkClasses = isset($sanitizedNodeAttrs['class'])
			? NavigationSelectorGuard::parseCssClasses($sanitizedNodeAttrs['class'])
			: [];

		$linkClasses = array_filter([
			$node->isPassive ? (string) ($cfg['headingClass'] ?? '') : (string) ($cfg['linkClass'] ?? ''),
			...$node->linkClasses,
			...$customLinkClasses,
			$node->isActive() ? (string) ($cfg['activeLinkClass'] ?? '') : '',
		]);
		$linkClassAttr = $linkClasses !== []
			? ' class="' . $this->esc(implode(' ', array_unique($linkClasses))) . '"'
			: '';

		$extraAttrs = $this->renderAttributes($node, $hasChildren, (bool) ($cfg['dropdownAria'] ?? true), $sanitizedNodeAttrs);
		$escapedTitle = $this->esc($node->title);
		$contentHtml = $escapedTitle;
		if (!empty($cfg['renderIcons']) && $node->icon !== '') {
			$iconSize = isset($cfg['iconSize']) && is_numeric($cfg['iconSize']) ? (int) $cfg['iconSize'] : 16;
			$iconClass = (string) ($cfg['iconClass'] ?? 'nav-icon');
			$svgHtml = $node->iconSvg($iconSize, $iconClass);
			if ($svgHtml !== '') {
				$contentHtml = $svgHtml . '<span class="nav-label">' . $escapedTitle . '</span>';
			}
		}

		if ($node->isPassive) {
			$innerHtml = "<span{$linkClassAttr}{$extraAttrs}>{$contentHtml}</span>";
		} else {
			$safeUrl = $this->esc(NavigationSelectorGuard::sanitizeUrl($node->url));
			$innerHtml = "<a href=\"{$safeUrl}\"{$linkClassAttr}{$extraAttrs}>{$contentHtml}</a>";
		}

		if (isset($cfg['itemCallback']) && is_callable($cfg['itemCallback'])) {
			$innerHtml = (string) ($cfg['itemCallback'])($node, $innerHtml, $depth);
		}

		$childrenHtml = $hasChildren
			? $this->renderNodeList($node->children(), $depth + 1, $maxDepth, $cfg)
			: '';

		return "<li{$liClassAttr}>{$innerHtml}{$childrenHtml}</li>";
	}

	private function hasVisibleChild(NavigationNode $node): bool
	{
		foreach ($node->children() as $child) {
			if ($child->visible) {
				return true;
			}
		}

		return false;
	}

	/**
	 * @param array<string, string>|null $sanitizedNodeAttrs
	 */
	private function renderAttributes(
		NavigationNode $node,
		bool $hasChildren,
		bool $dropdownAria,
		?array $sanitizedNodeAttrs = null,
	): string {
		$attrs = [];

		if ($node->isActive() && !$node->isPassive) {
			$attrs['aria-current'] = 'page';
		}

		if ($hasChildren && $dropdownAria && !$node->isPassive) {
			$attrs['aria-haspopup'] = 'true';
			$attrs['aria-expanded'] = $node->isActiveTrail() ? 'true' : 'false';
		}

		$customAttrs = $sanitizedNodeAttrs ?? NavigationSelectorGuard::sanitizeAttributes($node->attributes);
		foreach ($customAttrs as $k => $v) {
			if ($k === 'class') {
				continue;
			}
			$attrs[$k] = $v;
		}

		if ($node->openNewTab && !$node->isPassive) {
			$attrs['target'] = '_blank';
		}

		if (!$node->isPassive && strtolower(trim((string) ($attrs['target'] ?? ''))) === '_blank') {
			$relTokens = preg_split('/\s+/', strtolower(trim((string) ($attrs['rel'] ?? ''))), -1, PREG_SPLIT_NO_EMPTY) ?: [];
			$relTokens = array_values(array_unique(array_filter(
				$relTokens,
				static fn(string $token): bool => $token !== 'noopener' && $token !== 'noreferrer'
			)));
			$relTokens[] = 'noopener';
			$relTokens[] = 'noreferrer';
			$attrs['rel'] = implode(' ', $relTokens);
		}

		if ($attrs === []) {
			return '';
		}

		$parts = [];
		foreach ($attrs as $k => $v) {
			$safeKey = (string) preg_replace('/[^a-zA-Z0-9\-_:]/', '', (string) $k);
			if ($safeKey === '') {
				continue;
			}
			$parts[] = $safeKey . '="' . $this->esc((string) $v) . '"';
		}

		return $parts !== [] ? ' ' . implode(' ', $parts) : '';
	}

	/**
	 * @return array<string, mixed>
	 */
	private function resolvePresetDefaults(string $preset): array
	{
		return match (strtolower(trim($preset))) {
			'uikit' => [
				'navTag' => 'nav',
				'navClass' => 'uk-navbar-container',
				'listClass' => 'uk-navbar-nav',
				'subListClass' => 'uk-nav uk-navbar-dropdown-nav',
				'itemClass' => '',
				'activeClass' => 'uk-active',
				'activeTrailClass' => 'uk-active',
				'parentClass' => 'uk-parent',
				'linkClass' => '',
				'activeLinkClass' => '',
				'headingClass' => 'uk-nav-header',
				'dividerClass' => 'uk-nav-divider',
				'dropdownAria' => true,
			],
			'tailwind' => [
				'navTag' => 'nav',
				'navClass' => 'relative',
				'listClass' => 'flex items-center gap-6',
				'subListClass' => 'mt-2 space-y-1 pl-4',
				'itemClass' => 'relative group',
				'activeClass' => 'is-active',
				'activeTrailClass' => 'is-active-trail',
				'parentClass' => 'has-children',
				'linkClass' => 'inline-flex items-center transition-colors',
				'activeLinkClass' => 'font-semibold',
				'headingClass' => 'text-xs font-semibold uppercase tracking-wider',
				'dividerClass' => 'my-2 border-t',
				'dropdownAria' => true,
			],
			'plain' => [
				'navTag' => 'nav',
				'navClass' => '',
				'listClass' => '',
				'subListClass' => '',
				'itemClass' => '',
				'activeClass' => 'active',
				'activeTrailClass' => 'active-trail',
				'parentClass' => 'has-children',
				'linkClass' => '',
				'activeLinkClass' => '',
				'headingClass' => '',
				'dividerClass' => '',
				'dropdownAria' => true,
			],
			default => [
				'navTag' => 'nav',
				'navClass' => 'nav-nav',
				'listClass' => 'nav-menu',
				'subListClass' => 'nav-submenu',
				'itemClass' => 'nav-item',
				'activeClass' => 'is-active',
				'activeTrailClass' => 'is-active-trail',
				'parentClass' => 'has-children',
				'linkClass' => 'nav-link',
				'activeLinkClass' => 'is-current',
				'headingClass' => 'nav-heading',
				'dividerClass' => 'nav-divider',
				'dropdownAria' => true,
			],
		};
	}

	private function esc(string $value): string
	{
		return $this->wire()->sanitizer->entities($value);
	}
}
