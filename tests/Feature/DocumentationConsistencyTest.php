<?php

use Faran\Pulsar\Internal\Documentation\CommandExtractor;
use Faran\Pulsar\Internal\Documentation\Repository;

describe('Documentation consistency', function () {
    $expectedMethods = [
        'Action' => 'execute',
        'Operation' => 'execute',
        'Query' => 'execute',
        'UseCase' => 'execute',
    ];

    $projectRoot = dirname(__DIR__, 2);

    $readSection = static function (string $path, string $heading): string {
        $content = file_get_contents($path);

        expect($content)->not->toBeFalse();

        $matched = preg_match(
            '/^#{2,3}\s+'.preg_quote($heading, '/').'\s*$\R(?<section>.*?)(?=^#{1,3}\s|\z)/ms',
            $content,
            $matches,
        );

        expect($matched)->toBe(1, "Missing [{$heading}] section in {$path}");

        return $matches['section'];
    };

    $readDocumentedCommands = static function (string $path, string $heading) use ($readSection): array {
        $section = $readSection($path, $heading);
        preg_match_all('/\|\s*`((?:make|publish):[a-z-]+|install|ping)`\s*\|/', $section, $matches);
        $commands = array_values(array_unique($matches[1]));
        sort($commands);

        return $commands;
    };

    $readDocumentedMethods = static function (string $path) use ($readSection): array {
        $section = $readSection($path, 'Generated Method Conventions');
        preg_match_all(
            '/\|\s*(Action|Operation|Query|UseCase)\s*\|\s*`([a-z]+)`\s*\|/',
            $section,
            $matches,
            PREG_SET_ORDER,
        );

        $methods = [];

        foreach ($matches as $match) {
            $methods[$match[1]] = $match[2];
        }

        ksort($methods);

        return $methods;
    };

    it('keeps every published command list aligned with bin/pulsar', function () use (
        $projectRoot,
        $readDocumentedCommands,
    ) {
        $registeredCommands = array_column(
            (new CommandExtractor(new Repository($projectRoot)))->definitions(),
            'name',
        );

        foreach ([
            [$projectRoot.DIRECTORY_SEPARATOR.'README.md', 'Commands Reference'],
            [$projectRoot.DIRECTORY_SEPARATOR.'CLAUDE.md', 'Pulsar Command Reference'],
            [$projectRoot.DIRECTORY_SEPARATOR.'src'.DIRECTORY_SEPARATOR.'stubs'.DIRECTORY_SEPARATOR.'context.stub', 'Commands Reference'],
            [$projectRoot.DIRECTORY_SEPARATOR.'src'.DIRECTORY_SEPARATOR.'stubs'.DIRECTORY_SEPARATOR.'skill.stub', 'Commands Reference'],
        ] as [$path, $heading]) {
            expect($readDocumentedCommands($path, $heading))
                ->toBe($registeredCommands, "Command list drifted in {$path}");
        }

        $agents = file_get_contents($projectRoot.DIRECTORY_SEPARATOR.'AGENTS.md');

        expect($agents)
            ->not->toBeFalse()
            ->toContain('[CLAUDE.md](CLAUDE.md)');
    });

    it('keeps generated workflow methods aligned with documented conventions', function () use (
        $expectedMethods,
        $projectRoot,
        $readDocumentedMethods,
    ) {
        $stubMethods = [];

        foreach ([
            'Action' => 'action',
            'Operation' => 'operation',
            'Query' => 'query',
            'UseCase' => 'use-case',
        ] as $type => $stubName) {
            $stubPath = $projectRoot.DIRECTORY_SEPARATOR.'src'.DIRECTORY_SEPARATOR.'stubs'
                .DIRECTORY_SEPARATOR.$stubName.'.stub';
            $stub = file_get_contents($stubPath);

            expect($stub)->not->toBeFalse();

            $matched = preg_match('/public function\s+([a-zA-Z_][a-zA-Z0-9_]*)\s*\(/', $stub, $methodMatch);

            expect($matched)->toBe(1, "Missing public method in {$stubPath}");

            $stubMethods[$type] = $methodMatch[1];
        }

        ksort($stubMethods);
        ksort($expectedMethods);

        expect($stubMethods)->toBe($expectedMethods);

        foreach ([
            $projectRoot.DIRECTORY_SEPARATOR.'README.md',
            $projectRoot.DIRECTORY_SEPARATOR.'src'.DIRECTORY_SEPARATOR.'stubs'.DIRECTORY_SEPARATOR.'context.stub',
            $projectRoot.DIRECTORY_SEPARATOR.'src'.DIRECTORY_SEPARATOR.'stubs'.DIRECTORY_SEPARATOR.'skill.stub',
        ] as $path) {
            expect($readDocumentedMethods($path))
                ->toBe($stubMethods, "Method convention drifted in {$path}");
        }
    });

    it('keeps browser delivery and inbound adapter rules aligned across published guidance', function () use (
        $projectRoot,
    ) {
        $publishedGuidance = [
            $projectRoot.DIRECTORY_SEPARATOR.'README.md',
            $projectRoot.DIRECTORY_SEPARATOR.'ARCHITECTURE.md',
            $projectRoot.DIRECTORY_SEPARATOR.'src'.DIRECTORY_SEPARATOR.'stubs'.DIRECTORY_SEPARATOR.'context.stub',
            $projectRoot.DIRECTORY_SEPARATOR.'src'.DIRECTORY_SEPARATOR.'stubs'.DIRECTORY_SEPARATOR.'skill.stub',
        ];
        $sharedRules = [
            'Every Controller method calls exactly one UseCase.',
            'Controllers never call Queries directly.',
            'The Controller owns top-level response assembly; a Service Resource owns reusable field-level shaping.',
            'Stock Laravel directories may coexist with `app/Pulsar` indefinitely',
            "Invalid Inertia form submissions use Laravel's normal redirect-and-flash validation flow.",
        ];
        $supersededRules = [
            'may call exactly one Query directly',
            'Read-only Controller -> one cohesive Domain Query',
            'Read-only Controllers → one cohesive Domain Query',
            'response-only static page',
        ];

        foreach ($publishedGuidance as $path) {
            $content = file_get_contents($path);

            expect($content)->not->toBeFalse();

            $normalized = preg_replace('/\s+/', ' ', $content);

            expect($normalized)->not->toBeNull();

            foreach ($sharedRules as $rule) {
                expect($normalized)->toContain($rule);
            }

            foreach ($supersededRules as $rule) {
                expect($normalized)->not->toContain($rule);
            }
        }

        foreach ([
            $projectRoot.DIRECTORY_SEPARATOR.'README.md',
            $projectRoot.DIRECTORY_SEPARATOR.'CLAUDE.md',
            $projectRoot.DIRECTORY_SEPARATOR.'src'.DIRECTORY_SEPARATOR.'stubs'.DIRECTORY_SEPARATOR.'context.stub',
            $projectRoot.DIRECTORY_SEPARATOR.'src'.DIRECTORY_SEPARATOR.'stubs'.DIRECTORY_SEPARATOR.'skill.stub',
        ] as $path) {
            $content = file_get_contents($path);

            expect($content)
                ->not->toBeFalse()
                ->toContain('| `make:service` | `{name} [--web]` |');
        }
    });
});
