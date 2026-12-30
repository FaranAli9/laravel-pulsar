# Testing Pulsar

Pulsar's unit/feature tier exercises generated files in isolated mock Laravel project directories.
It checks filesystem placement, namespaces, declarations, public methods, CLI argument wiring,
command output, exit codes, PHP syntax, and safe bootstrap patching. A separate
Orchestra Testbench tier boots a real Laravel fixture through its generated
`bootstrap/app.php`.

## Current measured state

The final PRD 10 hardening run on August 6, 2026 produced:

```text
Unit/feature: 580 passed (1,854 assertions)
Integration:  9 passed (36 assertions)
```

The most recent measured line-coverage figure is **95.2%**. The enforced minimum remains
**85%**.

Every generator has dedicated feature coverage. Every `Make*Command` is exercised through
Symfony's `CommandTester`; `InstallCommand` additionally covers dry-run and safe manual fallback.
Those tests assert successful and failed exit codes, output, generated paths, input validation,
and option/argument mapping.

Generated PHP is checked with the `toBeValidPhp`, `toHaveNamespace`, and `toHaveClass`
expectations. Reflection-based assertions lock compatible generated method names, including
`Operation::execute()` and `Action::execute()` / `Query::execute()` / `UseCase::execute()`.

## Running the checks

Install development dependencies:

```bash
composer install
```

Run the complete Pest suite:

```bash
vendor/bin/pest
```

Run the coverage gate:

```bash
composer test:coverage
```

Run the real-Laravel tier:

```bash
composer test:integration
```

Run static analysis and style checks:

```bash
composer analyse
composer lint
```

Regenerate or verify the committed documentation manifest:

```bash
composer docs:manifest
composer docs:manifest:check
```

Run one test file or a matching subset:

```bash
vendor/bin/pest tests/Feature/OperationGeneratorTest.php
vendor/bin/pest --filter=validateName
```

## Local coverage driver

`composer test:coverage` requires PCOV. To install it locally with PECL, run the following command.

```bash
pecl install pcov
```

Enable `extension=pcov.so` in the CLI PHP configuration, then verify it:

```bash
php -r "var_dump(extension_loaded('pcov'));"
```

The verification command must print `bool(true)` before running coverage.

## Test isolation

`tests/Pest.php` creates a unique temporary mock Laravel project for every test and removes it
afterward. Tests must not share generated files or depend on execution order. Build paths with
`DIRECTORY_SEPARATOR` so the suite remains portable.

Feature tests use real filesystem operations. Generated framework classes are loaded against
real Illuminate classes because Testbench is a development dependency. The guarded aliases in
`tests/Pest.php` act as a fallback when those classes are unavailable.

## Real Laravel integration

`tests/Integration/fixture` is a minimal Laravel application with an installed
`PulsarServiceProvider` and patched bootstrap chain. Testbench boots that file and proves:

- policy resolution through `Gate::guessPolicyNamesUsing`;
- listener and command discovery from the Pulsar paths;
- regular, contextual, and scoped container bindings;
- queued Job dispatch plus repeat handling (the at-least-once reality);
- rollback suppression and after-commit dispatch for `ShouldDispatchAfterCommit`.

The same nine tests run against Laravel 12/Testbench 10 and Laravel 13/Testbench 11.

## Static analysis

PHPStan runs at level 6 over `src/` and `bin/pulsar` with no baseline. PHPStan-only annotations
document consistent custom-exception constructors and the value types accepted by shared
generator array parameters. New findings fail the build.

## Before pushing to main

Run the checks locally. Pushes, pull requests and schedules do not run tests on GitHub.

```bash
composer validate --strict
composer audit --locked
composer lint
composer analyse
composer test
composer test:integration
```

`composer test` checks the documentation manifest before running the unit and feature tests.
Use `composer test:coverage` to check the 85% coverage minimum with PCOV.

## PHP and Laravel compatibility

The documentation manifest reads its compatibility list from the matrices in
[`.github/workflows/ci.yml`](.github/workflows/ci.yml). The workflow is disabled on GitHub
and has only a manual trigger in the repository.

The unit and feature suite covers PHP 8.3, 8.4 and 8.5. For integration tests, use Testbench 10
with Laravel 12 on PHP 8.3 or 8.4 and Testbench 11 with Laravel 13 on PHP 8.3, 8.4 or 8.5.
The separate PHP 8.6 smoke test exercises a fresh Laravel 13 application outside the published
support matrix.

When changing the lockfile or a manifest input, run `composer docs:manifest` and review the diff.

## Adding or changing generators

For each generator:

1. Add or update its dedicated feature test.
2. Assert the exact relative path, namespace, declaration, applicable public methods, valid PHP,
   and absence of `{{placeholder}}` remnants.
3. Cover duplicate output and missing parent service where applicable.
4. Add or update the corresponding `CommandTester` case, including success and failure exit
   codes.
5. Run Pint, PHPStan, the full Pest suite, and coverage before handing off the change.
