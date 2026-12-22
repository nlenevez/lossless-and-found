<?php
declare(strict_types=1);

namespace Laf\Http;

final class Response
{
    public function __construct(
        public string $body = '',
        public int $status = 200,
        public array $headers = [],
    ) {}

    public static function html(string $body, int $status = 200): self
    {
        return new self($body, $status, ['Content-Type' => 'text/html; charset=utf-8']);
    }

    public static function json(mixed $data, int $status = 200): self
    {
        return new self(json_encode($data, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR), $status, ['Content-Type' => 'application/json']);
    }

    public static function redirect(string $to, int $status = 302): self
    {
        return new self('', $status, ['Location' => $to]);
    }

    /** Hand the bytes to nginx: X-Accel-Redirect to an internal location. */
    public static function accel(string $internalUri, string $contentType, array $extra = []): self
    {
        return new self('', 200, ['X-Accel-Redirect' => $internalUri, 'Content-Type' => $contentType] + $extra);
    }

    public static function notFound(): self
    {
        return self::html('<h1>Not found</h1>', 404);
    }

    public function send(): void
    {
        http_response_code($this->status);
        foreach ($this->headers as $k => $v) {
            header("$k: $v");
        }
        echo $this->body;
    }
}
