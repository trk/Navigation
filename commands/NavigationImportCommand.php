<?php

declare(strict_types=1);

namespace Totoglu\Navigation\Commands;

use Laravel\Prompts\Prompt;
use ProcessWire\Navigation;
use ProcessWire\ProcessWire;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Input\InputArgument;
use Symfony\Component\Console\Input\InputInterface;
use Symfony\Component\Console\Input\InputOption;
use Symfony\Component\Console\Output\OutputInterface;
use Totoglu\Console\Traits\InteractWithProcessWire;
use Totoglu\Navigation\Transfer\NavigationPorter;
use function Laravel\Prompts\confirm;
use function Laravel\Prompts\info;

final class NavigationImportCommand extends Command
{
	use InteractWithProcessWire;
	protected function configure(): void
	{
		$this
			->setName('navigation:import')
			->setDescription('Import Navigation menus and node trees from a JSON file.')
			->addArgument('path', InputArgument::REQUIRED, 'Source JSON file path')
			->addOption('mode', null, InputOption::VALUE_REQUIRED, 'Import mode: upsert, replace, or skip', 'upsert')
			->addOption('dry-run', null, InputOption::VALUE_NONE, 'Validate JSON payload and preview counts without modifying the database')
			->addOption('force', 'f', InputOption::VALUE_NONE, 'Skip confirmation when running destructive --mode=replace')
			->addOption('json', null, InputOption::VALUE_NONE, 'Output result as JSON');
	}

	protected function execute(InputInterface $input, OutputInterface $output): int
	{
		Prompt::setOutput($output);

		$asJson = (bool) $input->getOption('json');
		$dryRun = (bool) $input->getOption('dry-run');
		$force = (bool) $input->getOption('force');
		$pw = ProcessWire::getCurrentInstance();
		$nav = ($pw instanceof ProcessWire && ($pw->modules->isInstalled('Navigation') || $pw->fuel->get('navigation') instanceof Navigation))
			? Navigation::instance($pw)
			: null;
		if (!$nav instanceof Navigation) {
			return $this->failCommand($output, $asJson, 'module_not_installed', 'Navigation module must be installed.');
		}
		if (!$dryRun && (bool) $pw->config->demo) {
			return $this->failCommand($output, $asJson, 'DEMO_MODE', 'Write operations are disabled in demo mode.');
		}

		$rawPath = trim((string) $input->getArgument('path'));
		if (str_contains($rawPath, "\0")) {
			return $this->failCommand($output, $asJson, 'io_error', 'Invalid source JSON file path.');
		}
		if ($rawPath !== '' && strtolower(pathinfo(basename($rawPath), PATHINFO_EXTENSION)) !== 'json') {
			return $this->failCommand($output, $asJson, 'invalid_extension', 'Import file must have a .json extension.');
		}
		if ($rawPath !== '' && is_link($rawPath)) {
			return $this->failCommand($output, $asJson, 'io_error', "Refusing to import from symlink target: {$rawPath}");
		}
		$path = $rawPath !== '' ? realpath($rawPath) : false;
		if ($path === false || !is_file($path) || !is_readable($path)) {
			return $this->failCommand($output, $asJson, 'file_not_found', "Import file not found: {$rawPath}");
		}
		if (strtolower(pathinfo(basename($path), PATHINFO_EXTENSION)) !== 'json') {
			return $this->failCommand($output, $asJson, 'invalid_extension', 'Resolved import file must have a .json extension.');
		}

		$mode = strtolower(trim((string) ($input->getOption('mode') ?: 'upsert')));
		if (!in_array($mode, ['upsert', 'replace', 'skip'], true)) {
			return $this->failCommand($output, $asJson, 'invalid_mode', "Unsupported import mode '{$mode}'. Use 'upsert', 'replace', or 'skip'.");
		}

		if ($mode === 'replace' && !$dryRun) {
			if (!$force && ($asJson || !$input->isInteractive())) {
				return $this->failCommand(
					$output,
					$asJson,
					'CONFIRMATION_REQUIRED',
					'Use --force when running navigation:import --mode=replace non-interactively or with --json.'
				);
			}
			if ($this->canPrompt($input, $asJson, $force) && !confirm('Replace mode deletes existing nodes in imported menus before importing. Continue?', default: false)) {
				return Command::SUCCESS;
			}
		}

		$size = @filesize($path);
		if (is_int($size) && $size > NavigationPorter::MAX_IMPORT_BYTES) {
			return $this->failCommand($output, $asJson, 'import_failed', 'Import JSON file exceeds the 10 MB maximum size limit.');
		}

		$rawJson = @file_get_contents($path, false, null, 0, NavigationPorter::MAX_IMPORT_BYTES + 1);
		if ($rawJson === false) {
			return $this->failCommand($output, $asJson, 'import_failed', "Failed to read JSON file: {$path}");
		}
		if (strlen($rawJson) > NavigationPorter::MAX_IMPORT_BYTES) {
			return $this->failCommand($output, $asJson, 'import_failed', 'Import JSON file exceeds the 10 MB maximum size limit.');
		}
		try {
			$stats = $nav->import($rawJson, $mode, $dryRun);
		} catch (\Throwable $e) {
			return $this->failCommand($output, $asJson, 'import_failed', $e->getMessage());
		}

		if ($asJson) {
			return $this->outputJsonSuccess($output, array_merge($stats, [
				'dryRun' => $dryRun,
			]));
		}

		info($dryRun
			? sprintf(
				'[Dry Run] Would import %d menu(s) and %d navigation node(s) (%d skipped) using mode "%s".',
				$stats['menus'],
				$stats['nodes'],
				$stats['skipped'],
				$mode
			)
			: sprintf(
				'Imported %d menu(s) and %d navigation node(s) (%d skipped) using mode "%s".',
				$stats['menus'],
				$stats['nodes'],
				$stats['skipped'],
				$mode
			));

		return Command::SUCCESS;
	}
}
