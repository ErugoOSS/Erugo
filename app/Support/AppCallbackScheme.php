<?php

namespace App\Support;

class AppCallbackScheme
{
    /**
     * The URL schemes native apps may be sent back to after SSO sign-in
     * (the ERUGO_APP_CALLBACK_SCHEMES env setting).
     */
    public static function allowed(): array
    {
        return (array) config('erugo.app_callback_schemes', ['erugo']);
    }

    /**
     * Whether the scheme is on the list. Anything that isn't a bare scheme,
     * like "https://example.com/?x", is refused whatever the list says, as
     * are http and https, which would send the sign-in code to a website.
     */
    public static function isAllowed(?string $scheme): bool
    {
        if ($scheme === null || !preg_match('/^[a-z][a-z0-9+.\-]*$/i', $scheme)) {
            return false;
        }

        $scheme = strtolower($scheme);

        if (in_array($scheme, ['http', 'https'], true)) {
            return false;
        }

        return in_array($scheme, self::allowed(), true);
    }

    /**
     * Validation rules for a callback_scheme request field.
     */
    public static function rules(): array
    {
        return [
            'required',
            'string',
            'max:50',
            function (string $attribute, mixed $value, \Closure $fail) {
                if (!is_string($value) || !self::isAllowed($value)) {
                    $fail('The callback scheme is not allowed.');
                }
            },
        ];
    }
}
