<?php // __(file-not-translatable)

declare(strict_types=1);

namespace Totoglu\Navigation\Tests\Unit;

use ProcessWire\Permission;
use ProcessWire\React;
use ProcessWire\Role;
use ProcessWire\User;
use ProcessWire\Entries;
use ProcessWire\Navigation;
use Totoglu\Entries\Entity\EntryItem;
use Totoglu\Navigation\Schema\NavigationBlueprints;
use function ProcessWire\bootNavigationForTesting;
use function ProcessWire\wire;

require_once dirname(__DIR__) . '/bootstrap.php';

test('Navigation lazily registers navigation command search provider, enforces per-menu RBAC, builds ?menu= routes, caps at 5, and guards selectors', function (): void {
	bootNavigationForTesting();

	$nav = wire('navigation');
	expect($nav)->toBeInstanceOf(Navigation::class);

	$react = wire('react') instanceof React ? wire('react') : React::instance();
	$registry = $react->commandSearch();

	expect($registry->has('navigation'))->toBeTrue();

	$entries = Entries::instance();
	expect($entries)->toBeInstanceOf(Entries::class);
	NavigationBlueprints::register($entries);

	$token = 'wncmd' . bin2hex(random_bytes(4));
	$createdEntryIds = [];
	$users = wire('users');
	$roles = wire('roles');
	$permissions = wire('permissions');
	$prevUser = $users->getCurrentUser();
	$superUser = $users->get('roles=superuser');
	expect($superUser instanceof User && $superUser->id > 0)->toBeTrue();

	$createdNavPerm = false;
	$createdNavAdminPerm = false;
	$navPerm = null;
	$navAdminPerm = null;
	$restrictedPerm = null;
	$roleEditor = null;
	$roleAdmin = null;
	$roleUnpriv = null;
	$userEditor = null;
	$userAdmin = null;
	$userUnpriv = null;

	$users->setCurrentUser($superUser);

	try {
		$navPerm = $permissions->get('navigation');
		if (!$navPerm instanceof Permission || !$navPerm->id) {
			$navPerm = $permissions->add('navigation');
			$createdNavPerm = true;
		}

		$navAdminPerm = $permissions->get('navigation-admin');
		if (!$navAdminPerm instanceof Permission || !$navAdminPerm->id) {
			$navAdminPerm = $permissions->add('navigation-admin');
			$createdNavAdminPerm = true;
		}

		$restrictedPermName = 'nav-menu-restrict-' . $token;
		$restrictedPerm = $permissions->add($restrictedPermName);

		$roleEditor = $roles->add('nav-cmd-ed-' . $token);
		$roleEditor->addPermission($navPerm);
		$roles->save($roleEditor);

		$roleAdmin = $roles->add('nav-cmd-adm-' . $token);
		$roleAdmin->addPermission($navAdminPerm);
		$roles->save($roleAdmin);

		$roleUnpriv = $roles->add('nav-cmd-no-' . $token);
		$roles->save($roleUnpriv);

		$userEditor = $users->add('nav-u-ed-' . $token);
		$userEditor->addRole('guest');
		$userEditor->addRole($roleEditor);
		$userEditor->pass = bin2hex(random_bytes(8));
		$users->save($userEditor);

		$userAdmin = $users->add('nav-u-adm-' . $token);
		$userAdmin->addRole('guest');
		$userAdmin->addRole($roleAdmin);
		$userAdmin->pass = bin2hex(random_bytes(8));
		$users->save($userAdmin);

		$userUnpriv = $users->add('nav-u-no-' . $token);
		$userUnpriv->addRole('guest');
		$userUnpriv->addRole($roleUnpriv);
		$userUnpriv->pass = bin2hex(random_bytes(8));
		$users->save($userUnpriv);
		$publicHandle = 'header-' . $token;
		$restrictedHandle = 'restricted-' . $token;

		$publicMenu = $entries->create(NavigationBlueprints::TYPE_MENUS, [
			'title' => "Header Menu {$token}",
			'handle' => $publicHandle,
		]);
		$publicMenu->status = EntryItem::STATUS_PUBLISHED;
		$entries->save($publicMenu);
		$createdEntryIds[] = $publicMenu->id;

		$restrictedMenu = $entries->create(NavigationBlueprints::TYPE_MENUS, [
			'title' => "Restricted Menu {$token}",
			'handle' => $restrictedHandle,
			'permission' => $restrictedPermName,
		]);
		$restrictedMenu->status = EntryItem::STATUS_PUBLISHED;
		$entries->save($restrictedMenu);
		$createdEntryIds[] = $restrictedMenu->id;

		for ($i = 1; $i <= 5; $i++) {
			$extra = $entries->create(NavigationBlueprints::TYPE_MENUS, [
				'title' => "Extra Menu {$i} {$token}",
				'handle' => "extra-{$i}-{$token}",
			]);
			$extra->status = EntryItem::STATUS_PUBLISHED;
			$entries->save($extra);
			$createdEntryIds[] = $extra->id;
		}

		$nav->clearCache();

		// RBAC: Guest denied
		$guest = $users->getGuestUser();
		$users->setCurrentUser($guest);
		$guestHits = array_values(array_filter(
			$registry->search($token, $guest, 16, 5),
			static fn(array $item): bool => str_starts_with((string) ($item['id'] ?? ''), 'nav-')
		));
		expect($guestHits)->toBe([]);

		// RBAC: Unprivileged logged-in user denied
		$users->setCurrentUser($userUnpriv);
		$unprivHits = array_values(array_filter(
			$registry->search($token, $userUnpriv, 16, 5),
			static fn(array $item): bool => str_starts_with((string) ($item['id'] ?? ''), 'nav-')
		));
		expect($unprivHits)->toBe([]);

		// RBAC: navigation user sees public menus, NOT restricted menu
		$users->setCurrentUser($userEditor);
		$editorRestrictedHits = array_values(array_filter(
			$registry->search($restrictedHandle, $userEditor, 16, 5),
			static fn(array $item): bool => str_starts_with((string) ($item['id'] ?? ''), 'nav-')
		));
		expect($editorRestrictedHits)->toBe([]);

		$editorPublicHits = array_values(array_filter(
			$registry->search($publicHandle, $userEditor, 16, 5),
			static fn(array $item): bool => str_starts_with((string) ($item['id'] ?? ''), 'nav-')
		));
		expect($editorPublicHits)->toHaveCount(1);

		// RBAC: navigation-admin sees restricted menu & total cap 5 across menus
		$users->setCurrentUser($userAdmin);
		$adminRestrictedHits = array_values(array_filter(
			$registry->search($restrictedHandle, $userAdmin, 16, 5),
			static fn(array $item): bool => str_starts_with((string) ($item['id'] ?? ''), 'nav-')
		));
		expect($adminRestrictedHits)->toHaveCount(1);

		$results = array_values(array_filter(
			$registry->search($token, $userAdmin, 16, 5),
			static fn(array $item): bool => str_starts_with((string) ($item['id'] ?? ''), 'nav-')
		));
		expect(count($results))->toBe(5);

		$procId = (int) wire('modules')->getModuleID('ProcessNavigation');
		$adminPage = $procId > 0 ? wire('pages')->get("template=admin, process={$procId}, include=all") : null;
		$expectedBase = ($adminPage && $adminPage->id > 0 && trim((string) $adminPage->url) !== '')
			? rtrim((string) $adminPage->url, '/') . '/'
			: rtrim($react->workspaces()->resolveUrl('navigation'), '/') . '/';

		expect($editorPublicHits[0]['id'] ?? '')->toBe('nav-menu-' . $publicHandle)
			->and($editorPublicHits[0]['badge'] ?? '')->toBe('Menu')
			->and($editorPublicHits[0]['icon'] ?? '')->toBe('sitemap')
			->and($editorPublicHits[0]['isInertia'] ?? false)->toBeTrue()
			->and($editorPublicHits[0]['href'] ?? '')->toBe($expectedBase . '?menu=' . rawurlencode($publicHandle));

		// Per-provider limit < 5
		$limited = array_values(array_filter(
			$registry->search($token, $userAdmin, 16, 2),
			static fn(array $item): bool => str_starts_with((string) ($item['id'] ?? ''), 'nav-')
		));
		expect(count($limited))->toBeLessThanOrEqual(2);

		// Selector injection safety
		$users->setCurrentUser($superUser);
		$injected = array_values(array_filter(
			$registry->search($token . '", id>0, (handle!=', $superUser, 16, 5),
			static fn(array $item): bool => str_starts_with((string) ($item['id'] ?? ''), 'nav-')
		));
		expect($injected)->toBe([]);
	} finally {
		if ($superUser instanceof User && $superUser->id > 0) {
			try {
				$users->setCurrentUser($superUser);
			} catch (\Throwable) {
			}
		}
		foreach ($createdEntryIds as $id) {
			try {
				$entries->delete($id);
			} catch (\Throwable) {
			}
		}
		try {
			$nav->clearCache();
		} catch (\Throwable) {
		}
		foreach ([$userEditor, $userAdmin, $userUnpriv] as $u) {
			if ($u instanceof User && $u->id) {
				try {
					$users->delete($u);
				} catch (\Throwable) {
				}
			}
		}
		foreach ([$roleEditor, $roleAdmin, $roleUnpriv] as $r) {
			if ($r instanceof Role && $r->id) {
				try {
					$roles->delete($r);
				} catch (\Throwable) {
				}
			}
		}
		if ($restrictedPerm instanceof Permission && $restrictedPerm->id) {
			try {
				$permissions->delete($restrictedPerm);
			} catch (\Throwable) {
			}
		}
		if ($createdNavPerm && $navPerm instanceof Permission && $navPerm->id) {
			try {
				$permissions->delete($navPerm);
			} catch (\Throwable) {
			}
		}
		if ($createdNavAdminPerm && $navAdminPerm instanceof Permission && $navAdminPerm->id) {
			try {
				$permissions->delete($navAdminPerm);
			} catch (\Throwable) {
			}
		}
		if ($prevUser instanceof User && $prevUser->id > 0) {
			try {
				$users->setCurrentUser($prevUser);
			} catch (\Throwable) {
			}
		}
	}
});
