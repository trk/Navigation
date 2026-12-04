<?php

declare(strict_types=1);

namespace Totoglu\Navigation\Entity;

use Totoglu\Navigation\Security\NavigationSelectorGuard;

/**
 * Ordered collection of `BreadcrumbItem` entries representing a resolved breadcrumb trail.
 *
 * @implements \IteratorAggregate<int, BreadcrumbItem>
 */
final class NavigationBreadcrumbs implements \Countable, \IteratorAggregate, \JsonSerializable
{
	/**
	 * @param list<BreadcrumbItem> $items
	 */
	public function __construct(
		private readonly array $items = [],
		private readonly string $defaultBaseUrl = '',
	) {
	}

	/**
	 * @return list<BreadcrumbItem>
	 */
	public function items(): array
	{
		return $this->items;
	}

	public function isEmpty(): bool
	{
		return $this->items === [];
	}

	public function count(): int
	{
		return count($this->items);
	}

	public function first(): ?BreadcrumbItem
	{
		return $this->items[0] ?? null;
	}

	public function last(): ?BreadcrumbItem
	{
		if ($this->items === []) {
			return null;
		}
		return $this->items[count($this->items) - 1];
	}

	/**
	 * @return \Traversable<int, BreadcrumbItem>
	 */
	public function getIterator(): \Traversable
	{
		return new \ArrayIterator($this->items);
	}

	/**
	 * @return list<array{title: string, url: string, isCurrent: bool, pageId: int, nodeId: string}>
	 */
	public function toArray(): array
	{
		return array_map(static fn (BreadcrumbItem $item): array => $item->toArray(), $this->items);
	}

	/**
	 * Build Schema.org `BreadcrumbList` JSON-LD array representation.
	 *
	 * @return array<string, mixed>
	 */
	public function toSchemaOrg(?string $httpUrlPrefix = null): array
	{
		$rawPrefix = trim($httpUrlPrefix ?? $this->defaultBaseUrl);
		$safePrefix = ($rawPrefix !== '' && preg_match('#^https?://[^\s/\\\\@]+$#i', rtrim($rawPrefix, '/')) === 1)
			? rtrim($rawPrefix, '/')
			: '';
		$namedItems = array_values(array_filter(
			$this->items,
			static fn (BreadcrumbItem $item): bool => trim($item->title) !== ''
		));
		$lastIndex = count($namedItems) - 1;
		$elements = [];
		$position = 1;
		foreach ($namedItems as $index => $item) {
			$itemUrl = NavigationSelectorGuard::sanitizeUrl($item->url);
			if ($itemUrl !== '' && $safePrefix !== '' && str_starts_with($itemUrl, '/') && !str_starts_with($itemUrl, '//')) {
				$itemUrl = NavigationSelectorGuard::sanitizeUrl($safePrefix . $itemUrl);
			}
			$hasNavigableUrl = $itemUrl !== '' && $itemUrl !== '#';
			if (!$hasNavigableUrl && $index < $lastIndex) {
				continue;
			}
			$entry = [
				'@type' => 'ListItem',
				'position' => $position++,
				'name' => trim($item->title),
			];
			if ($hasNavigableUrl) {
				$entry['item'] = $itemUrl;
			}
			$elements[] = $entry;
		}

		return [
			'@context' => 'https://schema.org',
			'@type' => 'BreadcrumbList',
			'itemListElement' => $elements,
		];
	}

	/**
	 * @return list<array{title: string, url: string, isCurrent: bool, pageId: int, nodeId: string}>
	 */
	public function jsonSerialize(): array
	{
		return $this->toArray();
	}
}
