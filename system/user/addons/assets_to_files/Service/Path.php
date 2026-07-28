<?php

namespace Mithra62\AssetsToFiles\Service;

/**
 * Path normalization shared by the Assets side and the native side.
 *
 * Every path comparison in this add-on must run through normalize() on
 * BOTH operands, so that "10344/foo.jpg", "10344\foo.jpg" and
 * "/10344//foo.jpg" all describe the same destination.
 */
class Path
{
    public static function normalize(string $path): string
    {
        $normalized = str_replace('\\', '/', $path);
        $normalized = preg_replace('#/+#', '/', $normalized);

        return trim((string) $normalized, '/');
    }

    /**
     * Case-insensitive destination identity for collision detection.
     */
    public static function identity(int $uploadLocationId, string $path): string
    {
        return $uploadLocationId . '|' . mb_strtolower(self::normalize($path));
    }

    /**
     * Case-sensitive resolution key for the native path index.
     */
    public static function key(int $uploadLocationId, string $path): string
    {
        return $uploadLocationId . '|' . self::normalize($path);
    }
}
