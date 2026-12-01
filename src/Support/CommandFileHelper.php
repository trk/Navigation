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
		if ($filePath === '' || str_contains($filePath, "\0")) {
			return false;
		}
		$baseName = basename($filePath);
		if ($baseName === '' || $baseName === '.' || $baseName === '..') {
			return false;
		}

		$dir = dirname($filePath);
		if (is_link($dir) || is_link($filePath)) {
			return false;
		}
		if (!self::ensureDirectory($nav, $dir)) {
			return false;
		}

		$realDir = realpath($dir);
		if (!is_string($realDir)) {
			return false;
		}

		$files = $nav->wire()->files;
		$safeTarget = rtrim($realDir, DIRECTORY_SEPARATOR) . DIRECTORY_SEPARATOR . $baseName;
		if (is_link($safeTarget) || !$files->allowPath($safeTarget, $realDir)) {
			return false;
		}

		try {
			$suffix = bin2hex(random_bytes(6));
		} catch (\Throwable) {
			$suffix = uniqid('', true);
		}

		$tmpPath = rtrim($realDir, DIRECTORY_SEPARATOR) . DIRECTORY_SEPARATOR . '.' . $baseName . '.tmp.' . $suffix;
		if (!$files->allowPath($tmpPath, $realDir)) {
			return false;
		}

		if ($files->filePutContents($tmpPath, $contents, LOCK_EX) === false) {
			$files->unlink($tmpPath, $realDir);
			return false;
		}

		if (!@rename($tmpPath, $safeTarget)) {
			$files->unlink($tmpPath, $realDir);
			return false;
		}

		$files->chmod($safeTarget);

		return true;
	}
}
