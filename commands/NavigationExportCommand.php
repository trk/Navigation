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
use Totoglu\Navigation\Support\CommandFileHelper;
use function Laravel\Prompts\info;

final class NavigationExportCommand extends Command
{
	use InteractWithProcessWire;
	protected function configure(): void
	{
		$this
			->setName('navigation:export')
			->setDescription('Export Navigation menus and hierarchical node trees to JSON.')
			->addArgument('path', InputArgument::OPTIONAL, 'Target output file path (.json)')
			->addOption('menu', 'm', InputOption::VALUE_REQUIRED, 'Export only a specific menu handle')
			->addOption('stdout', null, InputOption::VALUE_NONE, 'Write JSON payload directly to stdout')
			->addOption('json', null, InputOption::VALUE_NONE, 'Output result as JSON');
	}

	protected function execute(InputInterface $input, OutputInterface $output): int
	{
		Prompt::setOutput($output);

		$asJson = (bool) $input->getOption('json');
		$pw = ProcessWire::getCurrentInstance();
		$nav = ($pw instanceof ProcessWire && ($pw->modules->isInstalled('Navigation') || $pw->fuel->get('navigation') instanceof Navigation))
			? Navigation::instance($pw)
			: null;
		if (!$nav instanceof Navigation) {
			return $this->failCommand($output, $asJson, 'module_not_installed', 'Navigation module must be installed.');
		}
		if ((bool) $pw->config->demo) {
			return $this->failCommand($output, $asJson, 'DEMO_MODE', 'Export operations are disabled in demo mode.');
		}

		$menuOpt = $input->getOption('menu');
		$menuHandle = null;
		if (is_string($menuOpt) && trim($menuOpt) !== '') {
			$normalizedMenu = MenuDefinition::normalizeHandle($menuOpt);
			if ($normalizedMenu === '') {
				return $this->failCommand($output, $asJson, 'invalid_handle', "Invalid menu handle '{$menuOpt}'.");
			}
			if ($nav->menu($normalizedMenu) === null) {
				return $this->failCommand($output, $asJson, 'menu_not_found', "Navigation menu '{$normalizedMenu}' was not found.");
			}
			$menuHandle = $normalizedMenu;
		}

		try {
			if ((bool) $input->getOption('stdout')) {
				if ($asJson) {
					return $this->outputJsonSuccess($output, [
						'menu' => $menuHandle ?? 'all',
						'bundle' => $nav->export($menuHandle),
					]);
				}
				$output->writeln($nav->exportJson($menuHandle));
				return Command::SUCCESS;
			}

			$json = $nav->exportJson($menuHandle);
		} catch (\Throwable $e) {
			return $this->failCommand($output, $asJson, 'export_failed', $e->getMessage());
		}

		$pathArg = $input->getArgument('path');
		$path = is_string($pathArg) ? trim($pathArg) : '';
		if (str_contains($path, "\0")) {
			return $this->failCommand($output, $asJson, 'io_error', 'Invalid target export file path.');
		}

		if ($path === '') {
			$exportsDir = rtrim((string) $nav->wire()->config->paths->assets, '/') . '/backups/navigation';
			$stamp = gmdate('Ymd-His');
			$suffix = $menuHandle ?? 'all';
			$path = "{$exportsDir}/navigation-{$suffix}-{$stamp}.json";
		}

		$fileName = basename($path);
		if ($fileName === '' || strtolower(pathinfo($fileName, PATHINFO_EXTENSION)) !== 'json') {
			return $this->failCommand($output, $asJson, 'invalid_extension', 'Target export file must have a .json extension.');
		}

		$dir = dirname($path);
		if (is_link($dir)) {
			return $this->failCommand($output, $asJson, 'io_error', "Refusing to write inside symlinked directory: {$dir}");
		}
		if (!CommandFileHelper::ensureDirectory($nav, $dir)) {
			return $this->failCommand($output, $asJson, 'io_error', "Cannot create export directory: {$dir}");
		}

		$realDir = realpath($dir);
		if ($realDir === false) {
			return $this->failCommand($output, $asJson, 'io_error', "Cannot resolve export directory: {$dir}");
		}
		$safePath = $realDir . '/' . $fileName;
		if (is_link($safePath)) {
			return $this->failCommand($output, $asJson, 'io_error', "Refusing to overwrite symlink target: {$safePath}");
		}

		if (!CommandFileHelper::atomicWriteFile($nav, $safePath, $json)) {
			return $this->failCommand($output, $asJson, 'io_error', "Failed to write JSON export file: {$safePath}");
		}

		if ($asJson) {
			return $this->outputJsonSuccess($output, [
				'path' => $safePath,
				'menu' => $menuHandle ?? 'all',
			]);
		}

		info("Exported Navigation JSON bundle to: {$safePath}");
		return Command::SUCCESS;
	}
}
