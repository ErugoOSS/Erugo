<?php

namespace App\Http\Controllers;

use App\Mail\mailSettingsTestMail;
use App\Mail\Transport\MicrosoftGraphException;
use App\Services\EmailConfigService;
use App\Services\SettingsService;
use Illuminate\Http\JsonResponse;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\Log;
use Symfony\Component\Mailer\Transport\Smtp\EsmtpTransport;
use Symfony\Component\Mailer\Transport\Smtp\Stream\SocketStream;

/**
 * The "Send test email" button in the mail settings. It sends straight away
 * (not through the queue) with the saved settings, to the admin who pressed
 * it, so they see at once whether mail works and, if not, why.
 */
class MailTestController extends Controller
{
    private const SMTP_TIMEOUT = 15;

    public function send(): JsonResponse
    {
        $to = Auth::user()->email;
        $service = new EmailConfigService();
        $transport = $service->usesMicrosoftGraph() ? 'microsoft_graph' : 'smtp';

        try {
            $mailable = new mailSettingsTestMail(
                (string) (app(SettingsService::class)->get('application_name') ?: 'Erugo'),
                $transport === 'microsoft_graph' ? 'Microsoft 365 (Graph API)' : 'SMTP'
            );
            $mailer = $service->configureMailer();
            // The admin is waiting for the answer: don't let an SMTP server
            // that never replies hold the request for PHP's default minute.
            $symfonyTransport = $mailer->getSymfonyTransport();
            if ($symfonyTransport instanceof EsmtpTransport) {
                $stream = $symfonyTransport->getStream();
                if ($stream instanceof SocketStream) {
                    $stream->setTimeout(self::SMTP_TIMEOUT);
                }
            }
            $mailer->to($to)->send($service->configureMailable($mailable));
        } catch (MicrosoftGraphException $e) {
            Log::warning('Test email through Microsoft 365 failed: ' . $e->getMessage());

            return response()->json([
                'status' => 'error',
                'code' => $e->reason,
                'message' => $e->getMessage(),
                'data' => ['transport' => $transport, 'retry_after' => $e->retryAfter],
            ], 422);
        } catch (\Throwable $e) {
            // Mostly SMTP errors (server unreachable, login refused). Symfony
            // doesn't put the password in these, but make sure.
            $message = $this->withoutSecrets($e->getMessage());
            Log::warning('Test email failed: ' . $message);

            return response()->json([
                'status' => 'error',
                'code' => 'send_failed',
                'message' => $message,
                'data' => ['transport' => $transport],
            ], 422);
        }

        return response()->json([
            'status' => 'success',
            'message' => 'Test email sent to ' . $to,
            'data' => ['to' => $to, 'transport' => $transport],
        ]);
    }

    private function withoutSecrets(string $text): string
    {
        $settings = app(SettingsService::class)->getMailSettings();
        foreach ([$settings['password'] ?? null, $settings['graph_client_secret'] ?? null] as $secret) {
            if (is_string($secret) && strlen($secret) >= 4) {
                $text = str_replace($secret, '[redacted]', $text);
            }
        }

        return $text;
    }
}
