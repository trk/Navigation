<?php

declare(strict_types=1);

namespace ProcessWire;

return [
	'title' => 'Navigation',
	'version' => 21,
	'summary' => 'Multi-menu, hierarchical navigation tree, and breadcrumb management service.',
	'href' => 'https://github.com/trk/Navigation',
	'author' => 'Iskender TOTOGLU @trk @ukyo',
	'singular' => true,
	'autoload' => true,
	'icon' => 'sitemap',
	'installs' => [
		'MarkupNavigation',
		'ProcessNavigation',
	],
	'requires' => [
		'PHP>=8.4',
		'ProcessWire>=3.0.271',
		'Inertia',
		'React',
		'Entries',
	],
	'permissions' => [
		'navigation' => 'Manage navigation menus and nodes',
		'navigation-admin' => 'Create, configure, import, and delete navigation schemas',
	],
	'reactCapabilities' => ['workspace', 'icons', 'commandSearch'],
	'entriesBlueprints' => ['navigation-'],
	'entriesHooks' => [
		'Entries::save',
		'Entries::saved',
		'Entries::saveMany',
		'Entries::updateMany',
		'Entries::publishDraft',
		'Entries::restoreRevision',
		'Entries::restoreRevisionFields',
		'Entries::processScheduledPublications',
		'Entries::trash',
		'Entries::restore',
		'Entries::delete',
		'Entries::deleteMany',
		'Entries::emptyTrash',
	],
	'headlessProviders' => ['navigation'],
	'aiCapabilities' => ['navigation'],
	'aiHooks' => ['collectEligibleBlueprints'],
];
