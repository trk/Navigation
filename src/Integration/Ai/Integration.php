<?php

declare(strict_types=1);

namespace Totoglu\Navigation\Integration\Ai;

use ProcessWire\Ai;
use ProcessWire\HookEvent;
use ProcessWire\Navigation;
use Totoglu\Ai\Capability\CapabilityRegistry;
use Totoglu\Navigation\Entity\MenuDefinition;
use Totoglu\Navigation\Schema\NavigationBlueprints;

/**
 * Optional `Ai` sibling integration for `Navigation`:
 * - Registers read-only `NavigationCapabilityProvider` (`navigation` namespace) via `Ai::registerCapabilities`.
 * - Opts editorial menu node blueprints into `Ai::collectEligibleBlueprints` while keeping internal settings closed.
 */
final class Integration
{
	/** @var array<int, list<string>> */
	private static array $hookIdsByWire = [];

	public static function boot(Navigation $navigation): void
	{
		$wire = $navigation->wire();
		$isInstalled = $wire->modules->isInstalled('Ai')
			|| $wire->fuel->get('ai') instanceof Ai;
		if (!$isInstalled) {
			return;
		}

		self::detachHooks($navigation);
		$wireId = spl_object_id($wire);
		$ids = [];

		$capHookId = $navigation->addHookAfter('Ai::registerCapabilities', static function (HookEvent $event) use ($navigation): void {
			$registry = $event->arguments(0);
			if (!$registry instanceof CapabilityRegistry) {
				return;
			}
			$registry->registerProvider(new NavigationCapabilityProvider($navigation));
		});
		if (is_string($capHookId) && $capHookId !== '') {
			$ids[] = $capHookId;
		}

		$eligibleHookId = $navigation->addHookAfter('Ai::collectEligibleBlueprints', static function (HookEvent $event) use ($navigation): void {
			$list = is_array($event->return) ? $event->return : [];
			$nodeTypes = [NavigationBlueprints::TYPE_NODES];
			foreach ($navigation->menus() as $menu) {
				if ($menu instanceof MenuDefinition) {
					$nodeTypes[] = $menu->nodeBlueprintName();
				}
			}
			$event->return = array_values(array_unique(array_merge($list, $nodeTypes)));
		});
		if (is_string($eligibleHookId) && $eligibleHookId !== '') {
			$ids[] = $eligibleHookId;
		}

		$eventHookId = $navigation->addHookAfter('Navigation::dispatchEvent', static function (HookEvent $event) use ($navigation): void {
			$eventName = $event->arguments(0);
			if (!is_string($eventName) || !in_array($eventName, ['navigation.saved', 'navigation.deleted'], true)) {
				return;
			}
			$ai = $navigation->wire()->fuel->get('ai');
			if ($ai instanceof Ai) {
				$ai->clearEligibleBlueprintsCache();
			}
		});
		if (is_string($eventHookId) && $eventHookId !== '') {
			$ids[] = $eventHookId;
		}

		if ($ids !== []) {
			self::$hookIdsByWire[$wireId] = $ids;
		}
	}

	public static function detach(Navigation $navigation): void
	{
		self::detachHooks($navigation);

		$ai = $navigation->wire()->fuel->get('ai');
		if ($ai instanceof Ai) {
			$ai->capabilities()->reset();
			$ai->clearEligibleBlueprintsCache();
		}
	}

	public static function unhook(Navigation $navigation): void
	{
		self::detach($navigation);
	}

	private static function detachHooks(Navigation $navigation): void
	{
		$wireId = spl_object_id($navigation->wire());
		foreach (self::$hookIdsByWire[$wireId] ?? [] as $hookId) {
			$navigation->removeHook($hookId);
		}
		unset(self::$hookIdsByWire[$wireId]);
	}
}
