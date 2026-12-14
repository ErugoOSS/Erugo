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

    public static function compile(string $name, array $design, array $original): string
    {
        $colour = ['required', 'regex:/^#[a-fA-F0-9]{6}$/D'];
        Validator::make(['design' => $design], [
            'design' => 'array:header,accent,blocks',
            'design.header' => 'required|string|max:300',
            'design.accent' => $colour,
            'design.blocks' => 'required|array|list|min:1|max:60',
            'design.blocks.*' => 'array:type,text,align,color,bold,when,existingText,url,width,height',
            'design.blocks.*.type' => 'required|in:heading,text,note,callout,divider,spacer,image,action,code',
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

        $blocks = $design['blocks'];
        $counts = array_count_values(array_column($blocks, 'type'));
        if (($counts['action'] ?? 0) !== (int) isset($original['action_url'])
            || ($counts['code'] ?? 0) !== (int) ($name === 'emailVerificationMail')
            || !array_intersect(['heading', 'text', 'callout', 'note'], array_keys($counts))) {
            throw ValidationException::withMessages(['design' => 'Keep the message and its required action or verification code.']);
        }

        $keys = Variables::keys($name);
        $header = self::text($design['header'], $keys);
        $accent = $design['accent'];
        $conditions = self::conditions($name);
        $body = '';
        $action = '';
        foreach ($blocks as $block) {
            $type = $block['type'];
            $when = $block['when'] ?? null;
            if ($when !== null && (!isset($conditions[$when]) || in_array($type, ['action', 'code']))) {
                throw ValidationException::withMessages(['design' => 'Invalid display condition.']);
            }
            $align = $block['align'] ?? (in_array($type, ['action', 'code', 'image']) ? 'center' : 'left');
            $color = $block['color'] ?? ($type === 'note' ? '#64748b' : '#1e293b');
            $weight = !empty($block['bold']) || $type === 'heading' ? 700 : 400;
            $style = "margin:0;padding:8px 0;text-align:$align;color:$color;font-weight:$weight;";
            $text = in_array($type, ['divider', 'spacer', 'code']) ? '' : self::text($block['text'] ?? '', $keys);
            if ($type === 'action') {
                if ($name === 'reverseShareInviteMail') {
                    $existing = self::text($block['existingText'] ?? '', $keys);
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
                'image' => self::image($block, $align, str_replace('<br>', ' ', $text)),
                'action' => "<div style=\"text-align:$align;padding:16px 0\"><a style=\"display:inline-block;background:$accent;color:#fff;text-decoration:none;font-weight:600;padding:12px 24px;border-radius:6px\" href=\"{{ block('action_url') }}\">{{ block('action_text') }}</a></div>",
            };
            $body .= ($when ? "{% if {$conditions[$when]} %}$html{% endif %}" : $html) . "\n";
        }

        $metadata = base64_encode(json_encode($design, JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE));

        return <<<TWIG
            {# erugo-design-v1 $metadata #}
            {% extends 'emails/layout' %}
            {% block header %}<span style="color:$accent">$header</span>{% endblock %}
            {% block content %}$body{% endblock %}
            $action
            TWIG;
    }

    private static function image(array $block, string $align, string $alt): string
    {
        if (empty($block['url'])) {
            throw ValidationException::withMessages(['design' => 'Enter an HTTPS image URL.']);
        }
        $url = e($block['url']);
        $width = $block['width'] ?? 240;
        return "<div style=\"text-align:$align;padding:8px 0\"><img src=\"$url\" width=\"$width\" style=\"max-width:100%;height:auto\" alt=\"$alt\"></div>";
    }

    private static function text(string $text, array $keys): string
    {
        if (trim($text) === '') {
            throw ValidationException::withMessages(['design' => 'Add text to each block or remove empty blocks.']);
        }
        Variables::check($text, $keys, 'design');

        return nl2br(e($text), false);
    }
}
