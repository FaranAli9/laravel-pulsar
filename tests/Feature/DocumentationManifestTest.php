<?php

use Faran\Pulsar\Internal\Documentation\AtomicManifestWriter;
use Faran\Pulsar\Internal\Documentation\CanonicalJson;
use Faran\Pulsar\Internal\Documentation\CommandExtractor;
use Faran\Pulsar\Internal\Documentation\ManifestBuilder;
use Faran\Pulsar\Internal\Documentation\ManifestException;
use Faran\Pulsar\Internal\Documentation\ManifestTool;
use Faran\Pulsar\Internal\Documentation\ManifestValidator;
use Faran\Pulsar\Internal\Documentation\Repository;

function documentationRepository(): Repository
{
    return new Repository(dirname(__DIR__, 2));
}

/**
 * @return array<string, mixed>
 */
function documentationManifest(): array
{
    static $manifest;

    return $manifest ??= (new ManifestBuilder(documentationRepository()))->build();
}

/**
 * @param  list<string>  $inputs
 */
function createDocumentationSandbox(string $root, array $inputs): Repository
{
    foreach ($inputs as $relative) {
        $source = dirname(__DIR__, 2).DIRECTORY_SEPARATOR.str_replace('/', DIRECTORY_SEPARATOR, $relative);
        $target = $root.DIRECTORY_SEPARATOR.str_replace('/', DIRECTORY_SEPARATOR, $relative);
        $directory = dirname($target);

        if (! is_dir($directory)) {
            mkdir($directory, 0755, true);
        }

        copy($source, $target);
    }

    return new Repository($root);
}

/**
 * @param  array<string, mixed>  $manifest
 * @param  list<int|string>  $path
 */
function mutateDocumentationManifest(array &$manifest, string $operation, array $path, mixed $value = null): void
{
    $cursor = &$manifest;
    $last = array_pop($path);

    foreach ($path as $segment) {
        $cursor = &$cursor[$segment];
    }

    if ($operation === 'unset') {
        unset($cursor[$last]);

        return;
    }

    $cursor[$last] = $value;
}

function replaceDocumentationSource(Repository $repository, string $path, string $search, string $replace): void
{
    $source = $repository->read($path);

    if (! str_contains($source, $search)) {
        throw new RuntimeException("Fixture token [{$search}] was not found in [{$path}]");
    }

    file_put_contents($repository->path($path), str_replace($search, $replace, $source));
}

it('builds the complete schema-version-1 source-backed inventory', function () {
    $manifest = documentationManifest();
    $stubs = [];

    foreach ($manifest['generators'] as $generator) {
        $stubs = array_merge($stubs, $generator['stubPaths']);
    }

    expect($manifest['schemaVersion'])->toBe(1)
        ->and($manifest['source']['revisionKind'])->toBe('content-sha256')
        ->and($manifest['source']['revision'])->toMatch('/^sha256:[0-9a-f]{64}$/')
        ->and($manifest['package'])->toBe([
            'name' => 'faran/pulsar',
            'version' => '0.4.1',
            'php' => ['constraint' => '^8.3', 'minimum' => '8.3.0'],
        ])
        ->and($manifest['links'])->toBe([
            'packageRepository' => 'https://github.com/FaranAli9/laravel-pulsar',
            'issueTracker' => 'https://github.com/FaranAli9/laravel-pulsar/issues',
            'documentationSite' => 'https://pulsar-arch.com',
            'documentationRepository' => 'https://github.com/FaranAli9/pulsar-arch.com',
        ])
        ->and($manifest['compatibility']['testedPhpVersions'])->toBe(['8.3', '8.4', '8.5'])
        ->and($manifest['compatibility']['laravel'])->toBe([
            ['major' => 12, 'testbenchConstraint' => '^10.0', 'phpVersions' => ['8.3', '8.4']],
            ['major' => 13, 'testbenchConstraint' => '^11.0', 'phpVersions' => ['8.3', '8.4', '8.5']],
        ])
        ->and($manifest['commands'])->toHaveCount(27)
        ->and($manifest['generators'])->toHaveCount(26)
        ->and(array_unique($stubs))->toHaveCount(33)
        ->and($manifest['types'])->toHaveCount(24)
        ->and($manifest['layers'])->toHaveCount(3)
        ->and($manifest['workflowMethods'])->toHaveCount(4)
        ->and($manifest['documents'])->toHaveCount(10);
});

