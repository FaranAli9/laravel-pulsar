<?php

namespace Faran\Pulsar\Internal\Documentation;

use Faran\Pulsar\Generators\ActionGenerator;
use Faran\Pulsar\Generators\AdapterGenerator;
use Faran\Pulsar\Generators\CommandGenerator;
use Faran\Pulsar\Generators\ContextGenerator;
use Faran\Pulsar\Generators\ContractGenerator;
use Faran\Pulsar\Generators\ControllerGenerator;
use Faran\Pulsar\Generators\DomainGenerator;
use Faran\Pulsar\Generators\DtoGenerator;
use Faran\Pulsar\Generators\EnumGenerator;
use Faran\Pulsar\Generators\EventGenerator;
use Faran\Pulsar\Generators\ExceptionGenerator;
use Faran\Pulsar\Generators\InstallGenerator;
use Faran\Pulsar\Generators\JobGenerator;
use Faran\Pulsar\Generators\ListenerGenerator;
use Faran\Pulsar\Generators\MailableGenerator;
use Faran\Pulsar\Generators\ModelGenerator;
use Faran\Pulsar\Generators\NotificationGenerator;
use Faran\Pulsar\Generators\OperationGenerator;
use Faran\Pulsar\Generators\PolicyGenerator;
use Faran\Pulsar\Generators\QueryGenerator;
use Faran\Pulsar\Generators\RequestGenerator;
use Faran\Pulsar\Generators\ResourceGenerator;
use Faran\Pulsar\Generators\ServiceGenerator;
use Faran\Pulsar\Generators\SkillGenerator;
use Faran\Pulsar\Generators\UseCaseGenerator;
use Faran\Pulsar\Generators\ValueObjectGenerator;
use FilesystemIterator;
use RecursiveDirectoryIterator;
use RecursiveIteratorIterator;
use SplFileInfo;
use Throwable;

/**
 * @internal
 */
final class GeneratorProbe
{
    private const SERVICE = 'DocumentationService';

    private const MODULE = 'DocumentationModule';

    private const DOMAIN = 'DocumentationDomain';

    private const AREA = 'DocumentationArea';

    private const NAME = 'DocumentationName';

    private const CUSTOM_PATH = 'DocumentationCustomPath';

    /**
     * @return list<string>
     */
    public function outputPatterns(string $id): array
    {
        $patterns = [];

        foreach ($this->variants($id) as $variant) {
            foreach ($this->run($id, $variant) as $path) {
                $patterns[] = $this->normalize($path, $id);
            }
        }

        $patterns = array_values(array_unique($patterns));
        sort($patterns, SORT_STRING);

        if ($patterns === []) {
            throw ManifestException::at('/generators/outputPatterns', "generator [{$id}] produced no probe output");
        }

        return $patterns;
    }

    /**
     * @return list<string>
     */
    private function variants(string $id): array
    {
        return match ($id) {
            'context', 'skill' => ['default', 'custom'],
            'controller', 'resource', 'service', 'policy', 'listener' => ['default', 'variant'],
            default => ['default'],
        };
    }

    /**
     * @return list<string>
     */
    private function run(string $id, string $variant): array
    {
        $temporary = tempnam(sys_get_temp_dir(), 'pulsar-documentation-probe-');

        if ($temporary === false || ! unlink($temporary) || ! mkdir($temporary, 0700)) {
            throw ManifestException::at('/generators/outputPatterns', 'unable to create an owned generator probe directory');
        }

        $root = realpath($temporary);

        if ($root === false || ! str_starts_with($root, rtrim((string) realpath(sys_get_temp_dir()), DIRECTORY_SEPARATOR).DIRECTORY_SEPARATOR)) {
            throw ManifestException::at('/generators/outputPatterns', 'generator probe directory escaped the system temporary root');
        }

        $original = getcwd();

        try {
            $this->createFixture($root);
            if ($id !== 'service') {
                $this->createServiceFixture($root);
            }
            $before = $this->snapshot($root);

            if (! chdir($root)) {
                throw ManifestException::at('/generators/outputPatterns', 'unable to enter the owned generator probe directory');
            }

            $this->generate($id, $variant);
            $after = $this->snapshot($root);
            $changed = [];

            foreach (array_keys($before) as $path) {
                if (! array_key_exists($path, $after)) {
                    throw ManifestException::at(
                        '/generators/outputPatterns',
                        "probe [{$id}:{$variant}] unexpectedly removed fixture file [{$path}]",
                    );
                }
            }

            foreach ($after as $path => $hash) {
                if (! isset($before[$path]) || $before[$path] !== $hash) {
                    $changed[] = $path;
                }
            }

            return $changed;
        } catch (Throwable $exception) {
            if ($exception instanceof ManifestException) {
                throw $exception;
            }

            throw ManifestException::at(
                '/generators/outputPatterns',
                "probe [{$id}:{$variant}] failed: {$exception->getMessage()}",
            );
        } finally {
            if (is_string($original)) {
                chdir($original);
            }

            $this->deleteOwnedDirectory($root);
        }
    }

