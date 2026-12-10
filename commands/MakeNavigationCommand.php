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
use Totoglu\Navigation\Entity\MenuDefinition;
use Totoglu\Navigation\Security\NavigationSelectorGuard;
use Totoglu\Navigation\Support\CommandFileHelper;
use function Laravel\Prompts\info;

final class MakeNavigationCommand extends Command
{
	use InteractWithProcessWire;
	protected function configure(): void
	{
		$this
			->setName('make:navigation')
			->setDescription('Scaffold a new Navigation menu definition in site/navigation/{handle}.yaml (or database).')
			->addArgument('handle', InputArgument::REQUIRED, 'Menu handle (e.g. main, footer, mobile)')
			->addOption('title', 't', InputOption::VALUE_REQUIRED, 'Human-readable menu title')
			->addOption('max-depth', 'd', InputOption::VALUE_REQUIRED, 'Maximum nesting depth (1..10)', '3')
			->addOption('icon', 'i', InputOption::VALUE_REQUIRED, 'Menu icon identifier', 'menu-2')
			->addOption('db', null, InputOption::VALUE_NONE, 'Create the menu in the database instead of writing a YAML file')
			->addOption('dry-run', null, InputOption::VALUE_NONE, 'Preview scaffold output without writing files or database records')
			->addOption('force', 'f', InputOption::VALUE_NONE, 'Overwrite existing YAML file or database menu if present')
			->addOption('json', null, InputOption::VALUE_NONE, 'Output result as JSON');
	}

	protected function execute(InputInterface $input, OutputInterface $output): int
	{
		Prompt::setOutput($output);

		$asJson = (bool) $input->getOption('json');
		$dryRun = (bool) $input->getOption('dry-run');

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

		$rawHandle = (string) $input->getArgument('handle');
		$handle = MenuDefinition::normalizeHandle($rawHandle);
		if ($handle === '') {
			return $this->failCommand($output, $asJson, 'invalid_handle', "Invalid menu handle '{$rawHandle}'.");
		}

		$titleOpt = $input->getOption('title');
		$title = is_string($titleOpt) && trim($titleOpt) !== ''
			? trim($titleOpt)
			: ucwords(str_replace(['-', '_'], ' ', $handle));
		$rawDepthOpt = $input->getOption('max-depth');
		$parsedDepth = is_scalar($rawDepthOpt) && trim((string) $rawDepthOpt) !== ''
			? (int) $rawDepthOpt
			: 3;
		$maxDepth = max(1, min(10, $parsedDepth));
		$icon = NavigationSelectorGuard::sanitizeIconName($input->getOption('icon')) ?: 'menu-2';
		$asDb = (bool) $input->getOption('db');
		$force = (bool) $input->getOption('force');
		if ($asDb) {
			if ($nav->menu($handle) !== null && !$force) {
				return $this->failCommand($output, $asJson, 'menu_exists', "Menu '{$handle}' already exists. Use --force to overwrite.");
			}
			if ($dryRun) {
				if ($asJson) {
					return $this->outputJsonSuccess($output, [
						'handle' => $handle,
						'title' => $title,
						'source' => 'db',
						'dryRun' => true,
					]);
				}
				info("[Dry Run] Would create database navigation menu '{$handle}'.");
				return Command::SUCCESS;
			}
			try {
				$item = $nav->saveMenu([
					'handle' => $handle,
					'title' => $title,
					'icon' => $icon,
					'maxDepth' => $maxDepth,
				]);
			} catch (\Throwable $e) {
				return $this->failCommand($output, $asJson, 'save_failed', $e->getMessage());
			}

			if ($asJson) {
				return $this->outputJsonSuccess($output, [
					'handle' => $handle,
					'title' => $title,
					'source' => 'db',
					'id' => $item->id,
				]);
			}

			info("Created database navigation menu '{$handle}' ({$item->id}).");
			return Command::SUCCESS;
		}

		$sitePath = rtrim((string) $nav->wire()->config->paths->site, '/');
		$navDir = $sitePath . '/navigation';
		if (is_link($navDir)) {
			return $this->failCommand($output, $asJson, 'io_error', "Refusing to write inside symlinked directory: {$navDir}");
		}
		$filePath = "{$navDir}/{$handle}.yaml";
		if (is_link($filePath)) {
			return $this->failCommand($output, $asJson, 'io_error', "Refusing to overwrite symlink target: {$filePath}");
		}
		if (is_file($filePath) && !$force) {
			return $this->failCommand($output, $asJson, 'file_exists', "Menu YAML file already exists at '{$filePath}'. Use --force to overwrite.");
		}
		if (!$dryRun && !CommandFileHelper::ensureDirectory($nav, $navDir)) {
			return $this->failCommand($output, $asJson, 'io_error', "Cannot create directory: {$navDir}");
		}

		$encodedTitle = (string) json_encode($title, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE);
		$encodedDescription = (string) json_encode("Navigation menu for {$title}", JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE);
		$safeIcon = preg_replace('/[^a-zA-Z0-9_-]/', '', $icon) ?: 'menu-2';

		$yaml = implode("\n", [
			"title: {$encodedTitle}",
			"description: {$encodedDescription}",
			"icon: {$safeIcon}",
			"maxDepth: {$maxDepth}",
			"cacheTtl: 3600",
			"includeHiddenPages: false",
			"permission: navigation",
			"fields:",
			"  subtitle:",
			"    type: text",
			"    label: \"Menu Subtitle / Badge\"",
			"    icon: typography",
			"    useLanguages: true",
			"    inheritLanguage: true",
			"    columnWidth: 50",
			"  badge_text:",
			"    type: text",
			"    label: \"Promo Badge\"",
			"    icon: tag",
			"    useLanguages: true",
			"    inheritLanguage: true",
			"    columnWidth: 50",
			"",
		]);

		if ($dryRun) {
			if ($asJson) {
				return $this->outputJsonSuccess($output, [
					'handle' => $handle,
					'title' => $title,
					'source' => 'yaml',
					'path' => $filePath,
					'dryRun' => true,
				]);
			}
			info("[Dry Run] Would scaffold navigation menu YAML at: {$filePath}");
			return Command::SUCCESS;
		}

		if (!CommandFileHelper::atomicWriteFile($nav, $filePath, $yaml)) {
			return $this->failCommand($output, $asJson, 'io_error', "Failed to write YAML file: {$filePath}");
		}

		$nav->clearCache($handle);

		if ($asJson) {
			return $this->outputJsonSuccess($output, [
				'handle' => $handle,
				'title' => $title,
				'source' => 'yaml',
				'path' => $filePath,
			]);
		}

		info("Scaffolded navigation menu YAML at: {$filePath}");
		return Command::SUCCESS;
	}
}
