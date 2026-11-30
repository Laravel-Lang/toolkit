<?php

declare(strict_types=1);

namespace LaravelLang\Toolkit\Commands;

use Illuminate\Filesystem\Filesystem;
use Illuminate\Http\Client\Factory;
use LaravelLang\Exceptions\DownloadArchiveException;
use LaravelLang\Exceptions\SourceDownloadException;
use LaravelLang\Exceptions\SourcePathException;
use LaravelLang\Exceptions\SourcePublicationException;
use LaravelLang\Exceptions\TranslationDirectoryNotFoundException;
use LaravelLang\Exceptions\TranslationFileException;
use LaravelLang\Toolkit\Services\DirectoryGuardService;
use LaravelLang\Toolkit\Services\TranslationFilesService;
use LaravelLang\Toolkit\Services\TranslationKeysService;
use RuntimeException;
use Symfony\Component\Console\Attribute\AsCommand;
use Symfony\Component\Console\Attribute\Option;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Formatter\OutputFormatter;
use Symfony\Component\Console\Output\OutputInterface;
use Throwable;
use ZipArchive;

#[AsCommand(name: 'download')]
final class DownloadCommand
{
    private const int MaxDownloadBytes  = 64  * 1024 * 1024;
    private const int MaxExpandedBytes  = 256 * 1024 * 1024;
    private const int MaxEntryBytes     = 16  * 1024 * 1024;
    private const int MaxEntries        = 25000;
    private const string StateDirectory = '.laravel-lang-download';

    public function __construct(
        protected Filesystem $filesystem = new Filesystem,
        protected Factory $http = new Factory,
        protected TranslationKeysService $keys = new TranslationKeysService,
        protected TranslationFilesService $translations = new TranslationFilesService,
    ) {}

