<?php

namespace Faran\Pulsar\Internal\Documentation;

use JsonException;
use Opis\JsonSchema\Errors\ErrorFormatter;
use Opis\JsonSchema\Validator;

/**
 * @internal
 */
final class ManifestValidator
{
    /** @var list<string> */
    private const FRAMEWORK_COMMANDS = ['_complete', 'completion', 'help', 'list'];

    /** @var list<string> */
    private const FRAMEWORK_OPTIONS = [
        'ansi',
        'help',
        'no-ansi',
        'no-interaction',
        'quiet',
        'silent',
        'verbose',
        'version',
    ];

    public function __construct(private readonly Repository $repository) {}

    /**
     * @param  array<string, mixed>  $manifest
     */
    public function validate(array $manifest): void
    {
        $this->validateSchema($manifest);
        $this->validateKeys($manifest);
        $this->validateSource($manifest['source']);
        $this->validateLinks($manifest['links']);
        $this->validateOrdering($manifest);
        $this->validateInventories($manifest);
        $this->validateRelationships($manifest);
        $this->validateProvenance($manifest);
    }

    /**
     * @param  array<string, mixed>  $manifest
     */
    private function validateSchema(array $manifest): void
    {
        try {
            $data = json_decode(CanonicalJson::encode($manifest), false, 512, JSON_THROW_ON_ERROR);
            $schema = json_decode(
                $this->repository->read('resources/documentation/manifest.schema.json'),
                false,
                512,
                JSON_THROW_ON_ERROR,
            );
        } catch (JsonException $exception) {
            throw ManifestException::at('/', 'schema preparation failed: '.$exception->getMessage());
        }

        $result = (new Validator)->validate($data, $schema);

        if ($result->isValid()) {
            return;
        }

        $error = $result->error();

        if ($error === null) {
            throw ManifestException::at('/', 'JSON Schema validation failed without an error');
        }

        $formatted = (new ErrorFormatter)->format($error, false);
        $pointer = (string) array_key_first($formatted);
        $message = (string) ($formatted[$pointer] ?? $error->message());

        throw ManifestException::at($pointer === '' ? '/' : $pointer, $message);
    }

    /**
     * @param  array<string, mixed>  $manifest
     */
    private function validateKeys(array $manifest): void
    {
        $this->assertKeys($manifest, [
            '$schema', 'schemaVersion', 'source', 'package', 'links', 'compatibility', 'layers',
            'workflowMethods', 'commands', 'generators', 'types', 'documents',
        ], '/');
        $this->assertKeys($manifest['source'], ['revisionKind', 'revision', 'inputs'], '/source');
        $this->assertKeys($manifest['package'], ['name', 'version', 'php'], '/package');
        $this->assertKeys($manifest['package']['php'], ['constraint', 'minimum'], '/package/php');
        $this->assertKeys(
            $manifest['links'],
            ['packageRepository', 'issueTracker', 'documentationSite', 'documentationRepository'],
            '/links',
        );
        $this->assertKeys($manifest['compatibility'], ['testedPhpVersions', 'laravel', 'evidence'], '/compatibility');

        foreach ($manifest['compatibility']['laravel'] as $index => $row) {
            $this->assertKeys($row, ['major', 'testbenchConstraint', 'phpVersions'], "/compatibility/laravel/{$index}");
        }

        foreach ($manifest['layers'] as $index => $layer) {
            $this->assertKeys($layer, ['id', 'name', 'rootPattern', 'evidence'], "/layers/{$index}");
        }

        foreach ($manifest['workflowMethods'] as $index => $method) {
            $this->assertKeys($method, ['type', 'method', 'stubPath', 'evidence'], "/workflowMethods/{$index}");
        }

        foreach ($manifest['commands'] as $index => $command) {
            $this->assertKeys(
                $command,
                ['name', 'category', 'description', 'synopsis', 'class', 'source', 'arguments', 'options'],
                "/commands/{$index}",
            );

            foreach ($command['arguments'] as $argumentIndex => $argument) {
                $this->assertKeys($argument, ['name', 'description', 'mode', 'array', 'default'], "/commands/{$index}/arguments/{$argumentIndex}");
            }

            foreach ($command['options'] as $optionIndex => $option) {
                $this->assertKeys(
                    $option,
                    ['name', 'description', 'shortcuts', 'valueMode', 'array', 'negatable', 'default'],
                    "/commands/{$index}/options/{$optionIndex}",
                );
            }
        }

        foreach ($manifest['generators'] as $index => $generator) {
            $this->assertKeys(
                $generator,
                ['id', 'class', 'source', 'command', 'type', 'layer', 'outputPatterns', 'stubPaths', 'evidence'],
                "/generators/{$index}",
            );
        }

        foreach ($manifest['types'] as $index => $type) {
            $this->assertKeys(
                $type,
                ['id', 'name', 'layer', 'pathPattern', 'command', 'generator', 'workflowMethod', 'evidence'],
                "/types/{$index}",
            );
        }

        foreach ($manifest['documents'] as $index => $document) {
            $this->assertKeys($document, ['id', 'path'], "/documents/{$index}");
        }
    }

