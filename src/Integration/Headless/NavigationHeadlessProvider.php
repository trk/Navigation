<?php

declare(strict_types=1);

namespace Totoglu\Navigation\Integration\Headless;

use ProcessWire\Page;
use ProcessWire\Sanitizer;
use ProcessWire\User;
use ProcessWire\WireException;
use ProcessWire\Navigation;
use Totoglu\Headless\Context\TransformationContext;
use Totoglu\Headless\Contract\HeadlessSchemaProviderInterface;
use Totoglu\Headless\Http\HeadlessRequest;
use Totoglu\Headless\Http\HeadlessResponse;
use Totoglu\Navigation\Entity\MenuDefinition;
use Totoglu\Navigation\Resolution\ResolutionContext;
use Totoglu\Navigation\Security\NavigationSelectorGuard;

/**
 * Exposes Navigation menus, hierarchical trees, breadcrumbs, and reorder actions
 * through Headless (`/api/v1/navigation/*`) and OpenAPI 3.1 schema definitions.
 */
final class NavigationHeadlessProvider implements HeadlessSchemaProviderInterface
{
	public function __construct(
		private readonly Navigation $navigation,
		private readonly ?Sanitizer $sanitizer = null,
	) {
	}

	public function namespace(): string
	{
		return 'navigation';
	}

	public function handle(
		string $subPath,
		HeadlessRequest $request,
		TransformationContext $context,
	): HeadlessResponse {
		$method = strtoupper($request->method);
		$trimmed = trim($subPath, '/');
		$segments = $trimmed !== '' ? explode('/', $trimmed) : [];

		// GET /api/v1/navigation -> list all registered menus
		if ($segments === []) {
			if ($method !== 'GET') {
				return HeadlessResponse::error(405, 'method_not_allowed', 'Listing navigation menus supports GET only.');
			}
			$readGuard = $this->verifyReadScope($context);
			if ($readGuard !== null) {
				return $readGuard;
			}

			return $this->handleListMenus();
		}

		// GET /api/v1/navigation/breadcrumbs?path=/... or ?page_id=123
		if (count($segments) === 1 && strtolower($segments[0]) === 'breadcrumbs') {
			if ($method !== 'GET') {
				return HeadlessResponse::error(405, 'method_not_allowed', 'Resolving breadcrumbs supports GET only.');
			}
			$readGuard = $this->verifyReadScope($context);
			if ($readGuard !== null) {
				return $readGuard;
			}

			return $this->handleBreadcrumbs(null, $request, $context);
		}

		$handle = MenuDefinition::normalizeHandle($segments[0]);
		if ($handle === '') {
			return HeadlessResponse::error(400, 'invalid_handle', 'Invalid navigation menu handle.');
		}

		// GET /api/v1/navigation/{handle} -> resolve hierarchical tree
		if (count($segments) === 1) {
			if ($method !== 'GET') {
				return HeadlessResponse::error(405, 'method_not_allowed', 'Resolving a navigation tree supports GET only.');
			}
			$readGuard = $this->verifyReadScope($context);
			if ($readGuard !== null) {
				return $readGuard;
			}

			return $this->handleTree($handle, $request, $context);
		}

		$action = strtolower($segments[1] ?? '');

		if (count($segments) === 2) {
			// GET /api/v1/navigation/{handle}/breadcrumbs
			if ($action === 'breadcrumbs') {
				if ($method !== 'GET') {
					return HeadlessResponse::error(405, 'method_not_allowed', 'Resolving menu breadcrumbs supports GET only.');
				}
				$readGuard = $this->verifyReadScope($context);
				if ($readGuard !== null) {
					return $readGuard;
				}

				return $this->handleBreadcrumbs($handle, $request, $context);
			}

			// POST /api/v1/navigation/{handle}/reorder
			if ($action === 'reorder') {
				if ($method !== 'POST') {
					return HeadlessResponse::error(405, 'method_not_allowed', 'Reordering a navigation tree requires POST.');
				}
				$writeGuard = $this->verifyWriteScope($context);
				if ($writeGuard !== null) {
					return $writeGuard;
				}

				return $this->handleReorder($handle, $request, $context);
			}
		}

		return HeadlessResponse::error(404, 'not_found', sprintf('Unknown Navigation endpoint "/navigation/%s".', $trimmed));
	}

