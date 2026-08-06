<?php

namespace Faran\Pulsar\Internal\Documentation;

use Composer\Semver\Semver;
use Faran\Pulsar\Pulsar;
use Symfony\Component\Yaml\Yaml;

/**
 * @internal
 */
final class ManifestBuilder
{
    /** @var array<string, string> */
    private const DOCUMENTS = [
        'readme' => 'README.md',
        'architecture' => 'ARCHITECTURE.md',
        'upgrading' => 'UPGRADING.md',
        'changelog' => 'CHANGELOG.md',
        'testing' => 'TESTING.md',
        'architecture-preset' => 'presets/PulsarArchitectureTest.php',
        'integration-bootstrap' => 'tests/Integration/BootstrapIntegrationTest.php',
        'integration-inertia' => 'tests/Integration/InertiaDeliveryTest.php',
        'integration-fixture' => 'tests/Integration/fixture/composer.json',
        'ci' => '.github/workflows/ci.yml',
    ];

    private readonly CommandExtractor $commands;

    private readonly GeneratorExtractor $generators;

    public function __construct(private readonly Repository $repository)
    {
        $this->commands = new CommandExtractor($repository);
        $this->generators = new GeneratorExtractor($repository, $this->commands, new GeneratorProbe);
    }

    /**
     * @return array<string, mixed>
     */
    public function build(): array
    {
        $commands = $this->commands->definitions();
        $generators = $this->generators->definitions();
        $inputs = $this->sourceInputs();
        $composer = $this->repository->json('composer.json');

        return [
            '$schema' => './manifest.schema.json',
            'schemaVersion' => 1,
            'source' => [
                'revisionKind' => 'content-sha256',
                'revision' => 'sha256:'.$this->contentRevision($inputs),
                'inputs' => $inputs,
            ],
            'package' => $this->package($composer),
            'links' => $this->links($composer),
            'compatibility' => $this->compatibility($composer),
            'layers' => $this->layers(),
            'workflowMethods' => $this->workflowMethods(),
            'commands' => $commands,
            'generators' => $generators,
            'types' => $this->types($generators),
            'documents' => $this->documents(),
        ];
    }

    /**
     * @param  array<string, mixed>  $composer
     * @return array<string, mixed>
     */
    private function package(array $composer): array
    {
        $name = $composer['name'] ?? null;
        $constraint = $composer['require']['php'] ?? null;

        if (! is_string($name) || ! is_string($constraint)) {
            throw ManifestException::at('/package', 'composer.json must declare package name and PHP constraint');
        }

        return [
            'name' => $name,
            'version' => Pulsar::VERSION,
            'php' => [
                'constraint' => $constraint,
                'minimum' => $this->minimumVersion($constraint),
            ],
        ];
    }

    /**
     * @param  array<string, mixed>  $composer
     * @return array<string, string>
     */
    private function links(array $composer): array
    {
        $homepage = $composer['homepage'] ?? null;
        $docs = $composer['support']['docs'] ?? null;

        if (! is_string($homepage) || $homepage !== $docs) {
            throw ManifestException::at('/links/documentationSite', 'composer homepage and support.docs must be identical strings');
        }

        $links = [
            'packageRepository' => $composer['support']['source'] ?? null,
            'issueTracker' => $composer['support']['issues'] ?? null,
            'documentationSite' => $homepage,
            'documentationRepository' => $composer['extra']['pulsar']['documentation-repository'] ?? null,
        ];

        foreach ($links as $role => $url) {
            if (! is_string($url) || $url === '') {
                throw ManifestException::at('/links/'.$role, 'Composer metadata is missing the required link role');
            }
        }

        /** @var array<string, string> $links */
        return $links;
    }

