<?php

declare(strict_types=1);

namespace Totoglu\Navigation\Security;

use ProcessWire\Config;
use ProcessWire\Field;
use ProcessWire\Fields;
use ProcessWire\NullPage;
use ProcessWire\Page;
use ProcessWire\Pages;
use ProcessWire\Sanitizer;
use ProcessWire\Template;
use Totoglu\Entries\Entity\EntryItem;
use Totoglu\Navigation\Entity\MenuDefinition;
use Totoglu\Navigation\Schema\NavigationBlueprints;
use Totoglu\React\Icon\IconManager;

/**
 * Sanitizes navigation URLs, URL suffixes, CSS class lists, permission names, and Page Children selectors.
 */
final class NavigationSelectorGuard
{
	/**
	 * System templates that must never be exposed by navigation nodes or Page Children branches.
	 *
	 * @var list<string>
	 */
	public const FORBIDDEN_TEMPLATES = [
		'admin',
		'user',
		'role',
		'permission',
		'language',
	];

	/**
	 * Check whether `$page` belongs to ProcessWire's protected system/admin/trash/RBAC structure.
	 */
	public static function isSystemPage(Page $page, ?Config $config = null): bool
	{
		$tpl = $page->template;
		$tplName = $tpl instanceof Template ? $tpl->name : (string) $tpl;
		if (in_array($tplName, self::FORBIDDEN_TEMPLATES, true)) {
			return true;
		}

		$cfg = $config ?? $page->wire()->config;
		$adminRootId = max(2, (int) ($cfg->adminRootPageID ?: 2));
		$trashId = max(7, (int) ($cfg->trashPageID ?: 7));
		$pageId = (int) $page->id;

		if ($pageId === 2 || $pageId === $adminRootId || $pageId === 7 || $pageId === $trashId) {
			return true;
		}

		$rootParent = $page->rootParent;
		if ($rootParent instanceof Page && (int) $rootParent->id > 1) {
			$rootParentId = (int) $rootParent->id;
			if ($rootParentId === 2 || $rootParentId === 7 || $rootParentId === $adminRootId || $rootParentId === $trashId) {
				return true;
			}
		}

		return false;
	}

	/**
	 * Filter an untrusted node field payload strictly to allowed schema fields for `$menu`,
	 * blocking all `EntryItem::SYSTEM_KEYS` (`id`, `type`, `kind`, `status`, etc.) to prevent
	 * cross-blueprint record overwrites or privilege escalation.
	 *
	 * @param array<mixed, mixed> $fields
	 * @return array<string, mixed>
	 */
	public static function filterAllowedNodeFields(array $fields, MenuDefinition $menu): array
	{
		$systemLookup = array_flip(EntryItem::SYSTEM_KEYS);
		$allowedLookup = [];
		foreach ([...NavigationBlueprints::baseNodeFieldNames(), ...array_keys($menu->fields)] as $allowedKey) {
			$key = (string) $allowedKey;
			if ($key !== '' && !isset($systemLookup[$key])) {
				$allowedLookup[$key] = true;
			}
		}

		$clean = [];
		foreach ($fields as $key => $value) {
			if (!is_string($key) || $key === '' || isset($systemLookup[$key]) || !isset($allowedLookup[$key])) {
				continue;
			}
			$clean[$key] = $value;
		}

		return $clean;
	}

	/**
	 * Check whether `$page` is a non-system, non-trashed ProcessWire `Page` eligible for navigation exposure.
	 *
	 * Allows the site root (`id = 1`) while blocking the admin root, trash root, 404 page,
	 * any descendant under the admin tree, `FORBIDDEN_TEMPLATES`, and `Template::flagSystem` templates.
	 */
	public static function isAllowedNavigationPage(Page $page, ?Config $config = null): bool
	{
		if ($page instanceof NullPage || (int) $page->id <= 0 || $page->isTrash()) {
			return false;
		}

		$cfg = $config ?? $page->wire()->config;
		$pageId = (int) $page->id;
		$http404Id = (int) ($cfg->http404PageID ?: 27);

		if (self::isSystemPage($page, $cfg) || ($http404Id > 1 && $pageId === $http404Id)) {
			return false;
		}

		$tpl = $page->template;
		if ($pageId !== 1 && $tpl instanceof Template && ($tpl->flags & Template::flagSystem) !== 0) {
			return false;
		}

		return true;
	}

