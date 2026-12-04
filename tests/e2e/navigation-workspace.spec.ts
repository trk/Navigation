import { test, expect, type Page } from '@playwright/test';
import AxeBuilder from '@axe-core/playwright';
import { attachRuntimeErrorTracker, getAdminUrl, runWirePhp } from '../../../../../tests/e2e/helpers';

async function assertWcag21AaClean(page: Page, contextLabel: string, selector = '#app'): Promise<void> {
	const axeResults = await new AxeBuilder({ page })
		.include(selector)
		.withTags(['wcag2a', 'wcag2aa', 'wcag21a', 'wcag21aa'])
		.analyze();
	expect(axeResults.violations, `WCAG 2.1 AA violations on ${contextLabel}`).toEqual([]);
}

async function selectModuleNavItem(page: Page, labelPattern: RegExp): Promise<void> {
	const directItem = page
		.locator('#app [data-rw-module-nav] button, #app [data-rw-module-nav] a', { hasText: labelPattern })
		.first();
	if (await directItem.isVisible().catch(() => false)) {
		await directItem.click();
		return;
	}

	const mobileTrigger = page.locator('#app [data-rw-mobile-menu-trigger]').first();
	await expect(mobileTrigger).toBeVisible();
	await mobileTrigger.click();
	const drawerItem = page
		.locator('#app [data-rw-mobile-drawer] [data-rw-module-nav] button, #app [data-rw-mobile-drawer] [data-rw-module-nav] a', {
			hasText: labelPattern,
		})
		.first();
	await expect(drawerItem).toBeVisible();
	await drawerItem.click();
}

const E2E_MENUS = [
	'pw_e2e_nav_main',
	'pw_e2e_nav_secondary',
	'pw_e2e_nav_quick',
	'pw_e2e_nav_quick_other',
	'pw_e2e_nav_tree',
	'pw_e2e_nav_editor',
	'pw_e2e_nav_export',
	'pw_e2e_nav_imported',
	'pw_e2e_layout_check',
];

function runPhp(code: string): void {
	runWirePhp(`${code}\necho 'true';`);
}

function cleanupE2eNavigationMenus(): void {
	runPhp(`
		$nav = \\ProcessWire\\Navigation::instance($wire);
		if ($nav) {
			foreach (${JSON.stringify(E2E_MENUS)} as $handle) {
				$nav->deleteMenu($handle, true);
			}
			$nav->clearCache();
		}
	`);
}