it('owns manifest tooling through Composer scripts, direct dependencies, and CI ordering', function () {
    $repository = documentationRepository();
    $composer = $repository->json('composer.json');
    $workflow = $repository->read('.github/workflows/ci.yml');

    expect($composer['require-dev'])->toMatchArray([
        'composer/semver' => '^3.4',
        'opis/json-schema' => '^2.6',
        'symfony/yaml' => '^7.4|^8.0',
    ])->and($composer['scripts']['docs:manifest'])->toBe('php tools/documentation-manifest.php generate')
        ->and($composer['scripts']['docs:manifest:check'])->toBe('php tools/documentation-manifest.php check')
        ->and($composer['scripts']['test'][0])->toBe('@docs:manifest:check')
        ->and(substr_count($workflow, 'composer docs:manifest:check'))->toBe(1)
        ->and(strpos($workflow, 'composer docs:manifest:check'))->toBeLessThan(strpos($workflow, 'vendor/bin/pint --test'));
});

it('extracts native command definitions without Symfony application commands or options', function () {
    $commands = documentationManifest()['commands'];
    $names = array_column($commands, 'name');
    $frameworkOptions = ['ansi', 'help', 'no-ansi', 'no-interaction', 'quiet', 'silent', 'verbose', 'version'];

    expect($names)->not->toContain('_complete', 'completion', 'help', 'list')
        ->and(array_count_values(array_column($commands, 'category')))->toMatchArray([
            'utility' => 2,
            'service' => 8,
            'domain' => 14,
            'infrastructure' => 1,
            'publishing' => 2,
        ]);

    foreach ($commands as $command) {
        expect(array_column($command['options'], 'name'))->not->toContain(...$frameworkOptions)
            ->and($command['synopsis'])->toContain($command['name']);
    }
});

it('derives all generator outputs, variants, stubs, types, layers, and workflow methods', function () {
    $manifest = documentationManifest();
    $generators = array_column($manifest['generators'], null, 'id');
    $types = array_column($manifest['types'], null, 'id');

    expect($generators['service']['outputPatterns'])->toContain(
        'app/Pulsar/Services/{Service}/Modules/.gitkeep',
        'app/Pulsar/Services/{Service}/Routes/api.php',
        'app/Pulsar/Services/{Service}/Routes/web.php',
    )
        ->and($generators['controller']['stubPaths'])->toBe([
            'src/stubs/controller-plain.stub',
            'src/stubs/controller-resource.stub',
        ])
        ->and($generators['install']['outputPatterns'])->toContain(
            'app/Providers/PulsarServiceProvider.php',
            'bootstrap/app.php',
            'bootstrap/app.php.pulsar.bak{.N}',
            'bootstrap/providers.php',
        )
        ->and($generators['context']['outputPatterns'])->toBe(['PULSAR.md', '{Path}'])
        ->and($generators['skill']['outputPatterns'])->toBe(['.claude/skills/pulsar/SKILL.md', '{Path}'])
        ->and($types['module'])->toMatchArray([
            'command' => null,
            'generator' => null,
            'workflowMethod' => null,
        ])
        ->and(array_column($manifest['workflowMethods'], 'method'))->toBe([
            'execute', 'execute', 'execute', 'execute',
        ]);
});

it('rejects every schema fixture with an actionable pointer', function (array $case) {
    $manifest = documentationManifest();
    mutateDocumentationManifest(
        $manifest,
        $case['operation'],
        $case['path'],
        $case['value'] ?? null,
    );

    expect(fn () => (new ManifestValidator(documentationRepository()))->validate($manifest))
        ->toThrow(ManifestException::class, $case['error']);
})->with(function (): array {
    $path = dirname(__DIR__).'/Fixtures/Documentation/negative-cases.json';
    $cases = json_decode(file_get_contents($path), true, 512, JSON_THROW_ON_ERROR);
    $datasets = [];

    foreach ($cases as $case) {
        $datasets[$case['id']] = [$case];
    }

    return $datasets;
});

