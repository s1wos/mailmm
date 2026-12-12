#!/bin/sh
set -eu
: "${SMTP_LOOKUP_PASSWORD:?required}"
if [ "$MAILMM_DB_USER" = mailmm_smtp_lookup ]; then
    echo "The application and SMTP lookup require separate database roles." >&2
    exit 1
fi

psql -X -v ON_ERROR_STOP=1 <<'SQL'
\getenv lookup_password SMTP_LOOKUP_PASSWORD
\getenv app_user MAILMM_DB_USER
BEGIN;
SELECT 'CREATE ROLE mailmm_smtp_lookup LOGIN'
    WHERE NOT EXISTS (SELECT FROM pg_roles WHERE rolname = 'mailmm_smtp_lookup') \gexec
ALTER ROLE mailmm_smtp_lookup PASSWORD :'lookup_password';
SELECT format('GRANT CONNECT ON DATABASE %I TO mailmm_smtp_lookup', current_database()) \gexec
GRANT USAGE ON SCHEMA public TO mailmm_smtp_lookup;
GRANT SELECT (name) ON public.mailbox_domains TO mailmm_smtp_lookup;

-- The lookup role can check one recipient without reading the mailbox or check lists.
-- Own the function as the application, never as the provisioning superuser.
SET LOCAL ROLE :"app_user";
CREATE OR REPLACE FUNCTION public.mailmm_accept_recipient(text)
RETURNS boolean LANGUAGE sql STABLE SECURITY DEFINER
SET search_path = pg_catalog, pg_temp
AS $$
    SELECT strpos($1, '@') > 1 AND EXISTS (
        SELECT 1 FROM public.mailbox_domains d
        WHERE d.name = split_part($1, '@', -1)
          AND (
              NOT d.reject_unknown
              OR $1 = 'postmaster@' || d.name
              OR EXISTS (
                  SELECT 1 FROM public.emails e
                  WHERE e.email = $1 AND e.closed_at IS NULL
                    AND e.created_at <= statement_timestamp() AT TIME ZONE 'UTC'
                    AND (e.expires_at IS NULL OR e.expires_at > statement_timestamp() AT TIME ZONE 'UTC')
              )
              OR EXISTS (
                  SELECT 1 FROM public.mailbox_domain_checks c
                  WHERE c.recipient = $1 AND c.expires_at > statement_timestamp() AT TIME ZONE 'UTC'
              )
          )
    )
$$;
REVOKE ALL ON FUNCTION public.mailmm_accept_recipient(text) FROM PUBLIC;
GRANT EXECUTE ON FUNCTION public.mailmm_accept_recipient(text) TO mailmm_smtp_lookup;
COMMIT;
SQL