    /**
     * @param  array<string, mixed>  $composer
     * @return array<string, mixed>
     */
    private function compatibility(array $composer): array
    {
        $workflowPath = $this->repository->path('.github/workflows/ci.yml');
        $workflow = Yaml::parseFile($workflowPath);

        if (! is_array($workflow)) {
            throw ManifestException::at('/compatibility', 'CI workflow must parse to a YAML mapping');
        }

        $unitVersions = $workflow['jobs']['test']['strategy']['matrix']['php'] ?? null;
        $rows = $workflow['jobs']['integration']['strategy']['matrix']['include'] ?? null;

        if (! is_array($unitVersions) || ! is_array($rows) || $unitVersions === [] || $rows === []) {
            throw ManifestException::at('/compatibility', 'CI workflow is missing the unit PHP matrix or integration rows');
        }

        $testedPhpVersions = array_map(static fn (mixed $version): string => (string) $version, $unitVersions);
        $this->sortVersions($testedPhpVersions);
        $laravel = [];
        $requiredTestbench = $composer['require-dev']['orchestra/testbench'] ?? null;

        if (! is_string($requiredTestbench)) {
            throw ManifestException::at('/compatibility/laravel', 'Composer must declare the Testbench development constraint');
        }

        foreach ($rows as $index => $row) {
            if (! is_array($row)
                || ! isset($row['laravel'], $row['testbench'], $row['php'])
                || ! is_string($row['testbench'])) {
                throw ManifestException::at('/compatibility/laravel/'.(string) $index, 'integration matrix row is incomplete');
            }

            $major = (int) $row['laravel'];
            $php = (string) $row['php'];
            $constraint = $row['testbench'];
            $testbenchMajor = $this->minimumVersion($constraint);

            if (! Semver::satisfies($testbenchMajor, $requiredTestbench)) {
                throw ManifestException::at('/compatibility/laravel/'.(string) $index, 'integration Testbench row is outside require-dev');
            }

            if (isset($laravel[$major]) && $laravel[$major]['testbenchConstraint'] !== $constraint) {
                throw ManifestException::at('/compatibility/laravel', "Laravel [{$major}] has conflicting Testbench constraints");
            }

            $laravel[$major] ??= [
                'major' => $major,
                'testbenchConstraint' => $constraint,
                'phpVersions' => [],
            ];
            $laravel[$major]['phpVersions'][] = $php;
        }

        ksort($laravel, SORT_NUMERIC);

        foreach ($laravel as &$row) {
            $row['phpVersions'] = array_values(array_unique($row['phpVersions']));
            $this->sortVersions($row['phpVersions']);
        }
        unset($row);

        return [
            'testedPhpVersions' => array_values(array_unique($testedPhpVersions)),
            'laravel' => array_values($laravel),
            'evidence' => [
                '.github/workflows/ci.yml',
                'composer.json',
                'composer.lock',
                'phpunit.xml.dist',
                'tests/Integration/BootstrapIntegrationTest.php',
                'tests/Integration/InertiaDeliveryTest.php',
                'tests/Integration/fixture/composer.json',
            ],
        ];
    }

    /**
     * @return list<array<string, mixed>>
     */
    private function layers(): array
    {
        return [
            [
                'id' => 'service',
                'name' => 'Service',
                'rootPattern' => 'app/Pulsar/Services/{Service}',
                'evidence' => ['ARCHITECTURE.md', 'README.md', 'src/stubs/context.stub', 'src/stubs/skill.stub'],
            ],
            [
                'id' => 'domain',
                'name' => 'Domain',
                'rootPattern' => 'app/Pulsar/Domain/{Domain}',
                'evidence' => ['ARCHITECTURE.md', 'README.md', 'src/stubs/context.stub', 'src/stubs/skill.stub'],
            ],
            [
                'id' => 'infrastructure',
                'name' => 'Infrastructure',
                'rootPattern' => 'app/Pulsar/Infrastructure/{Area}',
                'evidence' => ['ARCHITECTURE.md', 'README.md', 'src/stubs/context.stub', 'src/stubs/skill.stub'],
            ],
        ];
    }

    /**
     * @return list<array<string, mixed>>
     */
    private function workflowMethods(): array
    {
        $methods = [];

        foreach (['action', 'operation', 'query', 'use-case'] as $type) {
            $stubPath = 'src/stubs/'.$type.'.stub';
            $stub = $this->repository->read($stubPath);

            if (preg_match('/public\s+function\s+([A-Za-z_][A-Za-z0-9_]*)\s*\(/', $stub, $match) !== 1) {
                throw ManifestException::at('/workflowMethods/'.$type, "stub [{$stubPath}] has no public workflow method");
            }

            $methods[] = [
                'type' => $type,
                'method' => $match[1],
                'stubPath' => $stubPath,
                'evidence' => [
                    'ARCHITECTURE.md',
                    'README.md',
                    $stubPath,
                    'tests/Feature/DocumentationConsistencyTest.php',
                ],
            ];
        }

        usort($methods, static fn (array $left, array $right): int => strcmp($left['type'], $right['type']));

        return $methods;
    }

