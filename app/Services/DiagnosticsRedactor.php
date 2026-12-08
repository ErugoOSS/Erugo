<?php

namespace App\Services;

/** Additional defence for built-in support bundles. Logs are free text, so
 * this is best-effort redaction, not a guarantee of anonymity. */
final class DiagnosticsRedactor
{
    public static function scrub(string $text): string
    {
        foreach (['services.convertx.token','services.tusd.hook_secret','app.key','jwt.secret'] as $key) {
            $value = config($key);
            if (is_string($value) && strlen($value) >= 8) $text = str_replace($value,'[secret]',$text);
        }
        $text = preg_replace(
            [
                '/[A-Za-z0-9._%+\-]+@[A-Za-z0-9.\-]+\.[A-Za-z]{2,}/',
                '/eyJ[A-Za-z0-9_\-]+\.[A-Za-z0-9_\-]+\.[A-Za-z0-9_\-]+/',
                '/(Bearer\s+)[^\s"\',;]+/i',
                '/((?:X-Erugo-Api-Token|Hook-Secret|Authorization|Cookie|Set-Cookie)\s*[:=]\s*+)(?!Bearer\s)[^\r\n]+/i',
                '/("(?:filename|file|name|original_name|file_path|resolved_path|absolute_path|storage_path|path|share_name|upload_id|upload_ids|long_id|share_id|recipient_email|recipient_name|password|token|refresh_token|access_token|url)"\s*:\s*)(?:"(?:\\\\.|[^"\\\\])*"|\[[^\]\r\n]*\]|[0-9]+)/i',
                '~/(?:files|shares|reverse-share|reverse-shares|invite)/[A-Za-z0-9_./%\-]+~i',
                '/\b(?:[0-9]{1,3}\.){3}[0-9]{1,3}\b/',
            ],
            ['[email]','[token]','$1[token]','$1[redacted]','$1"[redacted]"','/[private-path]','[ip]'],
            $text
        ) ?? '[log redaction failed]';
        return $text;
    }
}
