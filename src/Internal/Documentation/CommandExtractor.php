<?php

namespace Faran\Pulsar\Internal\Documentation;

use ReflectionClass;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Input\InputArgument;
use Symfony\Component\Console\Input\InputOption;

/**
 * @internal
 */
final readonly class RegisteredCommand
{
    /**
     * @param  class-string<Command>  $class
     */
    public function __construct(
        public string $class,
        public string $category,
    ) {}
}

/**
 * @internal
 */
final class CommandExtractor
{
    /** @var array<string, string> */
    private const CATEGORY_COMMENTS = [
        'Utility commands' => 'utility',
        'Service layer commands' => 'service',
        'Domain layer commands' => 'domain',
        'Infrastructure layer commands' => 'infrastructure',
        'Publishing commands' => 'publishing',
    ];

    public function __construct(private readonly Repository $repository) {}

    /**
     * @return list<RegisteredCommand>
     */
    public function registrations(): array
    {
        $tokens = token_get_all($this->repository->read('bin/pulsar'));
        $imports = $this->imports($tokens);
        $category = null;
        $registrations = [];

        foreach ($tokens as $index => $token) {
            if (is_array($token) && $token[0] === T_COMMENT) {
                $label = trim(preg_replace('/^\/\//', '', $token[1]) ?? '');

                if (isset(self::CATEGORY_COMMENTS[$label])) {
                    $category = self::CATEGORY_COMMENTS[$label];
                }

                continue;
            }

            if (! is_array($token) || $token[0] !== T_STRING || $token[1] !== 'addCommand') {
                continue;
            }

            if ($category === null) {
                throw ManifestException::at('/commands', 'found an unclassified addCommand() registration in [bin/pulsar]');
            }

            $class = null;
            $seenNew = false;

            for ($cursor = $index + 1, $count = count($tokens); $cursor < $count; $cursor++) {
                $candidate = $tokens[$cursor];

                if ($candidate === ';') {
                    break;
                }

                if (is_array($candidate) && $candidate[0] === T_NEW) {
                    $seenNew = true;

                    continue;
                }

                if ($seenNew && is_array($candidate) && in_array($candidate[0], [T_STRING, T_NAME_QUALIFIED, T_NAME_FULLY_QUALIFIED], true)) {
                    $class = ltrim($candidate[1], '\\');
                    break;
                }
            }

            if ($class === null || str_contains($class, '\\') && str_starts_with($class, 'Faran\\Pulsar\\') === false) {
                throw ManifestException::at('/commands', 'unsupported addCommand() registration shape in [bin/pulsar]');
            }

            $class = $imports[$class] ?? $class;

            if (! class_exists($class) || ! is_subclass_of($class, Command::class)) {
                throw ManifestException::at('/commands', "registered class [{$class}] is not an autoloadable Symfony command");
            }

            /** @var class-string<Command> $class */
            $registrations[] = new RegisteredCommand($class, $category);
        }

        if ($registrations === []) {
            throw ManifestException::at('/commands', 'no Pulsar command registrations were found');
        }

        $this->assertUnique(
            array_map(static fn (RegisteredCommand $registration): string => $registration->class, $registrations),
            '/commands/class',
        );

        return $registrations;
    }

