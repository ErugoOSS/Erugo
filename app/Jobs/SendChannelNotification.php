<?php

namespace App\Jobs;

use App\Models\NotificationChannel;
use App\Services\Notifications\ChannelSender;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Queue\Queueable;
use Illuminate\Support\Facades\Log;

/**
 * Sends one event to one notification channel.
 *
 * The message is built when the event happens and carried in the job, so it
 * says what was true then (the download count, say) and still goes out if
 * the share has been deleted by the time the job runs.
 */
class SendChannelNotification implements ShouldQueue
{
    use Queueable;

    // Three goes in all, a minute and then five minutes apart. That covers a
    // receiver that is restarting without keeping jobs around for hours.
    public $tries = 3;
    public $backoff = [60, 300];

    // The request itself gives up after 10 seconds (see ChannelSender). This
    // is well under the queue's retry_after of 90, so a job is never picked
    // up a second time while it is still running.
    public $timeout = 30;

    /**
     * @param array<string,mixed> $message See NotificationEvents.
     */
    public function __construct(
        public int $channelId,
        public array $message,
        public string $deliveryId,
    ) {
        // If the event was raised inside a database transaction, wait for it
        // to be committed, so the job never runs for something rolled back.
        $this->afterCommit();
    }

    public function handle(ChannelSender $sender): void
    {
        try {
            $channel = NotificationChannel::with('user')->find($this->channelId);
            if (!$channel || !$channel->enabled || !$channel->ownerMayUseChannels()) {
                return;
            }

            $result = $sender->send($channel, $this->message, $this->deliveryId);

            if (!$result['ok'] && $result['retry'] && $this->job && $this->attempts() < $this->tries) {
                $this->release($this->backoff[$this->attempts() - 1] ?? 300);
            }
        } catch (\Throwable $e) {
            // Nothing is thrown from here: a channel that can't be reached
            // shouldn't fill the failed jobs table.
            Log::warning('Notification channel ' . $this->channelId . ' could not be sent to: ' . $e->getMessage());
        }
    }
}