it('rejects semantic ordering, links, framework leakage, Module, paths, and revision drift', function (
    Closure $mutate,
    string $error,
) {
    $manifest = documentationManifest();
    $mutate($manifest);

    expect(fn () => (new ManifestValidator(documentationRepository()))->validate($manifest))
        ->toThrow(ManifestException::class, $error);
})->with([
    'unstable command ordering' => [
        function (array &$manifest): void {
            [$manifest['commands'][0], $manifest['commands'][1]] = [$manifest['commands'][1], $manifest['commands'][0]];
        },
        'canonical order',
    ],
    'cross-role issue URL' => [
        function (array &$manifest): void {
            $manifest['links']['issueTracker'] = 'https://github.com/FaranAli9/laravel-pulsar/discussions';
        },
        'plus [/issues]',
    ],
    'framework option leakage' => [
        function (array &$manifest): void {
            $manifest['commands'][0]['options'][] = [
                'name' => 'help',
                'description' => 'framework option',
                'shortcuts' => [],
                'valueMode' => 'none',
                'array' => false,
                'negatable' => false,
                'default' => false,
            ];
        },
        'framework option',
    ],
    'Module relationship' => [
        function (array &$manifest): void {
            foreach ($manifest['types'] as &$type) {
                if ($type['id'] === 'module') {
                    $type['command'] = 'make:service';
                }
            }
        },
        'Module must have null',
    ],
    'escaping provenance path' => [
        function (array &$manifest): void {
            $manifest['commands'][0]['source'] = '../escape.php';
        },
        'match pattern',
    ],
    'duplicate command' => [
        function (array &$manifest): void {
            $manifest['commands'][1] = $manifest['commands'][0];
        },
        'duplicate',
    ],
    'noncanonical URL' => [
        function (array &$manifest): void {
            $manifest['links']['documentationSite'] = 'https://pulsar-arch.com/';
        },
        'canonical HTTPS browser URL',
    ],
    'invalid UTF-8' => [
        function (array &$manifest): void {
            $manifest['commands'][0]['description'] = "invalid-\xB1";
        },
        'JSON encoding failed',
    ],
    'content revision' => [
        function (array &$manifest): void {
            $manifest['source']['revision'] = 'sha256:'.str_repeat('0', 64);
        },
        'content revision mismatch',
    ],
]);

