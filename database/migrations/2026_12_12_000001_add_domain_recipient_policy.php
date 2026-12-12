<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('mailbox_domains', function (Blueprint $table) {
            $table->boolean('reject_unknown')->default(true);
        });
        // Preserve catch-all on every domain already accepting mail, including the initial domain.
        DB::table('mailbox_domains')->update(['reject_unknown' => false]);

        Schema::create('mailbox_domain_checks', function (Blueprint $table) {
            $table->string('recipient', 254)->primary();
            $table->timestamp('expires_at')->index();
        });
    }

    public function down(): void
    {
        if (DB::getDriverName() === 'pgsql') {
            DB::statement('DROP FUNCTION IF EXISTS public.mailmm_accept_recipient(text)');
        }
        Schema::dropIfExists('mailbox_domain_checks');
        Schema::table('mailbox_domains', function (Blueprint $table) {
            $table->dropColumn('reject_unknown');
        });
    }
};
