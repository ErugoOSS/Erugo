<?php

namespace App\Services\EmailTemplates;

use Illuminate\Validation\ValidationException;

/** A block is plain text with optional formatted runs. No editor HTML or CSS is accepted. */
class RichText
{
    private const FONTS = [
        'Arial' => 'Arial, sans-serif',
        'Georgia' => 'Georgia, serif',
        'Tahoma' => 'Tahoma, sans-serif',
        'Verdana' => 'Verdana, sans-serif',
        'Times New Roman' => "'Times New Roman', serif",
        'Courier New' => "'Courier New', monospace",
        'Trebuchet MS' => "'Trebuchet MS', sans-serif",
    ];

    public static function render(array $block, array $keys): string
    {
        $text = $block['text'] ?? '';
        if (trim($text) === '') {
            throw ValidationException::withMessages(['design' => 'Add text to each block or remove empty blocks.']);
        }
        if (!isset($block['runs'])) {
            return self::plain($text, $keys);
        }

        $runs = $block['runs'];
        if (!is_array($runs) || !array_is_list($runs) || count($runs) > 500
            || !in_array($block['type'], ['title', 'heading', 'text', 'note', 'callout', 'signature'], true)) {
            self::invalid();
        }

        $html = '';
        $full = '';
        foreach ($runs as $run) {
            if (!is_array($run) || !is_string($run['text'] ?? null)
                || array_diff(array_keys($run), ['text', 'font', 'size', 'color', 'bold', 'italic', 'underline', 'strike'])) {
                self::invalid();
            }
            $full .= $run['text'];
            if (strlen($full) > strlen($text)) {
                self::invalid();
            }
            $styles = [];
            if (isset($run['font'])) {
                if (!is_string($run['font']) || !isset(self::FONTS[$run['font']])) {
                    self::invalid();
                }
                $styles[] = 'font-family:' . self::FONTS[$run['font']];
            }
            if (isset($run['size'])) {
                if (!is_int($run['size']) || $run['size'] < 8 || $run['size'] > 72) {
                    self::invalid();
                }
                $styles[] = 'font-size:' . $run['size'] . 'px';
            }
            if (isset($run['color'])) {
                if (!is_string($run['color']) || !preg_match('/^#[0-9a-f]{6}$/iD', $run['color'])) {
                    self::invalid();
                }
                $styles[] = 'color:' . $run['color'];
            }
            foreach (['bold', 'italic', 'underline', 'strike'] as $mark) {
                if (isset($run[$mark]) && !is_bool($run[$mark])) {
                    self::invalid();
                }
            }
            if (isset($run['bold'])) {
                $styles[] = $run['bold'] ? 'font-weight:700' : 'font-weight:400';
            }
            if (!empty($run['italic'])) {
                $styles[] = 'font-style:italic';
            }
            $decoration = (!empty($run['underline']) ? 'underline ' : '') . (!empty($run['strike']) ? 'line-through' : '');
            if ($decoration !== '') {
                $styles[] = 'text-decoration:' . trim($decoration);
            }

            // Validate each run independently. Markup must never split a Twig token.
            $part = self::plain($run['text'], $keys);
            $html .= $styles ? '<span style="' . implode(';', $styles) . '">' . $part . '</span>' : $part;
        }
        if ($full !== $text) {
            self::invalid();
        }

        return $html;
    }

    private static function plain(string $text, array $keys): string
    {
        Variables::check($text, $keys, 'design');
        return nl2br(e($text), false);
    }

    private static function invalid(): never
    {
        throw ValidationException::withMessages(['design' => 'Invalid text formatting.']);
    }
}
