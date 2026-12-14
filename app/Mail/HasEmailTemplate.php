<?php

namespace App\Mail;

use App\Models\Setting;
use App\Services\EmailTemplates\Renderer;
use App\Services\EmailTemplates\Variables;
use Illuminate\Mail\Mailables\Content;
use Illuminate\Mail\Mailables\Envelope;

trait HasEmailTemplate
{
    public function envelope(): Envelope
    {
        $name = class_basename($this);
        $subject = Setting::where('key', "email_subject_{$name}.twig")->value('value');
        if ($subject === null && $name === 'liveshareInviteMail') {
            $subject = 'You have been invited to a liveshare';
        }

        return new Envelope(subject: Variables::subject($name, (string) $subject, get_object_vars($this)));
    }

    public function content(): Content
    {
        $name = class_basename($this);
        $id = $name === 'reverseShareInviteMail' ? 'reverseShareInviteMailV2' : $name;
        $path = storage_path("templates/emails/$id.twig");
        if (is_file($path)) {
            $source = file_get_contents($path);
            if (str_starts_with($source, '{# erugo-design-v1 ')) {
                $allowed = Variables::example($name) + ['token' => null, 'inviteUrl' => null];
                $data = array_intersect_key(get_object_vars($this), $allowed);
                $data['settings'] = Variables::globals();
                return new Content(htmlString: Renderer::html($source, $data));
            }
        }

        return new Content(view: "emails.$id");
    }
}
