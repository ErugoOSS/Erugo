<?php

namespace App\Mail\Concerns;

use App\Models\Setting;
use App\Services\SettingsService;
use App\Twig\EmailTemplateSandbox;
use Twig\Environment;
use Twig\Extension\SandboxExtension;
use Twig\Loader\ArrayLoader;
use Twig\Sandbox\SecurityPolicy;

trait RendersSubject
{
    /**
     * Render an email subject stored in settings through Twig, giving it the same
     * variables the email body receives (the Mailable's public properties plus the
     * global `settings` view data). This lets subjects use the same {{ }} placeholders
     * as the body, e.g. {{ share.name }} or {{ sender_name }}.
     *
     * Subjects are edited by admins, so they run in the same sandbox as the
     * admin-edited email bodies (see EmailTemplateSandbox): only the allowed
     * tags, filters, functions and model properties can be used. A subject that
     * reaches outside the allow-list, or fails to render, is sent as typed.
     */
    protected function renderSubject(string $settingKey, string $default = ''): string
    {
        $raw = optional(Setting::where('key', $settingKey)->first())->value ?? $default;

        // Nothing to render: skip building the Twig environment.
        if (!str_contains($raw, '{')) {
            return $raw;
        }

        // Public properties of the Mailable, identical to what the body view sees.
        $context = $this->buildViewData();

        try {
            $context['settings'] = app(SettingsService::class)->getGlobalViewData();
        } catch (\Throwable $e) {
            $context['settings'] = [];
        }

        try {
            return self::subjectTwig()->createTemplate($raw)->render($context);
        } catch (\Throwable $e) {
            // A malformed or disallowed template must never break email sending.
            return $raw;
        }
    }

    /**
     * A Twig environment that sandboxes every template it renders.
     * EmailTemplateSandbox::make() only sandboxes files under storage/templates,
     * and a subject is a string with no file, so it gets its own extension built
     * from the same allow-lists with the sandbox on for everything.
     */
    private static function subjectTwig(): Environment
    {
        // autoescape OFF: subjects are plain text, so '&'/'<' must not become entities.
        $twig = new Environment(new ArrayLoader(), ['autoescape' => false]);
        $twig->addExtension(new SandboxExtension(
            new SecurityPolicy(
                EmailTemplateSandbox::TAGS,
                EmailTemplateSandbox::FILTERS,
                EmailTemplateSandbox::METHODS,
                EmailTemplateSandbox::PROPERTIES,
                EmailTemplateSandbox::FUNCTIONS,
            ),
            true
        ));

        return $twig;
    }
}
