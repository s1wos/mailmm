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

        foreach ([
            'messages_subject_prefix_index' => 'lower(substr(subject, 1, 254))',
            'messages_recipient_prefix_index' => 'lower(recipient)',
        ] as $index => $expression) {
            // An interrupted concurrent build can leave an invalid index with the expected name.
            if (DB::scalar('select count(*) from pg_index where indexrelid = to_regclass(?) and not indisvalid', [$index])) {
                DB::statement("DROP INDEX CONCURRENTLY $index");
            }
            DB::statement("CREATE INDEX CONCURRENTLY IF NOT EXISTS $index ON messages ($expression text_pattern_ops)");
        }
    }

    public function down(): void
    {
        if (DB::getDriverName() === 'pgsql') {
            DB::statement('DROP INDEX IF EXISTS messages_subject_prefix_index, messages_recipient_prefix_index');
        }
    }
};