    /**
     * @return list<array<string, mixed>>
     */
    public function definitions(): array
    {
        $definitions = [];

        foreach ($this->registrations() as $registration) {
            $class = $registration->class;
            $reflection = new ReflectionClass($class);

            if (! $reflection->isInstantiable() || $reflection->getConstructor()?->getNumberOfRequiredParameters() > 0) {
                throw ManifestException::at('/commands', "registered command [{$class}] must have a zero-argument constructor");
            }

            /** @var Command $command */
            $command = $reflection->newInstance();
            $name = $command->getName();

            if ($name === null || $name === '') {
                throw ManifestException::at('/commands/name', "registered command [{$class}] has no native name");
            }

            $sourcePath = 'src/Commands/'.$reflection->getShortName().'.php';
            $this->repository->read($sourcePath);

            $arguments = [];

            foreach ($command->getDefinition()->getArguments() as $argument) {
                $arguments[] = $this->argument($argument);
            }

            $options = [];

            foreach ($command->getDefinition()->getOptions() as $option) {
                $options[] = $this->option($option);
            }

            $definitions[] = [
                'name' => $name,
                'category' => $registration->category,
                'description' => $command->getDescription(),
                'synopsis' => $command->getSynopsis(),
                'class' => $class,
                'source' => $sourcePath,
                'arguments' => $arguments,
                'options' => $options,
            ];
        }

        usort($definitions, static fn (array $left, array $right): int => strcmp($left['name'], $right['name']));
        $this->assertUnique(array_column($definitions, 'name'), '/commands/name');

        return $definitions;
    }

    /**
     * @param  list<array{0: int, 1: string, 2: int}|string>  $tokens
     * @return array<string, class-string>
     */
    private function imports(array $tokens): array
    {
        $imports = [];
        $namespaceSeen = false;

        for ($index = 0, $count = count($tokens); $index < $count; $index++) {
            $token = $tokens[$index];

            if (is_array($token) && $token[0] === T_NAMESPACE) {
                $namespaceSeen = true;

                continue;
            }

            if (! is_array($token) || $token[0] !== T_USE || $namespaceSeen) {
                continue;
            }

            $name = '';

            for ($cursor = $index + 1; $cursor < $count && $tokens[$cursor] !== ';'; $cursor++) {
                $part = $tokens[$cursor];

                if (is_array($part) && in_array($part[0], [T_STRING, T_NAME_QUALIFIED, T_NAME_FULLY_QUALIFIED, T_NS_SEPARATOR], true)) {
                    $name .= $part[1];
                } elseif (is_array($part) && $part[0] === T_AS) {
                    throw ManifestException::at('/commands', 'aliased command imports are not supported in [bin/pulsar]');
                }
            }

            if ($name === '') {
                continue;
            }

            $name = ltrim($name, '\\');
            $short = basename(str_replace('\\', '/', $name));
            /** @var class-string $name */
            $imports[$short] = $name;
        }

        return $imports;
    }

    /**
     * @return array{name: string, description: string, mode: string, array: bool, default: mixed}
     */
    private function argument(InputArgument $argument): array
    {
        return [
            'name' => $argument->getName(),
            'description' => $argument->getDescription(),
            'mode' => $argument->isRequired() ? 'required' : 'optional',
            'array' => $argument->isArray(),
            'default' => $argument->getDefault(),
        ];
    }

    /**
     * @return array{name: string, description: string, shortcuts: list<string>, valueMode: string, array: bool, negatable: bool, default: mixed}
     */
    private function option(InputOption $option): array
    {
        $shortcut = $option->getShortcut();
        $shortcuts = is_string($shortcut) && $shortcut !== ''
            ? array_values(array_filter(explode('|', $shortcut), static fn (string $value): bool => $value !== ''))
            : [];
        sort($shortcuts, SORT_STRING);

        return [
            'name' => $option->getName(),
            'description' => $option->getDescription(),
            'shortcuts' => $shortcuts,
            'valueMode' => ! $option->acceptValue()
                ? 'none'
                : ($option->isValueRequired() ? 'required' : 'optional'),
            'array' => $option->isArray(),
            'negatable' => $option->isNegatable(),
            'default' => $option->getDefault(),
        ];
    }

    /**
     * @param  list<string>  $values
     */
    private function assertUnique(array $values, string $pointer): void
    {
        $seen = [];

        foreach ($values as $value) {
            $folded = strtolower($value);

            if (isset($seen[$value]) || isset($seen[$folded])) {
                throw ManifestException::at($pointer, "duplicate or case-folded collision [{$value}]");
            }

            $seen[$value] = true;
            $seen[$folded] = true;
        }
    }
}
