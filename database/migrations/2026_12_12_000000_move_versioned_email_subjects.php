<?php

use App\Models\Setting;
use Illuminate\Database\Migrations\Migration;

/**
 * The email template editor saved the subject of a versioned template
 * (reverseShareInviteMailV2) under email_subject_reverseShareInviteMailV2.twig,
 * but the mail reads email_subject_reverseShareInviteMail.twig, so the edit
 * never reached anyone. Move any such subject to the key the mail reads. The
 * editor showed the admin the saved one, so it wins over the seeded default.
 */
return new class extends Migration
{
    public function up(): void
    {
        $versioned = Setting::where('key', 'like', 'email_subject_%')
            ->orderBy('key')
            ->get()
            ->filter(fn (Setting $s) => preg_match('/V\d+\.twig$/', $s->key));

        foreach ($versioned as $setting) {
            $key = preg_replace('/V\d+\.twig$/', '.twig', $setting->key);
            Setting::updateOrCreate(
                ['key' => $key],
                ['value' => $setting->value, 'group' => 'system.emails.subjects']
            );
            $setting->delete();
        }
    }

    public function down(): void
    {
        // The subject now sits where the mail reads it. Moving it back would
        // only stop it working again.
    }
};