it('detects every prepared authoritative source drift without rewriting the committed bytes', function (
    Closure $mutate,
    string $error,
) {
    $source = documentationManifest();
    $sandboxRoot = $this->tempDir.DIRECTORY_SEPARATOR.'source-drift-repository';
    $repository = createDocumentationSandbox($sandboxRoot, $source['source']['inputs']);
    $tool = new ManifestTool($repository);
    $tool->run('generate');
    $target = $repository->path('resources/documentation/manifest.json');
    $before = file_get_contents($target);

    $mutate($repository);

    expect(fn () => $tool->run('check'))->toThrow(ManifestException::class, $error)
        ->and(file_get_contents($target))->toBe($before);
})->with([
    'registered command add' => [
        function (Repository $repository): void {
            replaceDocumentationSource(
                $repository,
                'bin/pulsar',
                '$app->addCommand(new PingCommand());',
                "\$app->addCommand(new PingCommand());\n\$app->addCommand(new PingCommand());",
            );
        },
        'duplicate',
    ],
    'registered command remove' => [
        function (Repository $repository): void {
            replaceDocumentationSource($repository, 'bin/pulsar', '$app->addCommand(new PingCommand());', '');
        },
        'expected [27]',
    ],
    'argument definition drift' => [
        function (Repository $repository): void {
            replaceDocumentationSource($repository, 'src/Commands/MakeActionCommand.php', "addArgument('name'", "addArgument('subject'");
        },
        'changed',
    ],
    'option definition drift' => [
        function (Repository $repository): void {
            replaceDocumentationSource($repository, 'src/Commands/MakeServiceCommand.php', "addOption('web'", "addOption('browser'");
        },
        'changed',
    ],
    'command category drift' => [
        function (Repository $repository): void {
            replaceDocumentationSource($repository, 'bin/pulsar', '// Utility commands', '// Domain layer commands');
        },
        'category counts',
    ],
    'generator add' => [
        function (Repository $repository): void {
            copy(
                $repository->path('src/Generators/ActionGenerator.php'),
                $repository->path('src/Generators/AddedGenerator.php'),
            );
        },
        'not autoloadable',
    ],
    'generator remove' => [
        function (Repository $repository): void {
            unlink($repository->path('src/Generators/ActionGenerator.php'));
        },
        'unreferenced=action',
    ],
    'generator orphan' => [
        function (Repository $repository): void {
            replaceDocumentationSource(
                $repository,
                'src/Commands/MakeActionCommand.php',
                "use Faran\\Pulsar\\Generators\\ActionGenerator;\n",
                '',
            );
        },
        'orphaned',
    ],
    'stub missing' => [
        function (Repository $repository): void {
            unlink($repository->path('src/stubs/action.stub'));
        },
        'missing stub [action]',
    ],
    'stub unreferenced' => [
        function (Repository $repository): void {
            copy($repository->path('src/stubs/action.stub'), $repository->path('src/stubs/unreferenced.stub'));
        },
        'unreferenced=unreferenced',
    ],
    'stub variant drift' => [
        function (Repository $repository): void {
            replaceDocumentationSource(
                $repository,
                'src/Generators/ControllerGenerator.php',
                "\$this->resource ? 'controller-resource' : 'controller-plain'",
                "\$this->resource ? 'controller-plain' : 'controller-plain'",
            );
        },
        'unreferenced=controller-resource',
    ],
    'output path drift' => [
        function (Repository $repository): void {
            replaceDocumentationSource(
                $repository,
                'src/Generators/ActionGenerator.php',
                "DIRECTORY_SEPARATOR.'Actions'",
                "DIRECTORY_SEPARATOR.'Activities'",
            );
        },
        'changed',
    ],
    'workflow method drift' => [
        function (Repository $repository): void {
            replaceDocumentationSource($repository, 'src/stubs/action.stub', 'function execute(', 'function perform(');
        },
        'const value',
    ],
    'package version drift' => [
        function (Repository $repository): void {
            replaceDocumentationSource($repository, 'src/Pulsar.php', "VERSION = '0.4.1'", "VERSION = '0.4.2'");
        },
        'changed',
    ],
    'PHP constraint drift' => [
        function (Repository $repository): void {
            replaceDocumentationSource($repository, 'composer.json', '"php": "^8.3"', '"php": "^8.4"');
        },
        'changed',
    ],
    'CI PHP row drift' => [
        function (Repository $repository): void {
            replaceDocumentationSource($repository, '.github/workflows/ci.yml', "php: ['8.3', '8.4', '8.5']", "php: ['8.3', '8.4']");
        },
        'changed',
    ],
    'Laravel Testbench row drift' => [
        function (Repository $repository): void {
            replaceDocumentationSource($repository, '.github/workflows/ci.yml', "testbench: '^11.0'", "testbench: '^10.0'");
        },
        'changed',
    ],
    'package repository link drift' => [
        function (Repository $repository): void {
            replaceDocumentationSource(
                $repository,
                'composer.json',
                '"source": "https://github.com/FaranAli9/laravel-pulsar"',
                '"source": "https://github.com/FaranAli9/other-pulsar"',
            );
        },
        'issue tracker must equal',
    ],
    'issue tracker link drift' => [
        function (Repository $repository): void {
            replaceDocumentationSource(
                $repository,
                'composer.json',
                '"issues": "https://github.com/FaranAli9/laravel-pulsar/issues"',
                '"issues": "https://github.com/FaranAli9/laravel-pulsar/discussions"',
            );
        },
        'issue tracker must equal',
    ],
    'documentation site link drift' => [
        function (Repository $repository): void {
            replaceDocumentationSource($repository, 'composer.json', 'https://pulsar-arch.com', 'https://docs.pulsar-arch.com');
        },
        'changed',
    ],
    'documentation repository link drift' => [
        function (Repository $repository): void {
            replaceDocumentationSource(
                $repository,
                'composer.json',
                '"documentation-repository": "https://github.com/FaranAli9/pulsar-arch.com"',
                '"documentation-repository": "https://github.com/FaranAli9/pulsar-docs"',
            );
        },
        'changed',
    ],
    'cross-role repository link drift' => [
        function (Repository $repository): void {
            replaceDocumentationSource(
                $repository,
                'composer.json',
                '"documentation-repository": "https://github.com/FaranAli9/pulsar-arch.com"',
                '"documentation-repository": "https://github.com/FaranAli9/laravel-pulsar"',
            );
        },
        'must differ',
    ],
    'source document absence' => [
        function (Repository $repository): void {
            unlink($repository->path('README.md'));
        },
        'missing or symlinked',
    ],
]);

