<?php // __(file-not-translatable)

declare(strict_types=1);

namespace ProcessWire;

if (PHP_SAPI === 'cli') {
	@ini_set('memory_limit', '1G');
}

$moduleRoot = dirname(__DIR__);
$pwRoot = dirname($moduleRoot, 3);
if ((!class_exists(ProcessWire::class, false) || ProcessWire::getCurrentInstance() === null) && is_file($pwRoot . '/index.php')) {
	require_once $pwRoot . '/index.php';
}

$inertiaRoot = dirname($moduleRoot) . '/Inertia';
$reactRoot = dirname($moduleRoot) . '/React';
$entriesRoot = dirname($moduleRoot) . '/Entries';
$headlessRoot = dirname($moduleRoot) . '/Headless';

if (is_dir($inertiaRoot . '/src')) {
	wire('classLoader')->addNamespace('Totoglu\\Inertia', $inertiaRoot . '/src/');
}
if (is_dir($reactRoot . '/src')) {
	wire('classLoader')->addNamespace('Totoglu\\React', $reactRoot . '/src/');
}
if (is_dir($entriesRoot . '/src')) {
	wire('classLoader')->addNamespace('Totoglu\\Entries', $entriesRoot . '/src/');
}
if (is_dir($entriesRoot . '/commands')) {
	wire('classLoader')->addNamespace('Totoglu\\Entries\\Commands', $entriesRoot . '/commands/');
}
if (is_dir($headlessRoot . '/src')) {
	wire('classLoader')->addNamespace('Totoglu\\Headless', $headlessRoot . '/src/');
}
if (is_dir($moduleRoot . '/src')) {
	wire('classLoader')->addNamespace('Totoglu\\Navigation', $moduleRoot . '/src/');
}
if (is_dir($moduleRoot . '/commands')) {
	wire('classLoader')->addNamespace('Totoglu\\Navigation\\Commands', $moduleRoot . '/commands/');
}
if (is_file($entriesRoot . '/EntriesField.php')) {
	require_once $entriesRoot . '/EntriesField.php';
}
if (is_file($entriesRoot . '/Entries.module.php')) {
	require_once $entriesRoot . '/Entries.module.php';
}
if (is_file($headlessRoot . '/Headless.module.php')) {
	require_once $headlessRoot . '/Headless.module.php';
}
require_once $moduleRoot . '/Navigation.module.php';
require_once $moduleRoot . '/ProcessNavigation.module.php';
require_once $moduleRoot . '/MarkupNavigation.module.php';

/**
 * Ensure React, Entries, and Navigation are booted in memory for testing.
 */
function bootNavigationForTesting(): Entries
{
	$modules = wire('modules');
	$users = wire('users');
	$currentUser = wire('user');
	if ($users && (!$currentUser || !$currentUser->isSuperuser())) {
		$adminUser = $users->get('roles=superuser');
		if ($adminUser && $adminUser->id) {
			$users->setCurrentUser($adminUser);
		}
	}

	$reactBootstrap = dirname(__DIR__, 2) . '/React/tests/bootstrap.php';
	if (is_file($reactBootstrap)) {
		require_once $reactBootstrap;
		$workspace = bootReactForTesting();
	} else {
		$workspace = wire('react');
		if (!$workspace instanceof React) {
			$workspace = new React();
			wire($workspace);
			$workspace->wired();
			$workspace->init();
		}
		$modules->set('React', $workspace);
	}

	$entries = wire('entries');
	if (!$entries instanceof Entries) {
		$entries = new Entries();
		wire($entries);
		$entries->wired();
		$entries->init();
	} else {
		$entries->tableManager()->install();
	}
	$modules->set('Entries', $entries);

	$nav = wire('navigation');
	if (!$nav instanceof Navigation) {
		$nav = new Navigation();
		wire($nav);
		$nav->wired();
		$nav->init();
	}
	$modules->set('Navigation', $nav);

	$markup = new MarkupNavigation();
	wire($markup);
	$modules->set('MarkupNavigation', $markup);

	return $entries;
}

bootNavigationForTesting();
