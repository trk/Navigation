<?php

declare(strict_types=1);

namespace ProcessWire;

return [
	'title' => 'Navigation Renderer',
	'version' => 13,
	'summary' => 'Accessible HTML and Schema.org JSON-LD renderer for navigation menus and breadcrumbs.',
	'href' => 'https://github.com/trk/Navigation',
	'author' => 'Iskender TOTOGLU @trk @ukyo',
	'singular' => true,
	'autoload' => false,
	'icon' => 'code',
	'requires' => [
		'PHP>=8.4',
		'ProcessWire>=3.0.271',
		'Navigation',
	],
];
