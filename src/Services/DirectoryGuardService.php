<?php

declare(strict_types=1);

namespace LaravelLang\Toolkit\Services;

use LaravelLang\Exceptions\SourcePathException;
use RecursiveDirectoryIterator;
use RecursiveIteratorIterator;
use SplFileInfo;

final class DirectoryGuardService
{
    public static function checkEntry(string $path): void
    {
        clearstatcache(true, $path);

        if (is_link($path)) {
            throw SourcePathException::symbolicLink($path);
        }

        $parent = realpath(dirname($path));
        $actual = realpath($path);

        if ($parent === false || $actual === false) {
            throw SourcePathException::inspectionFailed($path);
        }

        // A Windows junction may resolve elsewhere even when is_link() is false.
        $expected = rtrim(str_replace('\\', '/', $parent), '/') . '/' . basename($path);
        $resolved = str_replace('\\', '/', $actual);

        if (PHP_OS_FAMILY === 'Windows' ? strcasecmp($expected, $resolved) !== 0 : $expected !== $resolved) {
            throw SourcePathException::symbolicLink($path);
        }
    }

    public static function checkTree(string $directory): void
    {
        self::checkEntry($directory);

        $files = new RecursiveIteratorIterator(
            new RecursiveDirectoryIterator($directory, RecursiveDirectoryIterator::SKIP_DOTS),
            RecursiveIteratorIterator::SELF_FIRST,
        );

        foreach ($files as $file) {
            if (! $file instanceof SplFileInfo || (! $file->isDir() && ! $file->isFile() && ! $file->isLink())) {
                throw SourcePathException::inspectionFailed($directory);
            }

            self::checkEntry($file->getPathname());
        }
    }
}