    private function createFixture(string $root): void
    {
        foreach ([
            'app/Pulsar/Services',
            'app/Pulsar/Domain/'.self::DOMAIN,
            'app/Pulsar/Infrastructure',
            'bootstrap',
        ] as $directory) {
            $path = $root.DIRECTORY_SEPARATOR.str_replace('/', DIRECTORY_SEPARATOR, $directory);

            if (! mkdir($path, 0755, true) && ! is_dir($path)) {
                throw ManifestException::at('/generators/outputPatterns', "unable to create fixture directory [{$directory}]");
            }
        }

        $composer = [
            'name' => 'pulsar/documentation-probe',
            'type' => 'project',
            'autoload' => ['psr-4' => ['App\\' => 'app/']],
        ];

        $this->write($this->fixturePath($root, 'composer.json'), json_encode($composer, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES)."\n");
        $this->write($this->fixturePath($root, 'artisan'), "<?php\n");
        $this->write($this->fixturePath($root, 'bootstrap/providers.php'), "<?php\n\nreturn [\n];\n");
        $this->write(
            $this->fixturePath($root, 'bootstrap/app.php'),
            "<?php\n\nuse Illuminate\\Foundation\\Application;\n\nreturn Application::configure(basePath: dirname(__DIR__))\n    ->create();\n",
        );
    }

    private function createServiceFixture(string $root): void
    {
        foreach (['Providers', 'Routes'] as $directory) {
            $path = $this->fixturePath(
                $root,
                'app/Pulsar/Services/'.self::SERVICE.'/'.$directory,
            );

            if (! mkdir($path, 0755, true) && ! is_dir($path)) {
                throw ManifestException::at('/generators/outputPatterns', 'unable to create the probe Service fixture');
            }
        }
    }

    private function generate(string $id, string $variant): void
    {
        match ($id) {
            'action' => (new ActionGenerator(self::NAME, self::DOMAIN))->generate(),
            'adapter' => (new AdapterGenerator(self::NAME, self::AREA, 'DocumentationContract', self::DOMAIN))->generate(),
            'command' => (new CommandGenerator(self::NAME, self::MODULE, self::SERVICE, 'documentation:probe'))->generate(),
            'context' => (new ContextGenerator(false, $variant === 'custom' ? self::CUSTOM_PATH : null))->generate(),
            'contract' => (new ContractGenerator(self::NAME, self::DOMAIN))->generate(),
            'controller' => (new ControllerGenerator(self::NAME, self::MODULE, self::SERVICE, $variant === 'variant'))->generate(),
            'domain' => (new DomainGenerator(self::NAME))->generate(),
            'dto' => (new DtoGenerator(self::NAME, self::DOMAIN))->generate(),
            'enum' => (new EnumGenerator(self::NAME, self::DOMAIN))->generate(),
            'event' => (new EventGenerator(self::NAME, self::DOMAIN))->generate(),
            'exception' => (new ExceptionGenerator(self::NAME, self::DOMAIN))->generate(),
            'install' => (new InstallGenerator)->generate(),
            'job' => (new JobGenerator(self::NAME, self::MODULE, self::SERVICE))->generate(),
            'listener' => (new ListenerGenerator(self::NAME, self::DOMAIN, $variant === 'variant' ? 'DocumentationEvent' : null, $variant === 'variant'))->generate(),
            'mailable' => (new MailableGenerator(self::NAME, self::DOMAIN))->generate(),
            'model' => (new ModelGenerator(self::NAME, self::DOMAIN))->generate(),
            'notification' => (new NotificationGenerator(self::NAME, self::DOMAIN))->generate(),
            'operation' => (new OperationGenerator(self::NAME, self::MODULE, self::SERVICE))->generate(),
            'policy' => (new PolicyGenerator(self::NAME, self::DOMAIN, $variant === 'variant' ? 'DocumentationModel' : null))->generate(),
            'query' => (new QueryGenerator(self::NAME, self::DOMAIN))->generate(),
            'request' => (new RequestGenerator(self::NAME, self::MODULE, self::SERVICE))->generate(),
            'resource' => (new ResourceGenerator(self::NAME, self::MODULE, self::SERVICE, $variant === 'variant'))->generate(),
            'service' => (new ServiceGenerator(self::SERVICE, $variant === 'variant'))->generate(),
            'skill' => (new SkillGenerator(false, $variant === 'custom' ? self::CUSTOM_PATH : null))->generate(),
            'use-case' => (new UseCaseGenerator(self::NAME, self::MODULE, self::SERVICE))->generate(),
            'value-object' => (new ValueObjectGenerator(self::NAME, self::DOMAIN))->generate(),
            default => throw ManifestException::at('/generators/id', "unsupported generator probe [{$id}]"),
        };
    }

