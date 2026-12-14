<?php

namespace App\Services\EmailTemplates;

use App\Twig\EmailTemplateSandbox;
use Illuminate\Validation\ValidationException;
use Twig\Environment;
use Twig\Error\Error;
use Twig\Loader\ArrayLoader;
use Twig\Sandbox\Sandbox;
use Twig\Sandbox\SecurityPolicy;

class Renderer
{
    // Only the supplied source and the bundled layout are reachable. The
    // array loader keys compiled classes by content, so a long-running queue
    // worker also picks up edits to a design it has already sent.
    public static function html(string $source, array $data, ?array $base = null, bool $preview = false): string
    {
        $data['emailBase'] = BaseTemplate::context($data['settings'], $base, $preview);
        return self::fragment($source, $data);
    }

    public static function fragment(string $source, array $data): string
    {
        if ($source === '') {
            return '';
        }
        $loader = new ArrayLoader([
            'emails/layout' => file_get_contents(resource_path('views/emails/layout.twig')),
            'draft' => $source,
        ]);
        $policy = new SecurityPolicy(
            ['extends', 'block', 'if'],
            ['escape', 'e', 'default', 'upper', 'lower', 'capitalize', 'title', 'trim', 'length', 'nl2br', 'date', 'number_format'],
            EmailTemplateSandbox::METHODS, EmailTemplateSandbox::PROPERTIES, ['block'], ['defined', 'empty', 'null']
        );
        $policy->setStrict(true);
        $sandbox = new Sandbox(new Environment($loader, ['autoescape' => 'html']), $policy);

        return $sandbox->render('draft', $data);
    }

    public static function sample(string $name, string $source, string $subject, ?string $fallback, ?string $scenario, ?array $base, bool $preview): array
    {
        $settings = Variables::globals();
        if ($fallback !== null) {
            $settings['email_template_fallback_text'] = $fallback;
        }
        $data = Variables::example($name) + [
            'settings' => $settings,
            'token' => 'example-only',
            'inviteUrl' => 'https://example.invalid/invitation',
        ];
        if ($scenario !== null) {
            if ($scenario === 'message' || !isset(Design::conditions($name)[$scenario])) {
                throw ValidationException::withMessages(['scenario' => 'Unknown sample.']);
            }
            match ($scenario) {
                'existing', 'guest' => $data['isExistingUser'] = $scenario === 'existing',
                'singleFile', 'multipleFiles' => $data['share']['file_count'] = $scenario === 'singleFile' ? 1 : 3,
                'none', 'once', 'many' => $data['share']['download_count'] = ['none' => 0, 'once' => 1, 'many' => 3][$scenario],
            };
        }

        try {
            return [
                'subject' => Variables::subject($name, $subject, $data),
                'html' => self::html($source, $data, $base, $preview),
            ];
        } catch (Error $e) {
            throw ValidationException::withMessages(['design' => 'This email could not be rendered safely.']);
        }
    }
}
