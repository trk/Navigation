<?php

declare(strict_types=1);

namespace Totoglu\Navigation\Entity;

/**
 * Canonical styles for passive (`node_type = 'passive'`) navigation items.
 */
enum PassiveKind: string
{
	case Heading = 'heading';
	case Divider = 'divider';
	case Text = 'text';

	/**
	 * @return list<string>
	 */
	public static function values(): array
	{
		return array_map(static fn (self $case): string => $case->value, self::cases());
	}

	public static function fromInput(mixed $raw): self
	{
		if ($raw instanceof self) {
			return $raw;
		}
		if (!is_scalar($raw) && !$raw instanceof \Stringable) {
			return self::Heading;
		}

		return self::tryFrom(strtolower(trim((string) $raw))) ?? self::Heading;
	}
}
