<?php

use App\Settings\LogoStorage;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\Storage;

/**
 * Before 0.4.0 an uploaded SVG logo was written to images/logo.png, served
 * as image/png and never drawn. Move it to images/logo.svg, where it's now
 * served from, and put the default PNG back in logo.png.
 */
return new class extends Migration
{
    public function up(): void
    {
        $disk = Storage::disk('public');
        if (!$disk->exists(LogoStorage::PNG)) {
            return;
        }

        $contents = $disk->get(LogoStorage::PNG);
        if (str_starts_with($contents, "\x89PNG") || !LogoStorage::isSvg(null, $contents)) {
            return;
        }

        $disk->put(LogoStorage::SVG, $contents);
        if ($disk->exists(LogoStorage::DEFAULT)) {
            $disk->put(LogoStorage::PNG, $disk->get(LogoStorage::DEFAULT));
        }
    }

    public function down(): void
    {
    }
};