    /** @param string[] $paths */
    public function __invoke(
        OutputInterface $output,
        #[Option('Source URL')]
        ?string $url = null,
        #[Option('Final destination directory for the source files')]
        ?string $directory = null,
        #[Option('Translation directories within the repository (repeatable)')]
        array $paths = [],
        #[Option('Copy translations without discovering keys')]
        bool $onlyCopy = false,
        #[Option('Expected SHA-256 of the archive, required to copy PHP files')]
        ?string $sha256 = null,
    ): int {
        if ($url === null || trim($url) === '') {
            $output->writeln('<error>URL option cannot be empty!</error>');

            return Command::FAILURE;
        }

        if ($directory === null || trim($directory) === '') {
            $output->writeln('<error>Directory option cannot be empty!</error>');

            return Command::FAILURE;
        }

        $lock      = null;
        $workspace = null;
        $staged    = null;

        try {
            if (
                ! filter_var($url, FILTER_VALIDATE_URL)
                || ! is_string($scheme = parse_url($url, PHP_URL_SCHEME))
                || ! in_array(strtolower($scheme), ['http', 'https'], true)
            ) {
                throw SourceDownloadException::invalidUrl();
            }

            if (! class_exists(ZipArchive::class)) {
                throw DownloadArchiveException::zipExtensionRequired();
            }

            if ($sha256 !== null && ! preg_match('/\A[0-9a-f]{64}\z/i', $sha256)) {
                throw SourceDownloadException::invalidChecksum();
            }

            $paths  = array_map($this->relativePath(...), $paths);
            $target = $this->targetPath($directory);
            $this->filesystem->ensureDirectoryExists(dirname($target));
            $state = $this->directoryPath(dirname($target), self::StateDirectory . '/' . basename($target));
            $this->filesystem->ensureDirectoryExists($state, 0o700);
            DirectoryGuardService::checkEntry($state);
            $lock = $this->lock($state . '/lock', $target);

            $this->recover($state, $target);

            $workspace = $state . '/work';
            $archive   = $workspace . '/repository.zip';
            $unpacked  = $workspace . '/repository';
            $staged    = $state . '/result';

            $this->filesystem->ensureDirectoryExists($unpacked);

            $output->writeln('Downloading repository...');
            $this->download($url, $archive);

            if ($sha256 !== null && (! is_string($actual = hash_file('sha256', $archive)) || ! hash_equals(strtolower($sha256), $actual))) {
                throw SourceDownloadException::checksumMismatch();
            }
            $repository = $this->unpack($archive, $unpacked);

            if ($this->filesystem->isDirectory($target)) {
                DirectoryGuardService::checkTree($target);

                if (! $this->filesystem->copyDirectory($target, $staged)) {
                    throw SourcePublicationException::preparationFailed();
                }
            } else {
                $this->filesystem->ensureDirectoryExists($staged);
            }

            if (! $onlyCopy && ($values = $this->keys->find($repository))) {
                $this->translations->store($staged . '/' . basename(dirname($target)) . '.json', $values);
            }

            foreach ($paths as $copy) {
                $selected = $this->directoryPath($repository, $copy);

                if (! $this->filesystem->isDirectory($selected)) {
                    throw TranslationDirectoryNotFoundException::forRequestedPath($copy);
                }

                foreach ($this->filesystem->allFiles($selected, true) as $file) {
                    if (! in_array(strtolower($file->getExtension()), ['php', 'json'], true)) {
                        continue;
                    }

                    $destination = $staged . '/' . $file->getFilename();

                    if (strtolower($file->getExtension()) === 'php') {
                        if ($sha256 === null) {
                            throw SourceDownloadException::phpChecksumRequired();
                        }

                        if (! $this->filesystem->copy($file->getPathname(), $destination)) {
                            throw TranslationFileException::unableToCopy($file->getPathname());
                        }

                        continue;
                    }

                    $existing = $this->filesystem->exists($destination) ? $this->translations->load($destination) : [];
                    $incoming = $this->translations->load($file->getPathname());

                    $this->translations->store($destination, array_replace_recursive($existing, $incoming));
                }
            }

            $this->publish($staged, $target, $state . '/previous');

            $output->writeln('<info>Source files updated: ' . OutputFormatter::escape($target) . '</info>');
        } catch (Throwable $exception) {
            $output->writeln('<error>' . OutputFormatter::escape($exception->getMessage()) . '</error>');

            return Command::FAILURE;
        } finally {
            if ($lock !== null) {
                try {
                    foreach ([$workspace, $staged] as $path) {
                        if ($path !== null && $this->filesystem->isDirectory($path)) {
                            if (! $this->filesystem->deleteDirectory($path)) {
                                $output->writeln('<comment>Unable to clean download workspace ' . OutputFormatter::escape($path) . '.</comment>');
                            }
                        }
                    }
                } finally {
                    fclose($lock);
                }
            }
        }

        return Command::SUCCESS;
    }

    protected function download(string $url, string $archive): void
    {
        $deadline = hrtime(true) + 120_000_000_000;
        $response = $this->http->connectTimeout(15)->timeout(120)->withOptions([
            'allow_redirects' => ['protocols' => ['http', 'https']],
            'stream'          => true,
            'decode_content'  => false,
            'read_timeout'    => 15,
        ])->get($url);
        $body = $response->toPsrResponse()->getBody();

        try {
            if ($exception = $response->toException()) {
                throw SourceDownloadException::requestFailed($exception);
            }

            $length = $response->header('Content-Length');

            if ((is_numeric($length) && (float) $length > self::MaxDownloadBytes)
                || ($body->getSize() ?? 0) > self::MaxDownloadBytes) {
                throw SourceDownloadException::sizeLimitExceeded(self::MaxDownloadBytes);
            }

            if (($file = @fopen($archive, 'xb')) === false) {
                throw new RuntimeException('Unable to open the archive file for writing.');
            }

            try {
                $remaining = self::MaxDownloadBytes;

                while (true) {
                    if (hrtime(true) > $deadline) {
                        throw new RuntimeException('The archive download timed out.');
                    }

                    $chunk = $body->read(min(65536, $remaining + 1));
                    $size  = strlen($chunk);

                    if ($chunk === '') {
                        if (! $body->eof()) {
                            throw new RuntimeException('The archive download stopped before the end of the response.');
                        }

                        break;
                    }

                    if ($size > $remaining) {
                        throw SourceDownloadException::sizeLimitExceeded(self::MaxDownloadBytes);
                    }

                    if (fwrite($file, $chunk) !== $size) {
                        throw new RuntimeException('Unable to write the complete downloaded archive.');
                    }

                    $remaining -= $size;
                }
            } finally {
                fclose($file);
            }
        } finally {
            $body->close();
        }
    }