	private function handleListMenus(): HeadlessResponse
	{
		$menus = [];
		foreach ($this->navigation->menus() as $menu) {
			$menus[] = $menu->toPublicArray();
		}

		return new HeadlessResponse(200, [
			'menus' => $menus,
			'total' => count($menus),
		]);
	}

	private function handleTree(string $handle, HeadlessRequest $request, TransformationContext $context): HeadlessResponse
	{
		return $this->runAsPrincipal($context, function () use ($handle, $request, $context): HeadlessResponse {
			$menu = $this->navigation->menu($handle);
			if ($menu === null) {
				return HeadlessResponse::error(404, 'menu_not_found', sprintf('Navigation menu "%s" was not found.', $handle));
			}

			$targetPage = $this->resolvePageFromQuery($request);
			$currentUrl = isset($request->query['path']) && is_string($request->query['path']) && trim($request->query['path']) !== ''
				? trim($request->query['path'])
				: ($targetPage instanceof Page ? ResolutionContext::resolvePageUrl($targetPage, $context->language) : '');

			$treeOptions = [
				'currentPage' => $targetPage ?? $this->navigation->wire()->pages->newNullPage(),
				'currentUrl' => $currentUrl,
			];
			if ($context->language !== null) {
				$treeOptions['language'] = $context->language;
			}

			$tree = $this->navigation->tree($handle, $treeOptions);

			return new HeadlessResponse(200, $tree->toPublicArray());
		});
	}

	private function handleBreadcrumbs(?string $menuHandle, HeadlessRequest $request, TransformationContext $context): HeadlessResponse
	{
		return $this->runAsPrincipal($context, function () use ($menuHandle, $request, $context): HeadlessResponse {
			if ($menuHandle !== null && $this->navigation->menu($menuHandle) === null) {
				return HeadlessResponse::error(404, 'menu_not_found', sprintf('Navigation menu "%s" was not found.', $menuHandle));
			}

			$targetPage = $this->resolvePageFromQuery($request);
			$options = [];
			if ($menuHandle !== null && $menuHandle !== '') {
				$options['menu'] = $menuHandle;
			}
			if ($context->language !== null) {
				$options['language'] = $context->language;
			}
			if (isset($request->query['prepend_home']) && is_scalar($request->query['prepend_home'])) {
				$options['prependHome'] = filter_var($request->query['prepend_home'], FILTER_VALIDATE_BOOLEAN);
			}
			if (isset($request->query['include_current']) && is_scalar($request->query['include_current'])) {
				$options['includeCurrent'] = filter_var($request->query['include_current'], FILTER_VALIDATE_BOOLEAN);
			}

			$breadcrumbs = $this->navigation->breadcrumbs(
				$targetPage ?? $this->navigation->wire()->pages->newNullPage(),
				$options
			);

			return new HeadlessResponse(200, [
				'breadcrumbs' => $breadcrumbs->toArray(),
				'schema' => $breadcrumbs->toSchemaOrg(),
			]);
		});
	}

	private function handleReorder(string $handle, HeadlessRequest $request, TransformationContext $context): HeadlessResponse
	{
		$menu = $this->navigation->menu($handle);
		if ($menu === null) {
			return HeadlessResponse::error(404, 'menu_not_found', sprintf('Navigation menu "%s" was not found.', $handle));
		}

		$user = $context->principal?->user;
		if ($user === null || !$this->navigation->canEditMenu($menu, $user)) {
			return HeadlessResponse::error(403, 'forbidden', 'You do not have permission to reorder navigation nodes.');
		}

		if ((bool) $this->navigation->wire()->config->demo) {
			return HeadlessResponse::error(403, 'demo_mode', 'State-changing actions are disabled in demo mode.');
		}

		$body = $request->body;
		$nodesPayload = isset($body['nodes']) && is_array($body['nodes']) ? $body['nodes'] : null;

		if (!is_array($nodesPayload) || $nodesPayload === []) {
			return HeadlessResponse::error(422, 'invalid_payload', 'Expected a non-empty "nodes" array in request body.');
		}

		try {
			$updated = $this->runAsPrincipal($context, function () use ($handle, $nodesPayload): int {
				return $this->navigation->reorderTree($handle, array_values($nodesPayload));
			});
		} catch (\Throwable $e) {
			if (NavigationSelectorGuard::isInternalException($e)) {
				$this->navigation->wire()->log->save('navigation', sprintf(
					'Headless reorder failed for menu %s: [%s] %s',
					$handle,
					$e::class,
					$e->getMessage()
				));
				$message = (bool) $this->navigation->wire()->config->debug
					? $e->getMessage()
					: 'Unable to reorder navigation nodes.';
				return HeadlessResponse::error(500, 'internal_error', $message);
			}
			return HeadlessResponse::error(422, 'validation_error', $e->getMessage());
		}

		if ($updated > 0) {
			$this->navigation->react()->notifyResourceSaved('navigation:tree:' . $handle, $user);
		}

		return new HeadlessResponse(200, [
			'menu' => $handle,
			'updated' => $updated,
		]);
	}