    /**
     * @return array<string, string>
     */
    private function snapshot(string $root): array
    {
        $snapshot = [];
        $iterator = new RecursiveIteratorIterator(
            new RecursiveDirectoryIterator($root, FilesystemIterator::SKIP_DOTS),
        );

        /** @var SplFileInfo $entry */
        foreach ($iterator as $entry) {
            if ($entry->isLink()) {
                throw ManifestException::at(
                    '/generators/outputPatterns',
                    'generator probe created an unexpected symlink below its owned root',
                );
            }

            if (! $entry->isFile()) {
                continue;
            }

            $path = str_replace('\\', '/', substr($entry->getPathname(), strlen($root) + 1));
            $hash = hash_file('sha256', $entry->getPathname());

            if (! is_string($hash)) {
                throw ManifestException::at('/generators/outputPatterns', "unable to hash probe output [{$path}]");
            }

            $snapshot[$path] = $hash;
        }

        ksort($snapshot, SORT_STRING);

        return $snapshot;
    }

    private function normalize(string $path, string $id): string
    {
        if ($path === self::CUSTOM_PATH) {
            return '{Path}';
        }

        $path = str_replace(
            [self::SERVICE, self::MODULE, self::DOMAIN, self::AREA, self::NAME],
            ['{Service}', '{Module}', '{Domain}', '{Area}', $id === 'domain' ? '{Domain}' : '{Name}'],
            $path,
        );

        return preg_replace('/bootstrap\/app\.php\.pulsar\.bak(?:\.\d+)?$/', 'bootstrap/app.php.pulsar.bak{.N}', $path) ?? $path;
    }

    private function write(string $path, string|false $contents): void
    {
        if (! is_string($contents) || file_put_contents($path, $contents) === false) {
            throw ManifestException::at('/generators/outputPatterns', "unable to write fixture file [{$path}]");
        }
    }

    private function fixturePath(string $root, string $relative): string
    {
        return $root.DIRECTORY_SEPARATOR.str_replace('/', DIRECTORY_SEPARATOR, $relative);
    }

    private function deleteOwnedDirectory(string $root): void
    {
        $temporaryRoot = realpath(sys_get_temp_dir());

        if ($temporaryRoot === false || ! str_starts_with($root, rtrim($temporaryRoot, DIRECTORY_SEPARATOR).DIRECTORY_SEPARATOR)) {
            throw ManifestException::at('/generators/outputPatterns', 'refused to clean an unowned probe directory');
        }

        $iterator = new RecursiveIteratorIterator(
            new RecursiveDirectoryIterator($root, FilesystemIterator::SKIP_DOTS),
            RecursiveIteratorIterator::CHILD_FIRST,
        );

        /** @var SplFileInfo $entry */
        foreach ($iterator as $entry) {
            $entry->isDir() && ! $entry->isLink()
                ? rmdir($entry->getPathname())
                : unlink($entry->getPathname());
        }

        rmdir($root);
    }
}
