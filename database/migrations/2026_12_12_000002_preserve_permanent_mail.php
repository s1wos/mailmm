<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

return new class extends Migration
{
    public function up(): void
    {
        // Capture the delivery's mailbox type once. Closing an address must not age out its history.
        DB::statement('ALTER TABLE messages ADD COLUMN is_permanent BOOLEAN NOT NULL DEFAULT FALSE');
        $permanent = 'SELECT id FROM emails WHERE owner_user_id IS NOT NULL AND expires_at IS NULL';
        DB::statement("UPDATE messages SET is_permanent = TRUE WHERE email_id IN ($permanent)");

        if (DB::getDriverName() === 'pgsql') {
            DB::unprepared(<<<SQL
                CREATE OR REPLACE FUNCTION set_message_retention() RETURNS trigger LANGUAGE plpgsql AS \$\$
                BEGIN
                    NEW.is_permanent := NEW.email_id IS NOT NULL AND EXISTS ($permanent AND id = NEW.email_id);
                    RETURN NEW;
                END;
                \$\$;
                CREATE TRIGGER message_retention BEFORE INSERT ON messages
                FOR EACH ROW EXECUTE FUNCTION set_message_retention();
                SQL);
        } else {
            DB::unprepared(<<<SQL
                CREATE TRIGGER message_retention AFTER INSERT ON messages
                WHEN NEW.email_id IS NOT NULL AND EXISTS ($permanent AND id = NEW.email_id)
                BEGIN UPDATE messages SET is_permanent = TRUE WHERE id = NEW.id; END;
                SQL);
        }

        // The minute-by-minute cleanup should not scan years of permanent mail.
        DB::statement('CREATE INDEX messages_expiring_idx ON messages (received_at, id) WHERE NOT is_permanent OR is_pending');
    }

    public function down(): void
    {
        DB::statement('DROP INDEX messages_expiring_idx');
        if (DB::getDriverName() === 'pgsql') {
            DB::unprepared('DROP TRIGGER message_retention ON messages; DROP FUNCTION set_message_retention()');
        } else {
            DB::statement('DROP TRIGGER message_retention');
        }
        DB::statement('ALTER TABLE messages DROP COLUMN is_permanent');
    }
};
