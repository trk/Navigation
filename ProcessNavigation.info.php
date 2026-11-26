<?php

declare(strict_types=1);

namespace ProcessWire;

return [
	'title' => 'Navigation',
	'version' => 11,
	'summary' => 'Admin interface for managing navigation menus, hierarchical items, and JSON import/export.',
	'href' => 'https://github.com/trk/Navigation',
	'author' => 'Iskender TOTOGLU @trk @ukyo',
	'singular' => true,
	'autoload' => false,
	'icon' => 'sitemap',
	'permission' => 'navigation',
	'page' => [
		'name' => 'navigation',
		'parent' => 'setup',
		'title' => 'Navigation',
	],
	'requires' => [
		'PHP>=8.4',
		'ProcessWire>=3.0.271',
		'Inertia',
		'Navigation',
		'Entries',
		'React',
	],
	'useNavJSON' => true,
];