	/**
	 * Sanitize a ProcessWire permission identifier, rejecting pure-numeric page IDs (`ctype_digit`)
	 * and invalid characters to prevent numeric-ID RBAC resolution bypasses.
	 */
	public static function sanitizePermissionName(mixed $raw): string
	{
		if (!is_scalar($raw) && !$raw instanceof \Stringable) {
			return '';
		}

		$trimmed = trim((string) $raw);
		if ($trimmed === '' || ctype_digit($trimmed) || strlen($trimmed) > 128) {
			return '';
		}

		if (preg_match('/^[a-zA-Z0-9_-]+$/', $trimmed) !== 1) {
			return '';
		}

		return $trimmed;
	}

	/**
	 * Resolve a viewable non-system ProcessWire `Page` from a numeric Page ID or path string.
	 */
	public static function resolveViewablePage(Pages $pages, ?Sanitizer $sanitizer, int|string $idOrPath): ?Page
	{
		$sanitizer ??= $pages->wire()->sanitizer;
		$candidate = null;

		if (is_int($idOrPath) || ctype_digit(trim($idOrPath))) {
			$pageId = (int) $idOrPath;
			if ($pageId > 0) {
				$candidate = $pages->get($pageId);
			}
		} else {
			$trimmed = trim($idOrPath);
			if ($trimmed !== '') {
				$cleanPath = '/' . trim($sanitizer->pagePathName($trimmed), '/');
				if ($cleanPath !== '/') {
					$cleanPath .= '/';
				}
				$safePath = $sanitizer->selectorValue($cleanPath);
				$candidate = $pages->get("path={$safePath}");
			}
		}

		if (
			!$candidate instanceof Page
			|| !self::isAllowedNavigationPage($candidate, $pages->wire()->config)
			|| !$candidate->viewable(false)
		) {
			return null;
		}

		return $candidate;
	}

	/**
	 * Convert scalar POST/field input to a trimmed string (returning `''` for non-scalars).
	 */
	public static function scalarInput(mixed $value): string
	{
		return is_scalar($value) ? (string) $value : '';
	}

	/**
	 * Normalize scalar/mixed input flags (`true`, `1`, `'1'`, `'true'`, `'yes'`, `'on'`) to `bool`.
	 */
	public static function toBool(mixed $value): bool
	{
		return $value === true
			|| $value === 1
			|| (is_scalar($value) && in_array(strtolower(trim((string) $value)), ['1', 'true', 'yes', 'on'], true));
	}