	private function verifyReadScope(TransformationContext $context): ?HeadlessResponse
	{
		$principal = $context->principal;
		if ($principal === null || !$principal->isAuthenticated()) {
			return null;
		}

		if (!$this->hasNavigationScope($principal->scopes, 'navigation:read')) {
			return HeadlessResponse::error(403, 'forbidden', 'Missing required scope "navigation:read".');
		}

		return null;
	}

	private function verifyWriteScope(TransformationContext $context): ?HeadlessResponse
	{
		$principal = $context->principal;
		if ($principal === null || !$principal->isAuthenticated()) {
			return HeadlessResponse::error(401, 'unauthorized', 'Authentication required to reorder navigation nodes.');
		}

		if (!$this->hasNavigationScope($principal->scopes, 'navigation:write')) {
			return HeadlessResponse::error(403, 'forbidden', 'Missing required scope "navigation:write".');
		}

		return null;
	}

	/**
	 * @param list<string> $scopes
	 */
	private function hasNavigationScope(array $scopes, string $requiredScope): bool
	{
		if (
			in_array('*', $scopes, true)
			|| in_array('navigation:*', $scopes, true)
			|| in_array($requiredScope, $scopes, true)
		) {
			return true;
		}

		if ($requiredScope === 'navigation:read' && in_array('navigation:write', $scopes, true)) {
			return true;
		}

		return false;
	}

	private function resolvePageFromQuery(HeadlessRequest $request): ?Page
	{
		$pages = $this->navigation->wire()->pages;

		$rawPageId = $request->query['page_id'] ?? null;
		$pageId = is_int($rawPageId)
			? $rawPageId
			: (is_string($rawPageId) && ctype_digit(trim($rawPageId)) ? (int) trim($rawPageId) : 0);
		if ($pageId > 0) {
			return NavigationSelectorGuard::resolveViewablePage($pages, $this->sanitizer, $pageId);
		}

		$path = isset($request->query['path']) && is_string($request->query['path'])
			? trim($request->query['path'])
			: '';
		if ($path !== '') {
			return NavigationSelectorGuard::resolveViewablePage($pages, $this->sanitizer, $path);
		}

		return null;
	}

	/**
	 * @template T
	 * @param callable(): T $callback
	 * @return T
	 */
	private function runAsPrincipal(TransformationContext $context, callable $callback): mixed
	{
		$wire = $this->navigation->wire();
		$users = $wire->users;
		$prevUser = $users->getCurrentUser();
		$targetUser = $context->principal?->user;
		if (!$targetUser instanceof User || !$targetUser->id) {
			$targetUser = $users->getGuestUser();
		}

		$switched = $targetUser->id !== $prevUser->id;
		if ($switched) {
			$users->setCurrentUser($targetUser);
		}

		try {
			return $callback();
		} finally {
			if ($switched && $prevUser->id) {
				$users->setCurrentUser($prevUser);
			}
		}
	}

