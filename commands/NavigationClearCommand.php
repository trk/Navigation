<?php

declare(strict_types=1);

namespace Totoglu\Navigation\Commands;

use ProcessWire\Navigation;
use ProcessWire\ProcessWire;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Input\InputInterface;
use Symfony\Component\Console\Input\InputOption;
use Symfony\Component\Console\Output\OutputInterface;
use Totoglu\Console\Traits\InteractWithProcessWire;
use Totoglu\Navigation\Entity\MenuDefinition;
use function Laravel\Prompts\info;

final class NavigationClearCommand extends Command
{
	use InteractWithProcessWire;
	protected function configure(): void
	{
		$this
			->setName('navigation:clear')
			->setDescription('Clear Navigation resolved tree and menu registry caches.')
			->addOption('menu', 'm', InputOption::VALUE_REQUIRED, 'Clear cache only for a specific menu handle')
			->addOption('json', null, InputOption::VALUE_NONE, 'Output result as JSON');
	}

	protected function execute(InputInterface $input, OutputInterface $output): int
	{
		\Laravel\Prompts\Prompt::setOutput($output);

		$asJson = (bool) $input->getOption('json');
		$pw = ProcessWire::getCurrentInstance();
		$nav = ($pw instanceof ProcessWire && ($pw->modules->isInstalled('Navigation') || $pw->wire('navigation') instanceof Navigation))
			? Navigation::instance($pw)
			: null;
		if (!$nav instanceof Navigation) {
			return $this->failCommand($output, $asJson, 'module_not_installed', 'Navigation module must be installed.');
		}

		$menuOpt = $input->getOption('menu');
		$menuHandle = null;
		if (is_string($menuOpt) && trim($menuOpt) !== '') {
			$normalizedMenu = MenuDefinition::normalizeHandle($menuOpt);
			if ($normalizedMenu === '') {
				return $this->failCommand($output, $asJson, 'invalid_handle', "Invalid menu handle '{$menuOpt}'.");
			}
			$menuHandle = $normalizedMenu;
		}

		$nav->clearCache($menuHandle);

		if ($asJson) {
			return $this->outputJsonSuccess($output, [
				'cleared' => $menuHandle ?? 'all',
			]);
		}

		if ($menuHandle !== null) {
			info("Cleared Navigation cache for menu '{$menuHandle}'.");
		} else {
			info('Cleared all Navigation tree and menu caches.');
		}

		return Command::SUCCESS;
	}
}
