<?php
declare(strict_types=1);

namespace Laf\Http;

/** Plain PHP templates in templates/, with escaping helpers. */
final class View
{
    public static function render(string $template, array $vars = [], int $status = 200): Response
    {
        return Response::html(self::fetch($template, $vars), $status);
    }

    public static function fetch(string $template, array $vars = []): string
    {
        $file = dirname(__DIR__, 2) . "/templates/$template.php";
        extract($vars, EXTR_SKIP);
        ob_start();
        try {
            require $file;
        } finally {
            $out = (string) ob_get_clean();
        }
        return $out;
    }
}

/** HTML-escape. */
function e(mixed $v): string
{
    return htmlspecialchars((string) $v, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');
}

/** "Album (1974) [FLAC]" as [name, year, format]; the last two are null when the name has no such ending. */
function folder_name(string $name): array
{
    return preg_match('/^(.+?)\s*\((\d{4})\)\s*\[([^\]]+)\]$/u', $name, $m) ? [$m[1], $m[2], $m[3]] : [$name, null, null];
}

/** Versioned asset URL so browsers fetch new code after each deploy (assets are cached 7 days). */
function asset(string $path): string
{
    $file = dirname(__DIR__, 2) . '/public' . $path;
    $v = @filemtime($file);
    return $path . ($v ? '?v=' . $v : '');
}
