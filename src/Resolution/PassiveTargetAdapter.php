<?php

declare(strict_types=1);

namespace Totoglu\Navigation\Resolution;

use Totoglu\Entries\Entity\EntryItem;
use Totoglu\Navigation\Contracts\NodeTargetResolverInterface;

/**
 * Resolves non-clickable passive heading, text, or divider nodes (`node_type = 'passive'`).
 */
final class PassiveTargetAdapter implements NodeTargetResolverInterface
{
	public function supports(string $nodeType): bool
	{
		return $nodeType === 'passive';
	}

	public function resolve(EntryItem $rawNode, ResolutionContext $context): ResolvedTarget
	{
		$kind = strtolower(trim((string) ($rawNode->get('passive_kind') ?: 'heading')));
		if (!in_array($kind, ['heading', 'divider', 'text'], true)) {
			$kind = 'heading';
		}

		$title = trim((string) $rawNode->get('title'));
		if ($title === '' && $kind === 'divider') {
			$title = '—';
		}

		return new ResolvedTarget(
			title: $title,
			url: '',
			visible: true,
			targetPublished: true,
			isPassive: true,
			passiveKind: $kind,
		);
	}
}
