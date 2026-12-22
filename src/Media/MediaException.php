<?php
declare(strict_types=1);

namespace Laf\Media;

/**
 * A media request that can't be served. Carries both a Subsonic error code (the
 * API answers with it) and an HTTP status (the web UI answers with that).
 */
final class MediaException extends \RuntimeException
{
    public const NOT_AUTHORISED = 50;
    public const NOT_FOUND = 70;
    public const GENERIC = 0;

    public function __construct(string $message, public readonly int $subsonicCode, public readonly int $httpStatus)
    {
        parent::__construct($message);
    }

    public static function notFound(string $what = 'Not found'): self
    {
        return new self($what, self::NOT_FOUND, 404);
    }

    public static function notAuthorised(string $why): self
    {
        return new self($why, self::NOT_AUTHORISED, 403);
    }

    public static function busy(string $why): self
    {
        return new self($why, self::GENERIC, 429);
    }
}
