<?php

namespace Faran\Pulsar\Internal\Documentation;

use RuntimeException;

/**
 * @internal
 */
final class ManifestException extends RuntimeException
{
    public static function at(string $pointer, string $message): self
    {
        return new self("Documentation manifest invariant [{$pointer}]: {$message}");
    }
}
