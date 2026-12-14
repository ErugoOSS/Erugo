<?php

namespace App\Http\Controllers;

use App\Models\Setting;
use App\Services\EmailConfigService;
use App\Services\EmailTemplates\BaseTemplate;
use App\Services\EmailTemplates\Design;
use App\Services\EmailTemplates\Renderer;
use App\Services\EmailTemplates\StarterDesign;
use App\Services\EmailTemplates\Variables;
use App\Support\Liveshares;
use Illuminate\Http\Request;
use Illuminate\Mail\Mailable;
use Illuminate\Support\Arr;
use Illuminate\Support\Facades\File;
use Illuminate\Support\Facades\Validator;
use Illuminate\Validation\ValidationException;

class EmailTemplatesController extends Controller
{
    public function index(Request $request)
    {
        $templates = [];
        foreach ($this->files() as $id => $file) {
            $original = $this->blocks(file_get_contents($file));
            $name = $this->name($id);
            $path = $this->path($id);
            $custom = is_file($path);
            $source = file_get_contents($custom ? $path : $file);
            $starter = StarterDesign::make($name, $original);
            $templates[] = [
                'id' => $id,
                'name' => $name,
                'subject' => $this->subject($id),
                'content' => $source,
                'variables' => $this->blocks($source),
                'requiredVariables' => ['subject', ...array_keys($original)],
                'design' => $custom ? Design::read($source) : $starter,
                'starter' => $starter,
                'examples' => Arr::dot(Variables::example($name)),
                'conditions' => array_keys(Design::conditions($name)),
            ];
        }
        return response()->json(['status' => 'success', 'data' => [
            'templates' => $templates,
            'base' => BaseTemplate::read(),
            'palette' => BaseTemplate::palette(),
            'logo' => BaseTemplate::logoPath(),
            'globals' => Arr::dot(['settings' => Variables::globals()]),
            'testRecipient' => $request->user()->email,
        ]]);
    }

    /** The same list gates reads, writes, previews and test sends. */
    private function files(): array
    {
        $files = [];
        foreach (glob(resource_path('views/emails/*.twig')) as $file) {
            $id = basename($file, '.twig');
            if ($id === 'layout' || ($id === 'liveshareInviteMail' && !Liveshares::available())) {
                continue;
            }
            $files[$id] = $file;
        }

        return $files;
    }

    private function path(string $id): string
    {
        return storage_path("templates/emails/$id.twig");
    }

    private function blocks(string $source): array
    {
        preg_match_all('/{% block (\w+) %}(.*?){% endblock %}/s', $source, $matches);
        $blocks = [];
        foreach ($matches[1] as $i => $key) {
            if (in_array($key, ['header', 'content', 'action_text', 'action_url'], true)) {
                $blocks[$key] = trim($matches[2][$i]);
            }
        }
        return $blocks;
    }

    // The subject belongs to the mailable, even when its view has a version suffix.
    private function name(string $id): string
    {
        return preg_replace('/V\d+$/', '', $id);
    }

    private function subjectKey(string $id): string
    {
        return 'email_subject_' . $this->name($id) . '.twig';
    }

    private function subject(string $id): ?string
    {
        return Setting::where('key', $this->subjectKey($id))->value('value');
    }

    public function update(Request $request)
    {
        $templates = $request->all();
        Validator::make(['templates' => $templates], [
            'templates' => 'required|array|list|max:20',
            'templates.*' => 'required|array',
            'templates.*.id' => 'required|string|distinct',
        ])->validate();

        // Validate the entire batch before changing any subject or file.
        $sources = [];
        foreach ($templates as $template) {
            try {
                $sources[$template['id']] = $this->draft($template, true);
            } catch (ValidationException $e) {
                return response()->json([
                    'status' => 'error', 'id' => $template['id'], 'message' => $e->getMessage(), 'errors' => $e->errors(),
                ], 422);
            }
        }
        File::ensureDirectoryExists(storage_path('templates/emails'), 0755);
        foreach ($templates as $template) {
            $id = $template['id'];
            if ($id === 'baseTemplate') {
                File::replace(BaseTemplate::path(), $sources[$id], 0644);
                continue;
            }
            if (($template['subjectOnly'] ?? false) !== true) {
                File::replace($this->path($id), $sources[$id], 0644);
            }
            Setting::updateOrCreate(
                ['key' => $this->subjectKey($id)],
                ['value' => $template['subject'], 'group' => 'system.emails.subjects']
            );
        }

        return response()->json(['status' => 'success', 'data' => $templates]);
    }

