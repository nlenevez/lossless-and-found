<?php
declare(strict_types=1);

namespace Laf;

/** This copy's release number: the VERSION file. Bump it with every change (CHANGELOG.md). */
final class Version
{
    public static function get(): string
    {
        static $v = null;
        return $v ??= trim((string) @file_get_contents(dirname(__DIR__) . '/VERSION')) ?: 'unknown';
    }
}
