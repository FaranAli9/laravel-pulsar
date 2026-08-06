<?php

namespace Faran\Pulsar\Internal\Documentation;

use Faran\Pulsar\Generators\Generator;
use ReflectionClass;

/**
 * @internal
 */
final class GeneratorExtractor
{
    public function __construct(
        private readonly Repository $repository,
        private readonly CommandExtractor $commands,
        private readonly GeneratorProbe $probe,
    ) {}

    /**
     * @return list<array<string, mixed>>
     */
    public function definitions(): array
    {
        $commandDefinitions = $this->commands->definitions();
        $commandByGenerator = [];

        foreach ($commandDefinitions as $command) {
            $source = $this->repository->read($command['source']);
            preg_match_all(
                '/^use\s+(Faran\\\\Pulsar\\\\Generators\\\\[A-Za-z]+Generator);$/m',
                $source,
                $matches,
            );

            foreach (array_values(array_unique($matches[1])) as $generatorClass) {
                if (isset($commandByGenerator[$generatorClass])) {
                    throw ManifestException::at('/generators/command', "generator [{$generatorClass}] is owned by multiple commands");
                }

                $commandByGenerator[$generatorClass] = $command;
            }
        }

        $stubBasenames = array_map(
            static fn (string $path): string => basename($path, '.stub'),
            $this->repository->files('src/stubs', '.stub'),
        );
        $definitions = [];
        $referencedStubs = [];

        foreach ($this->repository->files('src/Generators', 'Generator.php') as $sourcePath) {
            if ($sourcePath === 'src/Generators/Generator.php') {
                continue;
            }

            $class = 'Faran\\Pulsar\\Generators\\'.basename($sourcePath, '.php');

            if (! class_exists($class)) {
                throw ManifestException::at('/generators/class', "generator source [{$sourcePath}] is not autoloadable");
            }

            $reflection = new ReflectionClass($class);

            if ($reflection->isAbstract() || ! $reflection->isSubclassOf(Generator::class)) {
                throw ManifestException::at('/generators/class', "[{$class}] must be a concrete Generator subclass");
            }

            $id = $this->id($reflection->getShortName());
            $command = $commandByGenerator[$class] ?? null;

            if ($command === null) {
                throw ManifestException::at('/generators/command', "generator [{$class}] is orphaned from a registered command");
            }

            $stubPaths = $this->stubPaths($sourcePath, $stubBasenames);
            $referencedStubs = array_merge($referencedStubs, $stubPaths);
            $outputPatterns = $this->probe->outputPatterns($id);
            $layer = $this->layer($outputPatterns);
            $type = in_array($id, ['install', 'context', 'skill'], true)
                ? null
                : ($id === 'exception' ? 'domain-exception' : $id);
            $evidence = [$sourcePath, $command['source'], ...$stubPaths];
            $testPath = 'tests/Feature/'.$reflection->getShortName().'Test.php';

            if (is_file($this->repository->path($testPath))) {
                $evidence[] = $testPath;
            }

            $evidence = array_values(array_unique($evidence));
            sort($evidence, SORT_STRING);
            $definitions[] = [
                'id' => $id,
                'class' => $class,
                'source' => $sourcePath,
                'command' => $command['name'],
                'type' => $type,
                'layer' => $layer,
                'outputPatterns' => $outputPatterns,
                'stubPaths' => $stubPaths,
                'evidence' => $evidence,
            ];
        }

        sort($stubBasenames, SORT_STRING);
        $referencedStubs = array_values(array_unique(array_map(
            static fn (string $path): string => basename($path, '.stub'),
            $referencedStubs,
        )));
        sort($referencedStubs, SORT_STRING);

        if ($referencedStubs !== $stubBasenames) {
            $missing = array_values(array_diff($stubBasenames, $referencedStubs));
            $extra = array_values(array_diff($referencedStubs, $stubBasenames));
            throw ManifestException::at(
                '/generators/stubPaths',
                'stub coverage mismatch; unreferenced='.implode(',', $missing).'; missing='.implode(',', $extra),
            );
        }

        usort($definitions, static fn (array $left, array $right): int => strcmp($left['id'], $right['id']));

        return $definitions;
    }

