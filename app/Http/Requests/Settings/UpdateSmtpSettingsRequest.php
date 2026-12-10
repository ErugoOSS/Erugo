<?php

namespace App\Http\Requests\Settings;

use App\Support\MailTransport;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;

class UpdateSmtpSettingsRequest extends FormRequest
{
    public function authorize(): bool
    {
        return true; // Admin middleware handles auth
    }

    public function rules(): array
    {
        return [
            'smtp_host' => 'sometimes|nullable|string|max:255',
            'smtp_port' => 'sometimes|nullable|integer|min:1|max:65535',
            'smtp_encryption' => 'sometimes|in:none,tls,ssl',
            'smtp_username' => 'sometimes|nullable|string|max:255',
            'smtp_password' => 'sometimes|nullable|string|max:255',
            'clear_smtp_password' => 'sometimes|boolean',
            'smtp_sender_name' => 'sometimes|nullable|string|max:255',
            'smtp_sender_address' => 'sometimes|nullable|email|max:255',
            // Microsoft 365 through the Graph API (see App\Support\MailTransport).
            'mail_transport' => ['sometimes', Rule::in(MailTransport::TRANSPORTS)],
            'mail_graph_tenant_id' => ['sometimes', 'nullable', 'string', 'max:255', $this->check(MailTransport::isValidTenantId(...), 'must be a directory (tenant) ID or a domain name of the tenant')],
            'mail_graph_client_id' => ['sometimes', 'nullable', 'string', 'max:255', $this->check(MailTransport::isValidClientId(...), 'must be the Application (client) ID of the app registration')],
            'mail_graph_client_secret' => 'sometimes|nullable|string|max:1024',
            'clear_mail_graph_client_secret' => 'sometimes|boolean',
            'mail_graph_sender' => ['sometimes', 'nullable', 'string', 'max:254', $this->check(MailTransport::isValidSender(...), 'must be an email address')],
        ];
    }

    private function check(callable $isValid, string $message): \Closure
    {
        return function (string $attribute, mixed $value, \Closure $fail) use ($isValid, $message) {
            if (is_string($value) && trim($value) !== '' && !$isValid(trim($value))) {
                $fail("The {$attribute} {$message}.");
            }
        };
    }
}