    /**
     * @param  array<string, mixed>  $source
     */
    private function validateSource(array $source): void
    {
        $context = hash_init('sha256');

        foreach ($source['inputs'] as $index => $path) {
            Repository::assertRepositoryPath($path);
            $bytes = $this->repository->read($path);
            hash_update($context, $path."\0".strlen($bytes)."\0".$bytes."\0");
        }

        $expected = 'sha256:'.hash_final($context);

        if (! hash_equals($expected, $source['revision'])) {
            throw ManifestException::at('/source/revision', "content revision mismatch; expected [{$expected}], actual [{$source['revision']}]");
        }
    }

    /**
     * @param  array<string, string>  $links
     */
    private function validateLinks(array $links): void
    {
        foreach ($links as $role => $url) {
            $parts = parse_url($url);

            if ($parts === false
                || ($parts['scheme'] ?? null) !== 'https'
                || ! isset($parts['host'])
                || isset($parts['user'])
                || isset($parts['pass'])
                || isset($parts['query'], $parts['fragment'])
                || str_ends_with($url, '/')
                || str_ends_with(strtolower($url), '.git')) {
                throw ManifestException::at('/links/'.$role, "[{$url}] is not a canonical HTTPS browser URL");
            }
        }

        if ($links['issueTracker'] !== $links['packageRepository'].'/issues') {
            throw ManifestException::at('/links/issueTracker', 'issue tracker must equal package repository plus [/issues]');
        }

        if ($links['packageRepository'] === $links['documentationRepository']) {
            throw ManifestException::at('/links/documentationRepository', 'package and documentation repositories must differ');
        }
    }

    /**
     * @param  array<string, mixed>  $manifest
     */
    private function validateOrdering(array $manifest): void
    {
        $this->assertSorted($manifest['source']['inputs'], '/source/inputs');
        $this->assertSorted($manifest['compatibility']['testedPhpVersions'], '/compatibility/testedPhpVersions', true);
        $this->assertSorted(array_column($manifest['compatibility']['laravel'], 'major'), '/compatibility/laravel', true);
        $this->assertSorted($manifest['compatibility']['evidence'], '/compatibility/evidence');

        foreach ($manifest['compatibility']['laravel'] as $index => $row) {
            $this->assertSorted($row['phpVersions'], "/compatibility/laravel/{$index}/phpVersions", true);
        }

        if (array_column($manifest['layers'], 'id') !== ['service', 'domain', 'infrastructure']) {
            throw ManifestException::at('/layers', 'layers must remain in service, domain, infrastructure order');
        }

        foreach (['workflowMethods' => 'type', 'commands' => 'name', 'generators' => 'id', 'types' => 'id', 'documents' => 'id'] as $list => $key) {
            $this->assertSorted(array_column($manifest[$list], $key), '/'.$list);
        }

        foreach ($manifest['commands'] as $index => $command) {
            $this->assertUnique(array_column($command['arguments'], 'name'), "/commands/{$index}/arguments");
            $this->assertUnique(array_column($command['options'], 'name'), "/commands/{$index}/options");

            foreach ($command['options'] as $optionIndex => $option) {
                $this->assertSorted($option['shortcuts'], "/commands/{$index}/options/{$optionIndex}/shortcuts");
            }
        }

        foreach ($manifest['generators'] as $index => $generator) {
            foreach (['outputPatterns', 'stubPaths', 'evidence'] as $list) {
                $this->assertSorted($generator[$list], "/generators/{$index}/{$list}");
            }
        }

        foreach (['layers', 'workflowMethods', 'types'] as $list) {
            foreach ($manifest[$list] as $index => $item) {
                $this->assertSorted($item['evidence'], "/{$list}/{$index}/evidence");
            }
        }
    }

