<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

return new class extends Migration
{
    public $withinTransaction = false;

    public function up(): void
    {
        $concurrently = '';
        if (DB::getDriverName() === 'pgsql') {
            $concurrently = 'CONCURRENTLY';
            if (DB::scalar("SELECT EXISTS (SELECT FROM pg_index WHERE indexrelid = to_regclass('messages_archive_publication_idx') AND NOT indisvalid)")) {
                DB::statement('DROP INDEX CONCURRENTLY messages_archive_publication_idx');
            }
        }
        DB::statement("CREATE INDEX $concurrently IF NOT EXISTS messages_archive_publication_idx ON messages (archive_publication) WHERE archive_publication IS NOT NULL");
    }

    public function down(): void
    {
        DB::statement('DROP INDEX IF EXISTS messages_archive_publication_idx');
    }
};