	/**
	 * Sanitize a navigation URL using iterative HTML-entity decoding, control/whitespace stripping,
	 * and a strict scheme/path allowlist (`#...`, single-slash `/...`, relative paths without `:`,
	 * and `http`, `https`, `mailto`, `tel`).
	 */
	public static function sanitizeUrl(string $url): string
	{
		$trimmed = trim($url);
		if ($trimmed === '') {
			return '';
		}

		$cleanUrl = trim((string) preg_replace('/[\x00-\x1f\x7f]+/', '', $trimmed));
		if ($cleanUrl === '') {
			return '#';
		}

		$cleanNoWs = (string) preg_replace('/[\x00-\x20\x7f]+/', '', $cleanUrl);
		$inspected = self::decodeAndStripWhitespace($cleanUrl);
		if ($inspected === '' || $cleanNoWs === '') {
			return '#';
		}

		// 1. Fragment links (#anchor)
		if (str_starts_with($inspected, '#') && str_starts_with($cleanUrl, '#')) {
			return $cleanUrl;
		}

		// 2. Single-slash root-relative paths (/path) — reject protocol-relative // and /\
		if (str_starts_with($inspected, '/') && str_starts_with($cleanUrl, '/')) {
			if (
				str_starts_with($inspected, '//')
				|| str_starts_with($inspected, '/\\')
				|| str_starts_with($cleanNoWs, '//')
				|| str_starts_with($cleanNoWs, '/\\')
			) {
				return '#';
			}

			return $cleanUrl;
		}

		// 3. Explicit scheme allowlist: http, https, mailto, tel
		if (
			preg_match('#^(?:https?://[^\s/\\\\]|mailto:|tel:)#i', $inspected) === 1
			&& preg_match('#^(?:https?://[^\s/\\\\]|mailto:|tel:)#i', $cleanUrl) === 1
		) {
			if (preg_match('#^https?://#i', $cleanUrl) === 1) {
				$inspectedRest = preg_replace('#^https?://#i', '', $inspected) ?? '';
				$cleanRest = preg_replace('#^https?://#i', '', $cleanUrl) ?? '';
				$inspectedParts = preg_split('#[/?\#]#', $inspectedRest, 2);
				$cleanParts = preg_split('#[/?\#]#', $cleanRest, 2);
				$inspectedAuthority = is_array($inspectedParts) ? $inspectedParts[0] : '';
				$cleanAuthority = is_array($cleanParts) ? $cleanParts[0] : '';
				if (
					$inspectedAuthority === ''
					|| $cleanAuthority === ''
					|| str_contains($inspectedAuthority, '@')
					|| str_contains($inspectedAuthority, '\\')
					|| str_contains($cleanAuthority, '@')
					|| str_contains($cleanAuthority, '\\')
				) {
					return '#';
				}
				$host = parse_url($cleanUrl, PHP_URL_HOST);
				if (!is_string($host) || trim($host) === '') {
					return '#';
				}
			}

			return $cleanUrl;
		}

		// 4. Relative paths without any colon or protocol-relative prefix
		if (
			!str_starts_with($inspected, '//')
			&& !str_starts_with($inspected, '/\\')
			&& !str_starts_with($inspected, '\\')
			&& !str_starts_with($cleanNoWs, '//')
			&& !str_starts_with($cleanNoWs, '/\\')
			&& !str_starts_with($cleanNoWs, '\\')
			&& !str_contains($inspected, ':')
			&& !str_contains($cleanNoWs, ':')
		) {
			return $cleanUrl;
		}

		return '#';
	}

	/**
	 * Sanitize an optional query string or hash suffix (`?foo=bar#section`) appended to Page/Entry URLs.
	 */
	public static function sanitizeUrlSuffix(string $suffix): string
	{
		$trimmed = trim($suffix);
		if ($trimmed === '' || str_starts_with($trimmed, '//') || str_starts_with($trimmed, '/\\')) {
			return '';
		}

		$clean = (string) preg_replace('/[\x00-\x20\x7f]+/', '', $trimmed);
		if ($clean === '' || str_starts_with($clean, '//') || str_starts_with($clean, '/\\')) {
			return '';
		}

		$inspected = strtolower(self::decodeAndStripWhitespace($clean));
		if (
			$inspected === ''
			|| str_starts_with($inspected, '//')
			|| str_starts_with($inspected, '/\\')
			|| str_contains($inspected, 'javascript:')
			|| str_contains($inspected, 'data:')
			|| str_contains($inspected, 'vbscript:')
			|| preg_match('/^[a-z][a-z0-9+.\-]*:/i', $inspected) === 1
		) {
			return '';
		}

		if (!str_starts_with($clean, '?') && !str_starts_with($clean, '#') && !str_starts_with($clean, '/')) {
			return '#' . ltrim($clean, '#');
		}

		return $clean;
	}

	/**
	 * Iteratively decode HTML entities (including semicolon-less numeric references) and strip
	 * ASCII control/whitespace bytes `[\x00-\x20\x7f]` until fixed point.
	 */
	private static function decodeAndStripWhitespace(string $value): string
	{
		$current = (string) preg_replace('/[\x00-\x20\x7f]+/', '', $value);
		for ($i = 0; $i < 6; $i++) {
			$normalizedHexPrefix = str_replace('&#X', '&#x', $current);
			$withSemicolons = (string) preg_replace(
				['/(&#x[0-9a-fA-F]+)(?![0-9a-fA-F;])/', '/(&#[0-9]+)(?![0-9;])/'],
				'$1;',
				$normalizedHexPrefix
			);
			$decoded = html_entity_decode($withSemicolons, ENT_QUOTES | ENT_HTML5, 'UTF-8');
			$stripped = (string) preg_replace('/[\x00-\x20\x7f]+/', '', $decoded);
			if ($stripped === $current) {
				break;
			}
			$current = $stripped;
		}

		return $current;
	}

