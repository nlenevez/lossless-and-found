<?php
declare(strict_types=1);

namespace Laf\Api;

/** A Subsonic error response (code + message). */
final class ApiError extends \RuntimeException
{
    public const GENERIC = 0;
    public const MISSING = 10;
    public const CLIENT_OLD = 20;
    public const SERVER_OLD = 30;
    public const BAD_AUTH = 40;
    public const TOKEN_UNSUPPORTED = 41;
    public const AUTH_UNSUPPORTED = 42;
    public const AUTH_CONFLICT = 43;
    public const BAD_API_KEY = 44;
    public const NOT_AUTHORISED = 50;
    public const TRIAL_OVER = 60;
    public const NOT_FOUND = 70;

    public function __construct(public readonly int $subsonicCode, string $message, public readonly int $httpStatus = 200)
    {
        parent::__construct($message);
    }

    public static function notFound(string $what = 'Requested data was not found'): self
    {
        return new self(self::NOT_FOUND, $what);
    }

    public static function notAuthorised(string $why = 'User is not authorized for the given operation'): self
    {
        return new self(self::NOT_AUTHORISED, $why);
    }
}