    /**
     * @param  array<string, mixed>  $manifest
     */
    private function validateInventories(array $manifest): void
    {
        foreach ([
            'commands' => 27,
            'generators' => 26,
            'types' => 24,
            'layers' => 3,
            'workflowMethods' => 4,
            'documents' => 10,
        ] as $list => $expected) {
            if (count($manifest[$list]) !== $expected) {
                throw ManifestException::at('/'.$list, "expected [{$expected}] records, found [".count($manifest[$list]).']');
            }
        }

        $categories = array_count_values(array_column($manifest['commands'], 'category'));
        ksort($categories, SORT_STRING);

        if ($categories !== ['domain' => 14, 'infrastructure' => 1, 'publishing' => 2, 'service' => 8, 'utility' => 2]) {
            throw ManifestException::at('/commands/category', 'command category counts must be domain=14, infrastructure=1, publishing=2, service=8, utility=2');
        }

        $stubPaths = [];

        foreach ($manifest['generators'] as $generator) {
            $stubPaths = array_merge($stubPaths, $generator['stubPaths']);
        }

        $stubPaths = array_values(array_unique($stubPaths));

        if (count($stubPaths) !== 33) {
            throw ManifestException::at('/generators/stubPaths', 'expected exactly 33 referenced stubs');
        }

        $commandNames = array_column($manifest['commands'], 'name');

        foreach (self::FRAMEWORK_COMMANDS as $frameworkCommand) {
            if (in_array($frameworkCommand, $commandNames, true)) {
                throw ManifestException::at('/commands', "framework command [{$frameworkCommand}] leaked into the manifest");
            }
        }

        foreach ($manifest['commands'] as $commandIndex => $command) {
            $optionNames = array_column($command['options'], 'name');

            foreach (self::FRAMEWORK_OPTIONS as $frameworkOption) {
                if (in_array($frameworkOption, $optionNames, true)) {
                    throw ManifestException::at("/commands/{$commandIndex}/options", "framework option [{$frameworkOption}] leaked into the native definition");
                }
            }
        }

        if (array_column($manifest['workflowMethods'], 'method') !== ['execute', 'execute', 'execute', 'execute']) {
            throw ManifestException::at('/workflowMethods', 'all four generated workflow methods must be [execute]');
        }
    }

    /**
     * @param  array<string, mixed>  $manifest
     */
    private function validateRelationships(array $manifest): void
    {
        $commands = array_column($manifest['commands'], null, 'name');
        $generatorCommands = array_column($manifest['generators'], 'command');
        $generatorsByType = [];

        $expectedLayers = [
            'service' => ['name' => 'Service', 'rootPattern' => 'app/Pulsar/Services/{Service}'],
            'domain' => ['name' => 'Domain', 'rootPattern' => 'app/Pulsar/Domain/{Domain}'],
            'infrastructure' => ['name' => 'Infrastructure', 'rootPattern' => 'app/Pulsar/Infrastructure/{Area}'],
        ];

        foreach ($manifest['layers'] as $index => $layer) {
            $expected = $expectedLayers[$layer['id']] ?? null;

            if ($expected === null
                || $layer['name'] !== $expected['name']
                || $layer['rootPattern'] !== $expected['rootPattern']) {
                throw ManifestException::at("/layers/{$index}", 'layer name or root pattern drifted');
            }
        }

        $expectedDocuments = ManifestBuilder::DOCUMENTS;
        ksort($expectedDocuments, SORT_STRING);

        if (array_column($manifest['documents'], 'path', 'id') !== $expectedDocuments) {
            throw ManifestException::at('/documents', 'approved source document inventory drifted');
        }

        foreach ($manifest['generators'] as $index => $generator) {
            if (! isset($commands[$generator['command']])) {
                throw ManifestException::at("/generators/{$index}/command", 'owning command does not exist');
            }

            if (($generator['type'] === null) !== ($generator['layer'] === null)) {
                throw ManifestException::at("/generators/{$index}", 'only non-architectural generators may have a null layer');
            }

            if ($generator['type'] !== null) {
                if (isset($generatorsByType[$generator['type']])) {
                    throw ManifestException::at("/generators/{$index}/type", 'architectural type is owned by multiple generators');
                }

                $generatorsByType[$generator['type']] = $generator;
            }
        }

        $nullGeneratorIds = [];

        foreach ($manifest['generators'] as $generator) {
            if ($generator['type'] === null) {
                $nullGeneratorIds[] = $generator['id'];
            }
        }
        sort($nullGeneratorIds, SORT_STRING);

        if ($nullGeneratorIds !== ['context', 'install', 'skill']) {
            throw ManifestException::at('/generators/type', 'only context, install, and skill may be non-architectural generators');
        }

        $generatedTypeIds = array_keys($generatorsByType);
        $declaredTypeIds = array_values(array_filter(
            array_column($manifest['types'], 'id'),
            static fn (string $id): bool => $id !== 'module',
        ));
        sort($generatedTypeIds, SORT_STRING);
        sort($declaredTypeIds, SORT_STRING);

        if ($generatedTypeIds !== $declaredTypeIds) {
            throw ManifestException::at('/types', 'generator-backed type inventory is incomplete or contains an extra type');
        }

        foreach ($commands as $name => $_command) {
            $owners = array_keys($generatorCommands, $name, true);

            if (($name === 'ping' && $owners !== []) || ($name !== 'ping' && count($owners) !== 1)) {
                throw ManifestException::at('/commands/'.$name, 'every command except ping must own exactly one generator');
            }
        }

        foreach ($manifest['types'] as $index => $type) {
            if ($type['id'] === 'module') {
                if ($type['name'] !== 'Module'
                    || $type['layer'] !== 'service'
                    || $type['pathPattern'] !== 'app/Pulsar/Services/{Service}/Modules/{Module}'
                    || $type['command'] !== null
                    || $type['generator'] !== null
                    || $type['workflowMethod'] !== null) {
                    throw ManifestException::at(
                        "/types/{$index}",
                        'Module must retain its exact name, layer, path, and null relationships',
                    );
                }

                continue;
            }

            $generator = $generatorsByType[$type['id']] ?? null;

            if ($generator === null
                || $type['name'] !== ManifestBuilder::typeName($type['id'])
                || $type['command'] !== $generator['command']
                || $type['generator'] !== $generator['id']
                || $type['layer'] !== $generator['layer']
                || $type['pathPattern'] !== ManifestBuilder::typePath($generator)
                || $type['evidence'] !== $generator['evidence']) {
                throw ManifestException::at(
                    "/types/{$index}",
                    'architectural type does not match its source-backed generator relationship',
                );
            }

            $expectedMethod = in_array($type['id'], ['action', 'operation', 'query', 'use-case'], true)
                ? 'execute'
                : null;

            if ($type['workflowMethod'] !== $expectedMethod) {
                throw ManifestException::at("/types/{$index}/workflowMethod", 'workflow method relationship drifted');
            }
        }

        foreach ($manifest['workflowMethods'] as $index => $method) {
            $expectedStub = 'src/stubs/'.$method['type'].'.stub';

            if ($method['stubPath'] !== $expectedStub
                || ! isset($generatorsByType[$method['type']])
                || ! in_array($expectedStub, $generatorsByType[$method['type']]['stubPaths'], true)) {
                throw ManifestException::at(
                    "/workflowMethods/{$index}",
                    'workflow method does not match its architectural type and generated stub',
                );
            }
        }
    }

