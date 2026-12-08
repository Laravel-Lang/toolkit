<?php

declare(strict_types=1);

namespace LaravelLang\Toolkit\Commands;

use Illuminate\Filesystem\Filesystem as BaseFilesystem;
use Illuminate\Support\Collection;
use LaravelLang\Exceptions\InvalidTranslationFileContentException;
use LaravelLang\Filesystem\Filesystem;
use LaravelLang\Filesystem\Processors\JsonProcessor;
use LaravelLang\Filesystem\Processors\PhpProcessor;
use LaravelLang\LocaleList\Locale;
use RuntimeException;
use Symfony\Component\Console\Attribute\Argument;
use Symfony\Component\Console\Attribute\AsCommand;
use Symfony\Component\Console\Attribute\Option;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Formatter\OutputFormatter;
use Symfony\Component\Console\Output\ConsoleOutputInterface;
use Symfony\Component\Console\Output\OutputInterface;
use Throwable;

use function array_replace;
use function array_values;
use function is_int;
use function is_string;
use function json_encode;
use function ksort;
use function rtrim;

#[AsCommand(
    name       : 'migrate-locales',
    description: 'Convert a legacy Laravel-Lang project to Mona locale files',
    help       : <<<'HELP'
        Reads source/ and locales/ from one legacy project and keeps files in source/.
        Writes default.json, inline.json, and _settings.json into locale subdirectories of the target.
        When a phrase already exists in the target dictionary, the migrated translation takes precedence.
        Stops before writing or deleting files if PHP sources assign different phrases to the same key.
        Deletes migrated legacy dictionaries and exclusion files, including when a separate target is used.
        HELP,
    usages     : ['path/to/project --target=path/to/new/locales'],
)]
final class MigrateLocalesCommand
{
    protected Filesystem $filesystem;

    public function __construct(protected BaseFilesystem $baseFilesystem = new BaseFilesystem)
    {
        $this->filesystem = new Filesystem(
            filesystem   : $baseFilesystem,
            jsonProcessor: new JsonProcessor($baseFilesystem),
            phpProcessor : new PhpProcessor($baseFilesystem),
            paths        : null,
        );
    }

    public function __invoke(
        OutputInterface $output,
        #[Argument('Legacy project directory with `source/` and `locales/`')]
        string $project,
        #[Option('Destination for locale directories. By default, project `locales/` directory')]
        ?string $target = null,
    ): int {
        $target ??= rtrim($project, '/\\') . '/locales';

        $staged = [];

        try {
            $keys      = $this->phpSourceKeys($project);
            $writes    = [];
            $originals = [];

            foreach (Locale::values() as $locale) {
                $legacy      = "$project/locales/$locale";
                $destination = "$target/$locale";

                $this->planSettings($legacy, $destination, $writes, $originals);
                $this->planDictionary($legacy, "$destination/default.json", '', $keys, $writes, $originals);
                $this->planDictionary($legacy, "$destination/inline.json", '-inline', $keys, $writes, $originals);
            }

            foreach ($writes as $path => $content) {
                $directory = dirname($path);

                if (! is_dir($directory) && (file_exists($directory) || (! $this->baseFilesystem->makeDirectory($directory, 0o755, true, true) && ! is_dir($directory)))) {
                    throw new RuntimeException("Unable to create migration directory: $directory.");
                }

                $file = $directory . '/.mona-' . bin2hex(random_bytes(16));

                if (($handle = @fopen($file, 'xb')) === false) {
                    throw new RuntimeException("Unable to stage migrated file: $path.");
                }

                fclose($handle);
                $staged[$path] = $file;

                if ($this->baseFilesystem->put($file, $content) !== strlen($content)) {
                    throw new RuntimeException("Unable to write the complete migrated file: $path.");
                }
            }

            foreach ($staged as $path => $file) {
                if (! $this->baseFilesystem->move($file, $path)) {
                    throw new RuntimeException("Unable to publish migrated file: $path.");
                }

                unset($staged[$path]);
            }

            foreach ($originals as $path) {
                if (! $this->baseFilesystem->delete($path)) {
                    throw new RuntimeException("Unable to remove migrated legacy file: $path.");
                }
            }
        } catch (Throwable $exception) {
            $errors = $output instanceof ConsoleOutputInterface ? $output->getErrorOutput() : $output;
            $errors->writeln('<error>' . OutputFormatter::escape($exception->getMessage()) . '</error>');

            return Command::FAILURE;
        } finally {
            foreach ($staged as $file) {
                $this->baseFilesystem->delete($file);
            }
        }

        return Command::SUCCESS;
    }

