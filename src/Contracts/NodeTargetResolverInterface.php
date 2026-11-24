<?php

declare(strict_types=1);

namespace Totoglu\Navigation\Contracts;

use Totoglu\Entries\Entity\EntryItem;
use Totoglu\Navigation\Resolution\ResolvedTarget;
use Totoglu\Navigation\Resolution\ResolutionContext;

/**
 * Seam for resolving a raw `Entries` navigation node into a `ResolvedTarget`.
 */
interface NodeTargetResolverInterface
{
	/**
	 * Return true if this adapter handles `$nodeType` (e.g. `'page'`, `'url'`, `'entry'`, `'passive'`, `'children'`).
	 */
	public function supports(string $nodeType): bool;

	/**
	 * Resolve title, URL, visibility, and dynamic children for `$rawNode`.
	 */
	public function resolve(EntryItem $rawNode, ResolutionContext $context): ResolvedTarget;
}
