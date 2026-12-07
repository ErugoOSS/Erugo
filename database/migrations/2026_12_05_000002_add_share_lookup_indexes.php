<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Indexes for the columns the share lists look rows up by. SQLite and
 * Postgres don't index a foreign key on their own, so without these, loading
 * the files for a list of shares reads the whole files table.
 *
 * MySQL already indexes foreign keys, so a column that has one is skipped.
 */
return new class extends Migration
{
    private const COLUMNS = [
        ['files', 'share_id'],
        ['shares', 'user_id'],
        ['shares', 'invite_id'],
        ['downloads', 'share_id'],
        ['settings', 'group'],
    ];

    private const NAME_SUFFIX = '_lookup_index';

    public function up(): void
    {
        foreach (self::COLUMNS as [$table, $column]) {
            if (Schema::hasIndex($table, [$column])) {
                continue;
            }

            Schema::table($table, function (Blueprint $blueprint) use ($table, $column) {
                $blueprint->index($column, $this->name($table, $column));
            });
        }
    }

    public function down(): void
    {
        foreach (self::COLUMNS as [$table, $column]) {
            $name = $this->name($table, $column);

            if (!Schema::hasIndex($table, $name)) {
                continue;
            }

            Schema::table($table, function (Blueprint $blueprint) use ($name) {
                $blueprint->dropIndex($name);
            });
        }
    }

    private function name(string $table, string $column): string
    {
        return $table . '_' . $column . self::NAME_SUFFIX;
    }
};
