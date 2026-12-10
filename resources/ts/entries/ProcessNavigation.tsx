import {
	DynamicIcon,
	registerPages,
	router,
	sanitizeSameOriginUrl,
	useEffect,
	useMemo,
	useRef,
	useState,
} from '@pw/react/core';
import {
	FileFieldControl,
	SchemaField,
	SchemaForm,
	SegmentedFieldControl,
	type SchemaFieldDefinition,
	type SchemaFormPayload,
	type SchemaTabPaneDefinition,
} from '@pw/react/fields';
import { getCsrfToken, useTranslations } from '@pw/react/hooks';
import {
	AppShell,
	EditPresenceBanner,
	type AppShellNavSection,
	type WorkspaceSharedContext,
} from '@pw/react/layout';
import {
	Alert,
	Badge,
	Button,
	buttonVariants,
	Card,
	CardContent,
	CardHeader,
	ConfirmDialog,
	Dialog,
	DropdownMenu,
	EmptyState,
	Label,
	Sheet,
	SortableHandle,
	SortableStatusRegion,
	useSortableList,
} from '@pw/react/ui';

interface TreeNodeItem {
	id: string;
	parentId: string | null;
	title: string;
	panelHandle?: string;
	icon?: string;
	type: string;
	passiveKind?: string;
	url: string;
	depth: number;
	published: boolean;
	locked?: boolean;
	targetPublished: boolean;
	draggable: boolean;
	canIndent: boolean;
	canOutdent: boolean;
	canAddChild: boolean;
	children: TreeNodeItem[];
}

interface MenuTabItem {
	handle: string;
	title: string;
	icon?: string;
	url: string;
	nodeCount?: number;
}

interface ActiveMenuItem {
	handle: string;
	title: string;
	description?: string;
	maxDepth: number;
	presenceKey?: string;
	presenceToken?: string;
	actionUrl: string;
	editMenuUrl: string;
	exportMenuUrl: string;
}

interface NodeDrawerState {
	open: boolean;
	isNew?: boolean;
	nodeId?: string;
	title?: string;
	subtitle?: string;
	form?: SchemaFormPayload | null;
	scriptAssets?: string[];
	styleAssets?: string[];
}

interface NavigationWorkspaceProps {
	workspace?: WorkspaceSharedContext;
	title?: string;
	isModal?: boolean;
	canAdmin?: boolean;
	canEdit?: boolean;
	baseUrl?: string;
	activeMenu?: ActiveMenuItem | null;
	menus?: MenuTabItem[];
	nodes?: TreeNodeItem[];
	createNodeForm?: SchemaFormPayload | null;
	nodeDrawer?: NodeDrawerState | null;
	flashMessage?: string;
	flashError?: string;
	importError?: string;
	initialImportOpen?: boolean;
	urls?: {
		newMenu?: string;
		exportAll?: string;
	};
}

const TREE_INDENT_PX = 24;
const MAX_IMPORT_FILE_BYTES = 10 * 1024 * 1024;
const EMPTY_NODES: TreeNodeItem[] = [];
const DEFAULT_DRAWER_FALLBACK_FOCUS = '[data-rw-row-actions-trigger="nav-add-item"]';

let pendingDrawerReturnFocus: { menuHandle: string; selectors: string[] } | null = null;

type DrawerPresetMode = 'link' | 'children' | 'heading' | 'divider' | 'text';
type ImportStrategyMode = 'upsert' | 'replace' | 'skip';

function cloneCreateNodeSchema(
	baseSchema: SchemaFormPayload,
	mode: DrawerPresetMode,
	parentNodeId: string
): SchemaFormPayload {
	const patchFields = (fields?: SchemaFieldDefinition[]): SchemaFieldDefinition[] | undefined =>
		Array.isArray(fields)
			? fields.map((f): SchemaFieldDefinition => {
					if (f.name === 'node_type') {
						return { ...f, value: mode, defaultValue: mode, values: [mode] };
					}
					if (f.name === 'parent_node_id') {
						return {
							...f,
							value: parentNodeId,
							defaultValue: parentNodeId,
							values: parentNodeId ? [parentNodeId] : [],
						};
					}
					if (Array.isArray(f.tabs)) {
						return {
							...f,
							tabs: f.tabs.map((tab: SchemaTabPaneDefinition): SchemaTabPaneDefinition => ({
								...tab,
								fields: patchFields(tab.fields) ?? [],
							})),
						};
					}
					if (Array.isArray(f.fields)) {
						return { ...f, fields: patchFields(f.fields) };
					}
					if (Array.isArray(f.children)) {
						return { ...f, children: patchFields(f.children) };
					}
					return f;
				})
			: fields;

	return {
		...baseSchema,
		fields: patchFields(baseSchema.fields),
		tabs: Array.isArray(baseSchema.tabs)
			? baseSchema.tabs.map((tab: SchemaTabPaneDefinition): SchemaTabPaneDefinition => ({
					...tab,
					fields: patchFields(tab.fields) ?? [],
				}))
			: baseSchema.tabs,
		values: {
			...(baseSchema.values || {}),
			node_type: mode,
			parent_node_id: parentNodeId,
			nav_node_id: '',
		},
		errors: {},
	};
}

function flattenTreeNodes(nodes: TreeNodeItem[]): TreeNodeItem[] {
	const flat: TreeNodeItem[] = [];
	const walk = (items: TreeNodeItem[]) => {
		for (const item of items) {
			flat.push(item);
			if (Array.isArray(item.children) && item.children.length > 0) {
				walk(item.children);
			}
		}
	};
	walk(nodes);
	return flat;
}

function buildMenuNavItems(menus: MenuTabItem[], activeHandle: string) {
	return menus.map((menu) => ({
		id: menu.handle,
		key: `menu:${menu.handle}`,
		label: menu.title,
		icon: menu.icon || 'menu-2',
		badge: typeof menu.nodeCount === 'number' ? String(menu.nodeCount) : menu.handle,
		href: menu.url,
		active: activeHandle !== '' && menu.handle === activeHandle,
	}));
}

