<?php

namespace Tests\Feature;

use App\Mail\reverseShareInviteMail;
use App\Models\ReverseShareInvite;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

// The guest link in a reverse-share invite is about 1000 characters long. The
// fallback copy of it under the button must be allowed to wrap, or the mail
// becomes many times wider than the screen (#90).
class EmailLongLinkTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        $this->seed();
    }

    public function test_fallback_link_can_wrap(): void
    {
        $sender = User::createAccount([
            'name' => 'Sender',
            'email' => 'sender@example.com',
            'password' => 'password',
        ], ['active' => true]);

        $invite = ReverseShareInvite::create([
            'user_id' => $sender->id,
            'recipient_name' => 'Guest',
            'recipient_email' => 'guest@example.com',
            'expires_at' => now()->addDays(7),
        ]);

        $token = str_repeat('a', 1000);
        $html = (new reverseShareInviteMail($sender, $invite, $token))->render();

        $this->assertMatchesRegularExpression(
            '/<p class="f-fallback sub" style="[^"]*word-break: break-all[^"]*">[^<]*invite_token=' . $token . '/',
            $html
        );
    }
}