	public function schema(): array
	{
		return [
			'/navigation' => [
				'get' => [
					'summary' => 'List all registered navigation menus',
					'tags' => ['Navigation'],
					'responses' => [
						'200' => [
							'description' => 'Public metadata for registered navigation menus',
						],
					],
				],
			],
			'/navigation/breadcrumbs' => [
				'get' => [
					'summary' => 'Resolve breadcrumbs across all registered navigation menus',
					'tags' => ['Navigation'],
					'parameters' => [
						[
							'name' => 'path',
							'in' => 'query',
							'required' => false,
							'schema' => ['type' => 'string'],
						],
						[
							'name' => 'page_id',
							'in' => 'query',
							'required' => false,
							'schema' => ['type' => 'integer'],
						],
						[
							'name' => 'prepend_home',
							'in' => 'query',
							'required' => false,
							'schema' => ['type' => 'boolean'],
						],
						[
							'name' => 'include_current',
							'in' => 'query',
							'required' => false,
							'schema' => ['type' => 'boolean'],
						],
					],
					'responses' => [
						'200' => [
							'description' => 'Resolved breadcrumbs and Schema.org BreadcrumbList JSON-LD',
						],
					],
				],
			],
			'/navigation/{handle}' => [
				'get' => [
					'summary' => 'Resolve hierarchical navigation tree for a menu handle',
					'tags' => ['Navigation'],
					'parameters' => [
						[
							'name' => 'handle',
							'in' => 'path',
							'required' => true,
							'schema' => ['type' => 'string'],
						],
						[
							'name' => 'path',
							'in' => 'query',
							'required' => false,
							'schema' => ['type' => 'string'],
						],
						[
							'name' => 'page_id',
							'in' => 'query',
							'required' => false,
							'schema' => ['type' => 'integer'],
						],
					],
					'responses' => [
						'200' => [
							'description' => 'Resolved hierarchical navigation tree',
						],
					],
				],
			],
			'/navigation/{handle}/breadcrumbs' => [
				'get' => [
					'summary' => 'Resolve breadcrumbs and Schema.org BreadcrumbList for a menu handle',
					'tags' => ['Navigation'],
					'parameters' => [
						[
							'name' => 'handle',
							'in' => 'path',
							'required' => true,
							'schema' => ['type' => 'string'],
						],
						[
							'name' => 'path',
							'in' => 'query',
							'required' => false,
							'schema' => ['type' => 'string'],
						],
						[
							'name' => 'page_id',
							'in' => 'query',
							'required' => false,
							'schema' => ['type' => 'integer'],
						],
						[
							'name' => 'prepend_home',
							'in' => 'query',
							'required' => false,
							'schema' => ['type' => 'boolean'],
						],
						[
							'name' => 'include_current',
							'in' => 'query',
							'required' => false,
							'schema' => ['type' => 'boolean'],
						],
					],
					'responses' => [
						'200' => [
							'description' => 'Resolved breadcrumbs and Schema.org BreadcrumbList JSON-LD',
						],
					],
				],
			],
			'/navigation/{handle}/reorder' => [
				'post' => [
					'summary' => 'Batch-reorder navigation nodes in a menu',
					'tags' => ['Navigation'],
					'parameters' => [
						[
							'name' => 'handle',
							'in' => 'path',
							'required' => true,
							'schema' => ['type' => 'string'],
						],
					],
					'requestBody' => [
						'required' => true,
						'content' => [
							'application/json' => [
								'schema' => [
									'type' => 'object',
									'required' => ['nodes'],
									'properties' => [
										'nodes' => [
											'type' => 'array',
											'minItems' => 1,
											'items' => [
												'type' => 'object',
												'required' => ['id'],
												'properties' => [
													'id' => ['type' => 'string'],
													'parent_id' => ['type' => ['string', 'null']],
													'sort' => ['type' => 'integer'],
												],
											],
										],
									],
								],
							],
						],
					],
					'responses' => [
						'200' => [
							'description' => 'Reorder result',
						],
						'401' => [
							'description' => 'Authentication required',
						],
						'403' => [
							'description' => 'Missing required scope or menu edit permission',
						],
						'404' => [
							'description' => 'Navigation menu not found',
						],
						'422' => [
							'description' => 'Invalid or depth-overflowing reorder payload',
						],
					],
				],
			],
		];
	}

