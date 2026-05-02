<?php
declare(strict_types=1);

namespace App\Services;

class TemplateEngine
{
    public function render(string $template, array $data): string
    {
        $rendered = preg_replace_callback(
            '/\{([a-zA-Z0-9_]+)\}/',
            static function (array $matches) use ($data): string {
                $key = $matches[1];
                $value = $data[$key] ?? '';

                return trim((string) $value);
            },
            $template
        );

        return $rendered === null ? $template : trim($rendered);
    }

    public function extractPlaceholders(string $template): array
    {
        preg_match_all('/\{([a-zA-Z0-9_]+)\}/', $template, $matches);

        return array_values(array_unique($matches[1] ?? []));
    }
}
