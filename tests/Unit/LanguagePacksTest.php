<?php // __(file-not-translatable)

declare(strict_types=1);

use ProcessWire\React;
use ProcessWire\ProcessNavigation;
use function ProcessWire\wire;

/**
 * Parse a LanguagePorter CSV string into header + data rows.
 *
 * @return array{header: list<string>, rows: list<list<string>>}
 */
function parseNavigationLanguageCsv(string $csvContent): array
{
	$stream = fopen('php://memory', 'r+');
	if ($stream === false) {
		throw new RuntimeException('Unable to open memory stream.');
	}

	fwrite($stream, $csvContent);
	rewind($stream);

	$rawHeader = fgetcsv($stream, 0, ',', '"', '\\');
	$header = is_array($rawHeader) ? array_map('strval', array_values($rawHeader)) : [];

	$rows = [];
	while (($row = fgetcsv($stream, 0, ',', '"', '\\')) !== false) {
		if (count($row) < 5) {
			continue;
		}
		$rows[] = array_map('strval', array_values($row));
	}

	fclose($stream);

	return [
		'header' => $header,
		'rows' => $rows,
	];
}

/**
 * Extract sprintf (%s, %d, %1$s) and {placeholder} interpolation tokens.
 *
 * @return list<string>
 */
function extractNavigationTranslationTokens(string $text): array
{
	$tokens = [];
	if (preg_match_all('/%(?:\d+\$)?[sd]/', $text, $printfMatches) > 0) {
		foreach ($printfMatches[0] as $token) {
			$tokens[] = $token;
		}
	}
	if (preg_match_all('/\{[A-Za-z0-9_]+\}/', $text, $braceMatches) > 0) {
		foreach ($braceMatches[0] as $token) {
			$tokens[] = $token;
		}
	}
	sort($tokens);

	return $tokens;
}

test('ProcessNavigation::translations() returns the static UI catalog across all workspace groups', function (): void {
	$process = new ProcessNavigation();
	wire($process);

	$catalog = $process->translations();

	expect($catalog)->toBeArray()
		->and(array_keys($catalog))->toBe(['workspace', 'sidebar', 'actions', 'drawer', 'tree', 'dialogs', 'editor']);

	foreach ($catalog as $group => $entries) {
		expect($entries)->toBeArray("Expected group '{$group}' to be an associative array.")
			->and($entries)->not->toBeEmpty();

		foreach ($entries as $key => $value) {
			expect($key)->toBeString()
				->and($value)->toBeString()
				->and(trim($value))->not->toBe('');
		}
	}

	$flattened = React::flattenTranslationCatalog($catalog);

	expect($flattened)->toMatchArray([
		'workspace.title' => 'Navigation',
		'workspace.networkError' => 'Unable to reach the server. Please check your connection and try again.',
		'sidebar.menus' => 'Menus',
		'sidebar.manage' => 'Manage',
		'actions.refresh' => 'Refresh',
		'actions.import' => 'Import',
		'actions.importJson' => 'Import JSON',
		'actions.exportAll' => 'Export All',
		'actions.newMenu' => 'New Menu',
		'actions.addLink' => 'Add Link',
		'drawer.addTitle' => 'Add Item to {menu}',
		'tree.emptyDescription' => 'Click Add Item above to add your first navigation item.',
		'tree.edit' => 'Edit',
		'tree.delete' => 'Delete',
		'dialogs.deleteItemConfirm' => 'Delete Item',
		'dialogs.importConfirm' => 'Import Navigation',
	]);

	// Verify bidirectional parity between frontend t('group.key', ...) calls and ___translations()
	$tsxSource = (string) file_get_contents(dirname(__DIR__, 2) . '/resources/ts/entries/ProcessNavigation.tsx');
	preg_match_all("/\\bt\\(\\s*'([a-zA-Z0-9_.]+)'/", $tsxSource, $tsxMatches);
	$usedTsxKeys = array_values(array_unique($tsxMatches[1]));
	expect($usedTsxKeys)->not->toBeEmpty();
	foreach ($usedTsxKeys as $tsxKey) {
		expect($flattened)->toHaveKey($tsxKey);
	}
	expect(array_values(array_diff(array_keys($flattened), $usedTsxKeys)))->toBe([]);
});