	public function componentSchemas(): array
	{
		return [
			'NavigationNode' => [
				'type' => 'object',
				'properties' => [
					'id' => ['type' => 'string'],
					'parentId' => ['type' => 'string'],
					'menuHandle' => ['type' => 'string'],
					'type' => ['type' => 'string', 'enum' => ['page', 'url', 'entry', 'passive', 'children']],
					'title' => ['type' => 'string'],
					'description' => ['type' => 'string'],
					'panelHandle' => ['type' => 'string'],
					'icon' => ['type' => 'string'],
					'url' => ['type' => 'string'],
					'depth' => ['type' => 'integer'],
					'sort' => ['type' => 'integer'],
					'isActive' => ['type' => 'boolean'],
					'isActiveTrail' => ['type' => 'boolean'],
					'hasChildren' => ['type' => 'boolean'],
					'openNewTab' => ['type' => 'boolean'],
					'isExternal' => ['type' => 'boolean'],
					'isPassive' => ['type' => 'boolean'],
					'passiveKind' => ['type' => 'string'],
					'pageId' => ['type' => 'integer'],
					'entryId' => ['type' => 'string'],
					'entryType' => ['type' => 'string'],
					'visible' => ['type' => 'boolean'],
					'targetPublished' => ['type' => 'boolean'],
					'itemClasses' => ['type' => 'array', 'items' => ['type' => 'string']],
					'linkClasses' => ['type' => 'array', 'items' => ['type' => 'string']],
					'attributes' => ['type' => 'object'],
					'customData' => ['type' => 'object'],
					'children' => [
						'type' => 'array',
						'items' => ['$ref' => '#/components/schemas/NavigationNode'],
					],
				],
			],
			'NavigationTree' => [
				'type' => 'object',
				'properties' => [
					'menu' => [
						'type' => 'object',
						'properties' => [
							'handle' => ['type' => 'string'],
							'title' => ['type' => 'string'],
							'description' => ['type' => 'string'],
							'icon' => ['type' => 'string'],
							'maxDepth' => ['type' => 'integer'],
							'customFields' => ['type' => 'array', 'items' => ['type' => 'string']],
						],
					],
					'nodes' => [
						'type' => 'array',
						'items' => ['$ref' => '#/components/schemas/NavigationNode'],
					],
					'pageIds' => [
						'type' => 'array',
						'items' => ['type' => 'integer'],
					],
					'totalRootNodes' => ['type' => 'integer'],
					'totalNodes' => ['type' => 'integer'],
				],
			],
		];
	}

	public function resourceSchema(string $type): ?array
	{
		if ($type === 'navigation') {
			return $this->componentSchemas()['NavigationTree'];
		}

		return null;
	}

	public function typeScript(?string $type = null): ?string
	{
		if ($type !== null && $type !== 'navigation') {
			return null;
		}

		return implode("\n", [
			'export interface NavigationNode {',
			'  id: string;',
			'  parentId: string;',
			'  menuHandle: string;',
			'  type: "page" | "url" | "entry" | "passive" | "children";',
			'  title: string;',
			'  description: string;',
			'  panelHandle: string;',
			'  icon: string;',
			'  url: string;',
			'  depth: number;',
			'  sort: number;',
			'  isActive: boolean;',
			'  isActiveTrail: boolean;',
			'  hasChildren: boolean;',
			'  openNewTab: boolean;',
			'  isExternal: boolean;',
			'  isPassive: boolean;',
			'  passiveKind: string;',
			'  pageId: number;',
			'  entryId: string;',
			'  entryType: string;',
			'  visible: boolean;',
			'  targetPublished: boolean;',
			'  itemClasses: string[];',
			'  linkClasses: string[];',
			'  attributes: Record<string, string>;',
			'  customData: Record<string, unknown>;',
			'  children: NavigationNode[];',
			'}',
			'',
			'export interface NavigationTree {',
			'  menu: {',
			'    handle: string;',
			'    title: string;',
			'    description: string;',
			'    icon: string;',
			'    maxDepth: number;',
			'    customFields: string[];',
			'  };',
			'  nodes: NavigationNode[];',
			'  pageIds: number[];',
			'  totalRootNodes: number;',
			'  totalNodes: number;',
			'}',
		]);
	}
}
