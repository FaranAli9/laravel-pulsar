<?php

namespace Faran\Pulsar\Internal\Documentation;

use RuntimeException;

/**
 * @internal
 */
final class ManifestException extends RuntimeException
{
    private function __construct(private readonly string $pointer, string $message)
    {
        parent::__construct("Documentation manifest invariant [{$pointer}]: {$message}");
    }

    public static function at(string $pointer, string $message): self
    {
        return new self($pointer, $message);
    }

    public function pointer(): string
    {
        return $this->pointer;
    }
}
