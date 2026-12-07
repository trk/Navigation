<?php // __(file-not-translatable)

declare(strict_types=1);

namespace ProcessWire;

use Totoglu\Navigation\Entity\MenuDefinition;
use Totoglu\Navigation\Schema\NavigationBlueprints;

test('P1-1: Ancestor page rename, move, and trash/restore invalidate child-linked cached menu while preserving unrelated menu cache', function (): void {
	$wire = wire();
	$nav = Navigation::instance($wire);
	$prevUser = $wire->user;
	$wire->users->setCurrentUser($wire->users->get($wire->config->superUserPageID));

	$suffix = substr(md5(uniqid('nav_aw2_', true)), 0, 8);
	$parentA = $wire->pages->new([
		'template' => 'page',
		'parent' => $wire->pages->get('/'),
		'name' => "nav-anc-a-{$suffix}",
		'title' => "Ancestor A {$suffix}",
	]);
	$childB = $wire->pages->new([
		'template' => 'page',
		'parent' => $parentA,
		'name' => "nav-child-b-{$suffix}",
		'title' => "Child B {$suffix}",
	]);
	$containerC = $wire->pages->new([
		'template' => 'page',
		'parent' => $wire->pages->get('/'),
		'name' => "nav-cont-c-{$suffix}",
		'title' => "Container C {$suffix}",
	]);

	$mainHandle = "aw2-main-{$suffix}";
	$otherHandle = "aw2-other-{$suffix}";
	$nav->saveMenu(['handle' => $mainHandle, 'title' => "Main {$suffix}", 'cache_ttl' => 3600]);
	$nav->saveMenu(['handle' => $otherHandle, 'title' => "Other {$suffix}", 'cache_ttl' => 3600]);
	$n1 = $nav->createNode($mainHandle, ['node_type' => 'page', 'target_page' => $childB->id, 'title' => 'Child Link']);
	$nav->saveNode($n1);
	$n2 = $nav->createNode($otherHandle, ['node_type' => 'url', 'url' => 'https://example.test/static', 'title' => 'Static Link']);
	$nav->saveNode($n2);

	try {
		$treeBefore = $nav->tree($mainHandle);
		expect($treeBefore->nodes())->toHaveCount(1)
			->and($treeBefore->nodes()[0]->url)->toContain("nav-anc-a-{$suffix}/nav-child-b-{$suffix}");

		// Warm unrelated menu cache
		$otherBefore = $nav->tree($otherHandle);
		expect($otherBefore->nodes())->toHaveCount(1);

		// 1. Rename ancestor A -> main must invalidate immediately
		$parentA->of(false);
		$parentA->name = "nav-anc-renamed-{$suffix}";
		$wire->pages->save($parentA);

		$treeRenamed = $nav->tree($mainHandle);
		expect($treeRenamed->nodes())->toHaveCount(1)
			->and($treeRenamed->nodes()[0]->url)->toContain("nav-anc-renamed-{$suffix}/nav-child-b-{$suffix}");

		// 2. Move ancestor A under container C -> main must invalidate immediately
		$parentA->of(false);
		$parentA->parent = $containerC;
		$wire->pages->save($parentA);

		$treeMoved = $nav->tree($mainHandle);
		expect($treeMoved->nodes())->toHaveCount(1)
			->and($treeMoved->nodes()[0]->url)->toContain("nav-cont-c-{$suffix}/nav-anc-renamed-{$suffix}/nav-child-b-{$suffix}");

		// 3. Trash ancestor A -> child B becomes trashed/hidden, main must invalidate
		$wire->pages->trash($parentA);
		$treeTrashed = $nav->tree($mainHandle);
		expect($treeTrashed->nodes())->toHaveCount(0);

		// 4. Restore ancestor A -> child B returns
		$wire->pages->uncacheAll();
		$parentATrashed = $wire->pages->get("id={$parentA->id}, include=all");
		$parentATrashed->of(false);
		$parentATrashed->parent = $containerC;
		$parentATrashed->removeStatus(Page::statusTrash);
		$wire->pages->save($parentATrashed);
		$wire->pages->uncacheAll();
		$treeRestored = $nav->tree($mainHandle);
		expect($treeRestored->nodes())->toHaveCount(1);
	} finally {
		$nav->deleteMenu($mainHandle);
		$nav->deleteMenu($otherHandle);
		if ($parentA->id) {
			$wire->pages->delete($parentA, true);
		}
		if ($containerC->id) {
			$wire->pages->delete($containerC, true);
		}
		$wire->users->setCurrentUser($prevUser);
	}
});

test('P2-2: NavigationBlueprints::registerMenuNodeBlueprint disables entity encoding when registering custom-field menu blueprints', function (): void {
	$wire = wire();
	/** @var Entries $entries */
	$entries = $wire->entries;
	$suffix = substr(md5(uniqid('nav_bp_', true)), 0, 8);
	$menu = new MenuDefinition(
		handle: "aw2-custom-{$suffix}",
		title: "Brand & Partner's Menu",
		description: '',
		maxDepth: 3,
		fields: [
			'custom_note' => [
				'type' => 'text',
				'label' => "Owner's & Partner Note",
			],
		],
		source: 'yaml',
	);

	$prevEncode = (bool) __(true, 'entityEncode');
	__(true, 'entityEncode', true);
	try {
		$bpName = NavigationBlueprints::registerMenuNodeBlueprint($entries, $menu, true);
		$bp = $entries->registry()->get($bpName);
		expect($bp)->not->toBeNull()
			->and($bp?->title)->not->toContain('&amp;')
			->and($bp?->title)->not->toContain('&#039;');
		expect((bool) __(true, 'entityEncode'))->toBeTrue();
	} finally {
		__(true, 'entityEncode', $prevEncode);
	}
});
