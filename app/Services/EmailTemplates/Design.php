<?php

namespace App\Services\EmailTemplates;

use Illuminate\Support\Facades\Validator;
use Illuminate\Validation\ValidationException;

/**
 * Only emit known markup and variables. The editor data travels in a Twig
 * comment so one atomic file replacement updates both the design and the mail.
 */
class Design
{
    public static function read(string $source): ?array
    {
        if (!preg_match('/\A\{# erugo-design-v1 ([a-zA-Z0-9+\/=]+) #\}/', $source, $match)) {
            return null;
        }
        return json_decode(base64_decode($match[1]), true);
    }

    public static function conditions(string $name): array
    {
        return match ($name) {
            'reverseShareInviteMail' => [
                'existing' => 'isExistingUser', 'guest' => 'not isExistingUser', 'message' => 'invite.message',
            ],
            'shareCreatedMail' => ['singleFile' => 'share.file_count == 1', 'multipleFiles' => 'share.file_count != 1'],
            'shareDeletedWarningMail', 'shareDeletionWarningMail', 'shareExpiredWarningMail' => [
                'none' => 'share.download_count == 0', 'once' => 'share.download_count == 1', 'many' => 'share.download_count > 1',
            ],
            default => [],
        };
    }

    private static function validate(array $design, bool $base): void
    {
        $colour = ['required', 'regex:/^#[a-fA-F0-9]{6}$/D'];
        Validator::make(['design' => $design], [
            'design' => $base ? 'array:accent,blocks' : 'array:header,accent,blocks',
            ...($base ? [] : [
                'design.header' => 'required|array:type,text,align,runs',
                'design.header.type' => 'required|string|in:title',
                'design.header.text' => 'required|string|max:300',
                'design.header.align' => 'sometimes|string|in:left,center,right',
                'design.header.runs' => 'sometimes|array|list|max:500',
            ]),
            'design.accent' => ($design['accent'] ?? null) === ($base ? 'theme' : 'inherit') ? 'string' : $colour,
            'design.blocks' => 'required|array|list|min:1|max:60',
            'design.blocks.*' => 'array:type,text,align,color,bold,when,existingText,url,width,height,runs',
            'design.blocks.*.type' => 'required|string|in:heading,text,note,callout,divider,spacer,image,logo,'
                . ($base ? 'body,signature' : 'action,code'),
            'design.blocks.*.runs' => 'sometimes|array|list|max:500',
            'design.blocks.*.align' => 'sometimes|in:left,center,right',
            'design.blocks.*.bold' => 'sometimes|boolean',
            'design.blocks.*.color' => ['sometimes', ...$colour],
            'design.blocks.*.text' => 'sometimes|filled|string|max:4000',
            'design.blocks.*.existingText' => 'sometimes|filled|string|max:300',
            'design.blocks.*.when' => 'sometimes|string',
            'design.blocks.*.url' => 'sometimes|required|string|max:2048|url:https|not_regex:/[{}]/',
            'design.blocks.*.width' => 'sometimes|integer|between:40,540',
            'design.blocks.*.height' => 'sometimes|integer|between:8,100',
        ])->validate();
    }

    /** Shared blocks surround exactly one fixed placeholder for each mail's own content. */
    public static function shared(array $design): array
    {
        self::validate($design, true);
        $blocks = $design['blocks'];
        $slots = array_keys(array_column($blocks, 'type'), 'body', true);
        if (count($slots) !== 1 || count($blocks[$slots[0]]) !== 1) {
            throw ValidationException::withMessages(['design' => 'Keep exactly one email content block.']);
        }

        $keys = Variables::keys('baseTemplate');
        $accent = '{{ emailBase.accent }}';
        return [
            self::blocks('baseTemplate', array_slice($blocks, 0, $slots[0]), $keys, $accent, [])[0],
            self::blocks('baseTemplate', array_slice($blocks, $slots[0] + 1), $keys, $accent, [])[0],
        ];
    }

