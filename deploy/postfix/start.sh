#!/bin/sh
set -eu
: "${MX_HOST:?required}" "${SMTP_LOOKUP_PASSWORD:?required}"
case "$MX_HOST" in *[!a-zA-Z0-9.-]*) echo "Invalid MX hostname" >&2; exit 1;; esac
cd /var/www
message_size_limit=$(php artisan mail:parse --check-limit) || { echo "$message_size_limit" >&2; exit 1; }

umask 0077
host_history=/var/spool/postfix/.mailmm-mx-hosts
touch "$host_history"
awk -F '[,[:space:]]+' '{
    for (i = 1; i <= NF; i++) {
        host = tolower($i)
        if (host != "" && !seen[host]++) print host
    }
}' "$host_history" - > "$host_history.new" <<EOF
$MX_HOST
${MX_PREVIOUS_HOSTS:-}
EOF
mv "$host_history.new" "$host_history"
MAILMM_SPOOL_HOSTS=$(paste -sd, "$host_history")
export MAILMM_SPOOL_HOSTS

write_lookup() {
    cat > "$1" <<EOF
hosts = $DB_HOST:$DB_PORT
dbname = $DB_DATABASE
user = mailmm_smtp_lookup
password = $SMTP_LOOKUP_PASSWORD
query = $2
EOF
    chown root:postfix "$1"
    chmod 0640 "$1"
}

domain_map=/etc/postfix/mailmm-domains.cf
recipient_map=/etc/postfix/mailmm-recipients.cf
write_lookup "$domain_map" "SELECT 1 FROM public.mailbox_domains WHERE name = lower('%s')"
virtual_domains="proxy:pgsql:$domain_map"
recipient_query="SELECT 1 WHERE public.mailmm_accept_recipient(lower('%s'))"
if [ -n "${FORWARD_BOUNCE_DOMAIN:-}" ]; then
    bounce_domain=$(php -r 'require "vendor/autoload.php"; echo App\Rules\MailboxDomainName::parse((string) getenv("FORWARD_BOUNCE_DOMAIN"));')
    if [ -z "$bounce_domain" ]; then
        echo "Invalid FORWARD_BOUNCE_DOMAIN" >&2
        exit 1
    fi
    virtual_domains="$virtual_domains, $bounce_domain"
    # The dedicated return domain validates signed DSNs in mail:parse.
    recipient_query="$recipient_query OR (lower('%d') = '$bounce_domain' AND NOT EXISTS (SELECT 1 FROM public.mailbox_domains WHERE name = '$bounce_domain'))"
fi
write_lookup "$recipient_map" "$recipient_query"
unset SMTP_LOOKUP_PASSWORD

umask 0027
php artisan config:cache
chgrp www-data bootstrap/cache/config.php
chmod 0640 bootstrap/cache/config.php
umask 0022

# Match the exact envelope address used by mail:parse, without stripping +extensions.
postconf -e "myhostname = $MX_HOST" "mydestination =" "relay_domains =" \
    "virtual_mailbox_domains = $virtual_domains" "virtual_mailbox_maps = proxy:pgsql:$recipient_map" \
    "recipient_delimiter =" "smtpd_reject_unlisted_recipient = yes" "unknown_virtual_mailbox_reject_code = 550" \
    "virtual_transport = mailmm" "mailmm_destination_recipient_limit = 1" "enable_long_queue_ids = yes" \
    "smtpd_relay_restrictions = reject_unauth_destination" \
    "message_size_limit = $message_size_limit" \
    "inet_interfaces = all" "maillog_file = /dev/stdout" "smtpd_tls_security_level = none"
postconf -P 'smtp/inet/max_use=1'
# With flags=q a literal <> would be quoted, hiding the empty DSN sender from mail:parse.
postconf -M 'mailmm/unix=mailmm unix - n n - - pipe flags=q null_sender= user=www-data argv=/usr/local/bin/php /var/www/artisan mail:parse --postfix --recipient=${recipient} --mail-from=${sender} --client-ip=${client_address} --helo=${client_helo}'
if [ -r /etc/letsencrypt/live/mailmm/fullchain.pem ]; then
    postconf -e 'smtpd_tls_security_level = may' \
        'smtpd_tls_cert_file = /etc/letsencrypt/live/mailmm/fullchain.pem' \
        'smtpd_tls_key_file = /etc/letsencrypt/live/mailmm/privkey.pem'
fi
exec postfix start-fg
