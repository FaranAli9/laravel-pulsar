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

/**
 * @return array{exit: int, stdout: string, stderr: string}
 */
function runDocumentationTool(Repository $repository, string $action): array
{
    $process = proc_open(
        [PHP_BINARY, $repository->path('tools/documentation-manifest.php'), $action],
        [
            1 => ['pipe', 'w'],
            2 => ['pipe', 'w'],
        ],
        $pipes,
        $repository->root(),
    );

    if (! is_resource($process)) {
        throw new RuntimeException('Unable to start the copied documentation manifest tool');
    }

    $stdout = stream_get_contents($pipes[1]);
    $stderr = stream_get_contents($pipes[2]);
    fclose($pipes[1]);
    fclose($pipes[2]);

    return [
        'exit' => proc_close($process),
        'stdout' => is_string($stdout) ? $stdout : '',
        'stderr' => is_string($stderr) ? $stderr : '',
    ];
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
        ->and($generators['domain']['outputPatterns'])->toBe([
            'app/Pulsar/Domain/{Domain}/.gitkeep',
        ])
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
    $path = dirname(__DIR__).DIRECTORY_SEPARATOR.'Fixtures'.DIRECTORY_SEPARATOR.'Documentation'
        .DIRECTORY_SEPARATOR.'negative-cases.json';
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
        'Module must retain',
    ],
    'Module layer' => [
        function (array &$manifest): void {
            foreach ($manifest['types'] as &$type) {
                if ($type['id'] === 'module') {
                    $type['layer'] = 'domain';
                }
            }
        },
        'Module must retain',
    ],
    'Module path' => [
        function (array &$manifest): void {
            foreach ($manifest['types'] as &$type) {
                if ($type['id'] === 'module') {
                    $type['pathPattern'] = 'app/Pulsar/Services/{Service}/Modules/{Other}';
                }
            }
        },
        'Module must retain',
    ],
    'reciprocal generator relationship' => [
        function (array &$manifest): void {
            $manifest['types'][0]['generator'] = 'adapter';
        },
        'source-backed generator relationship',
    ],
    'duplicate command argument' => [
        function (array &$manifest): void {
            $manifest['commands'][1]['arguments'][] = $manifest['commands'][1]['arguments'][0];
        },
        'duplicate',
    ],
    'credentialed URL' => [
        function (array &$manifest): void {
            $manifest['links']['packageRepository'] = 'https://user@github.com/FaranAli9/laravel-pulsar';
            $manifest['links']['issueTracker'] = $manifest['links']['packageRepository'].'/issues';
        },
        'match pattern',
    ],
    'escaping output pattern' => [
        function (array &$manifest): void {
            $manifest['generators'][0]['outputPatterns'][0] = '../escape.php';
        },
        'match pattern',
    ],
    'escaping type path' => [
        function (array &$manifest): void {
            $manifest['types'][0]['pathPattern'] = '../escape';
        },
        'match pattern',
    ],
    'drive-absolute output pattern' => [
        function (array &$manifest): void {
            $manifest['generators'][0]['outputPatterns'][0] = 'C:/escape.php';
        },
        'match pattern',
    ],
    'provenance omitted from source inputs' => [
        function (array &$manifest): void {
            $manifest['generators'][0]['evidence'][] = 'CLAUDE.md';
            $manifest['types'][0]['evidence'][] = 'CLAUDE.md';
            sort($manifest['generators'][0]['evidence'], SORT_STRING);
            sort($manifest['types'][0]['evidence'], SORT_STRING);
        },
        'absent from source inputs',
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
        'outside the package PHP constraint',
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
    'duplicate Laravel PHP row' => [
        function (Repository $repository): void {
            $row = "          - laravel: '12'\n            testbench: '^10.0'\n            php: '8.3'";
            replaceDocumentationSource($repository, '.github/workflows/ci.yml', $row, $row."\n".$row);
        },
        'duplicate Laravel [12] / PHP [8.3]',
    ],
    'integration command drift' => [
        function (Repository $repository): void {
            replaceDocumentationSource(
                $repository,
                '.github/workflows/ci.yml',
                'vendor/bin/pest --configuration=phpunit.xml.dist --testsuite=Integration',
                'vendor/bin/pest --configuration=phpunit.xml.dist --testsuite=Pulsar',
            );
        },
        'execute the committed Integration testsuite',
    ],
    'integration testsuite drift' => [
        function (Repository $repository): void {
            replaceDocumentationSource(
                $repository,
                'phpunit.xml.dist',
                '<testsuite name="Integration">',
                '<testsuite name="Compatibility">',
            );
        },
        'map the Integration testsuite',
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
        ->and($first)->toBe(file_get_contents(
            dirname(__DIR__, 2).DIRECTORY_SEPARATOR.'resources'.DIRECTORY_SEPARATOR.'documentation'
                .DIRECTORY_SEPARATOR.'manifest.json',
        ));

    $changed = json_decode($first, true, 512, JSON_THROW_ON_ERROR);
    $changed['commands'][0]['description'] .= ' changed';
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

it('reconstructs from a clean copied checkout and ignores owned runtime artifacts', function () {
    $source = documentationManifest();
    $sandboxRoot = $this->tempDir.DIRECTORY_SEPARATOR.'clean-documentation-repository';
    $repository = createDocumentationSandbox($sandboxRoot, $source['source']['inputs']);
    $projectRoot = dirname(__DIR__, 2);
    $vendor = $sandboxRoot.DIRECTORY_SEPARATOR.'vendor';
    mkdir($vendor, 0755, true);
    $dependencyAutoload = $projectRoot.DIRECTORY_SEPARATOR.'vendor'.DIRECTORY_SEPARATOR.'autoload.php';
    $sandboxSource = $sandboxRoot.DIRECTORY_SEPARATOR.'src'.DIRECTORY_SEPARATOR;
    $autoload = "<?php\n\nrequire ".var_export($dependencyAutoload, true).";\n\n"
        .'spl_autoload_register(static function (string $class): void {'."\n"
        .'    $prefix = \'Faran\\\\Pulsar\\\\\';'."\n"
        .'    if (! str_starts_with($class, $prefix)) {'."\n"
        .'        return;'."\n"
        .'    }'."\n"
        .'    $relative = substr($class, strlen($prefix));'."\n"
        .'    $path = '.var_export($sandboxSource, true).'.str_replace(\'\\\\\', DIRECTORY_SEPARATOR, $relative).\'.php\';'."\n"
        .'    if (is_file($path)) {'."\n"
        .'        require $path;'."\n"
        .'    }'."\n"
        .'}, true, true);'."\n";
    file_put_contents($vendor.DIRECTORY_SEPARATOR.'autoload.php', $autoload);

    $runtimeArtifacts = [
        'tests/Integration/fixture/bootstrap/cache/packages.php',
        'tests/Integration/fixture/bootstrap/cache/services.php',
        'tests/Integration/fixture/storage/logs/laravel.log',
    ];

    foreach ($runtimeArtifacts as $relative) {
        file_put_contents($repository->path($relative), "runtime artifact\n");
    }

    $result = runDocumentationTool($repository, 'generate');
    $target = $repository->path('resources/documentation/manifest.json');
    $generated = json_decode(file_get_contents($target), true, 512, JSON_THROW_ON_ERROR);

    expect($result['exit'])->toBe(0, $result['stderr'])
        ->and(file_get_contents($target))->toBe(CanonicalJson::encode($source))
        ->and(array_intersect($runtimeArtifacts, $generated['source']['inputs']))->toBe([]);

    replaceDocumentationSource(
        $repository,
        'src/Commands/MakeActionCommand.php',
        'Create a new domain action class',
        'Create a documented domain action class',
    );

    $result = runDocumentationTool($repository, 'generate');
    $regenerated = json_decode(file_get_contents($target), true, 512, JSON_THROW_ON_ERROR);
    $action = array_column($regenerated['commands'], null, 'name')['make:action'];

    expect($result['exit'])->toBe(0, $result['stderr'])
        ->and($action['description'])->toBe('Create a documented domain action class');

    $beforeFailure = file_get_contents($target);
    replaceDocumentationSource(
        $repository,
        'src/Generators/ActionGenerator.php',
        '$filePath = $this->getActionPath();',
        "\$filePath = \$this->getActionPath();\n        unlink(getcwd().DIRECTORY_SEPARATOR.'bootstrap'.DIRECTORY_SEPARATOR.'providers.php');",
    );

    $result = runDocumentationTool($repository, 'generate');

    expect($result['exit'])->toBe(1)
        ->and($result['stderr'])->toContain('unexpectedly removed fixture file [bootstrap/providers.php]')
        ->and(file_get_contents($target))->toBe($beforeFailure);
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
        ->and(glob(dirname($target).DIRECTORY_SEPARATOR.'.manifest.json.*'))->toBe([]);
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

it('rejects a documentation directory reached through a symlinked ancestor', function () {
    if (! function_exists('symlink')) {
        $this->markTestSkipped('symlinks are unavailable');
    }

    $manifest = documentationManifest();
    $sandboxRoot = $this->tempDir.DIRECTORY_SEPARATOR.'symlinked-directory-repository';
    $repository = createDocumentationSandbox($sandboxRoot, $manifest['source']['inputs']);
    $directory = $repository->path('resources/documentation');
    $outside = $this->tempDir.DIRECTORY_SEPARATOR.'outside-documentation';
    rename($directory, $outside);
    file_put_contents($outside.DIRECTORY_SEPARATOR.'manifest.json', "outside\n");
    symlink($outside, $directory);

    expect(fn () => (new ManifestTool($repository))->run('generate'))
        ->toThrow(ManifestException::class, 'real in-repository directory')
        ->and(file_get_contents($outside.DIRECTORY_SEPARATOR.'manifest.json'))->toBe("outside\n");
});