    private function id(string $shortName): string
    {
        $base = preg_replace('/Generator$/', '', $shortName) ?? $shortName;
        $id = strtolower(preg_replace('/(?<!^)[A-Z]/', '-$0', $base) ?? $base);

        if ($id === '') {
            throw ManifestException::at('/generators/id', "unable to derive generator ID from [{$shortName}]");
        }

        return $id;
    }

    /**
     * @param  list<string>  $stubBasenames
     * @return list<string>
     */
    private function stubPaths(string $sourcePath, array $stubBasenames): array
    {
        $tokens = token_get_all($this->repository->read($sourcePath));
        $candidates = [];
        $variables = [];

        foreach ($tokens as $index => $token) {
            if (! is_array($token) || $token[0] !== T_STRING || $token[1] !== 'getStubPath') {
                continue;
            }

            $open = $this->nextToken($tokens, $index + 1, '(');

            if ($open === null) {
                throw ManifestException::at('/generators/stubPaths', "unsupported getStubPath() shape in [{$sourcePath}]");
            }

            $depth = 0;

            for ($cursor = $open, $count = count($tokens); $cursor < $count; $cursor++) {
                $part = $tokens[$cursor];

                if ($part === '(') {
                    $depth++;

                    continue;
                }

                if ($part === ')') {
                    $depth--;

                    if ($depth === 0) {
                        break;
                    }

                    continue;
                }

                if (is_array($part) && $part[0] === T_CONSTANT_ENCAPSED_STRING) {
                    $candidates[] = stripcslashes(substr($part[1], 1, -1));
                } elseif (is_array($part) && $part[0] === T_VARIABLE && $part[1] !== '$this') {
                    $variables[] = $part[1];
                }
            }
        }

        foreach (array_values(array_unique($variables)) as $variable) {
            foreach ($tokens as $index => $token) {
                if (! is_array($token) || $token[0] !== T_VARIABLE || $token[1] !== $variable) {
                    continue;
                }

                $equals = $this->nextToken($tokens, $index + 1, '=');

                if ($equals === null) {
                    continue;
                }

                for ($cursor = $equals + 1, $count = count($tokens); $cursor < $count && $tokens[$cursor] !== ';'; $cursor++) {
                    $part = $tokens[$cursor];

                    if (is_array($part) && $part[0] === T_CONSTANT_ENCAPSED_STRING) {
                        $candidates[] = stripcslashes(substr($part[1], 1, -1));
                    }
                }
            }
        }

        $paths = [];

        foreach ($candidates as $value) {
            if (! in_array($value, $stubBasenames, true)) {
                throw ManifestException::at('/generators/stubPaths', "generator [{$sourcePath}] references missing stub [{$value}]");
            }

            $paths[] = 'src/stubs/'.$value.'.stub';
        }

        $paths = array_values(array_unique($paths));
        sort($paths, SORT_STRING);

        return $paths;
    }

    /**
     * @param  list<array{0: int, 1: string, 2: int}|string>  $tokens
     */
    private function nextToken(array $tokens, int $start, string $needle): ?int
    {
        for ($index = $start, $count = count($tokens); $index < $count; $index++) {
            $token = $tokens[$index];

            if ($token === $needle) {
                return $index;
            }

            if (is_array($token) && ! in_array($token[0], [T_WHITESPACE, T_COMMENT, T_DOC_COMMENT], true)) {
                return null;
            }
        }

        return null;
    }

    /**
     * @param  list<string>  $patterns
     */
    private function layer(array $patterns): ?string
    {
        $layers = [];

        foreach ($patterns as $pattern) {
            foreach ([
                'app/Pulsar/Services/' => 'service',
                'app/Pulsar/Domain/' => 'domain',
                'app/Pulsar/Infrastructure/' => 'infrastructure',
            ] as $prefix => $layer) {
                if (str_starts_with($pattern, $prefix)) {
                    $layers[] = $layer;
                }
            }
        }

        $layers = array_values(array_unique($layers));

        if (count($layers) > 1) {
            throw ManifestException::at('/generators/layer', 'one generator produced outputs in multiple architectural layers');
        }

        return $layers[0] ?? null;
    }
}
