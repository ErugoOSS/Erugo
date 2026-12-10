<?php

namespace App\Http\Controllers;

use App\Models\Setting;
use App\Services\EmailTranslator;
use App\Services\SettingsService;
use Illuminate\Http\Request;

/**
 * Languages of the emails. Shipped ones (lang/emails) are read only: edits and
 * new languages are written to storage/templates/lang.
 */
class EmailLanguagesController extends Controller
{
    private const MAX_LENGTH = 500;

    public function index()
    {
        $english = EmailTranslator::lines(EmailTranslator::FALLBACK);
        $keys = array_values(array_filter(array_keys($english), fn ($key) => $key !== '_meta.name'));

        $languages = [];
        foreach (EmailTranslator::languages() as $code => $name) {
            $own = EmailTranslator::ownLines($code);
            $languages[] = [
                'code' => $code,
                'name' => $name,
                'shipped' => is_file(EmailTranslator::shippedPath($code)),
                'custom' => is_file(EmailTranslator::customPath($code)),
                'lines' => EmailTranslator::lines($code),
                'missing' => count(array_diff($keys, array_keys($own))),
            ];
        }

        return response()->json([
            'status' => 'success',
            'message' => 'Email languages fetched successfully',
            'data' => [
                'languages' => $languages,
                'reference' => $english,
                'keys' => $keys,
                'active' => EmailTranslator::locale(),
                'override' => EmailTranslator::override(),
                'fallback_text' => EmailTranslator::fallbackText(),
            ],
        ]);
    }

    public function store(Request $request)
    {
        $code = trim((string) $request->input('code'));
        $name = trim((string) $request->input('name'));

        if (!EmailTranslator::isValidCode($code)) {
            return $this->error('Invalid language code. Use a code such as "es" or "pt-BR".', 422);
        }
        if ($name === '' || mb_strlen($name) > 40) {
            return $this->error('A language name of 1 to 40 characters is required.', 422);
        }
        if (EmailTranslator::exists($code)) {
            return $this->error('This language already exists.', 409);
        }

        $this->write($code, ['_meta.name' => $name]);

        return $this->index();
    }

    /** Language of the emails. An empty code follows the instance again. */
    public function activate(Request $request, SettingsService $settings)
    {
        $code = (string) $request->input('code');
        if ($code !== '' && !EmailTranslator::exists($code)) {
            return $this->error('Language not found.', 404);
        }

        Setting::updateOrCreate(['key' => 'email_language'], ['value' => $code, 'group' => 'system.emails']);
        $settings->clearCache();

        return $this->index();
    }

    /** Only the texts that changed are sent. An empty one goes back to the default. */
    public function update(Request $request, string $code)
    {
        if (!EmailTranslator::exists($code)) {
            return $this->error('Language not found.', 404);
        }

        $incoming = $request->input('lines');
        if (!is_array($incoming)) {
            return $this->error('Invalid payload.', 422);
        }

        $english = EmailTranslator::lines(EmailTranslator::FALLBACK);
        $custom = EmailTranslator::customLines($code);

        foreach ($incoming as $key => $value) {
            // Laravel turns an empty string into null.
            if (!array_key_exists($key, $english) || !(is_string($value) || $value === null)) {
                continue;
            }
            $value = trim((string) $value);
            if ($value === '') {
                unset($custom[$key]);
                continue;
            }
            if (mb_strlen($value) > self::MAX_LENGTH) {
                return $this->error("The text for \"{$key}\" is too long.", 422);
            }
            // Dropping a placeholder loses information. The _one and _other
            // forms may spell the number out.
            if (!preg_match('/_(one|other)$/', $key)) {
                preg_match_all('/\{[a-z_]+\}/', $english[$key], $matches);
                foreach ($matches[0] as $placeholder) {
                    if (!str_contains($value, $placeholder)) {
                        return $this->error("The text for \"{$key}\" must contain {$placeholder}.", 422);
                    }
                }
            }
            $custom[$key] = $value;
        }

        $this->write($code, $custom);

        return $this->index();
    }

    /** Drop the admin's edits. A language the admin added goes away with them. */
    public function destroy(string $code)
    {
        if (!EmailTranslator::isValidCode($code) || !is_file(EmailTranslator::customPath($code))) {
            return $this->error('Language not found.', 404);
        }
        if (!is_file(EmailTranslator::shippedPath($code)) && $code === EmailTranslator::locale()) {
            return $this->error('Emails are sent in this language, so it cannot be deleted.', 409);
        }

        unlink(EmailTranslator::customPath($code));

        return $this->index();
    }

    private function write(string $code, array $lines): void
    {
        $path = EmailTranslator::customPath($code);
        if (!is_dir(dirname($path))) {
            mkdir(dirname($path), 0755, true);
        }
        file_put_contents($path, json_encode($lines, JSON_PRETTY_PRINT | JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES) . "\n");
    }

    private function error(string $message, int $status)
    {
        return response()->json(['status' => 'error', 'message' => $message, 'data' => []], $status);
    }
}
