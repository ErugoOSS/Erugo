<?php

use Illuminate\Database\Migrations\Migration;

return new class extends Migration
{
    /**
     * The "share created" email moved to shareCreatedMailV2.twig, because its
     * link can now carry a recipient's personal token (issue #374). An admin's
     * customised copy of the old template would otherwise be dropped, or, if
     * it kept winning, send links without the token. Carry it over with the
     * new link in place of the old one.
     */
    public function up(): void
    {
        $dir = storage_path('templates/emails');
        $old = $dir . '/shareCreatedMail.twig';
        $new = $dir . '/shareCreatedMailV2.twig';
        if (!is_file($old) || is_file($new)) {
            return;
        }

        $link = '{% block action_url %}{{ settings.application_url }}/shares/{{ share.long_id }}'
            . '{% if access_token %}?r={{ access_token }}{% endif %}{% endblock %}';
        $content = preg_replace('/{% block action_url %}.*?{% endblock %}/s', $link, (string) file_get_contents($old), 1, $count);
        if ($count === 1) {
            file_put_contents($new, $content);
        }
    }

    public function down(): void
    {
        // The old copy is left where it was, so there is nothing to undo.
    }
};
