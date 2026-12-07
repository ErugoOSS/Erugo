<?php

namespace App\Jobs;

use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Queue\Queueable;
use App\Models\Share;
use App\Jobs\sendEmail;
use App\Mail\shareExpiryWarningMail;
use App\Services\SettingsService;
use App\Services\Notifications\NotificationEvents;

class sendExpiryWarningEmails implements ShouldQueue
{
    use Queueable;

    /**
     * Create a new job instance.
     */
    public function __construct()
    {
        //
    }

    /**
     * Execute the job.
     */
    public function handle(): void
    {
        $settingsService = new SettingsService();

        $sendEmails = $settingsService->get('emails_share_expiry_warning_enabled') ?? true;

        // Notification channels hear about an expiring share whether or not
        // the email is turned on, so each has its own "already sent" flag.
        // With the email off, sent_expiry_warning is left alone as before.
        $expiry_warning_days = $settingsService->get('expiry_warning_days') ?? 3;
        $shares = Share::where('expires_at', '<', now()->addDays($expiry_warning_days))
            ->where('expires_at', '>', now())
            ->where(function ($query) use ($sendEmails) {
                $query->where('sent_expiry_notification', false);
                if ($sendEmails) {
                    $query->orWhere('sent_expiry_warning', false);
                }
            })
            ->whereNotIn('status', ['pending_deletion', 'deleted'])
            ->get();

        foreach ($shares as $share) {
            if ($sendEmails && !$share->sent_expiry_warning) {
                // The owner can be gone (shares.user_id is SET NULL on user delete): no mail, but still mark it processed.
                if ($share->user && $share->user->email) {
                    sendEmail::dispatch($share->user->email, shareExpiryWarningMail::class, ['share' => $share]);
                }
                $share->sent_expiry_warning = true;
            }

            if (!$share->sent_expiry_notification) {
                NotificationEvents::shareExpiring($share);
                $share->sent_expiry_notification = true;
            }

            $share->save();
        }
    }
}
