<?php

namespace App\Jobs;

use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Queue\Queueable;
use App\Services\EmailConfigService;
use Illuminate\Mail\Mailable;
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
        $this->mailableData = $mailableData;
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
