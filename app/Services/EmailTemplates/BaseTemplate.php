<?php

namespace App\Services\EmailTemplates;

use App\Models\Theme;
use Twig\Markup;

class BaseTemplate
{
    public static function path(): string
    {
        return storage_path('templates/emails/base.json');
    }

    public static function read(): array
    {
        if (is_file(self::path())) {
            return json_decode(file_get_contents(self::path()), true, 512, JSON_THROW_ON_ERROR);
        }

        return [
            'accent' => 'theme',
            'blocks' => [
                ['type' => 'body'],
                ['type' => 'signature', 'text' => '{{ settings.application_name }}', 'align' => 'center'],
            ],
        ];
    }

    public static function logoPath(): string
    {
        // This public endpoint also converts SVG uploads for mail clients.
        return route('app.branding.logoPng', [], false);
    }

    /** Pick solid colours from the active theme, including the stops of gradients. */
    public static function palette(): array
    {
        $theme = Theme::where('active', true)->first()?->theme;
        $colors = [];
        foreach ([
            'links.default', 'buttons.primary.default.background', 'links.hover', 'panel.text',
            'panel.background', 'buttons.secondary.default.background', 'buttons.primary.default.text',
        ] as $path) {
            $value = data_get($theme, $path);
            if (!is_string($value)) {
                continue;
            }
            preg_match_all('/#([a-f0-9]{6}|[a-f0-9]{3})\b|rgba?\(\s*(\d{1,3}),\s*(\d{1,3}),\s*(\d{1,3})/i', $value, $matches, PREG_SET_ORDER);
            foreach ($matches as $match) {
                if ($match[1] !== '') {
                    $hex = strlen($match[1]) === 3 ? preg_replace('/(.)/', '$1$1', $match[1]) : $match[1];
                    $colors[] = '#' . strtolower($hex);
                } elseif (max($match[2], $match[3], $match[4]) <= 255) {
                    $colors[] = sprintf('#%02x%02x%02x', $match[2], $match[3], $match[4]);
                }
            }
        }

        return array_values(array_unique($colors ?: ['#2563eb']));
    }

    /** Only validated, server-rendered blocks may be marked up for the layout. */
    public static function context(array $settings, ?array $draft = null, bool $preview = false): array
    {
        $design = $draft ?? self::read();
        [$header, $footer] = Design::shared($design);
        $accent = $design['accent'] === 'theme' ? self::palette()[0] : $design['accent'];
        $logo = ($preview ? '' : rtrim($settings['application_url'] ?? config('app.url'), '/')) . self::logoPath();
        $data = ['settings' => $settings, 'emailBase' => compact('accent', 'logo')];
        $render = fn (string $source) => new Markup(Renderer::fragment($source, $data), 'UTF-8');

        return compact('accent', 'logo') + ['header' => $render($header), 'footer' => $render($footer)];
    }
}