    protected function targetPath(string $directory): string
    {
        $directory = str_replace('\\', '/', $directory);

        if (preg_match('~^[A-Za-z]:/~', $directory)) {
            $root      = substr($directory, 0, 3);
            $directory = substr($directory, 3);
        } elseif (str_starts_with($directory, '/')) {
            $root      = '/';
            $directory = ltrim($directory, '/');
        } else {
            if (($root = getcwd()) === false) {
                throw SourcePathException::workingDirectoryUnavailable();
            }

            $directory = preg_replace('~^(?:\./)+~', '', $directory)
                ?? throw SourcePathException::destinationNormalizationFailed();
        }

        $relative = $this->relativePath($directory);

        if (in_array(self::StateDirectory, explode('/', strtolower($relative)), true)) {
            throw SourcePathException::unsafeRelativePath($relative);
        }

        return $this->directoryPath($root, $relative);
    }

    protected function relativePath(string $value): string
    {
        $value = str_replace('\\', '/', $value);

        if (preg_match('/[\x00-\x1f<>:"|?*]/', $value)) {
            throw SourcePathException::unsafeRelativePath($value);
        }

        foreach (explode('/', rtrim($value, '/')) as $segment) {
            if (
                in_array($segment, ['', '.', '..'], true)
                || preg_match('/[. ]$/', $segment)
                || preg_match('/^(CON|PRN|AUX|NUL|COM[1-9]|LPT[1-9])(?:\.|$)/i', $segment)
            ) {
                throw SourcePathException::unsafeRelativePath($value);
            }
        }

        return rtrim($value, '/');
    }

    protected function directoryPath(string $root, string $relative): string
    {
        $path = rtrim(str_replace('\\', '/', realpath($root) ?: $root), '/');

        foreach (explode('/', $relative) as $segment) {
            $path .= '/' . $segment;

            if (is_link($path) || ($this->filesystem->exists($path) && ! $this->filesystem->isDirectory($path))) {
                throw SourcePathException::unexpectedDirectory($path);
            }

            if (($actual = realpath($path)) !== false) {
                $resolved = str_replace('\\', '/', $actual);

                if (PHP_OS_FAMILY === 'Windows' ? strcasecmp($resolved, $path) !== 0 : $resolved !== $path) {
                    throw SourcePathException::outsideProjectRoot($path);
                }
            }
        }

        return $path;
    }