test('Navigation language packs match LanguagePorter exportCsv row-for-row across all 6 locales', function (): void {
	$languages = wire('languages');
	expect($languages)->not->toBeNull();

	$defaultLang = $languages->getDefault();
	$exportedCsv = (string) $defaultLang->porter->exportCsv([
		'source' => 'site/modules/Navigation/',
		'scope' => 'all',
		'exportTo' => 'string',
	]);

	$expected = parseNavigationLanguageCsv($exportedCsv);
	expect($expected['rows'])->not->toBeEmpty();

	foreach ($expected['rows'] as $row) {
		expect($row[3])->not->toContain('/tests/');
	}

	$moduleDir = dirname(__DIR__, 2);
	$locales = ['en', 'tr', 'de', 'fr', 'es', 'ru'];

	foreach ($locales as $locale) {
		$csvPath = $moduleDir . '/languages/' . $locale . '.csv';
		expect(is_file($csvPath))->toBeTrue("Missing language pack: {$csvPath}");

		$raw = (string) file_get_contents($csvPath);
		$parsed = parseNavigationLanguageCsv($raw);

		$expectedHeader = $locale === 'en'
			? ['default', 'en', 'description', 'file', 'hash']
			: ['en', $locale, 'description', 'file', 'hash'];

		expect($parsed['header'])->toBe($expectedHeader)
			->and(count($parsed['rows']))->toBe(count($expected['rows']));

		foreach ($expected['rows'] as $index => $expectedRow) {
			$actualRow = $parsed['rows'][$index];
			[$expectedOriginal, , $expectedDesc, $expectedFile, $expectedHash] = $expectedRow;
			[$actualOriginal, $actualTranslation, $actualDesc, $actualFile, $actualHash] = $actualRow;

			expect($actualOriginal)->toBe($expectedOriginal, "Original mismatch at {$locale}.csv row #{$index}")
				->and(trim($actualTranslation))->not->toBe('', "Empty translation at {$locale}.csv row #{$index}")
				->and($actualDesc)->toBe($expectedDesc, "Description mismatch at {$locale}.csv row #{$index}")
				->and($actualFile)->toBe($expectedFile, "File mismatch at {$locale}.csv row #{$index}")
				->and($actualHash)->toBe($expectedHash, "Hash mismatch at {$locale}.csv row #{$index}");

			if ($locale === 'en') {
				expect($actualTranslation)->toBe($expectedOriginal);
			} else {
				expect(extractNavigationTranslationTokens($actualTranslation))
					->toBe(
						extractNavigationTranslationTokens($expectedOriginal),
						"Placeholder mismatch in {$locale}.csv row #{$index}: {$expectedOriginal}"
					);
			}

			if (str_contains($expectedOriginal, '%') || str_contains($actualTranslation, '%')) {
				preg_match_all('/%(?:\d+\$)?[bcdeEfFgGhHosuxX]/', $expectedOriginal, $origSpecs);
				preg_match_all('/%(?:\d+\$)?[bcdeEfFgGhHosuxX]/', $actualTranslation, $transSpecs);
				$origList = $origSpecs[0];
				$transList = $transSpecs[0];

				if ($origList !== [] || $transList !== []) {
					$hasPositional = false;
					foreach ($transList as $spec) {
						if (str_contains($spec, '$')) {
							$hasPositional = true;
							break;
						}
					}
					if (!$hasPositional) {
						expect($transList)->toBe(
							$origList,
							"Printf specifier sequence mismatch in {$locale}.csv row #{$index}: {$expectedOriginal}"
						);
					}
					$sampleArgs = [];
					foreach ($origList as $spec) {
						$sampleArgs[] = str_ends_with($spec, 'd') ? 42 : 'sample';
					}
					$formatted = vsprintf($actualTranslation, $sampleArgs);
					expect($formatted)->toBeString()->not->toBe('');
				}
			}
		}
	}
});