	/**
	 * Sanitize an icon value (`ReactIconValue`, JSON object, `-filled`/`:filled` variant,
	 * prefixed alias, or plain icon slug) into a clean canonical icon identifier.
	 */
	public static function sanitizeIconName(mixed $raw): string
	{
		$norm = IconManager::normalizeValue($raw);
		if ($norm['name'] !== '' && IconManager::resolveCanonicalName($norm['name']) !== '') {
			return IconManager::encodeForStorage($raw, [
				'allowCustomization' => false,
			]);
		}

		if (is_object($raw) && method_exists($raw, 'get')) {
			$raw = $raw->get('name') ?? '';
		} elseif (is_array($raw)) {
			$raw = $raw['name'] ?? '';
		}

		if (!is_scalar($raw) && !$raw instanceof \Stringable) {
			return '';
		}

		$trimmed = trim((string) $raw);
		if ($trimmed === '' || strlen($trimmed) > 2048) {
			return '';
		}

		if (str_starts_with($trimmed, '{')) {
			$decoded = json_decode($trimmed, true, 4);
			$trimmed = is_array($decoded) && isset($decoded['name']) && is_scalar($decoded['name'])
				? trim((string) $decoded['name'])
				: '';
			if ($trimmed === '') {
				return '';
			}
		}

		$clean = strtolower((string) preg_replace('/[^a-zA-Z0-9_-]/', '', $trimmed));

		return substr($clean, 0, 64);
	}

	/**
	 * Sanitize an optional panel handle (`[a-z0-9][a-z0-9_-]{0,63}`) attached to a top-level navigation node.
	 */
	public static function sanitizePanelHandle(mixed $raw): string
	{
		if (!is_scalar($raw) && !$raw instanceof \Stringable) {
			return '';
		}

		$clean = strtolower(trim((string) $raw));
		if ($clean === '' || preg_match('/^[a-z0-9][a-z0-9_-]{0,63}$/', $clean) !== 1) {
			return '';
		}

		return $clean;
	}

	/**
	 * Parse a CSS class string or array of scalar tokens into sanitized unique class names.
	 *
	 * @return list<string>
	 */
	public static function parseCssClasses(mixed $rawClasses): array
	{
		if (is_array($rawClasses)) {
			$joined = implode(' ', array_map(
				static fn(mixed $v): string => is_scalar($v) ? (string) $v : '',
				$rawClasses,
			));
		} elseif (is_scalar($rawClasses) || $rawClasses instanceof \Stringable) {
			$joined = (string) $rawClasses;
		} else {
			return [];
		}

		$trimmed = trim($joined);
		if ($trimmed === '') {
			return [];
		}

		$parts = preg_split('/\s+/', $trimmed) ?: [];
		$clean = [];
		foreach ($parts as $part) {
			$token = (string) preg_replace('/[^a-zA-Z0-9_:\/\[\]\.\-%#]/', '', $part);
			if ($token !== '' && !in_array($token, $clean, true)) {
				$clean[] = $token;
			}
		}

		return $clean;
	}

	/**
	 * Decode a ProcessWire Page title cleanly (optionally localized for `$language`),
	 * falling back to `$fallback` or `$page->name`.
	 */
	public static function decodePageTitle(Page $page, string $fallback = '', ?Page $language = null): string
	{
		$rawTitle = '';
		if ($language instanceof \ProcessWire\Language && $language->id > 0 && $page->hasHook('getLanguageValue()')) {
			$rawTitle = (string) $page->getLanguageValue($language, 'title');
		}
		if ($rawTitle === '') {
			$rawTitle = (string) $page->get('title');
		}

		$decoded = trim(html_entity_decode($rawTitle, ENT_QUOTES | ENT_HTML5, 'UTF-8'));
		if ($decoded !== '') {
			return $decoded;
		}

		return $fallback !== '' ? $fallback : (string) $page->name;
	}

	/**
	 * Single canonical regex pattern matching allowed custom HTML attribute names
	 * (`id`, `class`, `title`, `target`, `rel`, `lang`, `hreflang`, `download`, `aria-*`, and `data-*` excluding `data-hx*` / `data-x*`).
	 */
	public const string ALLOWED_ATTRIBUTE_PATTERN = '/^(?:id|class|title|target|rel|lang|hreflang|download|aria-[a-z0-9\-]+|data-(?!hx(?:-|$)|x(?:-|$))[a-z0-9_\-]+)$/i';

