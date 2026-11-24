<?php

declare(strict_types=1);

namespace Totoglu\Navigation\Support;

use ProcessWire\Navigation;

/**
 * Shared atomic filesystem helpers for Navigation CLI commands (loaded after Navigation::instance()).
 */
final class CommandFileHelper
{
	public static function ensureDirectory(Navigation $nav, string $dir): bool
	{
		if (is_dir($dir)) {
			return true;
		}

		return $nav->wire()->files->mkdir($dir, true);
	}

	public static function atomicWriteFile(Navigation $nav, string $filePath, string $contents): bool
	{
		$dir = dirname($filePath);
		if (is_link($dir) || is_link($filePath)) {
			return false;
		}
		if (!self::ensureDirectory($nav, $dir)) {
			return false;
		}

		try {
			$suffix = bin2hex(random_bytes(6));
		} catch (\Throwable) {
			$suffix = uniqid('', true);
		}

		$tmpPath = $dir . '/.' . basename($filePath) . '.tmp.' . $suffix;
		if (@file_put_contents($tmpPath, $contents, LOCK_EX) === false) {
			@unlink($tmpPath);
			return false;
		}

		if (!@rename($tmpPath, $filePath)) {
			@unlink($tmpPath);
			return false;
		}

		return true;
	}
}
