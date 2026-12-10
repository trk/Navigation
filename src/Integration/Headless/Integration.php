<?php

declare(strict_types=1);

namespace Totoglu\Navigation\Integration\Headless;

use ProcessWire\HookEvent;
use ProcessWire\Headless;
use ProcessWire\Navigation;

/**
 * Optional Headless integration: exposes `/api/v1/navigation/*` through
 * `NavigationHeadlessProvider`, registers `navigation:*` scopes and `navigation.*` webhook events,
 * and delivers `Navigation::dispatchEvent()` calls as webhooks. Booted by
 * `Navigation::bootIntegrations()`; does nothing when Headless is not installed.
 */
final class Integration
{
	public static bool $simulateUninstalled = false;

	/** @var array<int, list<string>> */
	private static array $hookIdsByInstance = [];

	public static function boot(Navigation $navigation): void
	{
		if (self::$simulateUninstalled) {
			return;
		}
		$instanceId = spl_object_id($navigation);
		if (isset(self::$hookIdsByInstance[$instanceId])) {
			return;
		}

		$wire = $navigation->wire();
		$modules = $wire->modules;
		$isInstalled = $modules->isInstalled('Headless')
			|| $wire->fuel->get('headless') instanceof Headless;
		if (!$isInstalled) {
			return;
		}

		$attachedProvider = null;
		$hooks = [];

		$hooks[] = $navigation->addHookAfter('Headless::registerProviders', static function (HookEvent $event) use ($navigation, &$attachedProvider): void {
			if (!$event->object instanceof Headless) {
				return;
			}
			if ($attachedProvider !== null && $event->object->registeredProvider('navigation') === $attachedProvider) {
				return;
			}
			self::attach($navigation, $event->object);
			$attachedProvider = $event->object->registeredProvider('navigation');
		});

		$hooks[] = $navigation->addHookAfter('Navigation::dispatchEvent', static function (HookEvent $event): void {
			if (self::$simulateUninstalled) {
				return;
			}
			$eventWire = $event->wire();
			if ((bool) $eventWire->config->demo) {
				return;
			}
			$eventModules = $eventWire->modules;
			$headless = $eventWire->fuel->get('headless');
			if (!$headless instanceof Headless && $eventModules->isInstalled('Headless')) {
				$headless = $eventModules->get('Headless');
			}
			if (!$headless instanceof Headless) {
				return;
			}
			try {
				$headless->webhookDispatcher()->dispatch((string) $event->arguments(0), (array) $event->arguments(1));
			} catch (\Throwable $e) {
				$eventWire->log->save('navigation', 'Headless webhook delivery failed: ' . $e->getMessage());
			}
		});

		self::$hookIdsByInstance[$instanceId] = $hooks;
	}

	public static function unhook(Navigation $navigation): void
	{
		$instanceId = spl_object_id($navigation);
		foreach (self::$hookIdsByInstance[$instanceId] ?? [] as $hookId) {
			if ($hookId !== '') {
				$navigation->removeHook($hookId);
			}
		}
		unset(self::$hookIdsByInstance[$instanceId]);
	}

	public static function attach(Navigation $navigation, Headless $headless): void
	{
		$headless->batchRegistration(static function (Headless $headless) use ($navigation): void {
			$headless->registerProvider(new NavigationHeadlessProvider($navigation, $navigation->wire()->sanitizer));
			$headless->registerScopes([
				'navigation:read' => 'navigation:read',
				'navigation:write' => 'navigation:write',
			]);
			$headless->registerWebhookEvents([
				'navigation.saved' => 'navigation.saved',
				'navigation.reordered' => 'navigation.reordered',
				'navigation.deleted' => 'navigation.deleted',
			]);
		});
	}
}