    /**
     * @param  array<string, string>  $writes
     * @param  list<string>  $originals
     */
    protected function planSettings(string $legacy, string $destination, array &$writes, array &$originals): void
    {
        $source   = "$legacy/_excludes.json";
        $target   = "$destination/_settings.json";
        $incoming = $this->filesystem->read($source);

        if ($incoming === []) {
            return;
        }

        $settings = $this->filesystem->read($target);
        $excludes = $settings['excludes'] ?? [];

        if (! is_array($excludes)) {
            throw InvalidTranslationFileContentException::expectedArrayForKey($target, 'excludes');
        }

        foreach ($incoming as $value) {
            if (! in_array($value, $excludes, true)) {
                $excludes[] = $value;
            }
        }

        $settings['excludes'] = array_values($excludes);
        $writes[$target]      = $this->encode($settings);
        $originals[]          = $source;
    }

    /** @return array<array-key, mixed> */
    protected function phpSourceKeys(string $source): array
    {
        $sourceData  = [];
        $sourceFiles = [];

        foreach ($this->filesystem->files($source . '/source') as $file) {
            if ($this->filesystem->isJson($file->getFilename())) {
                continue;
            }

            $path = $file->getPathname();
            $data = $this->filesystem->read($path);

            $normalized = (new Collection($data))
                ->dot()
                ->forget('custom.attribute-name.rule-name')
                ->all();

            foreach ($normalized as $key => $value) {
                $phrase = is_int($value) ? (string) $value : $value;

                if (isset($sourceFiles[$key]) && $sourceData[$key] !== $phrase) {
                    throw new RuntimeException("Conflicting PHP source phrases for key \"$key\" in \"{$sourceFiles[$key]}\" and \"$path\".");
                }

                $sourceData[$key]  = $phrase;
                $sourceFiles[$key] = $path;
            }
        }

        return $sourceData;
    }

    /**
     * @param  array<array-key, mixed>  $keys
     * @param  array<string, string>  $writes
     * @param  list<string>  $originals
     */
    protected function planDictionary(
        string $legacy,
        string $target,
        string $suffix,
        array $keys,
        array &$writes,
        array &$originals,
    ): void {
        $json     = "$legacy/json$suffix.json";
        $php      = "$legacy/php$suffix.json";
        $jsonData = $this->filesystem->read($json);
        $phpData  = $this->combine($keys, $this->filesystem->read($php));

        if ($jsonData === [] && $phpData === [] && ! is_file($json)) {
            return;
        }

        $data = array_replace($this->filesystem->read($target), $jsonData, $phpData);
        ksort($data);

        if ($data !== []) {
            $writes[$target] = $this->encode($data);
        }

        // Keep the higher-precedence PHP input if removing the JSON input fails.
        if (is_file($json)) {
            $originals[] = $json;
        }

        if ($phpData !== []) {
            $originals[] = $php;
        }
    }

    /**
     * @param  array<array-key, mixed>  $source
     * @param  array<array-key, mixed>  $target
     * @return array<array-key, mixed>
     */
    protected function combine(array $source, array $target): array
    {
        $result = [];

        foreach ($target as $key => $value) {
            $newKey = $source[$key] ?? null;

            if ($newKey === '' || (! is_int($newKey) && ! is_string($newKey))) {
                continue;
            }

            $result[$newKey] = $value;
        }

        return $result;
    }

    /** @param array<array-key, mixed> $data */
    protected function encode(array $data): string
    {
        return json_encode($data, JSON_THROW_ON_ERROR | JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE);
    }
}
