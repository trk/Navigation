<?php

declare(strict_types=1);

namespace Totoglu\Navigation\Entity;

/**
 * Canonical stored navigation item types persisted on `navigation-nodes` records.
 */
enum NodeType: string
{
	case Page = 'page';
	case Url = 'url';
	case Entry = 'entry';
	case Children = 'children';
	case Passive = 'passive';

	/**
	 * @return list<string>
	 */
	public static function values(): array
	{
		return array_map(static fn (self $case): string => $case->value, self::cases());
	}

	public static function tryFromInput(mixed $raw): ?self
	{
		if ($raw instanceof self) {
			return $raw;
		}
		if (!is_scalar($raw) && !$raw instanceof \Stringable) {
			return null;
		}

		return self::tryFrom(strtolower(trim((string) $raw)));
	}

	public function isLinkLike(): bool
	{
		return match ($this) {
			self::Page, self::Url, self::Entry => true,
			self::Children, self::Passive => false,
		};
	}
}