    public static function compile(string $name, array $design, array $original): string
    {
        // Normalise old plain titles for rendering, preserving the saved design format.
        $title = $design['header'] ?? null;
        if (is_string($title)) {
            $title = ['type' => 'title', 'text' => $title];
        }
        self::validate(['header' => $title] + $design, false);
        $blocks = $design['blocks'];
        $counts = array_count_values(array_column($blocks, 'type'));
        if (($counts['action'] ?? 0) !== (int) isset($original['action_url'])
            || ($counts['code'] ?? 0) !== (int) ($name === 'emailVerificationMail')
            || !array_intersect(['heading', 'text', 'callout', 'note'], array_keys($counts))) {
            throw ValidationException::withMessages(['design' => 'Keep the message and its required action or verification code.']);
        }

        $keys = Variables::keys($name);
        $header = RichText::render($title, $keys);
        $align = $title['align'] ?? 'center';
        $accent = $design['accent'] === 'inherit' ? '{{ emailBase.accent }}' : $design['accent'];
        [$body, $action] = self::blocks($name, $blocks, $keys, $accent, $original);
        $metadata = base64_encode(json_encode($design, JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE));

        return <<<TWIG
            {# erugo-design-v1 $metadata #}
            {% extends 'emails/layout' %}
            {% block header %}<span style="display:block;text-align:$align;color:$accent">$header</span>{% endblock %}
            {% block content %}$body{% endblock %}
            $action
            TWIG;
    }

    private static function blocks(string $name, array $blocks, array $keys, string $accent, array $original): array
    {
        $conditions = self::conditions($name);
        $body = '';
        $action = '';
        foreach ($blocks as $block) {
            $type = $block['type'];
            $when = $block['when'] ?? null;
            if ($when !== null && (!isset($conditions[$when]) || in_array($type, ['action', 'code']))) {
                throw ValidationException::withMessages(['design' => 'Invalid display condition.']);
            }
            $align = $block['align'] ?? (in_array($type, ['action', 'code', 'image', 'logo', 'signature']) ? 'center' : 'left');
            $color = $block['color'] ?? ($type === 'note' ? '#64748b' : '#1e293b');
            $weight = !empty($block['bold']) || $type === 'heading' ? 700 : 400;
            $style = "margin:0;padding:8px 0;text-align:$align;color:$color;font-weight:$weight;";
            $text = in_array($type, ['divider', 'spacer', 'code', 'logo']) ? '' : RichText::render($block, $keys);
            if (in_array($type, ['logo', 'signature']) && isset($block['url'])) {
                throw ValidationException::withMessages(['design' => 'Erugo sets the application URL.']);
            }
            if ($type === 'action') {
                if ($name === 'reverseShareInviteMail') {
                    $existing = RichText::render(['text' => $block['existingText'] ?? ''], $keys);
                    $text = "{% if isExistingUser %}$existing{% else %}$text{% endif %}";
                }
                $action = "{% block action_url %}{$original['action_url']}{% endblock %}\n"
                    . "{% block action_text %}$text{% endblock %}\n{% block button %}{% endblock %}";
            }

            $html = match ($type) {
                'heading' => "<h2 style=\"{$style}font-size:22px;\">$text</h2>",
                'text' => "<p style=\"{$style}font-size:16px;\">$text</p>",
                'note' => "<p style=\"{$style}font-size:13px;\">$text</p>",
                'callout' => "<p style=\"{$style}background:#f1f5f9;border-left:3px solid $accent;padding:14px;margin:8px 0;\">$text</p>",
                'divider' => '<hr style="margin:16px 0;border:none;border-top:1px solid #e2e8f0">',
                'spacer' => '<div style="font-size:1px;line-height:' . ($block['height'] ?? 24) . 'px">&nbsp;</div>',
                'code' => '<div style="text-align:center;padding:16px"><strong style="font:700 30px monospace;letter-spacing:6px;background:#f1f5f9;padding:10px 16px;border-radius:8px">{{ code }}</strong></div>',
                'signature' => "<div style=\"{$style}font-size:13px;\"><a style=\"color:$accent\" href=\"{{ settings.application_url }}\">$text</a></div>",
                'logo' => self::image($block, $align, '{{ settings.application_name }}'),
                'image' => self::image($block, $align, str_replace('<br>', ' ', $text)),
                'action' => "<div style=\"text-align:$align;padding:16px 0\"><a style=\"display:inline-block;background:$accent;color:#fff;text-decoration:none;font-weight:600;padding:12px 24px;border-radius:6px\" href=\"{{ block('action_url') }}\">{{ block('action_text') }}</a></div>",
            };
            $body .= ($when ? "{% if {$conditions[$when]} %}$html{% endif %}" : $html) . "\n";
        }

        return [$body, $action];
    }

    private static function image(array $block, string $align, string $alt): string
    {
        if ($block['type'] !== 'logo' && empty($block['url'])) {
            throw ValidationException::withMessages(['design' => 'Enter an HTTPS image URL.']);
        }
        $url = $block['type'] === 'logo' ? '{{ emailBase.logo }}' : e($block['url']);
        $width = $block['width'] ?? 240;
        return "<div style=\"text-align:$align;padding:8px 0\"><img src=\"$url\" width=\"$width\" style=\"max-width:100%;height:auto\" alt=\"$alt\"></div>";
    }
}