    private function draft(array $template, bool $saving = false): string
    {
        if ($saving && $template['id'] === 'baseTemplate') {
            Validator::make($template, ['design' => 'required|array'])->validate();
            Design::shared($template['design']);
            return json_encode($template['design'], JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE);
        }

        Validator::make($template, [
            'id' => 'required|string',
            'subject' => ['required', 'string', 'max:255', 'not_regex:/[\x00-\x1f\x7f]/'],
            'design' => 'sometimes|required|array',
        ])->validate();
        $id = $template['id'];
        $file = $this->files()[$id] ?? null;
        abort_unless($file, 404, 'Template not found');
        $original = $this->blocks(file_get_contents($file));

        if (($template['subjectOnly'] ?? false) === true) {
            // Changing the subject alone must not convert a bundled template
            // to a custom design or change the live HTML.
            Variables::checkSubject($this->name($id), $template['subject']);
            $path = $this->path($id);
            return file_get_contents(is_file($path) ? $path : $file);
        }

        if (isset($template['design'])) {
            $name = $this->name($id);
            Variables::checkSubject($name, $template['subject']);
            return Design::compile($name, $template['design'], $original);
        }

        // Old custom HTML stays editable. Only preview it from disk, never
        // execute arbitrary Twig supplied in a preview or test request.
        if (!$saving) {
            if (($template['saved'] ?? false) !== true || $template['subject'] !== $this->subject($id)) {
                throw ValidationException::withMessages(['design' => 'A design is required.']);
            }
            $path = $this->path($id);
            return file_get_contents(is_file($path) ? $path : $file);
        }

        $rules = ['content' => 'required|string', 'variables' => 'required|array'];
        foreach ($original as $key => $_) {
            $rules["variables.$key"] = 'required|string';
        }
        Validator::make($template, $rules)->validate();
        $source = "{% extends 'emails/layout' %}\n";
        foreach ($original as $key => $default) {
            $value = $key === 'action_url' ? $default : $template['variables'][$key];
            $source .= "{% block $key %}$value{% endblock %}\n";
        }

        return $source;
    }

    private function sample(Request $request, bool $preview): array
    {
        $request->validate([
            'fallback' => 'nullable|string|max:4000',
            'base' => 'sometimes|required|array',
            'scenario' => 'nullable|string',
            'to' => 'missing', 'recipient' => 'missing', 'email' => 'missing', 'cc' => 'missing', 'bcc' => 'missing',
        ]);
        $source = $this->draft($request->all());
        return Renderer::sample(
            $this->name($request->input('id')), $source, $request->input('subject'),
            $request->has('fallback') ? (string) $request->input('fallback') : null, $request->input('scenario'),
            $request->input('base'), $preview
        );
    }

    public function preview(Request $request)
    {
        return response()->json(['status' => 'success', 'data' => $this->sample($request, true)]);
    }

    public function sendTest(Request $request, EmailConfigService $email)
    {
        $sample = $this->sample($request, false);
        $recipient = $request->user()->email;
        try {
            $message = (new Mailable())->subject('[Test] ' . $sample['subject'])->html($sample['html']);
            $sent = $email->configureMailer()->to($recipient)->send($email->configureMailable($message));
        } catch (\Throwable $e) {
            // SMTP exceptions can include server details and credentials.
            $sent = null;
        }
        if (!$sent) {
            return response()->json(['status' => 'error', 'message' => 'Could not send the test email. Check SMTP settings.'], 502);
        }

        return response()->json(['status' => 'success', 'data' => ['recipient' => $recipient]]);
    }
}
