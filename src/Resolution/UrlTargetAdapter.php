<?php

declare(strict_types=1);

namespace Totoglu\Navigation\Resolution;

use Totoglu\Entries\Entity\EntryItem;
use Totoglu\Navigation\Contracts\NodeTargetResolverInterface;
use Totoglu\Navigation\Security\NavigationSelectorGuard;

use function ProcessWire\__;

/**
 * Resolves custom URL navigation nodes (`node_type = 'url'`).
 */
final class UrlTargetAdapter implements NodeTargetResolverInterface
{
	public function supports(string $nodeType): bool
	{
		return $nodeType === 'url';
	}

	public function resolve(EntryItem $rawNode, ResolutionContext $context): ResolvedTarget
	{
		$title = trim((string) $rawNode->get('title'));
		$rawUrl = trim((string) $rawNode->get('custom_url'));
		$safeUrl = NavigationSelectorGuard::sanitizeUrl($rawUrl);

		$isExternal = false;
		if (str_starts_with(strtolower($safeUrl), 'http://') || str_starts_with(strtolower($safeUrl), 'https://')) {
			$host = (string) parse_url($safeUrl, PHP_URL_HOST);
			if ($host !== '' && ($context->httpHost === '' || strcasecmp($host, $context->httpHost) !== 0)) {
				$isExternal = true;
			}
		}

		return new ResolvedTarget(
			title: $title !== '' ? $title : ($safeUrl !== '' ? $safeUrl : ResolvedTarget::text(__('Link', __FILE__))),
			url: $safeUrl !== '' ? $safeUrl : '#',
			visible: true,
			targetPublished: true,
			isExternal: $isExternal,
		);
	}
}
