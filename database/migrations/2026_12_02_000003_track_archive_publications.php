<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

return new class extends Migration
{
    public function up(): void
    {
        $postgres = DB::getDriverName() === 'pgsql';
        $type = $postgres ? 'xid8' : 'integer';
        DB::statement("ALTER TABLE messages ADD COLUMN archive_publication $type");
        DB::statement('CREATE TABLE panel_archive_state (id integer PRIMARY KEY, reset_revision bigint NOT NULL, publication bigint NOT NULL)');
        DB::statement('INSERT INTO panel_archive_state VALUES (1, 0, 0)');

        $columns = 'id, email_id, recipient, received_at, is_pending, "from", from_name, subject';
        $old = 'OLD.'.str_replace(', ', ', OLD.', $columns);
        $new = 'NEW.'.str_replace(', ', ', NEW.', $columns);
        if ($postgres) {
            DB::unprepared(<<<SQL
                CREATE OR REPLACE FUNCTION track_panel_archive_message() RETURNS trigger LANGUAGE plpgsql AS \$\$
                BEGIN
                    IF TG_OP = 'UPDATE' AND ROW($old) IS NOT DISTINCT FROM ROW($new) THEN RETURN NEW; END IF;
                    IF TG_OP <> 'INSERT' AND NOT OLD.is_pending
                        AND (TG_OP <> 'DELETE' OR OLD.archive_publication IS DISTINCT FROM '0'::xid8) THEN
                        UPDATE panel_archive_state SET reset_revision = reset_revision + 1 WHERE id = 1;
                    END IF;
                    IF TG_OP = 'DELETE' THEN RETURN OLD; END IF;
                    IF NOT NEW.is_pending THEN NEW.archive_publication := pg_current_xact_id(); END IF;
                    RETURN NEW;
                END;
                \$\$;
                CREATE TRIGGER panel_archive_message BEFORE INSERT OR DELETE OR UPDATE OF $columns ON messages
                FOR EACH ROW EXECUTE FUNCTION track_panel_archive_message();
                SQL);
        } else {
            $publish = 'UPDATE panel_archive_state SET publication = publication + 1 WHERE id = 1;
                UPDATE messages SET archive_publication = (SELECT publication FROM panel_archive_state WHERE id = 1) WHERE id = NEW.id;';
            DB::unprepared(<<<SQL
                CREATE TRIGGER panel_archive_insert AFTER INSERT ON messages WHEN NOT NEW.is_pending BEGIN $publish END;
                CREATE TRIGGER panel_archive_publish AFTER UPDATE OF is_pending ON messages
                WHEN OLD.is_pending AND NOT NEW.is_pending BEGIN $publish END;
                CREATE TRIGGER panel_archive_edit AFTER UPDATE OF $columns ON messages
                WHEN NOT OLD.is_pending AND ($old) IS NOT ($new)
                BEGIN UPDATE panel_archive_state SET reset_revision = reset_revision + 1 WHERE id = 1; END;
                CREATE TRIGGER panel_archive_delete AFTER DELETE ON messages WHEN NOT OLD.is_pending AND OLD.archive_publication IS NOT 0
                BEGIN UPDATE panel_archive_state SET reset_revision = reset_revision + 1 WHERE id = 1; END;
                SQL);
        }
    }

    public function down(): void
    {
        if (DB::getDriverName() === 'pgsql') {
            DB::unprepared('DROP TRIGGER panel_archive_message ON messages; DROP FUNCTION track_panel_archive_message()');
        } else {
            DB::unprepared('DROP TRIGGER panel_archive_insert; DROP TRIGGER panel_archive_publish; DROP TRIGGER panel_archive_edit; DROP TRIGGER panel_archive_delete;');
        }
        DB::statement('ALTER TABLE messages DROP COLUMN archive_publication');
        DB::statement('DROP TABLE panel_archive_state');
    }
};
