<?php

declare(strict_types=1);

namespace Totoglu\Navigation\Entity;

/**
 * Immutable breadcrumb trail item.
 */
readonly class BreadcrumbItem implements \JsonSerializable
{
	public function __construct(
		public string $title,
		public string $url,
		public bool $isCurrent = false,
		public int $pageId = 0,
		public string $nodeId = '',
	) {
	}

	/**
	 * @return array{title: string, url: string, isCurrent: bool, pageId: int, nodeId: string}
	 */
	public function toArray(): array
	{
		return [
			'title' => $this->title,
			'url' => $this->url,
			'isCurrent' => $this->isCurrent,
			'pageId' => $this->pageId,
			'nodeId' => $this->nodeId,
		];
	}

	/**
	 * @return array{title: string, url: string, isCurrent: bool, pageId: int, nodeId: string}
	 */
	public function jsonSerialize(): array
	{
		return $this->toArray();
	}
}
