<?php

declare(strict_types=1);

namespace ProcessWire;

/** @var Page $page */
/** @var Sanitizer $sanitizer */
/** @var Navigation $navigation */
$navigation = wire()->navigation;

// 1. Render primary header navigation using Tailwind classes and inline SVG icons
echo $navigation->render('main', [
	'preset' => 'tailwind',
	'maxDepth' => 3,
	'renderIcons' => true,
	'iconSize' => 18,
]);

// 2. Render breadcrumbs with Schema.org BreadcrumbList JSON-LD
echo $navigation->renderBreadcrumbs($page, [
	'menu' => 'main',
	'prependHome' => true,
	'homeLabel' => __('Home', __FILE__),
	'schemaJsonLd' => true,
]);

// 3. Custom loop over tree nodes to display custom YAML fields (subtitle & badge_text)
$tree = $navigation->tree('main', ['currentPage' => $page]);
if (!$tree->isEmpty()) {
	echo '<nav aria-label="Custom Header">';
	foreach ($tree->nodes() as $node) {
		$badge = (string) $node->getCustom('badge_text', '');
		$subtitle = (string) $node->getCustom('subtitle', '');
		$activeAttr = $node->isActive() ? ' aria-current="page"' : '';
		echo '<a href="' . $sanitizer->entities($node->url) . '"' . $activeAttr . '>';
		echo $node->iconSvg(16, 'mr-2');
		echo $sanitizer->entities($node->title);
		if ($badge !== '') {
			echo ' <span class="badge">' . $sanitizer->entities($badge) . '</span>';
		}
		if ($subtitle !== '') {
			echo ' <small>' . $sanitizer->entities($subtitle) . '</small>';
		}
		echo '</a>';
	}
	echo '</nav>';
}
