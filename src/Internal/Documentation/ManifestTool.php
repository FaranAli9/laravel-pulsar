<?php

namespace Faran\Pulsar\Internal\Documentation;

use JsonException;

/**
 * @internal
 */
final readonly class ManifestTool
{
    private ManifestBuilder $builder;

    private ManifestValidator $validator;

    public function __construct(private Repository $repository)
    {
        $this->builder = new ManifestBuilder($repository);
        $this->validator = new ManifestValidator($repository);
    }

    public function run(string $action): string
    {
        if (! in_array($action, ['generate', 'check'], true)) {
            throw ManifestException::at('/action', 'expected exactly [generate] or [check]');
        }

        $this->repository->assertDocumentationLayout();
        $manifest = $this->builder->build();
        $this->validator->validate($manifest);
        $bytes = CanonicalJson::encode($manifest);
        $hash = hash('sha256', $bytes);

        if ($action === 'generate') {
            $changed = (new AtomicManifestWriter($this->repository))->write(
                $bytes,
                function (string $staged): void {
                    $this->decodeAndValidate($staged);
                },
            );

            return ($changed ? 'generated' : 'unchanged')." resources/documentation/manifest.json sha256:{$hash}";
        }

        $path = $this->repository->path('resources/documentation/manifest.json');

        if (! is_file($path)) {
            throw ManifestException::at('/manifest', 'missing [resources/documentation/manifest.json]');
        }

        $actual = file_get_contents($path);

        if (! is_string($actual)) {
            throw ManifestException::at('/manifest', 'unable to read [resources/documentation/manifest.json]');
        }

        try {
            $this->decodeAndValidate($actual);
        } catch (ManifestException $exception) {
            if ($exception->pointer() !== '/source/revision') {
                throw ManifestException::at('/manifest', 'invalid [resources/documentation/manifest.json]: '.$exception->getMessage());
            }
        }

        if (! hash_equals(hash('sha256', $bytes), hash('sha256', $actual))) {
            throw ManifestException::at(
                '/manifest',
                'changed [resources/documentation/manifest.json]; expected sha256:'.hash('sha256', $bytes)
                .', actual sha256:'.hash('sha256', $actual),
            );
        }

        return "valid resources/documentation/manifest.json sha256:{$hash}";
    }

    /**
     * @return array<string, mixed>
     */
    private function decodeAndValidate(string $bytes): array
    {
        try {
            $manifest = json_decode($bytes, true, 512, JSON_THROW_ON_ERROR);
        } catch (JsonException $exception) {
            throw ManifestException::at('/', 'JSON decoding failed: '.$exception->getMessage());
        }

        if (! is_array($manifest)) {
            throw ManifestException::at('/', 'manifest root must be an object');
        }

        $this->validator->validate($manifest);

        if (! hash_equals(hash('sha256', CanonicalJson::encode($manifest)), hash('sha256', $bytes))) {
            throw ManifestException::at('/', 'manifest bytes are not canonical four-space JSON with one LF newline');
        }

        return $manifest;
    }
}