    /**
     * @param  list<array<string, mixed>>  $generators
     * @return list<array<string, mixed>>
     */
    private function types(array $generators): array
    {
        $types = [[
            'id' => 'module',
            'name' => 'Module',
            'layer' => 'service',
            'pathPattern' => 'app/Pulsar/Services/{Service}/Modules/{Module}',
            'command' => null,
            'generator' => null,
            'workflowMethod' => null,
            'evidence' => ['ARCHITECTURE.md', 'README.md', 'src/stubs/context.stub', 'src/stubs/skill.stub'],
        ]];

        foreach ($generators as $generator) {
            if ($generator['type'] === null) {
                continue;
            }

            $type = $generator['type'];
            $types[] = [
                'id' => $type,
                'name' => $this->typeName($type),
                'layer' => $generator['layer'],
                'pathPattern' => $this->typePath($generator),
                'command' => $generator['command'],
                'generator' => $generator['id'],
                'workflowMethod' => in_array($type, ['action', 'operation', 'query', 'use-case'], true)
                    ? 'execute'
                    : null,
                'evidence' => $generator['evidence'],
            ];
        }

        usort($types, static fn (array $left, array $right): int => strcmp($left['id'], $right['id']));

        return $types;
    }

    /**
     * @param  array<string, mixed>  $generator
     */
    private function typePath(array $generator): string
    {
        if ($generator['id'] === 'service') {
            return 'app/Pulsar/Services/{Service}';
        }

        if ($generator['id'] === 'domain') {
            return 'app/Pulsar/Domain/{Domain}';
        }

        foreach ($generator['outputPatterns'] as $pattern) {
            if (str_ends_with($pattern, '.php')) {
                return $pattern;
            }
        }

        return $generator['outputPatterns'][0];
    }

    private function typeName(string $id): string
    {
        return match ($id) {
            'dto' => 'DTO',
            'use-case' => 'UseCase',
            'value-object' => 'Value Object',
            'domain-exception' => 'Domain Exception',
            default => implode(' ', array_map('ucfirst', explode('-', $id))),
        };
    }

    /**
     * @return list<array{id: string, path: string}>
     */
    private function documents(): array
    {
        $documents = [];

        foreach (self::DOCUMENTS as $id => $path) {
            $this->repository->read($path);
            $documents[] = ['id' => $id, 'path' => $path];
        }

        usort($documents, static fn (array $left, array $right): int => strcmp($left['id'], $right['id']));

        return $documents;
    }

    /**
     * @return list<string>
     */
    private function sourceInputs(): array
    {
        $inputs = [
            '.github/workflows/ci.yml',
            'ARCHITECTURE.md',
            'CHANGELOG.md',
            'README.md',
            'TESTING.md',
            'UPGRADING.md',
            'bin/pulsar',
            'composer.json',
            'composer.lock',
            'phpunit.xml.dist',
            'presets/PulsarArchitectureTest.php',
            'resources/documentation/manifest.schema.json',
            'src/Pulsar.php',
            'src/Traits/Finder.php',
            'tests/Integration/fixture/composer.json',
            'tools/documentation-manifest.php',
        ];

        foreach (['src/Commands', 'src/Generators', 'src/Internal/Documentation', 'src/stubs', 'tests'] as $directory) {
            $inputs = array_merge($inputs, $this->repository->files($directory));
        }

        $inputs = array_values(array_unique(array_filter(
            $inputs,
            static fn (string $path): bool => $path !== 'resources/documentation/manifest.json',
        )));
        sort($inputs, SORT_STRING);

        foreach ($inputs as $input) {
            $this->repository->read($input);
        }

        return $inputs;
    }

    /**
     * @param  list<string>  $inputs
     */
    private function contentRevision(array $inputs): string
    {
        $context = hash_init('sha256');

        foreach ($inputs as $path) {
            $bytes = $this->repository->read($path);
            hash_update($context, $path."\0".strlen($bytes)."\0".$bytes."\0");
        }

        return hash_final($context);
    }

    private function minimumVersion(string $constraint): string
    {
        preg_match_all('/\d+(?:\.\d+){0,2}/', $constraint, $matches);
        $minimumMajor = 0;

        if ($matches[0] !== []) {
            $minimumMajor = min(array_map(static fn (string $version): int => (int) explode('.', $version)[0], $matches[0]));
        }

        for ($major = $minimumMajor; $major <= 30; $major++) {
            for ($minor = 0; $minor <= 99; $minor++) {
                for ($patch = 0; $patch <= 99; $patch++) {
                    $candidate = "{$major}.{$minor}.{$patch}";

                    if (Semver::satisfies($candidate, $constraint)) {
                        return $candidate;
                    }
                }
            }
        }

        throw ManifestException::at('/package/php/constraint', "unable to calculate a stable minimum for [{$constraint}]");
    }

    /**
     * @param  list<string>  $versions
     */
    private function sortVersions(array &$versions): void
    {
        usort(
            $versions,
            static fn (string $left, string $right): int => version_compare($left, $right),
        );
    }
}