	/**
	 * Explicit allowlist of exact custom HTML attribute names allowed on navigation nodes.
	 *
	 * @var list<string>
	 */
	public const ALLOWED_ATTRIBUTES = [
		'class',
		'id',
		'title',
		'target',
		'rel',
		'lang',
		'hreflang',
		'download',
	];

	/**
	 * Sanitize custom HTML attributes using an allowlist (`class`, `id`, `title`, `target`, `rel`,
	 * `aria-*`, `data-*` except `data-hx-*` and `data-x-*`, `lang`, `hreflang`, `download`).
	 *
	 * @return array<string, string>
	 */
	public static function sanitizeAttributes(mixed $raw): array
	{
		if (is_string($raw) && trim($raw) !== '') {
			if (strlen($raw) > 65536) {
				return [];
			}
			$decoded = json_decode($raw, true, 8);
			$raw = is_array($decoded) ? $decoded : [];
		}
		if (!is_array($raw)) {
			return [];
		}

		$clean = [];
		foreach ($raw as $key => $val) {
			if (is_array($val) && isset($val['key'])) {
				$attrName = strtolower(trim((string) $val['key']));
				$attrVal = (string) ($val['value'] ?? '');
			} elseif (is_string($key)) {
				$attrName = strtolower(trim($key));
				$attrVal = is_scalar($val) ? (string) $val : '';
			} else {
				continue;
			}

			if (!self::isAllowedAttributeName($attrName)) {
				continue;
			}

			$clean[$attrName] = $attrVal;
		}

		return $clean;
	}

	/**
	 * Sanitize custom HTML attributes into `Entries` key/value row format (`list<array{key: string, value: string}>`).
	 *
	 * @return list<array{key: string, value: string}>
	 */
	public static function sanitizeKeyValueAttributes(mixed $raw): array
	{
		$rows = [];
		foreach (self::sanitizeAttributes($raw) as $attrName => $attrVal) {
			$rows[] = [
				'key' => $attrName,
				'value' => $attrVal,
			];
		}

		return $rows;
	}

	/**
	 * Check whether an attribute name matches the navigation custom-attribute allowlist.
	 */
	public static function isAllowedAttributeName(string $attrName): bool
	{
		if ($attrName === '') {
			return false;
		}

		if (in_array($attrName, self::ALLOWED_ATTRIBUTES, true)) {
			return true;
		}

		if (preg_match('/^aria-[a-z0-9\-]+$/', $attrName) === 1) {
			return true;
		}

		if (preg_match('/^data-[a-z0-9\-_]+$/', $attrName) === 1) {
			if (
				$attrName === 'data-hx'
				|| str_starts_with($attrName, 'data-hx-')
				|| $attrName === 'data-x'
				|| str_starts_with($attrName, 'data-x-')
			) {
				return false;
			}

			return true;
		}

		return false;
	}

	/**
	 * Built-in ProcessWire page properties accepted directly for `Page Children` sorting.
	 *
	 * @var list<string>
	 */
	public const array BUILTIN_SORT_FIELDS = ['sort', 'id', 'name', 'created', 'modified', 'published', 'random'];

	/**
	 * Sensitive or selector-control field names blocked from `Page Children` sorting.
	 *
	 * @var list<string>
	 */
	public const array FORBIDDEN_SORT_FIELDS = [
		'pass',
		'roles',
		'permissions',
		'tfa_type',
		'admin_theme',
		'language',
		'email',
		'include',
		'check_access',
		'status',
		'limit',
		'start',
	];

	/**
	 * Sanitize a user-entered `Page Children` sort field name idempotently.
	 * Strips leading sort signs (`-`, `+`), validates safe field/subfield syntax, and blocks sensitive fields.
	 */
	public static function sanitizeSortField(string $raw): string
	{
		$trimmed = trim($raw);
		if ($trimmed === '') {
			return 'sort';
		}

		$clean = ltrim($trimmed, "+-\t ");
		if ($clean === '' || preg_match('/^[a-zA-Z][a-zA-Z0-9_]{0,63}(?:\.[a-zA-Z][a-zA-Z0-9_]{0,63})?$/', $clean) !== 1) {
			return 'sort';
		}

		foreach (explode('.', $clean, 2) as $part) {
			if (in_array(strtolower($part), self::FORBIDDEN_SORT_FIELDS, true)) {
				return 'sort';
			}
		}

		return $clean;
	}

