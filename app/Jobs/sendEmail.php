<?php

namespace App\Jobs;

use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Queue\Queueable;
use App\Services\EmailConfigService;
use Illuminate\Mail\Mailable;
use App\Models\User;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Database\Eloquent\Model;
use App\Mail\Transport\MicrosoftGraphException;
use Illuminate\Queue\Jobs\SyncJob;
class sendEmail implements ShouldQueue
{
    use Queueable;
    public $to;
    public $mailableClass;
    public $mailableData;
    /**
     * Create a new job instance.
     */
    public function __construct(String $to, String $mailableClass, $mailableData = [])
    {
        $this->to = $to;
        $this->mailableClass = $mailableClass;
        $this->mailableData = self::withoutSecrets($mailableData);
    }

    /** User columns no email needs, and that shouldn't sit in the jobs table. */
    private const USER_SECRETS = [
        'password',
        'remember_token',
        'totp_secret',
        'two_factor_recovery_codes',
    ];

    /**
     * The job is stored whole in the jobs table until it runs, and in
     * failed_jobs if it can't be sent. Models inside this list are stored
     * with everything on them, so users are swapped for copies without
     * their password hash, two-factor secrets, or the API token they
     * signed in with.
     */
    private static function withoutSecrets($value)
    {
        if (is_array($value)) {
            return array_map(fn ($item) => self::withoutSecrets($item), $value);
        }

        if (!$value instanceof Model) {
            return $value;
        }

        $copy = $value instanceof User
            ? $value->newFromBuilder(array_diff_key($value->getAttributes(), array_flip(self::USER_SECRETS)))
            : clone $value;

        return $copy->setRelations(array_map(
            fn ($related) => $related instanceof Collection
                ? $related->map(fn ($item) => self::withoutSecrets($item))
                : self::withoutSecrets($related),
            $value->getRelations()
        ));
    }

    /**
     * Execute the job.
     */
    public function handle(): void
    {
        $emailService = new EmailConfigService();
        $mailer = $emailService->configureMailer();
        $mailable = new $this->mailableClass(...$this->mailableData);
        $mailable = $emailService->configureMailable($mailable);

        try {
            $mailer->to($this->to)->send($mailable);
        } catch (MicrosoftGraphException $e) {
            // Microsoft 365 limits how many mails a mailbox sends per minute.
            // Try again when it says to instead of failing straight away.
            // (A sync queue can't hold a job back, so there it just fails.)
            if ($e->reason === 'throttled' && $this->job && !$this->job instanceof SyncJob) {
                $this->release($e->retryAfter ?? 60);
                return;
            }
            throw $e;
        }
    }
}