    /**
     * @param  array<string, mixed>  $manifest
     */
    private function validateProvenance(array $manifest): void
    {
        $paths = [];

        foreach ($manifest['commands'] as $command) {
            $paths[] = $command['source'];
        }

        foreach ($manifest['generators'] as $generator) {
            $paths[] = $generator['source'];
            $paths = array_merge($paths, $generator['stubPaths'], $generator['evidence']);

            foreach ($generator['outputPatterns'] as $pattern) {
                Repository::assertRepositoryPath($pattern);
            }
        }

        foreach ($manifest['layers'] as $layer) {
            Repository::assertRepositoryPath($layer['rootPattern']);
        }

        foreach ($manifest['workflowMethods'] as $method) {
            $paths[] = $method['stubPath'];
        }

        foreach ($manifest['types'] as $type) {
            Repository::assertRepositoryPath($type['pathPattern']);
        }

        foreach (['compatibility', 'layers', 'workflowMethods', 'types'] as $list) {
            $items = $list === 'compatibility' ? [$manifest[$list]] : $manifest[$list];

            foreach ($items as $item) {
                $paths = array_merge($paths, $item['evidence']);
            }
        }

        foreach ($manifest['documents'] as $document) {
            $paths[] = $document['path'];
        }

        $sourceInputs = array_fill_keys($manifest['source']['inputs'], true);

        foreach (array_values(array_unique($paths)) as $path) {
            if (! isset($sourceInputs[$path])) {
                throw ManifestException::at('/source/inputs', "provenance path [{$path}] is absent from source inputs");
            }

            $this->repository->read($path);
        }
    }

    /**
     * @param  array<string, mixed>  $value
     * @param  list<string>  $expected
     */
    private function assertKeys(array $value, array $expected, string $pointer): void
    {
        if (array_keys($value) !== $expected) {
            throw ManifestException::at($pointer, 'object fields are missing, extra, or not in canonical order');
        }
    }

    /**
     * @param  list<int|string>  $values
     */
    private function assertUnique(array $values, string $pointer): void
    {
        $folded = array_map(static fn (int|string $value): string => strtolower((string) $value), $values);

        if (count(array_unique($folded)) !== count($folded)) {
            throw ManifestException::at($pointer, 'array contains a duplicate or case-folded collision');
        }
    }

    /**
     * @param  list<int|string>  $values
     */
    private function assertSorted(array $values, string $pointer, bool $versions = false): void
    {
        $expected = $values;

        if ($versions) {
            usort($expected, static fn (int|string $left, int|string $right): int => version_compare((string) $left, (string) $right));
        } else {
            sort($expected, SORT_STRING);
        }

        if ($values !== $expected) {
            throw ManifestException::at($pointer, 'array is not in canonical order');
        }

        $this->assertUnique($values, $pointer);
    }
}
