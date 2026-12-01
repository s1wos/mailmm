<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

return new class extends Migration
{
    public $withinTransaction = false;

    public function up(): void
    {
        if (DB::getDriverName() !== 'pgsql') {
            return;
        }

        DB::statement(<<<'SQL'
            CREATE OR REPLACE FUNCTION archive_word_prefixes(text) RETURNS text[]
            LANGUAGE sql IMMUTABLE STRICT PARALLEL SAFE
            RETURN ARRAY(
                SELECT hit[1] FROM regexp_matches(lower($1), '(?<![[:alnum:]])([[:alnum:]]{2})', 'g') AS hit
            )
            SQL);
        if (DB::scalar("SELECT count(*) FROM pg_index WHERE indexrelid = to_regclass('messages_subject_words_index') AND NOT indisvalid")) {
            DB::statement('DROP INDEX CONCURRENTLY messages_subject_words_index');
        }
        DB::statement('CREATE INDEX CONCURRENTLY IF NOT EXISTS messages_subject_words_index ON messages USING gin (archive_word_prefixes(subject))');
        DB::statement('DROP INDEX CONCURRENTLY IF EXISTS messages_subject_prefix_index');
    }

    public function down(): void
    {
        if (DB::getDriverName() === 'pgsql') {
            // RollbackMigrator restores the previous schema inside a transaction.
            DB::statement('CREATE INDEX IF NOT EXISTS messages_subject_prefix_index ON messages (lower(substr(subject, 1, 254)) text_pattern_ops)');
            DB::statement('DROP INDEX IF EXISTS messages_subject_words_index');
            DB::statement('DROP FUNCTION IF EXISTS archive_word_prefixes(text)');
        }
    }
};