    protected function unpack(string $archive, string $destination): string
    {
        $zip = new ZipArchive;

        if ($zip->open($archive, ZipArchive::RDONLY) !== true) {
            throw DownloadArchiveException::unreadable();
        }

        try {
            if ($zip->numFiles === 0) {
                throw DownloadArchiveException::emptyArchive();
            }

            if ($zip->numFiles > self::MaxEntries) {
                throw DownloadArchiveException::limitsExceeded();
            }

            $remaining = self::MaxExpandedBytes;
            $entries   = [];

            for ($index = 0; $index < $zip->numFiles; $index++) {
                $entry = $zip->statIndex($index);

                if ($entry === false || str_contains($name = $entry['name'], '\\')) {
                    throw DownloadArchiveException::invalidEntryPath();
                }

                $path      = $this->relativePath($name);
                $directory = str_ends_with($name, '/');
                $size      = $entry['size'];

                if ($size < 0 || $size > self::MaxEntryBytes || $size > $remaining || ($directory && $size !== 0)) {
                    throw DownloadArchiveException::limitsExceeded();
                }

                if ($zip->getExternalAttributesIndex($index, $system, $attributes)) {
                    if (! is_int($attributes)) {
                        throw DownloadArchiveException::entryAttributesUnavailable($name);
                    }

                    if (($attributes >> 16 & 0o170000) === 0o120000) {
                        throw DownloadArchiveException::symbolicLink($name);
                    }
                }

                $entries[] = [$path, $directory, $size, $entry['crc']];
                $remaining -= $size;
            }

            foreach ($entries as $index => [$path, $directory, $size, $crc]) {
                $path = $destination . '/' . $path;

                if ($directory) {
                    if (! $this->filesystem->isDirectory($path) && ! @mkdir($path, 0o755, true)) {
                        throw DownloadArchiveException::extractionFailed();
                    }

                    continue;
                }

                $parent = dirname($path);

                if (! $this->filesystem->isDirectory($parent) && ! @mkdir($parent, 0o755, true)) {
                    throw DownloadArchiveException::extractionFailed();
                }

                $contents = $zip->getFromIndex($index, $size + 1);

                if (
                    $contents === false
                    || strlen($contents) !== $size
                    || crc32($contents)  !== $crc
                    || ($output = @fopen($path, 'xb')) === false
                ) {
                    throw DownloadArchiveException::extractionFailed();
                }

                try {
                    if (fwrite($output, $contents) !== $size) {
                        throw DownloadArchiveException::extractionFailed();
                    }
                } finally {
                    fclose($output);
                }
            }
        } finally {
            $zip->close();
        }

        $directories = $this->filesystem->directories($destination);

        return count($directories) === 1 && $this->filesystem->files($destination, true) === []
            ? $directories[0]
            : $destination;
    }

    /** @return resource */
    protected function lock(string $path, string $target)
    {
        if (is_link($path) || (file_exists($path) && ! is_file($path)) || ($handle = @fopen($path, 'c+b')) === false) {
            throw SourcePublicationException::lockUnavailable($target);
        }

        if (! flock($handle, LOCK_EX | LOCK_NB)) {
            fclose($handle);

            throw SourcePublicationException::lockUnavailable($target);
        }

        return $handle;
    }

    protected function recover(string $state, string $target): void
    {
        $backup = $state . '/previous';

        foreach ([$backup, $state . '/result', $state . '/work'] as $path) {
            if (is_link($path) || ($this->filesystem->exists($path) && ! $this->filesystem->isDirectory($path))) {
                throw SourcePathException::unexpectedDirectory($path);
            }

            if (! $this->filesystem->isDirectory($path)) {
                continue;
            }

            DirectoryGuardService::checkTree($path);

            if ($path === $backup && ! $this->filesystem->exists($target)) {
                $this->restore($backup, $target, SourcePublicationException::publicationFailed());

                continue;
            }

            if (! $this->filesystem->deleteDirectory($path)) {
                throw SourcePublicationException::cleanupFailed($path);
            }
        }
    }

    protected function publish(string $staged, string $target, string $backup): void
    {
        $hadTarget = $this->filesystem->isDirectory($target);

        if ($hadTarget) {
            try {
                if (! $this->filesystem->moveDirectory($target, $backup)) {
                    throw SourcePublicationException::backupFailed();
                }
            } catch (Throwable $exception) {
                throw SourcePublicationException::fromBackupFailure($exception);
            }
        }

        try {
            if (! $this->filesystem->moveDirectory($staged, $target)) {
                throw SourcePublicationException::publicationFailed();
            }
        } catch (Throwable $exception) {
            if ($hadTarget) {
                $this->restore($backup, $target, $exception);
            }

            throw SourcePublicationException::publicationFailedAfterRollback($exception);
        }

        if ($hadTarget && ! $this->filesystem->deleteDirectory($backup)) {
            throw SourcePublicationException::cleanupFailed($backup);
        }
    }

    protected function restore(string $backup, string $target, Throwable $cause): void
    {
        try {
            if (! $this->filesystem->moveDirectory($backup, $target)) {
                throw SourcePublicationException::backupRestoreFailed($cause);
            }
        } catch (Throwable $exception) {
            throw SourcePublicationException::restoreFailed($target, $backup, $exception);
        }
    }
}
