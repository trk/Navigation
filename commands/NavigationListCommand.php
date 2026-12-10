<?php

declare(strict_types=1);

namespace Totoglu\Navigation\Commands;

use Laravel\Prompts\Prompt;
use ProcessWire\Navigation;
use ProcessWire\ProcessWire;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Input\InputInterface;
use Symfony\Component\Console\Input\InputOption;
use Symfony\Component\Console\Output\OutputInterface;
use Totoglu\Console\Traits\InteractWithProcessWire;
use function Laravel\Prompts\info;
use function Laravel\Prompts\table;

final class NavigationListCommand extends Command
{
	use InteractWithProcessWire;
	protected function configure(): void
	{
		$this
			->setName('navigation:list')
			->setDescription('List all registered Navigation menus, sources, max depth, and node counts.')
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

		$menus = $nav->menus();
		$counts = $nav->countNodesByMenus($menus, true);
		$rows = [];
		$jsonMenus = [];

		foreach ($menus as $menu) {
			$nodeCount = $counts[$menu->handle] ?? 0;

			$rows[] = [
				$menu->handle,
				$menu->title,
				$menu->source,
				(string) $menu->maxDepth,
				(string) $menu->cacheTtl . 's',
				(string) $nodeCount,
			];

			$jsonMenus[] = array_merge($menu->toArray(), [
				'nodeCount' => $nodeCount,
			]);
		}

		if ($asJson) {
			return $this->outputJsonSuccess($output, [
				'menus' => $jsonMenus,
				'total' => count($jsonMenus),
			]);
		}

		if ($rows === []) {
			info('No navigation menus are currently registered.');
			return Command::SUCCESS;
		}

		table(
			['Handle', 'Title', 'Source', 'Max Depth', 'Cache TTL', 'Nodes'],
			$rows
		);

		return Command::SUCCESS;
	}
}
