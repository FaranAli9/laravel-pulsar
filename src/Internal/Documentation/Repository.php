<?php

namespace Faran\Pulsar\Internal\Documentation;

use JsonException;
use RecursiveDirectoryIterator;
use RecursiveIteratorIterator;
use SplFileInfo;

/**
 * @internal
 */
final readonly class Repository
{
    private string $root;

    public function __construct(string $root)
    {
        if (is_link($root)) {
            throw ManifestException::at('/repository', 'the repository root must not be a symlink');
        }

        $real = realpath($root);

        if ($real === false || ! is_dir($real)) {
            throw ManifestException::at('/repository', "repository root [{$root}] does not exist");
        }

        $this->root = rtrim($real, DIRECTORY_SEPARATOR);
    }

    public function root(): string
    {
        return $this->root;
    }

    public function path(string $relative): string
    {
        self::assertRepositoryPath($relative);

        return $this->root.DIRECTORY_SEPARATOR.str_replace('/', DIRECTORY_SEPARATOR, $relative);
    }

    public function read(string $relative): string
    {
        $path = $this->path($relative);

        if (! is_file($path) || is_link($path)) {
            throw ManifestException::at('/source/inputs', "required regular file [{$relative}] is missing or symlinked");
        }

        $contents = file_get_contents($path);

        if ($contents === false) {
            throw ManifestException::at('/source/inputs', "unable to read [{$relative}]");
        }

        return $contents;
    }

    /**
     * @return array<string, mixed>
     */
    public function json(string $relative): array
    {
        try {
            $decoded = json_decode($this->read($relative), true, 512, JSON_THROW_ON_ERROR);
        } catch (JsonException $exception) {
            throw ManifestException::at('/source/inputs', "invalid JSON in [{$relative}]: {$exception->getMessage()}");
        }

        if (! is_array($decoded)) {
            throw ManifestException::at('/source/inputs', "expected [{$relative}] to contain a JSON object");
        }

        return $decoded;
    }

    /**
     * @return list<string>
     */
    public function files(string $relativeDirectory, ?string $suffix = null): array
    {
        $directory = $this->path($relativeDirectory);

        if (! is_dir($directory) || is_link($directory)) {
            throw ManifestException::at('/source/inputs', "required directory [{$relativeDirectory}] is missing or symlinked");
        }

        $files = [];
        $iterator = new RecursiveIteratorIterator(
            new RecursiveDirectoryIterator($directory, RecursiveDirectoryIterator::SKIP_DOTS),
        );

        /** @var SplFileInfo $entry */
        foreach ($iterator as $entry) {
            if (! $entry->isFile() || $entry->isLink()) {
                continue;
            }

            $relative = $this->relative($entry->getPathname());

            if ($suffix === null || str_ends_with($relative, $suffix)) {
                $files[] = $relative;
            }
        }

        sort($files, SORT_STRING);

        return $files;
    }

    public function relative(string $absolute): string
    {
        $normalized = str_replace('\\', '/', $absolute);
        $root = str_replace('\\', '/', $this->root).'/';

        if (! str_starts_with($normalized, $root)) {
            throw ManifestException::at('/repository', "path [{$absolute}] escapes the repository root");
        }

        $relative = substr($normalized, strlen($root));
        self::assertRepositoryPath($relative);

        return $relative;
    }

    public function assertDocumentationLayout(): void
    {
        foreach ([
            'resources/documentation',
            'resources/documentation/manifest.schema.json',
        ] as $relative) {
            $path = $this->path($relative);

            if (is_link($path)) {
                throw ManifestException::at('/repository', "[{$relative}] must not be a symlink");
            }
        }

        $manifest = $this->path('resources/documentation/manifest.json');

        if (is_link($manifest)) {
            throw ManifestException::at('/repository', '[resources/documentation/manifest.json] must not be a symlink');
        }
    }

    public static function assertRepositoryPath(string $path): void
    {
        if ($path === '' || str_contains($path, "\0") || str_contains($path, '\\') || str_starts_with($path, '/')) {
            throw ManifestException::at('/path', "[{$path}] is not a canonical repository-relative path");
        }

        foreach (explode('/', $path) as $segment) {
            if ($segment === '' || $segment === '.' || $segment === '..') {
                throw ManifestException::at('/path', "[{$path}] contains an empty or dot segment");
            }
        }
    }
}