	/**
	 * Resolve a sanitized `Page Children` sort field, validating custom field existence against `$fields`.
	 */
	public static function resolveChildrenSortField(string $raw, ?Fields $fields = null): string
	{
		$clean = self::sanitizeSortField($raw);
		$lower = strtolower($clean);
		if (in_array($lower, self::BUILTIN_SORT_FIELDS, true)) {
			return $lower;
		}

		if ($fields !== null) {
			$parts = explode('.', $clean, 2);
			$fieldObj = $fields->get($parts[0]);
			if (
				!$fieldObj instanceof Field
				|| $fieldObj->type instanceof \ProcessWire\FieldtypePassword
				|| ($fieldObj->useRoles && !$fieldObj->viewable())
			) {
				return 'sort';
			}
			if (isset($parts[1])) {
				$subFieldObj = $fields->get($parts[1]);
				if (
					$subFieldObj instanceof Field
					&& (
						$subFieldObj->type instanceof \ProcessWire\FieldtypePassword
						|| ($subFieldObj->useRoles && !$subFieldObj->viewable())
					)
				) {
					return 'sort';
				}
			}
		}

		return $clean;
	}

	/**
	 * Normalize a `Page Children` sort direction to `'asc'` or `'desc'`.
	 */
	public static function sanitizeSortDirection(string $raw): string
	{
		return strtolower(trim($raw)) === 'desc' ? 'desc' : 'asc';
	}

	/**
	 * Compile a privilege-hardened ProcessWire selector for expanding direct child pages of `$parentPageId`.
	 */
	public static function compileChildrenSelector(
		int $parentPageId,
		int $limit = 10,
		string $sortField = 'sort',
		string $sortDir = 'asc',
		bool $includeHidden = false,
		?Config $config = null,
		?Fields $fields = null,
	): string {
		if ($parentPageId <= 0) {
			return '';
		}

		$adminId = max(2, (int) ($config?->adminRootPageID ?: 2));
		$trashId = max(7, (int) ($config?->trashPageID ?: 7));
		$http404Id = (int) ($config?->http404PageID ?: 27);

		$blockedIds = array_values(array_unique(array_filter(
			[2, 7, $adminId, $trashId, $http404Id > 1 ? $http404Id : 0],
			static fn (int $id): bool => $id > 1
		)));
		if (in_array($parentPageId, $blockedIds, true)) {
			return '';
		}

		$blockedBranchIds = array_values(array_unique([2, 7, $adminId, $trashId]));
		$safeSortField = self::resolveChildrenSortField($sortField, $fields);
		$safeSortDir = self::sanitizeSortDirection($sortDir);
		$sortExpr = $safeSortField === 'random'
			? 'random'
			: ($safeSortDir === 'desc' ? '-' . $safeSortField : $safeSortField);

		$safeClauses = [
			'parent_id=' . $parentPageId,
			'template!=' . implode('|', self::FORBIDDEN_TEMPLATES),
			'id!=' . implode('|', $blockedIds),
			'has_parent!=' . implode('|', $blockedBranchIds),
		];
		if ($includeHidden) {
			$safeClauses[] = 'include=hidden';
		}

		$safeClauses[] = 'sort=' . $sortExpr;
		$safeClauses[] = 'limit=' . max(1, min(100, $limit));

		return implode(', ', $safeClauses);
	}

	/**
	 * Determine whether `$e` is an internal database, filesystem, or non-domain runtime exception
	 * whose raw message must be logged and replaced with a generic message when `$config->debug === false`.
	 */
	public static function isInternalException(\Throwable $e): bool
	{
		if (
			$e instanceof \ProcessWire\WireDatabaseException
			|| $e instanceof \ProcessWire\WireFilesException
			|| $e instanceof \PDOException
		) {
			return true;
		}

		return !$e instanceof \ProcessWire\WireException;
	}
}
