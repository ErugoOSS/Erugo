<?php

namespace App\Twig;

use App\Services\EmailTranslator;
use Twig\Extension\AbstractExtension;
use Twig\TwigFunction;

/**
 * Translations for the email templates.
 */
class EmailExtension extends AbstractExtension
{
    public function getFunctions(): array
    {
        return [
            // Escaped by EmailTranslator, so Twig must not escape it again.
            new TwigFunction('t', fn (string $key, array $params = []) => EmailTranslator::t($key, $params), ['is_safe' => ['html']]),
            new TwigFunction('email_language', fn () => EmailTranslator::locale()),
            new TwigFunction('email_fallback_text', fn () => EmailTranslator::fallbackText()),
        ];
    }
}
