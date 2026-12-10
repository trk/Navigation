<?php

declare(strict_types=1);

namespace Totoglu\Navigation\Integration\Ai;

use ProcessWire\Navigation;
use Totoglu\Ai\Capability\CallableTool;
use Totoglu\Ai\Capability\RiskClass;
use Totoglu\Ai\Capability\ToolExecutionContext;
use Totoglu\Ai\Capability\ToolResult;
use Totoglu\Ai\Contract\AiCapabilityProviderInterface;
use Totoglu\Navigation\Entity\MenuDefinition;
use Totoglu\Navigation\Security\NavigationSelectorGuard;

/**
 * Read-only `navigation` capability provider exposing menu definitions and resolved
 * navigation trees to `Ai` assistants while enforcing `Navigation` access checks.
 */
final class NavigationCapabilityProvider implements AiCapabilityProviderInterface
{
	public function __construct(
		private readonly Navigation $navigation,
	) {
	}

	public function namespace(): string
	{
		return 'navigation';
	}

	public function scopes(): array
	{
		return [
			'navigation:read' => 'Inspect Navigation menus and resolved node trees',
		];
	}

	public function tools(): array
	{
		return [
			new CallableTool(
				name: 'navigation_list_menus',
				description: 'List configured Navigation menus (handle, title, maxDepth, nodeBlueprint).',
				inputSchema: [
					'type' => 'object',
					'properties' => new \stdClass(),
					'additionalProperties' => false,
				],
				riskClass: RiskClass::Read,
				requiredScope: 'navigation:read',
				handler: fn(array $args, ToolExecutionContext $ctx): ToolResult => $this->listMenus($ctx),
			),
			new CallableTool(
				name: 'navigation_get_tree',
				description: 'Fetch the resolved hierarchical tree for a Navigation menu by handle.',
				inputSchema: [
					'type' => 'object',
					'properties' => [
						'handle' => ['type' => 'string', 'description' => 'Menu handle (e.g. main, footer)'],
						'locale' => ['type' => 'string', 'description' => 'Optional locale code'],
					],
					'required' => ['handle'],
					'additionalProperties' => false,
				],
				riskClass: RiskClass::Read,
				requiredScope: 'navigation:read',
				handler: fn(array $args, ToolExecutionContext $ctx): ToolResult => $this->getTree($args, $ctx),
			),
		];
	}

	public function resources(): array
	{
		return [];
	}

	private function listMenus(ToolExecutionContext $ctx): ToolResult
	{
		$canManage = $ctx->actor->isSuperuser()
			|| $ctx->actor->hasPermission('navigation-admin')
			|| $ctx->actor->hasPermission('navigation');
		if (!$canManage) {
			return ToolResult::error('Permission denied to inspect Navigation menus.');
		}

		$menus = [];
		foreach ($this->navigation->manageableMenus($ctx->actor) as $menu) {
			$menus[] = [
				'handle' => $menu->handle,
				'title' => $menu->title,
				'maxDepth' => $menu->maxDepth,
				'nodeBlueprint' => $menu->nodeBlueprintName(),
			];
		}

		return ToolResult::json([
			'count' => count($menus),
			'menus' => $menus,
		]);
	}

	/**
	 * @param array<string, mixed> $args
	 */
	private function getTree(array $args, ToolExecutionContext $ctx): ToolResult
	{
		$canManage = $ctx->actor->isSuperuser()
			|| $ctx->actor->hasPermission('navigation-admin')
			|| $ctx->actor->hasPermission('navigation');
		if (!$canManage) {
			return ToolResult::error('Permission denied to inspect Navigation trees.');
		}

		$handle = MenuDefinition::normalizeHandle(trim(NavigationSelectorGuard::scalarInput($args['handle'] ?? '')));
		if ($handle === '') {
			return ToolResult::error('Menu handle is required.');
		}
		$menu = $this->navigation->menu($handle);
		if (!$menu instanceof MenuDefinition) {
			return ToolResult::error(sprintf('Navigation menu "%s" not found.', $handle));
		}
		if (!$this->navigation->canEditMenu($menu, $ctx->actor)) {
			return ToolResult::error('Permission denied to inspect this Navigation menu.');
		}

		$wire = $this->navigation->wire();
		$opts = [
			'currentPage' => $wire->pages->newNullPage(),
			'currentUrl' => '',
		];
		$locale = trim(NavigationSelectorGuard::scalarInput($args['locale'] ?? ''));
		if ($locale !== '') {
			$opts['language'] = $locale;
		}

		$users = $wire->users;
		$prevUser = $wire->user;
		$switched = $prevUser->id !== $ctx->actor->id;
		if ($switched) {
			$users->setCurrentUser($ctx->actor);
		}
		try {
			$tree = $this->navigation->tree($handle, $opts);
		} finally {
			if ($switched) {
				$users->setCurrentUser($prevUser);
			}
		}

		return ToolResult::json([
			'handle' => $handle,
			'title' => $menu->title,
			'tree' => $tree->toPublicArray(),
		]);
	}
}
