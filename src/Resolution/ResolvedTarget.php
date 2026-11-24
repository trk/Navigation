<?php

declare(strict_types=1);

namespace Totoglu\Navigation\Resolution;

use Totoglu\Navigation\Entity\NavigationNode;

/**
 * Immutable output of a `NodeTargetResolverInterface` adapter.
 */
readonly class ResolvedTarget
{
	/**
	 * @param list<NavigationNode> $dynamicChildren
	 */
	public function __construct(
		public string $title,
		public string $url,
		public bool $visible = true,
		public bool $targetPublished = true,
		public bool $isExternal = false,
		public bool $isPassive = false,
		public string $passiveKind = 'heading',
		public int $pageId = 0,
		public string $entryId = '',
		public string $entryType = '',
		public array $dynamicChildren = [],
	) {
	}
}