test.describe('Navigation Admin Workspace, Tree Hierarchy, Node Editor & JSON Transfer (ProcessNavigation)', () => {
	test.beforeEach(async ({ page }) => {
		await page.addInitScript(() => {
			const inject = () => {
				if (!document.head || document.getElementById('pw-e2e-hide-tracy')) {
					return;
				}
				const style = document.createElement('style');
				style.id = 'pw-e2e-hide-tracy';
				style.textContent =
					'#tracy-debug, #tracy-debug-bar { display: none !important; pointer-events: none !important; }';
				document.head.appendChild(style);
			};
			if (document.readyState === 'loading') {
				document.addEventListener('DOMContentLoaded', inject, { once: true });
			} else {
				inject();
			}
		});
	});

	test.afterAll(() => {
		cleanupE2eNavigationMenus();
	});

	test('1. creates menus, edits menu settings, and switches menu tabs as a true Inertia SPA without page reloads', async ({
		page,
	}) => {
		test.setTimeout(90_000);
		const tracker = attachRuntimeErrorTracker(page);
		runPhp(`
			$nav = \\ProcessWire\\Navigation::instance($wire);
			$nav->deleteMenu('pw_e2e_nav_main', true);
			$nav->deleteMenu('pw_e2e_nav_secondary', true);
			$nav->clearCache();
		`);

		await page.goto(getAdminUrl('setup/navigation/'), { waitUntil: 'networkidle' });
		await expect(page.locator('#app')).toBeVisible();
		await expect(page.locator('#app [data-rw-app-shell]').first()).toBeVisible();

		// Set in-memory SPA session marker to verify zero full-page browser reloads across all transitions
		await page.evaluate(() => {
			(window as unknown as { __pwSpaSessionMarker?: string }).__pwSpaSessionMarker = 'nav-spa-alive';
		});

		// Navigate to New Menu SchemaForm editor via SPA
		const newMenuBtn = page.getByRole('button', { name: /New Menu|Create First Menu/i }).first();
		await expect(newMenuBtn).toBeVisible();
		await newMenuBtn.click();

		await expect(page).toHaveURL(/navigation\/edit-menu/);
		const menuForm = page.locator('[data-rw-schema-form="ProcessNavigationMenuForm"]');
		await expect(menuForm).toBeVisible();

		// Fill and save primary E2E menu (max_depth uses RangeField slider; save button renders in both RecordHeader and outside-card footer actions bar)
		await menuForm.locator('input[name="title"]').first().fill('E2E Primary Nav');
		await menuForm.locator('input[name="handle"]').first().fill('pw_e2e_nav_main');
		await menuForm.locator('textarea[name="description"]').first().fill('Primary E2E navigation menu');
		const maxDepthRange = menuForm.locator('input[type="range"][name="max_depth"]').first();
		await expect(maxDepthRange).toBeVisible();
		await maxDepthRange.fill('3');
		const headerSaveMenuBtn = page.locator(
			'#app [data-rw-record-header] [data-rw-head-buttons] button[name="submit_save_menu"]:not([name="restore_revision_id"]):visible'
		);
		await expect(headerSaveMenuBtn).toBeVisible();
		await expect(page.locator('#app [data-rw-form-card] [data-rw-form-actions]')).toHaveCount(0);
		await expect(page.locator('#app [data-rw-form-actions]').first()).toBeVisible();
		await expect(page.locator('#app [data-rw-form-actions] button[name="submit_save_menu"]').first()).toBeVisible();
		await headerSaveMenuBtn.first().click();

		await expect(page).toHaveURL(/navigation\/edit-menu\/\?id=/);
		await page.locator('#app [data-rw-record-back]').first().click();
		await expect(page).toHaveURL(/menu=pw_e2e_nav_main/);
		await expect(page.locator('#app')).toContainText('E2E Primary Nav');
		await expect(page.locator('#app')).toContainText('Primary E2E navigation menu');

		// Create secondary E2E menu via SPA
		await page.getByRole('button', { name: /New Menu/i }).first().click();
		await expect(page).toHaveURL(/navigation\/edit-menu/);
		await menuForm.locator('input[name="title"]').first().fill('E2E Secondary Nav');
		await menuForm.locator('input[name="handle"]').first().fill('pw_e2e_nav_secondary');
		await headerSaveMenuBtn.first().click();

		await expect(page).toHaveURL(/navigation\/edit-menu\/\?id=/);
		await page.locator('#app [data-rw-record-back]').first().click();
		await expect(page).toHaveURL(/menu=pw_e2e_nav_secondary/);
		await expect(page.locator('#app')).toContainText('E2E Secondary Nav');

		// Switch back to E2E Primary Nav tab via SPA
		await page.locator('#app [data-rw-module-nav] button, #app [data-rw-module-nav] a', { hasText: /E2E Primary Nav/i }).first().click();
		await expect(page.locator('#app')).toContainText('Primary E2E navigation menu');

		// Assert header action consolidation: single Actions dropdown + primary New Menu button
		const headActions = page.locator('#app [data-rw-record-header] [data-rw-record-actions]');
		await expect(headActions.locator('button[aria-haspopup="menu"]')).toHaveCount(1);
		await expect(headActions.locator('[data-rw-row-actions-trigger="nav-actions"]')).toBeVisible();
		await expect(headActions.getByRole('button', { name: /New Menu/i })).toHaveCount(1);

		// Open Menu Settings via Actions dropdown (SPA navigation) and update description, max_depth, cache_ttl, and include_hidden_pages
		await page.locator('[data-rw-row-actions-trigger="nav-actions"]').click();
		await page.locator('[role="menu"] [role="menuitem"]', { hasText: /^Menu Settings$/i }).first().click();
		await expect(page).toHaveURL(/edit-menu\/\?handle=pw_e2e_nav_main/);
		const stillAliveAfterSettings = await page.evaluate(
			() => (window as unknown as { __pwSpaSessionMarker?: string }).__pwSpaSessionMarker
		);
		expect(stillAliveAfterSettings).toBe('nav-spa-alive');
		await menuForm.locator('textarea[name="description"]').first().fill('Updated E2E menu description');
		await menuForm.locator('input[type="range"][name="max_depth"]').first().fill('4');
		await menuForm.locator('input[name="cache_ttl"]').first().fill('900');
		await menuForm.locator('[data-field-name="include_hidden_pages"] label:has(input[value="1"])').first().click();
		await headerSaveMenuBtn.first().click();

		await expect(page).toHaveURL(/navigation\/edit-menu\/\?id=/);
		await page.locator('#app [data-rw-record-back]').first().click();
		await expect(page).toHaveURL(/menu=pw_e2e_nav_main/);
		await expect(page.locator('#app')).toContainText('Updated E2E menu description');

		const markerAfter = await page.evaluate(
			() => (window as unknown as { __pwSpaSessionMarker?: string }).__pwSpaSessionMarker
		);
		expect(markerAfter).toBe('nav-spa-alive');

		// Form Save-and-Reload verification on Menu Settings
		await page.goto(getAdminUrl('setup/navigation/edit-menu/?handle=pw_e2e_nav_main'), { waitUntil: 'networkidle' });
		await page.reload({ waitUntil: 'networkidle' });
		await expect(menuForm.locator('input[name="title"]').first()).toHaveValue('E2E Primary Nav');
		await expect(menuForm.locator('textarea[name="description"]').first()).toHaveValue('Updated E2E menu description');
		await expect(menuForm.locator('input[type="range"][name="max_depth"]').first()).toHaveValue('4');
		await expect(menuForm.locator('input[name="cache_ttl"]').first()).toHaveValue('900');
		await expect(
			menuForm.locator('[data-field-name="include_hidden_pages"] input[type="radio"][value="1"]').first()
		).toBeChecked();

		tracker.assertNoErrors();
	});

	test('2. creates Link (URL, Email, Phone, Page), Passive Heading/Divider, Page Children, and nested Child items via the Workspace Sheet drawer + InputfieldReactLink', async ({
		page,
	}) => {
		test.setTimeout(90_000);
		const tracker = attachRuntimeErrorTracker(page);
		runPhp(`
			$nav = \\ProcessWire\\Navigation::instance($wire);
			$nav->deleteMenu('pw_e2e_nav_quick', true);
			$nav->deleteMenu('pw_e2e_nav_quick_other', true);
			$nav->saveMenu(['handle' => 'pw_e2e_nav_quick', 'title' => 'E2E Quick Primary', 'maxDepth' => 3]);
			$nav->saveMenu(['handle' => 'pw_e2e_nav_quick_other', 'title' => 'E2E Quick Other', 'maxDepth' => 3]);
		`);

		await page.goto(getAdminUrl('setup/navigation/?menu=pw_e2e_nav_quick'), { waitUntil: 'networkidle' });

		const drawer = page.locator('[data-nav-node-drawer]');
		const drawerForm = page.locator('[data-rw-schema-form="ProcessNavigationDrawerNodeForm"]');
		const treeList = page.locator('[data-nav-tree-list]');

		// 1. Open Sheet drawer via '+ Add Item' -> 'Add Link' -> create Custom URL node via InputfieldReactLink
		await page.locator('[data-rw-row-actions-trigger="nav-add-item"]').click();
		await page.locator('[role="menu"] [role="menuitem"]', { hasText: /Add Link/i }).first().click();
		await expect(drawer).toBeVisible();
		await expect(page).toHaveURL(/menu=pw_e2e_nav_quick/);

		const linkField = drawerForm.locator('[data-field-name="target_link"]');
		await linkField.getByLabel('Link type').selectOption('url');
		await linkField.getByLabel('Link URL or #anchor').fill('/e2e-fleet/');
		await drawerForm.locator('input[name="title"]').first().fill('Fleet Overview');
		await drawerForm.locator('button[name="submit_save_node"]').first().click();

		await expect(drawer).toHaveCount(0);
		await expect(treeList).toContainText('Fleet Overview');
		await expect(treeList).toContainText('/e2e-fleet/');

		// 2. Open Sheet drawer via '+ Add Item' -> 'Add Link' -> create Email link via InputfieldReactLink
		await page.locator('[data-rw-row-actions-trigger="nav-add-item"]').click();
		await page.locator('[role="menu"] [role="menuitem"]', { hasText: /Add Link/i }).first().click();
		await expect(drawer).toBeVisible();
		await drawerForm.locator('[data-field-name="target_link"]').getByLabel('Link type').selectOption('email');
		await drawerForm.locator('[data-field-name="target_link"]').getByLabel('Email address').fill('concierge@example.com');
		await drawerForm.locator('input[name="title"]').first().fill('Email Concierge');
		await drawerForm.locator('button[name="submit_save_node"]').first().click();

		await expect(drawer).toHaveCount(0);
		await expect(treeList).toContainText('Email Concierge');
		await expect(treeList).toContainText('mailto:concierge@example.com');

		// 3. Open Sheet drawer via '+ Add Item' -> verify Add Text exists and create Divider & Heading with human-readable badges
		await page.locator('[data-rw-row-actions-trigger="nav-add-item"]').click();
		await expect(page.locator('[role="menu"] [role="menuitem"]', { hasText: /^Add Text$/i })).toBeVisible();
		await page.locator('[role="menu"] [role="menuitem"]', { hasText: /^Add Divider$/i }).first().click();
		await expect(drawer).toBeVisible();
		await expect(drawerForm.locator('[data-field-name="node_type"] [data-rw-segment="divider"]')).toHaveAttribute('aria-checked', 'true');
		await expect(drawerForm.locator('[data-field-name="title"]')).toHaveCount(0);
		await expect(drawerForm.locator('[data-field-name="nav_section_display"]')).toHaveCount(0);
		await drawerForm.locator('button[name="submit_save_node"]').first().click();
		await expect(drawer).toHaveCount(0);

		await page.locator('[data-rw-row-actions-trigger="nav-add-item"]').click();
		await page.locator('[role="menu"] [role="menuitem"]', { hasText: /^Add Heading$/i }).first().click();
		await expect(drawer).toBeVisible();
		await expect(drawerForm.locator('[data-field-name="node_type"] [data-rw-segment="heading"]')).toHaveAttribute('aria-checked', 'true');
		await drawerForm.locator('input[name="title"]').first().fill('Section Header');
		await drawerForm.locator('button[name="submit_save_node"]').first().click();
		await expect(drawer).toHaveCount(0);
		await expect(treeList).toContainText('Section Header');
		await expect(
			treeList.locator('[data-nav-node-id]', { hasText: 'Section Header' }).first().locator('[data-nav-node-type="passive"]')
		).toHaveText('Heading');

		// 4. Open Sheet drawer via '+ Add Item' -> 'Add Page Children' and verify zero synthetic '-page-*' rows leak into the admin tree
		await page.locator('[data-rw-row-actions-trigger="nav-add-item"]').click();
		await page.locator('[role="menu"] [role="menuitem"]', { hasText: /Add Page Children/i }).first().click();
		await expect(drawer).toBeVisible();
		await expect(drawerForm.locator('[data-field-name="node_type"] [data-rw-segment="children"]')).toHaveAttribute('aria-checked', 'true');
		const targetPageField = drawerForm.locator('[data-field-name="target_page"]');
		await expect(targetPageField).toBeVisible();
		await targetPageField.getByRole('button', { name: /Select from Page Tree/i }).click();
		await targetPageField.locator('button', { hasText: /^Home(\s*\(\d+\))?$/i }).first().click();
		const sortFieldControl = drawerForm.locator('[data-field-name="children_sort_field"]');
		await sortFieldControl.locator('button[aria-label], [role="combobox"]').first().click();
		await page.locator('[role="option"]', { hasText: /Title \(title\)/i }).first().click();
		await drawerForm.locator('[data-field-name="children_sort_dir"] [data-rw-segment="desc"]').click();
		await drawerForm.locator('input[name="title"]').first().fill('Dynamic Subpages');
		await drawerForm.locator('[data-field-name="nav_section_advanced"] > button').click();
		await drawerForm.locator('[data-field-name="override_title"] label:has(input[value="1"])').click();
		await drawerForm.locator('button[name="submit_save_node"]').first().click();
		await expect(drawer).toHaveCount(0);
		await expect(treeList).toContainText('Dynamic Subpages');
		await expect(
			treeList.locator('[data-nav-node-id]', { hasText: 'Dynamic Subpages' }).first().locator('[data-nav-node-type="children"]')
		).toHaveText('Page Children');

		const renderedIds = await treeList
			.locator('[data-nav-node-id]')
			.evaluateAll((els) => els.map((el) => el.getAttribute('data-nav-node-id') || ''));
		for (const id of renderedIds) {
			expect(id).not.toContain('-page-');
		}

		// 5. Open 'Fleet Overview' row actions -> 'Add Child Item' -> verify Parent Item preselects Fleet Overview
		const fleetRow = treeList.locator('[data-nav-node-id]', { hasText: 'Fleet Overview' }).first();
		const fleetId = (await fleetRow.getAttribute('data-nav-node-id')) || '';
		expect(fleetId).not.toBe('');

		await page.locator(`[data-rw-row-actions-trigger="${fleetId}"]`).click();
		await page.getByRole('menuitem', { name: 'Add Child Item' }).click();
		await expect(drawer).toBeVisible();
		await expect(drawerForm.locator('input[name="parent_node_id"]')).toHaveValue(fleetId);

		await drawerForm.locator('[data-field-name="target_link"]').getByLabel('Link type').selectOption('url');
		await drawerForm.locator('[data-field-name="target_link"]').getByLabel('Link URL or #anchor').fill('/e2e-fleet/catamarans/');
		await drawerForm.locator('input[name="title"]').first().fill('Catamarans');
		await drawerForm.locator('button[name="submit_save_node"]').first().click();

		await expect(drawer).toHaveCount(0);
		const catamaransRow = treeList.locator('[data-nav-node-id]', { hasText: 'Catamarans' }).first();
		await expect(catamaransRow).toHaveAttribute('data-nav-node-depth', '1');

		// 6. Switch to E2E Quick Other tab and create a Phone ('tel') link via Sheet drawer
		await selectModuleNavItem(page, /E2E Quick Other/i);
		await expect(page).toHaveURL(/menu=pw_e2e_nav_quick_other/);
		await expect(page.locator('#app [data-rw-record-title]').filter({ hasText: 'E2E Quick Other' }).first()).toBeVisible();
		await expect(drawer).toHaveCount(0);

		await page.locator('[data-rw-row-actions-trigger="nav-add-item"]').click();
		await page.locator('[role="menu"] [role="menuitem"]', { hasText: /Add Link/i }).first().click();
		await expect(drawer).toBeVisible();
		await expect(drawerForm.locator('input[name="parent_node_id"]')).toHaveValue('');
		await drawerForm.locator('[data-field-name="target_link"]').getByLabel('Link type').selectOption('tel');
		await drawerForm.locator('[data-field-name="target_link"]').getByLabel('Phone number').fill('+905551112233');
		await drawerForm.locator('input[name="title"]').first().fill('Secondary Hotline');
		await drawerForm.locator('button[name="submit_save_node"]').first().click();

		await expect(drawer).toHaveCount(0);
		await expect(page.locator('[data-nav-tree-list]')).toContainText('Secondary Hotline');
		await expect(page.locator('[data-nav-tree-list]')).toContainText('tel:+905551112233');

		tracker.assertNoErrors();
	});

	test('3. executes Indent, Outdent, keyboard Grab-Move-Drop reorder, Hide/Show toggle, Duplicate, and ConfirmDialog Delete', async ({
		page,
	}) => {
		test.setTimeout(90_000);
		const tracker = attachRuntimeErrorTracker(page);

		runPhp(`
			$nav = \\ProcessWire\\Navigation::instance($wire);
			$nav->deleteMenu('pw_e2e_nav_tree', true);
			$nav->saveMenu(['handle' => 'pw_e2e_nav_tree', 'title' => 'E2E Tree Ops', 'maxDepth' => 3]);
			foreach ([['Node Alpha', '/alpha/'], ['Node Beta', '/beta/'], ['Node Gamma', '/gamma/']] as [$t, $u]) {
				$n = $nav->createNode('pw_e2e_nav_tree', ['node_type' => 'url', 'title' => $t, 'custom_url' => $u]);
				$nav->saveNode($n);
			}
		`);

		await page.goto(getAdminUrl('setup/navigation/?menu=pw_e2e_nav_tree'), { waitUntil: 'networkidle' });
		const treeList = page.locator('[data-nav-tree-list]');
		await expect(treeList.locator('[data-nav-node-id]')).toHaveCount(3);

		// 1. Indent Node Beta under Node Alpha -> depth becomes 1; Outdent back -> depth becomes 0
		await page.getByRole('button', { name: 'Indent Node Beta' }).click();
		const betaRow = treeList.locator('[data-nav-node-id]', { hasText: 'Node Beta' }).first();
		await expect(betaRow).toHaveAttribute('data-nav-node-depth', '1');

		await page.getByRole('button', { name: 'Move Node Beta out one level' }).click();
		await expect(betaRow).toHaveAttribute('data-nav-node-depth', '0');

		// 2. Keyboard Grab-Move-Drop: Escape cancels with 0 POSTs, multi-step Space+ArrowUp+ArrowUp+Space emits 1 POST
		const gammaRow = treeList.locator('[data-nav-node-id]', { hasText: 'Node Gamma' }).first();
		const gammaId = (await gammaRow.getAttribute('data-nav-node-id')) || '';
		const gammaHandle = treeList.locator(`[data-rw-sortable-handle="${gammaId}"]`);
		let reorderPostCount = 0;
		const countReorderPost = (req: import('@playwright/test').Request) => {
			if (req.url().includes('navigation') && req.method() === 'POST') {
				reorderPostCount++;
			}
		};
		page.on('request', countReorderPost);
		try {
			await gammaHandle.focus();
			await page.keyboard.press('Space');
			await page.keyboard.press('ArrowUp');
			await page.keyboard.press('Escape');
			await page.waitForTimeout(150);
			expect(reorderPostCount).toBe(0);
			expect(await treeList.locator('[data-nav-node-id]').last().textContent()).toContain('Node Gamma');

			await gammaHandle.focus();
			await page.keyboard.press('Space');
			await page.keyboard.press('ArrowUp');
			await page.keyboard.press('ArrowUp');
			expect(reorderPostCount).toBe(0);
			const reorderResp = page.waitForResponse(
				(res) => res.url().includes('navigation') && res.request().method() === 'POST'
			);
			await page.keyboard.press('Space');
			await reorderResp;
			expect(reorderPostCount).toBe(1);
		} finally {
			page.off('request', countReorderPost);
		}

		// Reload via Refresh button inside Actions dropdown and verify persisted order starts with Node Gamma
		const refreshResp = page.waitForResponse(
			(res) => res.url().includes('navigation') && res.request().method() === 'POST'
		);
		await page.locator('[data-rw-row-actions-trigger="nav-actions"]').click();
		await page.locator('[role="menu"] [role="menuitem"]', { hasText: /^Refresh$/i }).first().click();
		await refreshResp;
		await expect(page.locator('[role="alert"]')).toContainText(/Navigation tree refreshed/i);
		const firstRowText = await treeList.locator('[data-nav-node-id]').first().textContent();
		expect(firstRowText).toContain('Node Gamma');

		// 3. Row actions menu: Hide Item -> Hidden badge -> Show Item -> Duplicate -> ConfirmDialog Delete
		const alphaRow = treeList.locator('[data-nav-node-id]', { hasText: /^.*Node Alpha(?! \(Copy\)).*$/ }).first();
		const alphaId = (await alphaRow.getAttribute('data-nav-node-id')) || '';

		await page.locator(`[data-rw-row-actions-trigger="${alphaId}"]`).click();
		await page.getByRole('menuitem', { name: 'Hide Item' }).click();
		await expect(treeList.locator(`[data-nav-node-id="${alphaId}"]`)).toContainText('Hidden');

		await page.locator(`[data-rw-row-actions-trigger="${alphaId}"]`).click();
		await page.getByRole('menuitem', { name: 'Show Item' }).click();
		await expect(treeList.locator(`[data-nav-node-id="${alphaId}"]`)).not.toContainText('Hidden');

		await page.locator(`[data-rw-row-actions-trigger="${alphaId}"]`).click();
		await page.getByRole('menuitem', { name: 'Duplicate' }).click();
		await expect(treeList).toContainText('Node Alpha (Copy)');

		const copyRow = treeList.locator('[data-nav-node-id]', { hasText: 'Node Alpha (Copy)' }).first();
		const copyId = (await copyRow.getAttribute('data-nav-node-id')) || '';
		await page.locator(`[data-rw-row-actions-trigger="${copyId}"]`).click();
		await page.getByRole('menuitem', { name: 'Delete' }).click();

		// ConfirmDialog requires checking the acknowledgment checkbox before 'Delete Item' button enables
		const confirmBtn = page.getByRole('button', { name: 'Delete Item' });
		await expect(confirmBtn).toBeDisabled();
		await page.getByRole('dialog').getByRole('checkbox').check();
		await expect(confirmBtn).toBeEnabled();
		await confirmBtn.click();

		await expect(treeList).not.toContainText('Node Alpha (Copy)');
		tracker.assertNoErrors();
	});

	test('4. edits nodes in-place inside the Workspace Sheet drawer + InputfieldReactLink, toggles showIf modes, excludes descendants from Parent Select, and verifies drawer save-and-reload persistence', async ({
		page,
	}) => {
		test.setTimeout(90_000);
		const tracker = attachRuntimeErrorTracker(page);

		runPhp(`
			$nav = \\ProcessWire\\Navigation::instance($wire);
			$nav->deleteMenu('pw_e2e_nav_editor', true);
			$nav->saveMenu(['handle' => 'pw_e2e_nav_editor', 'title' => 'E2E Node Editor', 'maxDepth' => 3]);
			$parent = $nav->createNode('pw_e2e_nav_editor', ['node_type' => 'url', 'title' => 'Fleet Overview', 'custom_url' => '/e2e-fleet/']);
			$nav->saveNode($parent);
			$child = $nav->createNode('pw_e2e_nav_editor', ['parent_node_id' => $parent->id, 'node_type' => 'url', 'title' => 'Catamarans', 'custom_url' => '/e2e-fleet/catamarans/']);
			$nav->saveNode($child);
			$sibling = $nav->createNode('pw_e2e_nav_editor', ['node_type' => 'url', 'title' => 'About Us', 'custom_url' => '/about/']);
			$nav->saveNode($sibling);
		`);

		await page.goto(getAdminUrl('setup/navigation/?menu=pw_e2e_nav_editor'), { waitUntil: 'networkidle' });
		const treeList = page.locator('[data-nav-tree-list]');

		// Click 'Fleet Overview' in tree -> opens right-side Sheet drawer WITHOUT leaving Workspace URL
		await treeList.getByRole('button', { name: 'Fleet Overview', exact: true }).first().click();
		const drawerForm = page.locator('[data-rw-schema-form="ProcessNavigationDrawerNodeForm"]');
		await expect(drawerForm).toBeVisible();
		await expect(page).toHaveURL(/setup\/navigation\/\?menu=pw_e2e_nav_editor$/);

		// Verify HTML5 form validity passes cleanly
		const isValid = await drawerForm.evaluate((el: HTMLFormElement) => el.checkValidity());
		expect(isValid).toBe(true);

		// Verify Parent Item combobox excludes both 'Fleet Overview' itself AND its descendant 'Catamarans', while including 'About Us'
		const parentField = drawerForm.locator('[data-field-name="parent_node_id"]');
		await parentField.getByRole('button', { name: /Toggle options/i }).click();
		const parentPopup = page.locator('[data-rw-portal-overlay]').last();
		await expect(parentPopup).toBeVisible();
		await expect(parentPopup.locator('[role="option"]').first()).toBeVisible();
		const parentOptionLabels = await parentPopup
			.locator('[role="option"]')
			.evaluateAll((opts) => opts.map((o) => o.textContent?.trim() || ''));
		expect(parentOptionLabels.some((t) => t.includes('Fleet Overview'))).toBe(false);
		expect(parentOptionLabels.some((t) => t.includes('Catamarans'))).toBe(false);
		expect(parentOptionLabels.some((t) => t.includes('About Us'))).toBe(true);
		await parentField.locator('button[aria-expanded="true"]').click();
		await expect(parentField.locator('button[aria-expanded="false"]')).toBeVisible();
		await expect(page.locator('[role="listbox"]')).toHaveCount(0);

		// Verify conditional showIf fields react dynamically across the segmented Item Type options
		await expect(drawerForm.locator('[data-field-name="node_type"] [data-rw-segment="link"]')).toHaveAttribute('aria-checked', 'true');
		await expect(drawerForm.locator('[data-field-name="target_link"]')).toBeVisible();
		await expect(drawerForm.locator('[data-field-name="nav_section_display"]')).toBeVisible();
		await expect(drawerForm.locator('[data-field-name="nav_section_display"] > button')).toHaveAttribute('aria-expanded', 'false');
		await expect(drawerForm.locator('[data-field-name="nav_section_advanced"] > button')).toHaveAttribute('aria-expanded', 'false');

		// Canonical Entries Settings status control replaces any legacy _nav_node_visible field
		await expect(drawerForm.locator('[data-field-name="_nav_node_visible"]')).toHaveCount(0);

		// Expand Advanced to confirm open_new_tab is hidden in link mode and visible only for Page Children
		await drawerForm.locator('[data-field-name="nav_section_advanced"] > button').click();
		await expect(drawerForm.locator('[data-field-name="open_new_tab"]')).toHaveCount(0);

		await drawerForm.locator('[data-field-name="node_type"] [data-rw-segment="children"]').click();
		await expect(drawerForm.locator('[data-field-name="target_page"]')).toBeVisible();
		await expect(drawerForm.locator('[data-field-name="children_sort_field"]')).toBeVisible();
		await expect(drawerForm.locator('[data-field-name="children_sort_dir"]')).toBeVisible();
		await expect(drawerForm.locator('[data-field-name="children_limit"]')).toBeVisible();
		await expect(drawerForm.locator('[data-field-name="children_inline"]')).toBeVisible();
		await expect(drawerForm.locator('[data-field-name="open_new_tab"]')).toBeVisible();
		await expect(drawerForm.locator('[data-field-name="target_link"]')).toHaveCount(0);

		await drawerForm.locator('[data-field-name="node_type"] [data-rw-segment="divider"]').click();
		await expect(drawerForm.locator('[data-field-name="title"]')).toHaveCount(0);
		await expect(drawerForm.locator('[data-field-name="nav_section_display"]')).toHaveCount(0);

		await drawerForm.locator('[data-field-name="node_type"] [data-rw-segment="heading"]').click();
		await expect(drawerForm.locator('[data-field-name="title"]')).toBeVisible();
		await expect(drawerForm.locator('[data-field-name="nav_section_display"]')).toBeVisible();

		await drawerForm.locator('[data-field-name="node_type"] [data-rw-segment="link"]').click();
		await expect(drawerForm.locator('[data-field-name="target_link"]')).toBeVisible();
		await expect(drawerForm.locator('[data-field-name="target_page"]')).toHaveCount(0);
		await expect(drawerForm.locator('[data-field-name="open_new_tab"]')).toHaveCount(0);
		await drawerForm.locator('[data-field-name="nav_section_advanced"] > button').click();

		// Expand collapsed 'Display & Icon' accordion and pick 'compass' vector icon via InputfieldReactIcon
		await drawerForm.locator('[data-field-name="nav_section_display"] > button').click();
		const iconField = drawerForm.locator('[data-field-name="icon"]');
		await expect(iconField).toBeVisible();
		await iconField.locator('button[aria-haspopup="dialog"]').click();
		const iconPopover = page.locator('[data-rw-icon-popover="true"]');
		await expect(iconPopover).toBeVisible();
		await iconPopover.locator('input[type="search"]').fill('compass');
		await iconPopover.getByRole('button', { name: /^compass$/i }).first().click();

		// WCAG 2.1 AA check inside the open Sheet node editor drawer
		await assertWcag21AaClean(page, 'Workspace Sheet Node Editor Drawer', '[data-nav-node-drawer]');

		await drawerForm.locator('input[name="title"]').first().fill('Fleet Overview Updated');
		await drawerForm
			.locator('[data-field-name="target_link"]')
			.getByLabel('Link URL or #anchor')
			.fill('/e2e-fleet-updated/');

		// Expand 'Advanced' collapsible section and populate custom_attributes KeyValue control
		await drawerForm.locator('[data-field-name="nav_section_advanced"] > button').click();
		const kvField = drawerForm.locator('[data-field-name="custom_attributes"]');
		await expect(kvField).toBeVisible();
		const kvInputs = kvField.locator('input[type="text"]');
		if ((await kvInputs.count()) >= 2) {
			await kvInputs.nth(0).fill('data-track');
			await kvInputs.nth(1).fill('e2e-cta');
		}

		await drawerForm.locator('button[name="submit_save_node"]').first().click();

		// Sheet closes automatically on successful save and tree renders updated title, URL, and 'compass' icon in-place
		await expect(page.locator('[data-nav-node-drawer]')).toHaveCount(0);
		await expect(page.locator('[data-nav-tree-list]')).toContainText('Fleet Overview Updated');
		await expect(page.locator('[data-nav-tree-list]')).toContainText('/e2e-fleet-updated/');
		await expect(page.locator('[data-nav-tree-list] [data-nav-node-icon="compass"]')).toBeVisible();

		// Reload Workspace, reopen the saved node in the Sheet drawer, verify icon section auto-expands and values persist
		await page.reload({ waitUntil: 'networkidle' });
		await treeList.getByRole('button', { name: 'Fleet Overview Updated', exact: true }).first().click();
		await expect(drawerForm).toBeVisible();
		await expect(drawerForm.locator('input[name="title"]').first()).toHaveValue('Fleet Overview Updated');
		await expect(drawerForm.locator('[data-field-name="nav_section_display"] > button')).toHaveAttribute('aria-expanded', 'true');
		await expect(drawerForm.locator('[data-field-name="icon"]')).toContainText(/Compass/i);
		await expect(
			drawerForm.locator('[data-field-name="target_link"]').getByLabel('Link URL or #anchor')
		).toHaveValue('/e2e-fleet-updated/');
		await drawerForm.locator('[data-field-name="nav_section_advanced"] > button').click();
		await expect(
			drawerForm.locator('[data-field-name="custom_attributes"] input[value="data-track"]').first()
		).toBeVisible();
		await expect(
			drawerForm.locator('[data-field-name="custom_attributes"] input[value="e2e-cta"]').first()
		).toBeVisible();

		// Edit fields in the Sheet drawer again, save, reload Workspace, and verify final persistence
		await drawerForm.locator('input[name="title"]').first().fill('Fleet Overview Reloaded');
		await drawerForm.locator('textarea[name="description"]').first().fill('Persisted drawer description');
		await drawerForm
			.locator('[data-field-name="target_link"]')
			.getByLabel('Link URL or #anchor')
			.fill('/e2e-fleet-reloaded/');
		await drawerForm.locator('[data-field-name="override_title"] label:has(input[value="1"])').first().click();
		await drawerForm.locator('button[name="submit_save_node"]').first().click();
		await expect(page.locator('[data-nav-node-drawer]')).toHaveCount(0);
		await expect(page.locator('[role="alert"]', { hasText: /Saved navigation item/i }).first()).toBeVisible();

		await page.reload({ waitUntil: 'networkidle' });
		await treeList.getByRole('button', { name: 'Fleet Overview Reloaded', exact: true }).first().click();
		await expect(drawerForm).toBeVisible();
		await expect(drawerForm.locator('input[name="title"]').first()).toHaveValue('Fleet Overview Reloaded');
		await expect(drawerForm.locator('textarea[name="description"]').first()).toHaveValue('Persisted drawer description');
		await expect(
			drawerForm.locator('[data-field-name="target_link"]').getByLabel('Link URL or #anchor')
		).toHaveValue('/e2e-fleet-reloaded/');
		await drawerForm.locator('[data-field-name="nav_section_advanced"] > button').click();
		await expect(
			drawerForm.locator('[data-field-name="override_title"] input[type="radio"][value="1"]').first()
		).toBeChecked();

		tracker.assertNoErrors();
	});

	test('5. exports JSON via /export/, uploads a .json file in Workspace Import dialog to hydrate hierarchical menus, Clear Cache works, and deletes menus cleanly via Settings Danger Zone modal', async ({
		page,
	}) => {
		test.setTimeout(90_000);
		const tracker = attachRuntimeErrorTracker(page);

		runPhp(`
			$nav = \\ProcessWire\\Navigation::instance($wire);
			$nav->deleteMenu('pw_e2e_nav_export', true);
			$nav->deleteMenu('pw_e2e_nav_imported', true);
			$nav->saveMenu(['handle' => 'pw_e2e_nav_export', 'title' => 'E2E Export Source', 'maxDepth' => 3]);
			$n = $nav->createNode('pw_e2e_nav_export', ['node_type' => 'url', 'title' => 'Exported Item', 'custom_url' => '/exported-item/']);
			$nav->saveNode($n);
		`);

		// 1. Verify authenticated GET /export/?menu=pw_e2e_nav_export returns valid JSON bundle
		const exportRes = await page.request.get(getAdminUrl('setup/navigation/export/?menu=pw_e2e_nav_export'));
		expect(exportRes.status()).toBe(200);
		expect(exportRes.headers()['content-type'] || '').toContain('application/json');
		expect((exportRes.headers()['x-content-type-options'] || '').toLowerCase()).toBe('nosniff');
		const exportedData = (await exportRes.json()) as {
			version: number;
			menus: Array<{ menu: { handle: string }; nodes: unknown[] }>;
		};
		expect(exportedData.version).toBe(1);
		expect(exportedData.menus[0]?.menu?.handle).toBe('pw_e2e_nav_export');
		expect(exportedData.menus[0]?.nodes?.length).toBe(1);

		// 2. Open Import dialog via Actions dropdown and upload a JSON file buffer via <input type="file">
		await page.goto(getAdminUrl('setup/navigation/?menu=pw_e2e_nav_export'), { waitUntil: 'networkidle' });
		await page.locator('[data-rw-row-actions-trigger="nav-actions"]').click();
		await page.locator('[role="menu"] [role="menuitem"]', { hasText: /^Clear Cache$/i }).first().click();
		await expect(page.locator('[role="alert"]')).toContainText(/Cleared cache for/i);

		await page.locator('[data-rw-row-actions-trigger="nav-actions"]').click();
		await page.locator('[role="menu"] [role="menuitem"]', { hasText: /^Import$/i }).first().click();
		await expect(page).toHaveURL(/setup\/navigation\/\?menu=pw_e2e_nav_export$/);
		const importDialog = page.getByRole('dialog').filter({ has: page.locator('[data-nav-import-dialog]') }).first();
		await expect(importDialog).toBeVisible();

		const importPayload = JSON.stringify(
			{
				version: 1,
				menus: [
					{
						menu: {
							handle: 'pw_e2e_nav_imported',
							title: 'E2E Imported Menu',
							maxDepth: 3,
						},
						nodes: [
							{
								id: '01950000-0000-7000-8000-00000000e2e1',
								sort: 0,
								fields: {
									node_type: 'url',
									title: 'Imported Root',
									custom_url: '/imported-root/',
									parent_node_id: '',
								},
							},
							{
								id: '01950000-0000-7000-8000-00000000e2e2',
								sort: 0,
								fields: {
									node_type: 'url',
									title: 'Imported Child',
									custom_url: '/imported-root/child/',
									parent_node_id: '01950000-0000-7000-8000-00000000e2e1',
								},
							},
						],
					},
				],
			},
			null,
			2
		);

		await expect(importDialog.getByRole('button', { name: /Load JSON File/i })).toBeVisible();
		const fileInput = importDialog.locator('#nav-import-file-input');
		await fileInput.setInputFiles({
			name: 'e2e-navigation-import.json',
			mimeType: 'application/json',
			buffer: Buffer.from(importPayload, 'utf8'),
		});

		await expect(importDialog.getByRole('radio', { name: /Upsert/i })).toBeVisible();
		await expect(importDialog.getByRole('radio', { name: /Replace/i })).toBeVisible();
		await expect(importDialog.getByRole('radio', { name: /Skip/i })).toBeVisible();
		await expect(importDialog.locator('textarea[name="import_json"]')).toHaveValue(/pw_e2e_nav_imported/);
		await assertWcag21AaClean(page, 'Workspace Import JSON Dialog', '[data-nav-import-dialog]');

		const importSubmitBtn = importDialog.locator('[data-nav-import-submit]').first();
		await expect(importSubmitBtn).toBeVisible();
		await importSubmitBtn.click();
		await expect(page.locator('[data-nav-import-dialog]')).toHaveCount(0);
		await expect(page.locator('[role="alert"]')).toContainText(/Imported 1 menu\(s\)/i);
		await selectModuleNavItem(page, /E2E Imported Menu/i);
		const importedTree = page.locator('[data-nav-tree-list]');
		await expect(importedTree).toContainText('Imported Root');
		await expect(importedTree.locator('[data-nav-node-id]', { hasText: 'Imported Child' }).first()).toHaveAttribute(
			'data-nav-node-depth',
			'1'
		);
		await assertWcag21AaClean(page, 'Navigation Workspace Populated Tree');

		// 3. Delete E2E Imported Menu via Menu Settings -> Settings tab -> Danger Zone modal
		await page.locator('[data-rw-row-actions-trigger="nav-actions"]').click();
		await page.locator('[role="menu"] [role="menuitem"]', { hasText: /^Menu Settings$/i }).first().click();
		await expect(page).toHaveURL(/edit-menu\/\?handle=pw_e2e_nav_imported/);
		await assertWcag21AaClean(page, 'Menu Settings Editor');

		const settingsTab = page.locator('#app [role="tab"]', { hasText: /^Settings$/i }).first();
		await expect(settingsTab).toBeVisible();
		await settingsTab.click();
		await expect(page.locator('button[name="submit_delete_menu"]')).toHaveCount(0);

		const dangerZone = page.locator('#app [data-rw-danger-zone="1"]').first();
		await expect(dangerZone).toBeVisible();
		await dangerZone.locator('[data-rw-danger-delete="1"]').click();

		const confirmAccept = page.locator('[data-rw-confirm-accept]').first();
		await expect(confirmAccept).toBeDisabled();
		await page.locator('[data-rw-confirm-acknowledge] label').first().click();
		await expect(confirmAccept).toBeEnabled();
		await confirmAccept.click();

		await expect(
			page.locator('#app [data-rw-module-nav] button, #app [data-rw-module-nav] a', { hasText: /E2E Imported Menu/i })
		).toHaveCount(0);
		tracker.assertNoErrors();
	});

	test('6. enforces AppShell header parity, RecordHeader alignment, card form surfaces, responsive layout, workspace mode, and WCAG 2.1 AA', async ({
		page,
	}) => {
		test.setTimeout(90_000);
		const tracker = attachRuntimeErrorTracker(page);
		runPhp(`
			$nav = \\ProcessWire\\Navigation::instance($wire);
			$nav->deleteMenu('pw_e2e_layout_check', true);
			$nav->clearCache();
		`);

		await page.goto(getAdminUrl('setup/navigation/'), { waitUntil: 'networkidle' });
		await expect(page.locator('#app [data-rw-app-shell][data-rw-shell-layout="sidebar"]').first()).toBeVisible();
		const headerLocator = page.locator('#app [data-rw-sidebar-header]').first();
		await expect(page.locator('#app [data-rw-sidebar]').first()).toBeVisible();
		await expect(headerLocator).toBeVisible();
		if ((await page.locator('#app [data-rw-module-nav]:visible').count()) > 0) {
			await expect(page.locator('#app [data-rw-module-nav]:visible').first()).toBeVisible();
		}

		const wsHeaderBox = await headerLocator.boundingBox();
		expect(wsHeaderBox).not.toBeNull();

		// 1. Menu Settings (Create) page: header parity, RecordHeader back button position, card form surface
		await page.getByRole('button', { name: /New Menu|Create First Menu/i }).first().click();
		await expect(page).toHaveURL(/navigation\/edit-menu/);
		await expect(headerLocator).toBeVisible();
		const newMenuHeaderBox = await headerLocator.boundingBox();
		expect(newMenuHeaderBox).not.toBeNull();
		expect(Math.abs((newMenuHeaderBox?.height ?? 0) - (wsHeaderBox?.height ?? 0))).toBeLessThanOrEqual(2);

		const recordHeader = page.locator('#app [data-rw-record-header]').first();
		await expect(recordHeader).toBeVisible();
		const backBtn = recordHeader.locator('[data-rw-record-back]').first();
		const headBtns = recordHeader.locator('[data-rw-head-buttons]').first();
		await expect(backBtn).toBeVisible();
		if ((await headBtns.count()) > 0) {
			const backBox = await backBtn.boundingBox();
			const headBox = await headBtns.boundingBox();
			if (backBox && headBox) {
				expect(backBox.x).toBeLessThan(headBox.x);
			}
		}

		await expect(page.locator('#app [data-rw-form-card]').first()).toBeVisible();
		await expect(page.locator('#app [data-rw-form-card] [data-rw-form-actions]')).toHaveCount(0);
		await expect(page.locator('#app [data-rw-form-actions]').first()).toBeVisible();
		await expect(page.locator('#app [data-rw-form-actions] button[name="submit_save_menu"]').first()).toBeVisible();
		const formCardBox = await page.locator('#app [data-rw-form-card]').first().boundingBox();
		const formActionsBox = await page.locator('#app [data-rw-form-actions]').first().boundingBox();
		expect(formCardBox).not.toBeNull();
		expect(formActionsBox).not.toBeNull();
		if (formCardBox && formActionsBox) {
			expect(formActionsBox.y).toBeGreaterThanOrEqual(formCardBox.y + formCardBox.height - 2);
		}
		await expect(
			page.locator('#app [data-rw-record-header] [data-rw-head-buttons] button[name="submit_save_menu"]:visible')
		).toBeVisible();
		await assertWcag21AaClean(page, 'Navigation Menu Editor');

		// Create temporary menu + node to inspect Standalone Node Editor & Delete-on-Save
		const menuForm = page.locator('#app form').first();
		await menuForm.locator('input[name="title"]').first().fill('E2E Layout Parity');
		await menuForm.locator('input[name="handle"]').first().fill('pw_e2e_layout_check');
		await page
			.locator('#app [data-rw-record-header] [data-rw-head-buttons] button[name="submit_save_menu"]:not([name="restore_revision_id"]):visible')
			.first()
			.click();
		await expect(page).toHaveURL(/navigation\/edit-menu\/\?id=/);
		await page.locator('#app [data-rw-record-back]').first().click();
		await expect(page).toHaveURL(/menu=pw_e2e_layout_check/);
		await expect(page.locator('#app [data-rw-module-nav]:visible').first()).toBeVisible();

		// 2. Workspace Import dialog: accessibility & close without navigating away
		await page.locator('[data-rw-row-actions-trigger="nav-actions"]').click();
		await page.locator('[role="menu"] [role="menuitem"]', { hasText: /^Import$/i }).first().click();
		const layoutImportDialog = page.getByRole('dialog').filter({ has: page.locator('[data-nav-import-dialog]') }).first();
		await expect(layoutImportDialog).toBeVisible();
		await assertWcag21AaClean(page, 'Navigation Import Dialog Surface', '[data-nav-import-dialog]');
		await layoutImportDialog.getByRole('button', { name: /Cancel/i }).first().click();
		await expect(page.locator('[data-nav-import-dialog]')).toHaveCount(0);

		// Add node via drawer then reopen it inside Sheet drawer and test Delete-on-Save
		await page.locator('[data-rw-row-actions-trigger="nav-add-item"]').click();
		await page.locator('[role="menu"] [role="menuitem"]', { hasText: /Add Link/i }).first().click();
		const drawerForm = page.locator('[data-nav-node-drawer] form').first();
		const linkField = drawerForm.locator('[data-field-name="target_link"]');
		await linkField.getByLabel('Link type').selectOption('url');
		await linkField.getByLabel('Link URL or #anchor').fill('/layout-check/');
		await drawerForm.locator('input[name="title"]').first().fill('Layout Check Node');
		await drawerForm.locator('button[name="submit_save_node"]').first().click();
		await expect(page.locator('[data-nav-node-drawer]')).toHaveCount(0);

		await page.locator('[data-nav-tree-list]').getByRole('button', { name: 'Layout Check Node', exact: true }).first().click();
		await expect(page.locator('[data-nav-node-drawer]')).toBeVisible();
		await assertWcag21AaClean(page, 'Navigation Sheet Node Editor Drawer', '[data-nav-node-drawer]');

		// Delete inside Workspace Sheet Node Editor via Settings tab -> Danger Zone modal
		const sheetDrawer = page.locator('[data-nav-node-drawer]');
		await sheetDrawer.locator('[role="tab"]', { hasText: /^Settings$/i }).first().click();
		await expect(sheetDrawer.locator('button[name="submit_delete_node"]')).toHaveCount(0);
		await sheetDrawer.locator('[data-rw-danger-zone="1"] [data-rw-danger-delete="1"]').first().click();
		const nodeConfirmAccept = page.locator('[data-rw-confirm-accept]').first();
		await expect(nodeConfirmAccept).toBeDisabled();
		await page.locator('[data-rw-confirm-acknowledge] label').first().click();
		await expect(nodeConfirmAccept).toBeEnabled();
		await nodeConfirmAccept.click();
		await expect(page.locator('[data-nav-node-drawer]')).toHaveCount(0);
		await expect(page.locator('[data-nav-node-id]', { hasText: 'Layout Check Node' })).toHaveCount(0);

		// Clean up temporary menu via Settings tab -> Danger Zone modal
		await page.locator('[data-rw-row-actions-trigger="nav-actions"]').click();
		await page.locator('[role="menu"] [role="menuitem"]', { hasText: /^Menu Settings$/i }).first().click();
		await expect(page).toHaveURL(/edit-menu\/\?handle=pw_e2e_layout_check/);
		await page.locator('#app [role="tab"]', { hasText: /^Settings$/i }).first().click();
		await page.locator('#app [data-rw-danger-zone="1"] [data-rw-danger-delete="1"]').first().click();
		const menuConfirmAccept = page.locator('[data-rw-confirm-accept]').first();
		await expect(menuConfirmAccept).toBeDisabled();
		await page.locator('[data-rw-confirm-acknowledge] label').first().click();
		await expect(menuConfirmAccept).toBeEnabled();
		await menuConfirmAccept.click();
		await expect(
			page.locator('#app [data-rw-module-nav] button, #app [data-rw-module-nav] a', { hasText: /E2E Layout Parity/i })
		).toHaveCount(0);

		// 3. Responsive overflow checks inside #app and module nav at 820 / 680 / 390
		await page.goto(getAdminUrl('setup/navigation/'), { waitUntil: 'networkidle' });
		for (const width of [820, 680, 390]) {
			await page.setViewportSize({ width, height: 860 });
			await expect
				.poll(
					() =>
						page.evaluate(() => {
							const app = document.querySelector('#app');
							const nav = document.querySelector('#app [data-rw-module-nav]');
							return {
								appOverflow: app ? app.scrollWidth > app.clientWidth + 1 : false,
								navOverflow: nav ? nav.scrollWidth > nav.clientWidth + 1 : false,
							};
						}),
					{ message: `Expected zero horizontal overflow in #app and module nav at width ${width}` }
				)
				.toEqual({ appOverflow: false, navOverflow: false });
		}
		await page.setViewportSize({ width: 1280, height: 860 });

		// 4. Standalone Full Workspace mode (?ws=1)
		await page.goto(getAdminUrl('setup/navigation/?ws=1'), { waitUntil: 'networkidle' });
		await expect(page.locator('#app [data-rw-app-shell][data-rw-shell-layout="sidebar"]').first()).toBeVisible();
		await expect(page.locator('#app [data-rw-sidebar]').first()).toBeVisible();
		await expect(page.locator('#app [data-rw-sidebar-header]').first()).toBeVisible();
		await expect(page.locator('#app [data-rw-module-nav]:visible').first()).toBeVisible();
		await assertWcag21AaClean(page, 'Navigation Full Workspace Mode');

		tracker.assertNoErrors();
	});
});