export function NavigationWorkspacePage(props: NavigationWorkspaceProps) {
	const { t } = useTranslations('ProcessNavigation');
	const [pendingDeleteNode, setPendingDeleteNode] = useState<TreeNodeItem | null>(null);
	const [pendingAction, setPendingAction] = useState<string | null>(null);
	const pendingActionRef = useRef(false);
	const [localCreateDrawer, setLocalCreateDrawer] = useState<{
		open: boolean;
		mode: DrawerPresetMode;
		parentId: string;
		revision: number;
	}>({
		open: false,
		mode: 'link',
		parentId: '',
		revision: 0,
	});
	const [serverDrawerDismissed, setServerDrawerDismissed] = useState<boolean>(false);
	const [isDrawerDirty, setIsDrawerDirty] = useState<boolean>(false);
	const [pendingDiscardDrawer, setPendingDiscardDrawer] = useState<boolean>(false);
	const [dismissedFlashError, setDismissedFlashError] = useState<boolean>(false);
	const [dismissedFlashMessage, setDismissedFlashMessage] = useState<boolean>(false);
	const [localTransportError, setLocalTransportError] = useState<string>('');

	const [importDialogOpen, setImportDialogOpen] = useState<boolean>(
		Boolean(props.initialImportOpen || props.importError)
	);
	const [importMode, setImportMode] = useState<ImportStrategyMode>('upsert');
	const [importJson, setImportJson] = useState<string>('');
	const [localImportError, setLocalImportError] = useState<string>('');
	const [dismissedServerImportError, setDismissedServerImportError] = useState<boolean>(false);
	const importReadSeqRef = useRef<number>(0);
	const returnFocusSelectorRef = useRef<string | null>(null);
	const lastReorderedHandleIdRef = useRef<string | null>(null);
	const prevGrabbedIdRef = useRef<string | null>(null);
	const pendingGrabReorderRef = useRef<{
		items: TreeNodeItem[];
		payload: Array<{ id: string; parent_id: string; sort: number }>;
		movedId: string;
	} | null>(null);

	const rafIdsRef = useRef<Set<number>>(new Set());

	useEffect(() => {
		return () => {
			if (typeof cancelAnimationFrame === 'function') {
				for (const id of rafIdsRef.current) {
					cancelAnimationFrame(id);
				}
			}
			rafIdsRef.current.clear();
		};
	}, []);

	const scheduleRaf = (callback: () => void) => {
		if (typeof requestAnimationFrame !== 'function') {
			return;
		}
		const id = requestAnimationFrame(() => {
			rafIdsRef.current.delete(id);
			callback();
		});
		rafIdsRef.current.add(id);
	};

	const focusFirstMatching = (selectors: string[]) => {
		if (typeof document === 'undefined') {
			return;
		}
		scheduleRaf(() => {
			for (const selector of selectors) {
				if (!selector) {
					continue;
				}
				const el = document.querySelector<HTMLElement>(selector);
				if (el && el.isConnected && !el.hasAttribute('disabled') && typeof el.focus === 'function') {
					el.focus();
					return;
				}
			}
		});
	};

	const restoreFocusToOrigin = () => {
		const selector = returnFocusSelectorRef.current;
		returnFocusSelectorRef.current = null;
		const fallbackSelectors =
			pendingDrawerReturnFocus && pendingDrawerReturnFocus.menuHandle === (activeMenu?.handle || '')
				? pendingDrawerReturnFocus.selectors
				: [];
		pendingDrawerReturnFocus = null;
		const candidates = [selector || '', ...fallbackSelectors].filter(Boolean);
		if (candidates.length === 0 || typeof document === 'undefined') {
			return;
		}
		focusFirstMatching(candidates);
	};

	const clearDrawerTopTabStorage = () => {
		if (typeof window === 'undefined') {
			return;
		}
		try {
			const prefix = `rw_top_tab:${window.location.pathname}`;
			const suffix = ':ProcessNavigationDrawerNodeForm';
			const toRemove: string[] = [];
			for (let i = 0; i < window.sessionStorage.length; i++) {
				const key = window.sessionStorage.key(i);
				if (key && key.startsWith(prefix) && key.endsWith(suffix)) {
					toRemove.push(key);
				}
			}
			for (const key of toRemove) {
				window.sessionStorage.removeItem(key);
			}
		} catch {
			// Ignore restricted sessionStorage environments.
		}
	};

	const activeMenu = props.activeMenu;
	const menus = Array.isArray(props.menus) ? props.menus : [];
	const rawNodes: TreeNodeItem[] = Array.isArray(props.nodes) ? props.nodes : EMPTY_NODES;
	const serverFlatNodes = useMemo(() => flattenTreeNodes(rawNodes), [rawNodes]);
	const [treeNodes, setTreeNodes] = useState<TreeNodeItem[]>(serverFlatNodes);

	useEffect(() => {
		setTreeNodes(serverFlatNodes);
	}, [serverFlatNodes]);

	const baseUrl: string = props.baseUrl || './';

	useEffect(() => {
		if (typeof window === 'undefined') {
			return;
		}
		const rt = window.ReactWorkspaceRuntime as { ensureIconsLoaded?: () => Promise<void> } | undefined;
		void rt?.ensureIconsLoaded?.();
	}, []);

	useEffect(() => {
		setPendingDeleteNode(null);
		setPendingDiscardDrawer(false);
		setIsDrawerDirty(false);
		setLocalTransportError('');
		setLocalCreateDrawer({ open: false, mode: 'link', parentId: '', revision: 0 });
		setServerDrawerDismissed(false);
		clearDrawerTopTabStorage();
	}, [activeMenu?.handle]);

	useEffect(() => {
		setServerDrawerDismissed(false);
		if (props.nodeDrawer?.open) {
			setLocalCreateDrawer((prev) => (prev.open ? { ...prev, open: false } : prev));
			if (
				!returnFocusSelectorRef.current &&
				pendingDrawerReturnFocus &&
				pendingDrawerReturnFocus.menuHandle === (activeMenu?.handle || '')
			) {
				returnFocusSelectorRef.current = pendingDrawerReturnFocus.selectors[0] || null;
			}
		} else {
			setPendingDiscardDrawer(false);
			setIsDrawerDirty(false);
			if (
				pendingDrawerReturnFocus &&
				pendingDrawerReturnFocus.menuHandle === (activeMenu?.handle || '') &&
				(props.flashMessage || props.flashError)
			) {
				const selectors = pendingDrawerReturnFocus.selectors;
				pendingDrawerReturnFocus = null;
				returnFocusSelectorRef.current = null;
				focusFirstMatching(selectors);
			}
		}
	}, [props.nodeDrawer, props.flashMessage, props.flashError, activeMenu?.handle]);

	useEffect(() => {
		if (typeof window === 'undefined') {
			return;
		}
		const onDirtyEvent = (ev: Event) => {
			const detail = (ev as CustomEvent<{ formId?: string; isDirty?: boolean }>).detail;
			if (detail?.formId === 'ProcessNavigationDrawerNodeForm') {
				setIsDrawerDirty(Boolean(detail.isDirty));
			}
		};
		window.addEventListener('rw:schema-form-dirty', onDirtyEvent);
		return () => window.removeEventListener('rw:schema-form-dirty', onDirtyEvent);
	}, []);

	useEffect(() => {
		setDismissedFlashError(false);
		setDismissedFlashMessage(false);
		setLocalTransportError('');
		if (props.importError) {
			setDismissedServerImportError(false);
			setImportDialogOpen(true);
		} else if (props.initialImportOpen) {
			setImportDialogOpen(true);
		} else {
			setImportDialogOpen(false);
		}
	}, [props]);

	const dispatchAction = (
		action: string,
		extra: Record<string, string | number | boolean> = {},
		options?: {
			onSuccess?: (page: { props?: Record<string, unknown> }) => void;
			onError?: () => void;
			onCancel?: () => void;
			onFinish?: () => void;
		}
	) => {
		if (pendingActionRef.current) {
			return;
		}
		pendingActionRef.current = true;
		let failed = false;
		const notifyFailure = (isTransportFailure = false) => {
			if (failed) {
				return;
			}
			failed = true;
			if (isTransportFailure) {
				const msg = t(
					'workspace.networkError',
					'Unable to reach the server. Please check your connection and try again.'
				);
				if (importDialogOpen) {
					setLocalImportError(msg);
				} else {
					setPendingDeleteNode(null);
					setLocalTransportError(msg);
				}
			}
			options?.onError?.();
		};
		const csrf = getCsrfToken();
		const postUrl = (() => {
			if (typeof window !== 'undefined' && activeMenu?.handle) {
				const params = new URLSearchParams(window.location.search);
				if (params.get('menu') === activeMenu.handle) {
					params.delete('import');
					if (props.isModal) {
						params.set('modal', '1');
					}
					const qs = params.toString();
					return qs ? `${window.location.pathname}?${qs}` : window.location.pathname;
				}
			}
			const fallbackUrl = activeMenu?.actionUrl || baseUrl;
			if (props.isModal && !/[?&]modal=1(?:&|$)/.test(fallbackUrl)) {
				return `${fallbackUrl}${fallbackUrl.includes('?') ? '&' : '?'}modal=1`;
			}
			return fallbackUrl;
		})();
		let visitStarted = false;
		try {
			router.post(
				postUrl,
				{
					[csrf.name]: csrf.value,
					menu: activeMenu?.handle || '',
					nav_action: action,
					...(props.isModal ? { _rw_modal: '1' } : {}),
					...extra,
				},
				{
					preserveScroll: true,
					onStart: () => {
						visitStarted = true;
						setLocalTransportError('');
						setPendingAction(action);
					},
					onFinish: () => {
						pendingActionRef.current = false;
						setPendingAction(null);
						options?.onFinish?.();
					},
					onSuccess: (page) => {
						setLocalTransportError('');
						setDismissedFlashError(false);
						setDismissedFlashMessage(false);
						options?.onSuccess?.(page);
					},
					onError: () => notifyFailure(false),
					onHttpException: () => notifyFailure(true),
					onNetworkError: () => {
						notifyFailure(true);
						return false;
					},
					onCancel: () => {
						options?.onCancel?.();
					},
				}
			);
		} finally {
			if (!visitStarted) {
				pendingActionRef.current = false;
			}
		}
	};

	const openCreateDrawer = (mode: DrawerPresetMode = 'link', parentId = '', focusSelector?: string) => {
		clearDrawerTopTabStorage();
		const primarySelector = focusSelector || DEFAULT_DRAWER_FALLBACK_FOCUS;
		returnFocusSelectorRef.current = primarySelector;
		pendingDrawerReturnFocus = {
			menuHandle: activeMenu?.handle || '',
			selectors: primarySelector === DEFAULT_DRAWER_FALLBACK_FOCUS
				? [DEFAULT_DRAWER_FALLBACK_FOCUS]
				: [primarySelector, DEFAULT_DRAWER_FALLBACK_FOCUS],
		};
		if (props.createNodeForm) {
			setServerDrawerDismissed(true);
			setIsDrawerDirty(false);
			setPendingDiscardDrawer(false);
			setLocalCreateDrawer((prev) => ({
				open: true,
				mode,
				parentId,
				revision: prev.revision + 1,
			}));
			return;
		}
		dispatchAction('openCreateNode', {
			nav_drawer_mode: mode,
			nav_parent_id: parentId,
		});
	};

	const openEditDrawer = (nodeId: string, focusSelector?: string) => {
		clearDrawerTopTabStorage();
		let primarySelector = focusSelector || '';
		if (!primarySelector && typeof CSS !== 'undefined' && typeof CSS.escape === 'function') {
			primarySelector = `[data-nav-node-edit="${CSS.escape(nodeId)}"]`;
		}
		if (primarySelector) {
			returnFocusSelectorRef.current = primarySelector;
		}
		pendingDrawerReturnFocus = {
			menuHandle: activeMenu?.handle || '',
			selectors: primarySelector
				? [primarySelector, DEFAULT_DRAWER_FALLBACK_FOCUS]
				: [DEFAULT_DRAWER_FALLBACK_FOCUS],
		};
		setIsDrawerDirty(false);
		setPendingDiscardDrawer(false);
		setLocalCreateDrawer((prev) => (prev.open ? { ...prev, open: false } : prev));
		dispatchAction(`openEditNode:${nodeId}`);
	};

	const openImportDialog = (focusSelector?: string) => {
		if (focusSelector) {
			returnFocusSelectorRef.current = focusSelector;
		}
		setLocalImportError('');
		setDismissedServerImportError(true);
		setImportDialogOpen(true);
	};

	useEffect(() => {
		if (!importDialogOpen) {
			importReadSeqRef.current += 1;
		}
	}, [importDialogOpen]);

	const handleImportQueuedFiles = (files: File[]) => {
		const file = files[0];
		if (!file) {
			return;
		}
		const readSeq = ++importReadSeqRef.current;
		setDismissedServerImportError(true);
		if (file.size > MAX_IMPORT_FILE_BYTES) {
			setLocalImportError(t('editor.fileTooLarge', 'Selected JSON file exceeds the 10 MB maximum size limit.'));
			return;
		}
		file.text()
			.then((contents) => {
				if (importReadSeqRef.current !== readSeq) {
					return;
				}
				setImportJson(contents);
				setLocalImportError('');
			})
			.catch(() => {
				if (importReadSeqRef.current !== readSeq) {
					return;
				}
				setLocalImportError(t('editor.fileReadError', 'Unable to read the selected JSON file. Please try again.'));
			});
	};

	const submitImportJson = () => {
		const trimmed = importJson.trim();
		if (trimmed === '') {
			setLocalImportError(t('dialogs.importEmptyError', 'Please paste a JSON payload to import.'));
			return;
		}
		setLocalImportError('');
		dispatchAction(
			'importJson',
			{
				import_json: trimmed,
				import_mode: importMode,
			},
			{
				onSuccess: (page) => {
					const nextProps = page?.props as NavigationWorkspaceProps | undefined;
					if (!nextProps?.importError) {
						setImportDialogOpen(false);
						setImportJson('');
						setLocalImportError('');
						if (
							nextProps?.activeMenu &&
							(!returnFocusSelectorRef.current ||
								returnFocusSelectorRef.current === '[data-nav-empty-import=""]')
						) {
							returnFocusSelectorRef.current = '[data-rw-row-actions-trigger="nav-actions"]';
						}
						restoreFocusToOrigin();
					}
				},
			}
		);
	};

	const activeServerDrawer = props.nodeDrawer?.open && !serverDrawerDismissed ? props.nodeDrawer : null;
	useEffect(() => {
		if (!activeServerDrawer?.open || typeof window === 'undefined') {
			return;
		}
		const rt = window.ReactWorkspaceRuntime;
		if (!rt) {
			return;
		}
		for (const href of activeServerDrawer.styleAssets ?? []) {
			if (typeof href === 'string' && href.trim() !== '') {
				rt.loadRuntimeStyle?.(href);
			}
		}
		for (const src of activeServerDrawer.scriptAssets ?? []) {
			if (typeof src === 'string' && src.trim() !== '') {
				void rt.loadRuntimeScript?.(src);
			}
		}
	}, [activeServerDrawer?.open, activeServerDrawer?.styleAssets, activeServerDrawer?.scriptAssets]);
	useEffect(() => {
		const nodeId = activeServerDrawer?.nodeId;
		if (!activeServerDrawer?.open || !nodeId) {
			return;
		}
		const handleStudioApplied = (rawEvent: Event) => {
			const detail = (rawEvent as CustomEvent<{ targetId?: string; templateOrType?: string }>).detail ?? {};
			if (detail.targetId && detail.targetId !== nodeId) {
				return;
			}
			if (detail.templateOrType && !detail.templateOrType.startsWith('navigation-node')) {
				return;
			}
			rawEvent.preventDefault();
			dispatchAction(`openEditNode:${nodeId}`);
		};
		window.addEventListener('ai:studio-applied', handleStudioApplied);
		return () => {
			window.removeEventListener('ai:studio-applied', handleStudioApplied);
		};
	}, [activeServerDrawer?.open, activeServerDrawer?.nodeId, activeMenu?.actionUrl]);
	const activeCreateSchema = useMemo(() => {
		if (!localCreateDrawer.open || !props.createNodeForm) {
			return null;
		}
		return cloneCreateNodeSchema(props.createNodeForm, localCreateDrawer.mode, localCreateDrawer.parentId);
	}, [
		props.createNodeForm,
		localCreateDrawer.open,
		localCreateDrawer.mode,
		localCreateDrawer.parentId,
		localCreateDrawer.revision,
	]);

	const isDrawerOpen = Boolean(activeServerDrawer || activeCreateSchema);
	const drawerTitle: string = activeServerDrawer
		? activeServerDrawer.title || t('drawer.editTitle', 'Edit Navigation Item')
		: t('drawer.addTitle', { menu: activeMenu?.title || '' }, 'Add Item to {menu}');
	const drawerSubtitle: string = activeServerDrawer
		? activeServerDrawer.subtitle || ''
		: t(
				'drawer.subtitle',
				{ title: activeMenu?.title || '', handle: activeMenu?.handle || '' },
				'Menu: {title} ({handle})'
			);
	const drawerSchema = activeServerDrawer ? activeServerDrawer.form : activeCreateSchema;
	const drawerFormKey = activeServerDrawer
		? `nav-drawer-server-${activeServerDrawer.nodeId || 'new'}-${JSON.stringify(activeServerDrawer.form?.errors || {})}`
		: `nav-drawer-create-${localCreateDrawer.mode}-${localCreateDrawer.parentId}-${localCreateDrawer.revision}`;

	const commitTreeReorder = (
		payload: Array<{ id: string; parent_id: string; sort: number }>,
		movedId: string
	) => {
		lastReorderedHandleIdRef.current = movedId || null;
		dispatchAction(
			'reorderTree',
			{
				nav_tree_order_json: JSON.stringify(payload),
			},
			{
				onError: () => setTreeNodes(serverFlatNodes),
				onCancel: () => setTreeNodes(serverFlatNodes),
				onFinish: () => {
					const handleId = lastReorderedHandleIdRef.current;
					lastReorderedHandleIdRef.current = null;
					if (
						handleId &&
						typeof CSS !== 'undefined' &&
						typeof CSS.escape === 'function'
					) {
						focusFirstMatching([`[data-rw-sortable-handle="${CSS.escape(handleId)}"]`]);
					}
				},
			}
		);
	};

	const serverOrderSignature = useMemo(
		() => JSON.stringify(serverFlatNodes.map((n) => [n.id, n.parentId || ''])),
		[serverFlatNodes]
	);

	const getRowDisplayTitle = (node: TreeNodeItem): string =>
		node.title.trim() || resolveNodeTypeLabel(node);

	const getRowAccessibleTitle = (node: TreeNodeItem): string => {
		const trimmed = node.title.trim();
		if (node.type === 'passive' && node.passiveKind === 'divider' && (trimmed === '' || trimmed === '—')) {
			return resolveNodeTypeLabel(node);
		}
		return trimmed || resolveNodeTypeLabel(node);
	};

	const treeSortable = useSortableList<TreeNodeItem>({
		items: treeNodes,
		getId: (n) => n.id,
		getLabel: (n) => getRowAccessibleTitle(n),
		axis: 'vertical',
		disabled: !props.canEdit || pendingAction !== null,
		tree: {
			maxDepth: Number(activeMenu?.maxDepth ?? 3),
			indentPx: TREE_INDENT_PX,
			onTreeReorder: (projected) => {
				if (pendingActionRef.current) {
					return;
				}
				const normalizedPayload = projected.payload.map(({ id, parent_id, sort }) => ({
					id,
					parent_id,
					sort,
				}));
				setTreeNodes(projected.items);
				if (prevGrabbedIdRef.current !== null) {
					pendingGrabReorderRef.current = {
						items: projected.items,
						payload: normalizedPayload,
						movedId: projected.movedId,
					};
					return;
				}
				commitTreeReorder(normalizedPayload, projected.movedId);
			},
		},
	});

	useEffect(() => {
		const prevGrabbed = prevGrabbedIdRef.current;
		const nextGrabbed = treeSortable.grabbedId;
		prevGrabbedIdRef.current = nextGrabbed;
		if (prevGrabbed !== null && nextGrabbed === null) {
			const pending = pendingGrabReorderRef.current;
			pendingGrabReorderRef.current = null;
			if (
				pending &&
				JSON.stringify(pending.payload.map((p) => [p.id, p.parent_id])) !== serverOrderSignature
			) {
				commitTreeReorder(pending.payload, pending.movedId || prevGrabbed);
			}
		}
	}, [treeSortable.grabbedId, serverOrderSignature]);

	const navItems = useMemo(
		() => buildMenuNavItems(menus, activeMenu?.handle || ''),
		[menus, activeMenu?.handle]
	);

	const navSections = useMemo<AppShellNavSection[]>(() => {
		const sections: AppShellNavSection[] = [];
		if (navItems.length > 0) {
			sections.push({
				id: 'menus',
				label: t('sidebar.menus', 'Menus'),
				items: navItems,
			});
		}
		if (props.canAdmin) {
			sections.push({
				id: 'management',
				label: t('sidebar.manage', 'Manage'),
				items: [
					{
						id: 'edit-menu',
						key: 'edit-menu',
						label: t('actions.newMenu', 'New Menu'),
						href: props.urls?.newMenu || `${baseUrl}edit-menu/`,
						icon: 'plus',
						active: false,
					},
					{
						id: 'import',
						key: 'import',
						label: t('actions.importJson', 'Import JSON'),
						icon: 'upload',
						active: importDialogOpen,
						onClick: () => openImportDialog(),
					},
				],
			});
		}
		return sections;
	}, [navItems, props.canAdmin, props.urls?.newMenu, baseUrl, importDialogOpen, t]);

	const outlineTriggerClass = buttonVariants({ variant: 'outline', size: 'sm' });
	const primaryTriggerClass = buttonVariants({ variant: 'primary', size: 'sm' });

	const toolsMenuItems = activeMenu
		? [
				...(props.canAdmin
					? [
							{
								key: 'menu-settings',
								label: t('actions.menuSettings', 'Menu Settings'),
								icon: 'pencil',
								href: sanitizeSameOriginUrl(activeMenu.editMenuUrl) || undefined,
							},
						]
					: []),
				{
					key: 'refresh',
					label: t('actions.refresh', 'Refresh'),
					icon: 'refresh',
					onSelect: () =>
						dispatchAction(
							'queryRefresh',
							{},
							{
								onFinish: () => focusFirstMatching(['[data-rw-row-actions-trigger="nav-actions"]']),
							}
						),
				},
				...(props.canEdit
					? [
							{
								key: 'clear-cache',
								label: t('actions.clearCache', 'Clear Cache'),
								icon: 'sparkles',
								onSelect: () =>
									dispatchAction(
										'clearMenuCache',
										{},
										{
											onFinish: () =>
												focusFirstMatching(['[data-rw-row-actions-trigger="nav-actions"]']),
										}
									),
							},
						]
					: []),
				...(props.canAdmin
					? [
							{
								key: 'import',
								label: t('actions.import', 'Import'),
								icon: 'upload',
								separatorBefore: true,
								onSelect: () => openImportDialog('[data-rw-row-actions-trigger="nav-actions"]'),
							},
							{
								key: 'export-menu',
								label: t('actions.exportJson', 'Export JSON'),
								icon: 'download',
								href: sanitizeSameOriginUrl(activeMenu.exportMenuUrl) || undefined,
								download: true,
							},
							{
								key: 'export-all',
								label: t('actions.exportAll', 'Export All'),
								icon: 'download',
								href: sanitizeSameOriginUrl(props.urls?.exportAll || `${baseUrl}export/`) || undefined,
								download: true,
							},
						]
					: []),
			]
		: [];

	const addNodeMenuItems = [
		{
			key: 'link',
			label: t('actions.addLink', 'Add Link'),
			icon: 'link',
			onSelect: () => openCreateDrawer('link', '', '[data-rw-row-actions-trigger="nav-add-item"]'),
		},
		{
			key: 'children',
			label: t('actions.addPageChildren', 'Add Page Children'),
			icon: 'stack-2',
			onSelect: () => openCreateDrawer('children', '', '[data-rw-row-actions-trigger="nav-add-item"]'),
		},
		{
			key: 'heading',
			label: t('actions.addHeading', 'Add Heading'),
			icon: 'heading',
			onSelect: () => openCreateDrawer('heading', '', '[data-rw-row-actions-trigger="nav-add-item"]'),
		},
		{
			key: 'divider',
			label: t('actions.addDivider', 'Add Divider'),
			icon: 'separator-horizontal',
			onSelect: () => openCreateDrawer('divider', '', '[data-rw-row-actions-trigger="nav-add-item"]'),
		},
		{
			key: 'text',
			label: t('actions.addText', 'Add Text'),
			icon: 'file-text',
			onSelect: () => openCreateDrawer('text', '', '[data-rw-row-actions-trigger="nav-add-item"]'),
		},
	];

	const resolveNodeTypeLabel = (node: TreeNodeItem): string => {
		switch (node.type) {
			case 'page':
				return t('tree.typePage', 'Page');
			case 'url':
				return t('tree.typeUrl', 'URL');
			case 'entry':
				return t('tree.typeEntry', 'Entry');
			case 'children':
				return t('tree.typeChildren', 'Page Children');
			case 'passive':
				if (node.passiveKind === 'divider') {
					return t('tree.typeDivider', 'Divider');
				}
				if (node.passiveKind === 'text') {
					return t('tree.typeText', 'Text');
				}
				return t('tree.typeHeading', 'Heading');
			default:
				return node.type;
		}
	};

	const recordHeader = activeMenu
		? {
				title: activeMenu.title,
				subtitle: activeMenu.description || undefined,
				badges: [
					{ label: activeMenu.handle, variant: 'outline' as const, mono: true },
					{
						label: t(
							'workspace.maxDepthBadge',
							{ depth: activeMenu.maxDepth },
							'Max depth {depth}'
						),
						variant: 'secondary' as const,
					},
				],
				showHeadButtonsPortal: false,
				actions: (
					<>
						{toolsMenuItems.length > 0 ? (
							<DropdownMenu
								align="end"
								disabled={pendingAction !== null}
								triggerDataAttr="nav-actions"
								triggerAriaLabel={t('actions.actions', 'Actions')}
								triggerClassName={outlineTriggerClass}
								trigger={
									<>
										<DynamicIcon name="dots-vertical" className="size-3.5" />
										<span>{t('actions.actions', 'Actions')}</span>
										<DynamicIcon name="chevron-down" className="size-3 opacity-70" />
									</>
								}
								items={toolsMenuItems}
							/>
						) : null}
						{props.canAdmin ? (
							<Button
								type="button"
								variant="primary"
								size="sm"
								onClick={() => router.visit(props.urls?.newMenu || `${baseUrl}edit-menu/`)}
							>
								<DynamicIcon name="plus" className="size-3.5" />
								<span>{t('actions.newMenu', 'New Menu')}</span>
							</Button>
						) : null}
					</>
				),
			}
		: undefined;

	const visibleFlashErrorMessage =
		localTransportError ||
		(props.flashError && !activeServerDrawer && !importDialogOpen && !dismissedFlashError ? props.flashError : '');
	const visibleFlashMessage = props.flashMessage && !dismissedFlashMessage;
	const activeImportError = localImportError || (dismissedServerImportError ? '' : props.importError || '');

	const workspaceBody = (
		<div className="space-y-5 text-foreground">
			{visibleFlashErrorMessage ? (
				<Alert variant="destructive" title={t('workspace.validationError', 'Validation Error')}>
					<div className="flex items-start justify-between gap-2">
						<span>{visibleFlashErrorMessage}</span>
						<Button
							type="button"
							variant="ghost"
							size="icon"
							className="size-6 shrink-0"
							onClick={() => {
								setDismissedFlashError(true);
								setLocalTransportError('');
							}}
							aria-label={t('workspace.dismiss', 'Dismiss')}
						>
							<DynamicIcon name="x" className="size-3.5" />
						</Button>
					</div>
				</Alert>
			) : null}

			{visibleFlashMessage ? (
				<Alert variant="success" title={t('workspace.completed', 'Completed')}>
					<div className="flex items-start justify-between gap-2">
						<span>{props.flashMessage}</span>
						<Button
							type="button"
							variant="ghost"
							size="icon"
							className="size-6 shrink-0"
							onClick={() => setDismissedFlashMessage(true)}
							aria-label={t('workspace.dismiss', 'Dismiss')}
						>
							<DynamicIcon name="x" className="size-3.5" />
						</Button>
					</div>
				</Alert>
			) : null}

			{!activeMenu ? (
				<EmptyState
					icon="sitemap"
					title={t('workspace.emptyMenusTitle', 'No Navigation Menus')}
					description={t(
						'workspace.emptyMenusDescription',
						'Create your first navigation menu to manage header, footer, or sidebar links.'
					)}
					action={
						props.canAdmin ? (
							<div className="flex flex-wrap items-center justify-center gap-2">
								<Button
									type="button"
									onClick={() => router.visit(props.urls?.newMenu || `${baseUrl}edit-menu/`)}
								>
									<DynamicIcon name="plus" className="size-3.5" />
									<span>{t('actions.createFirstMenu', 'Create First Menu')}</span>
								</Button>
								<Button
									type="button"
									variant="outline"
									data-nav-empty-import=""
									onClick={() => openImportDialog('[data-nav-empty-import=""]')}
								>
									<DynamicIcon name="upload" className="size-3.5" />
									<span>{t('actions.import', 'Import')}</span>
								</Button>
							</div>
						) : undefined
					}
				/>
			) : (
				<div className="space-y-4">
					{props.canEdit && activeMenu?.presenceKey && activeMenu?.presenceToken ? (
						<EditPresenceBanner
							resourceKey={activeMenu.presenceKey}
							presenceToken={activeMenu.presenceToken}
						/>
					) : null}

					<Card className="border-border bg-card text-foreground">
						<CardHeader className="flex flex-row flex-wrap items-center justify-between gap-3 border-b border-border px-4 py-3.5">
							<div className="flex min-w-0 flex-wrap items-center gap-2.5">
								<span className="text-xs font-semibold tabular-nums text-foreground">
									{t('tree.itemsCount', { count: treeNodes.length }, '{count} item(s)')}
								</span>
								{props.canEdit && treeNodes.length > 0 ? (
									<span className="hidden text-xs text-muted-foreground md:inline">
										{t(
											'tree.dragHint',
											'Drag vertically to reorder, horizontally to nest, or press Space + Arrow keys'
										)}
									</span>
								) : null}
							</div>
							{props.canEdit ? (
								<DropdownMenu
									align="end"
									disabled={pendingAction !== null}
									triggerDataAttr="nav-add-item"
									triggerAriaLabel={t('actions.addItem', 'Add Item')}
									triggerClassName={primaryTriggerClass}
									trigger={
										<>
											<DynamicIcon name="plus" className="size-3.5" />
											<span>{t('actions.addItem', 'Add Item')}</span>
											<DynamicIcon name="chevron-down" className="size-3 opacity-80" />
										</>
									}
									items={addNodeMenuItems}
								/>
							) : null}
						</CardHeader>

						<CardContent className="p-0">
							<SortableStatusRegion message={treeSortable.statusMessage} />
							{treeNodes.length === 0 ? (
								<div className="p-6">
									<EmptyState
										icon="sitemap"
										title={t('tree.emptyTitle', 'No menu items yet')}
										description={t(
											'tree.emptyDescription',
											'Click Add Item above to add your first navigation item.'
										)}
										action={
											props.canEdit ? (
												<Button
													type="button"
													size="sm"
													data-nav-empty-add=""
													onClick={() => openCreateDrawer('link', '', '[data-nav-empty-add=""]')}
												>
													<DynamicIcon name="plus" className="size-3.5" />
													<span>{t('actions.addLink', 'Add Link')}</span>
												</Button>
											) : undefined
										}
									/>
								</div>
							) : (
								<div
									{...treeSortable.getContainerProps()}
									className="divide-y divide-border"
									role="list"
									aria-busy={pendingAction !== null || undefined}
									data-nav-tree-list=""
								>
									{treeNodes.map((node, idx) => {
										const depthIndex = Math.max(0, Math.min(node.depth, Number(activeMenu?.maxDepth ?? 9)));
										const isLocked = node.locked === true;
										const rowTriggerSelector =
											typeof CSS !== 'undefined' && typeof CSS.escape === 'function'
												? `[data-rw-row-actions-trigger="${CSS.escape(node.id)}"]`
												: undefined;
										const menuItems = props.canEdit
											? [
													{
														key: 'edit',
														label: t('tree.edit', 'Edit'),
														icon: 'pencil',
														onSelect: () => openEditDrawer(node.id, rowTriggerSelector),
													},
													...(node.canAddChild
														? [
																{
																	key: 'add_child',
																	label: t('tree.addChildItem', 'Add Child Item'),
																	icon: 'plus',
																	onSelect: () => openCreateDrawer('link', node.id, rowTriggerSelector),
																},
															]
														: []),
													...(!isLocked
														? [
																{
																	key: 'toggle',
																	label: node.published
																		? t('tree.hideItem', 'Hide Item')
																		: t('tree.showItem', 'Show Item'),
																	icon: node.published ? 'eye-off' : 'eye',
																	onSelect: () =>
																		dispatchAction(`toggleNode:${node.id}`, {}, {
																			onFinish: () => {
																				if (rowTriggerSelector) {
																					focusFirstMatching([rowTriggerSelector]);
																				}
																			},
																		}),
																},
															]
														: []),
													{
														key: 'duplicate',
														label: t('tree.duplicate', 'Duplicate'),
														icon: 'copy',
														onSelect: () =>
															dispatchAction(`duplicateNode:${node.id}`, {}, {
																onFinish: () => {
																	if (rowTriggerSelector) {
																		focusFirstMatching([rowTriggerSelector]);
																	}
																},
															}),
													},
													...(!isLocked
														? [
																{
																	key: 'delete',
																	label: t('tree.delete', 'Delete'),
																	icon: 'trash',
																	variant: 'danger' as const,
																	onSelect: () => {
																		if (rowTriggerSelector) {
																			returnFocusSelectorRef.current = rowTriggerSelector;
																		}
																		setPendingDeleteNode(node);
																	},
																},
															]
														: []),
												]
											: [];
										const displayTitle = getRowDisplayTitle(node);
										const accessibleTitle = getRowAccessibleTitle(node);
										const escapedNodeId =
											typeof CSS !== 'undefined' && typeof CSS.escape === 'function'
												? CSS.escape(node.id)
												: '';
										return (
											<div
												key={node.id}
												role="listitem"
												data-nav-node-id={node.id}
												data-nav-node-depth={depthIndex}
												{...treeSortable.getItemProps(node)}
												style={{ paddingInlineStart: `calc(1rem + min(${depthIndex * TREE_INDENT_PX}px, 42%))` }}
												className="flex items-start justify-between gap-3 py-2.5 pe-4 hover:bg-muted/30 sm:items-center"
											>
												<div className="flex min-w-0 flex-1 flex-wrap items-center gap-x-2 gap-y-1">
													{props.canEdit && node.draggable !== false && (
														<SortableHandle
															size="xs"
															showKeyHint
															title={t(
																'tree.dragHint',
																'Drag vertically to reorder, horizontally to nest, or press Space + Arrow keys'
															)}
															{...treeSortable.getHandleProps(node, idx)}
														/>
													)}
													{depthIndex > 0 && (
														<span
															aria-hidden="true"
															className="inline-flex shrink-0 items-center text-muted-foreground"
														>
															<DynamicIcon name="corner-down-right" className="size-3.5 rtl:rotate-180" />
														</span>
													)}
													{depthIndex > 0 && (
														<span className="sr-only">
															{t('tree.levelSr', { level: depthIndex + 1 }, 'Level {level}: ')}
														</span>
													)}
													{node.icon ? (
														<span
															data-nav-node-icon={node.icon}
															className="inline-flex shrink-0 items-center text-muted-foreground"
														>
															<DynamicIcon name={node.icon} className="size-3.5" />
														</span>
													) : null}
													{props.canEdit ? (
														<button
															type="button"
															disabled={pendingAction !== null}
															data-nav-node-edit={node.id}
															aria-label={accessibleTitle !== displayTitle ? accessibleTitle : undefined}
															onClick={() => openEditDrawer(node.id)}
															className="min-w-0 max-w-full cursor-pointer touch-manipulation truncate rounded text-start text-sm font-medium text-foreground hover:text-primary hover:underline focus-visible:outline-2 focus-visible:outline-offset-2 focus-visible:outline-ring disabled:cursor-wait disabled:opacity-60"
														>
															{displayTitle}
														</button>
													) : (
														<span className="min-w-0 max-w-full truncate text-sm font-medium text-foreground">
															{accessibleTitle !== displayTitle ? (
																<>
																	<span aria-hidden="true">{displayTitle}</span>
																	<span className="sr-only">{accessibleTitle}</span>
																</>
															) : (
																displayTitle
															)}
														</span>
													)}
													<Badge variant="outline" data-nav-node-type={node.type}>
														{resolveNodeTypeLabel(node)}
													</Badge>
													{depthIndex === 0 && node.panelHandle ? (
														<Badge
															variant="secondary"
															data-nav-node-panel={node.panelHandle}
														>
															{t('tree.panelBadge', { handle: node.panelHandle }, 'Panel: {handle}')}
														</Badge>
													) : null}
													{!node.published && (
														<Badge variant="secondary">
															{t('tree.hidden', 'Hidden')}
														</Badge>
													)}
													{node.locked && (
														<Badge variant="secondary" data-nav-node-locked="">
															{t('tree.locked', 'Locked')}
														</Badge>
													)}
													{node.published && !node.targetPublished && (
														<Badge variant="secondary">
															{t('tree.targetHidden', 'Target Unpublished')}
														</Badge>
													)}
													{node.url && (
														<code className="max-w-full min-w-0 truncate text-xs text-muted-foreground sm:max-w-xs">
															{node.url}
														</code>
													)}
												</div>

												{props.canEdit && (
													<div className="flex shrink-0 items-center gap-1">
														{node.canOutdent && (
															<Button
																type="button"
																variant="ghost"
																size="icon"
																disabled={pendingAction !== null}
																data-nav-node-outdent={node.id}
																className="size-9 md:size-8"
																onClick={() =>
																	dispatchAction(`outdent:${node.id}`, {}, {
																		onFinish: () => {
																			if (escapedNodeId) {
																				focusFirstMatching([
																					`[data-nav-node-outdent="${escapedNodeId}"]`,
																					`[data-nav-node-indent="${escapedNodeId}"]`,
																					`[data-nav-node-edit="${escapedNodeId}"]`,
																				]);
																			}
																		},
																	})
																}
																title={t('tree.moveOutTitle', 'Move out one level')}
																aria-label={t(
																	'tree.moveOutAria',
																	{ title: accessibleTitle },
																	'Move {title} out one level'
																)}
															>
																<DynamicIcon name="chevron-left" className="size-3.5 rtl:rotate-180" />
															</Button>
														)}
														{node.canIndent && (
															<Button
																type="button"
																variant="ghost"
																size="icon"
																disabled={pendingAction !== null}
																data-nav-node-indent={node.id}
																className="size-9 md:size-8"
																onClick={() =>
																	dispatchAction(`indent:${node.id}`, {}, {
																		onFinish: () => {
																			if (escapedNodeId) {
																				focusFirstMatching([
																					`[data-nav-node-indent="${escapedNodeId}"]`,
																					`[data-nav-node-outdent="${escapedNodeId}"]`,
																					`[data-nav-node-edit="${escapedNodeId}"]`,
																				]);
																			}
																		},
																	})
																}
																title={t('tree.indentTitle', 'Move under previous item')}
																aria-label={t(
																	'tree.indentAria',
																	{ title: accessibleTitle },
																	'Indent {title}'
																)}
															>
																<DynamicIcon name="chevron-right" className="size-3.5 rtl:rotate-180" />
															</Button>
														)}
														<DropdownMenu
															items={menuItems}
															disabled={pendingAction !== null}
															triggerDataAttr={node.id}
															triggerAriaLabel={t(
																'tree.actionsForAria',
																{ title: accessibleTitle },
																'Actions for {title}'
															)}
														/>
													</div>
												)}
											</div>
										);
									})}
								</div>
							)}
						</CardContent>
					</Card>
				</div>
			)}

			<Sheet
				open={isDrawerOpen}
				onOpenChange={(open: boolean) => {
					if (!open) {
						if (isDrawerDirty && drawerSchema?.dirtyGuard !== false) {
							if (typeof document !== 'undefined') {
								const sheetEl = document.querySelector<HTMLDialogElement>('dialog[data-rw-sheet-dialog]');
								if (sheetEl && !sheetEl.open && typeof sheetEl.showModal === 'function') {
									try {
										sheetEl.showModal();
									} catch {
										sheetEl.setAttribute('open', '');
									}
								}
							}
							setPendingDiscardDrawer(true);
							return;
						}
						setIsDrawerDirty(false);
						setPendingDiscardDrawer(false);
						setLocalCreateDrawer((prev) => (prev.open ? { ...prev, open: false } : prev));
						setServerDrawerDismissed(true);
						setDismissedFlashError(true);
						restoreFocusToOrigin();
					}
				}}
				title={drawerTitle}
				subtitle={drawerSubtitle}
			>
				<div className="space-y-4 pb-14" data-nav-node-drawer="">
					{activeServerDrawer && (props.flashError || drawerSchema?.errors?._form) ? (
						<Alert variant="destructive" title={t('workspace.validationError', 'Validation Error')}>
							{drawerSchema?.errors?._form || props.flashError}
						</Alert>
					) : null}
					{drawerSchema ? <SchemaForm key={drawerFormKey} schema={drawerSchema} /> : null}
				</div>
			</Sheet>

			<ConfirmDialog
				open={pendingDiscardDrawer}
				onOpenChange={(open: boolean) => {
					if (!open) {
						setPendingDiscardDrawer(false);
					}
				}}
				title={t('dialogs.discardChangesTitle', 'Discard unsaved changes?')}
				description={t(
					'dialogs.discardChangesDescription',
					'You have unsaved changes in this navigation item. Closing now will discard them.'
				)}
				confirmLabel={t('dialogs.discardChangesConfirm', 'Discard Changes')}
				variant="warning"
				requireAcknowledge={false}
				onConfirm={() => {
					setPendingDiscardDrawer(false);
					setIsDrawerDirty(false);
					setLocalCreateDrawer((prev) => (prev.open ? { ...prev, open: false } : prev));
					setServerDrawerDismissed(true);
					setDismissedFlashError(true);
					restoreFocusToOrigin();
				}}
			/>

			<ConfirmDialog
				open={pendingDeleteNode !== null}
				onOpenChange={(open: boolean) => {
					if (!open) {
						setPendingDeleteNode(null);
						restoreFocusToOrigin();
					}
				}}
				title={
					pendingDeleteNode
						? t('dialogs.deleteItemNamedTitle', { title: getRowAccessibleTitle(pendingDeleteNode) }, 'Delete "{title}"?')
						: t('dialogs.deleteItemTitle', 'Delete Navigation Item?')
				}
				description={t(
					'dialogs.deleteItemDescription',
					'This will permanently delete this navigation item and any child items nested under it.'
				)}
				confirmLabel={t('dialogs.deleteItemConfirm', 'Delete Item')}
				variant="danger"
				loading={pendingAction !== null}
				onConfirm={() => {
					if (pendingDeleteNode) {
						dispatchAction(
							`deleteNode:${pendingDeleteNode.id}`,
							{},
							{
								onSuccess: () => {
									setPendingDeleteNode(null);
									returnFocusSelectorRef.current = '[data-rw-row-actions-trigger="nav-add-item"]';
									restoreFocusToOrigin();
								},
							}
						);
					}
				}}
			/>

			{props.canAdmin ? (
				<Dialog
					open={importDialogOpen}
					onOpenChange={(open: boolean) => {
						setImportDialogOpen(open);
						if (!open) {
							setLocalImportError('');
							setDismissedServerImportError(true);
							setDismissedFlashError(true);
							restoreFocusToOrigin();
						}
					}}
					title={t('dialogs.importTitle', 'Import Navigation JSON')}
					description={t('dialogs.importSubtitle', 'Restore or migrate menu definitions and hierarchical node trees.')}
					icon="upload"
					maxWidth="max-w-2xl"
					footer={
						<div className="flex flex-wrap items-center justify-end gap-2">
							<Button
								type="button"
								variant="outline"
								disabled={pendingAction !== null}
								onClick={() => {
									setImportDialogOpen(false);
									setLocalImportError('');
									setDismissedServerImportError(true);
									setDismissedFlashError(true);
									restoreFocusToOrigin();
								}}
							>
								{t('dialogs.cancel', 'Cancel')}
							</Button>
							<Button
								type="button"
								variant="primary"
								disabled={pendingAction !== null}
								aria-busy={pendingAction === 'importJson' || undefined}
								data-nav-import-submit=""
								onClick={submitImportJson}
							>
								<DynamicIcon name="upload" className="size-3.5" />
								<span>
									{pendingAction === 'importJson'
										? t('dialogs.importing', 'Importing…')
										: t('dialogs.importConfirm', 'Import Navigation')}
								</span>
							</Button>
						</div>
					}
				>
					<div className="space-y-4" data-nav-import-dialog="">
						{activeImportError ? (
							<Alert variant="destructive" title={t('workspace.validationError', 'Validation Error')}>
								{activeImportError}
							</Alert>
						) : null}

						<div className="space-y-2 rounded-lg border border-border bg-muted/30 p-3">
							<div className="min-w-0">
								<Label htmlFor="nav-import-file-input" className="text-xs font-medium text-foreground">
									{t('editor.loadJsonFile', 'Load JSON File')}
								</Label>
								<p className="text-xs text-muted-foreground">
									{t('editor.loadJsonDescription', 'Select an exported .json file to fill the import data automatically.')}
								</p>
							</div>
							<FileFieldControl
								id="nav-import-file-input"
								name="nav_import_file"
								controlType="file"
								maxFiles={1}
								extensions={['json']}
								onQueuedFilesChange={handleImportQueuedFiles}
							/>
						</div>

						<div className="space-y-2">
							<span className="block text-xs font-medium leading-none text-foreground">
								{t('dialogs.importStrategyLabel', 'Import Strategy')}
							</span>
							<SegmentedFieldControl
								id="nav-import-mode"
								name="import_mode"
								controlType="segmented"
								label={t('dialogs.importStrategyLabel', 'Import Strategy')}
								fullWidth
								value={importMode}
								onValueChange={(_name: string, nextValue: unknown) => {
									setImportMode(
										nextValue === 'replace' || nextValue === 'skip' ? nextValue : 'upsert'
									);
								}}
								options={[
									{
										value: 'upsert',
										label: t('dialogs.importStrategyUpsert', 'Upsert: Merge and update matching items without deleting existing ones').split(':')[0] ?? 'Upsert',
									},
									{
										value: 'replace',
										label: t('dialogs.importStrategyReplace', 'Replace: Clear existing items in imported menus before importing').split(':')[0] ?? 'Replace',
									},
									{
										value: 'skip',
										label: t('dialogs.importStrategySkip', 'Skip: Import only new menus and items, keeping existing ones unchanged').split(':')[0] ?? 'Skip',
									},
								]}
							/>
							<p className="text-xs text-muted-foreground">
								{importMode === 'replace'
									? t('dialogs.importStrategyReplace', 'Replace: Clear existing items in imported menus before importing')
									: importMode === 'skip'
										? t('dialogs.importStrategySkip', 'Skip: Import only new menus and items, keeping existing ones unchanged')
										: t('dialogs.importStrategyUpsert', 'Upsert: Merge and update matching items without deleting existing ones')}
							</p>
						</div>

						<div className="space-y-1.5">
							<Label htmlFor="nav-import-json-input" className="text-xs font-medium text-foreground">
								{t('dialogs.importJsonLabel', 'Navigation Data (JSON)')}
							</Label>
							<p id="nav-import-json-desc" className="text-xs text-muted-foreground">
								{t('dialogs.importJsonDescription', 'Paste exported Navigation JSON or select a .json file from disk.')}
							</p>
							<SchemaField
								field={{
									id: 'nav-import-json-input',
									name: 'import_json',
									type: 'json',
									editorMode: 'json',
									monospace: true,
									label: '',
									rows: 10,
									placeholder: t('dialogs.importJsonPlaceholder', '{"version":1,"menus":[...]}'),
								}}
								value={importJson}
								suppressInlineSettings={true}
								onChange={(nextVal: unknown) => {
									setImportJson(
										typeof nextVal === 'string'
											? nextVal
											: JSON.stringify(nextVal ?? {}, null, 2)
									);
									if (localImportError) {
										setLocalImportError('');
									}
									if (!dismissedServerImportError) {
										setDismissedServerImportError(true);
									}
								}}
							/>
						</div>
					</div>
				</Dialog>
			) : null}
		</div>
	);

	if (props.isModal) {
		return (
			<div
				className="space-y-5 bg-background p-4 text-foreground sm:p-5"
				data-nav-modal-workspace=""
				data-rw-surface="elevated"
			>
				{recordHeader ? (
					<div className="flex flex-wrap items-center justify-between gap-3 border-b border-border pb-3">
						<div className="min-w-0">
							<h1 className="truncate text-base font-semibold text-foreground">{recordHeader.title}</h1>
							{recordHeader.subtitle ? (
								<p className="text-xs text-muted-foreground">{recordHeader.subtitle}</p>
							) : null}
						</div>
						{recordHeader.actions ? (
							<div className="flex flex-wrap items-center gap-2">{recordHeader.actions}</div>
						) : null}
					</div>
				) : null}
				{workspaceBody}
			</div>
		);
	}

	return (
		<AppShell
			workspace={props.workspace}
			title={props.title || t('workspace.title', 'Navigation')}
			icon="sitemap"
			sections={navSections}
			activeNav={activeMenu ? `menu:${activeMenu.handle}` : undefined}
			recordHeader={recordHeader}
		>
			{workspaceBody}
		</AppShell>
	);
}

registerPages({
	'Navigation/Workspace': NavigationWorkspacePage,
});
