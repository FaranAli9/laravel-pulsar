<?php

namespace Faran\Pulsar\Internal\Documentation;

use JsonException;

/**
 * @internal
 */
final class CanonicalJson
{
    /**
     * @param  array<string, mixed>  $value
     */
    public static function encode(array $value): string
    {
        try {
            $json = json_encode(
                $value,
                JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR,
            );
        } catch (JsonException $exception) {
            throw ManifestException::at('/', 'JSON encoding failed: '.$exception->getMessage());
        }

        if (preg_match('//u', $json) !== 1) {
            throw ManifestException::at('/', 'canonical JSON must be valid UTF-8');
        }

        return str_replace("\r\n", "\n", $json)."\n";
    }
}
