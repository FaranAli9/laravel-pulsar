<?php

namespace Faran\Pulsar\Internal\Documentation;

/**
 * @internal
 */
final readonly class AtomicManifestWriter
{
    public function __construct(private Repository $repository) {}

    /**
     * @param  callable(string): void  $validateStagedBytes
     */
    public function write(string $bytes, callable $validateStagedBytes): bool
    {
        $this->repository->assertDocumentationLayout();
        $directoryPath = $this->repository->path('resources/documentation');
        $directory = realpath($directoryPath);

        if ($directory === false || $directory !== $directoryPath || ! is_dir($directory)) {
            throw ManifestException::at('/repository', 'documentation directory must be a real in-repository directory');
        }

        $target = $this->repository->path('resources/documentation/manifest.json');
        $current = is_file($target) ? file_get_contents($target) : false;

        if (is_string($current) && hash_equals(hash('sha256', $current), hash('sha256', $bytes))) {
            return false;
        }

        $temporary = tempnam($directory, '.manifest.json.');

        if ($temporary === false || dirname($temporary) !== $directory || is_link($temporary)) {
            throw ManifestException::at('/repository', 'unable to create a safe sibling manifest staging file');
        }

        try {
            if (! chmod($temporary, 0600) || file_put_contents($temporary, $bytes, LOCK_EX) !== strlen($bytes)) {
                throw ManifestException::at('/repository', 'unable to write the complete staged manifest');
            }

            $staged = file_get_contents($temporary);

            if (! is_string($staged) || ! hash_equals(hash('sha256', $bytes), hash('sha256', $staged))) {
                throw ManifestException::at('/repository', 'staged manifest bytes did not match the in-memory build');
            }

            $validateStagedBytes($staged);

            if (! rename($temporary, $target)) {
                throw ManifestException::at('/repository', 'atomic manifest replacement failed');
            }

            return true;
        } finally {
            if (is_file($temporary)) {
                unlink($temporary);
            }
        }
    }
}