it('generates deterministically and keeps check mode repository-read-only', function () {
    $source = documentationManifest();
    $sandboxRoot = $this->tempDir.DIRECTORY_SEPARATOR.'documentation-repository';
    $repository = createDocumentationSandbox($sandboxRoot, $source['source']['inputs']);
    $tool = new ManifestTool($repository);

    expect($tool->run('generate'))->toStartWith('generated ');
    $path = $repository->path('resources/documentation/manifest.json');
    $first = file_get_contents($path);
    $firstHash = hash('sha256', $first);

    expect($tool->run('generate'))->toStartWith('unchanged ')
        ->and(hash('sha256', file_get_contents($path)))->toBe($firstHash)
        ->and($tool->run('check'))->toStartWith('valid ')
        ->and($first)->toBe(file_get_contents(dirname(__DIR__, 2).'/resources/documentation/manifest.json'));

    $changed = json_decode($first, true, 512, JSON_THROW_ON_ERROR);
    $changed['generators'][0]['outputPatterns'][0] = 'app/Pulsar/Domain/{Domain}/Actions/Changed.php';
    $changedBytes = CanonicalJson::encode($changed);
    file_put_contents($path, $changedBytes);

    expect(fn () => $tool->run('check'))->toThrow(ManifestException::class, 'changed')
        ->and(file_get_contents($path))->toBe($changedBytes);

    $invalid = "{invalid\n";
    file_put_contents($path, $invalid);

    expect(fn () => $tool->run('check'))->toThrow(ManifestException::class, 'invalid')
        ->and(file_get_contents($path))->toBe($invalid);

    unlink($path);

    expect(fn () => $tool->run('check'))->toThrow(ManifestException::class, 'missing')
        ->and(file_exists($path))->toBeFalse();
});

it('checks successfully when the committed manifest cannot be opened for writing', function () {
    $source = documentationManifest();
    $sandboxRoot = $this->tempDir.DIRECTORY_SEPARATOR.'read-only-check-repository';
    $repository = createDocumentationSandbox($sandboxRoot, $source['source']['inputs']);
    $tool = new ManifestTool($repository);
    $tool->run('generate');
    $path = $repository->path('resources/documentation/manifest.json');
    $before = file_get_contents($path);
    chmod($path, 0444);

    try {
        expect($tool->run('check'))->toStartWith('valid ')
            ->and(file_get_contents($path))->toBe($before)
            ->and(fileperms($path) & 0777)->toBe(0444);
    } finally {
        chmod($path, 0600);
    }
});

it('preserves old bytes when staged generation validation fails', function () {
    $manifest = documentationManifest();
    $sandboxRoot = $this->tempDir.DIRECTORY_SEPARATOR.'atomic-repository';
    $repository = createDocumentationSandbox($sandboxRoot, $manifest['source']['inputs']);
    $target = $repository->path('resources/documentation/manifest.json');
    $old = "old manifest bytes\n";
    file_put_contents($target, $old);

    expect(fn () => (new AtomicManifestWriter($repository))->write(
        "new manifest bytes\n",
        static fn () => throw ManifestException::at('/fixture', 'intentional staged failure'),
    ))->toThrow(ManifestException::class, 'intentional staged failure')
        ->and(file_get_contents($target))->toBe($old)
        ->and(glob(dirname($target).'/.manifest.json.*'))->toBe([]);
});

it('rejects unclassified registrations, duplicate registrations, and missing stubs in fixtures', function () {
    $manifest = documentationManifest();
    $sandboxRoot = $this->tempDir.DIRECTORY_SEPARATOR.'negative-repository';
    $repository = createDocumentationSandbox($sandboxRoot, $manifest['source']['inputs']);
    $binary = $repository->path('bin/pulsar');
    $source = file_get_contents($binary);
    file_put_contents($binary, str_replace('// Utility commands', '// Removed category', $source));

    expect(fn () => (new CommandExtractor($repository))->registrations())
        ->toThrow(ManifestException::class, 'unclassified');

    file_put_contents($binary, str_replace(
        '$app->addCommand(new InstallCommand());',
        '$app->addCommand(new PingCommand());',
        $source,
    ));

    expect(fn () => (new CommandExtractor($repository))->registrations())
        ->toThrow(ManifestException::class, 'duplicate');

    file_put_contents($binary, $source);
    unlink($repository->path('src/stubs/action.stub'));

    expect(fn () => (new ManifestBuilder($repository))->build())
        ->toThrow(ManifestException::class, 'missing stub [action]');
});

it('rejects symlinked owned manifest paths without following them', function () {
    if (! function_exists('symlink')) {
        $this->markTestSkipped('symlinks are unavailable');
    }

    $manifest = documentationManifest();
    $sandboxRoot = $this->tempDir.DIRECTORY_SEPARATOR.'symlink-repository';
    $repository = createDocumentationSandbox($sandboxRoot, $manifest['source']['inputs']);
    $target = $repository->path('resources/documentation/manifest.json');
    $outside = $this->tempDir.DIRECTORY_SEPARATOR.'outside-manifest.json';
    file_put_contents($outside, "outside\n");
    symlink($outside, $target);

    expect(fn () => (new ManifestTool($repository))->run('check'))
        ->toThrow(ManifestException::class, 'must not be a symlink')
        ->and(file_get_contents($outside))->toBe("outside\n");
});
