<?php

$history = env('MX_PREVIOUS_HOSTS', '').','.env('MAILMM_SPOOL_HOSTS', '');

return [
    'domain' => strtolower(env('MAILBOX_DOMAIN', 'mailmm.test')),
    'search_enabled' => env('MAILBOX_SEARCH_ENABLED', false),
    'search_cursor_version' => env('MAILBOX_SEARCH_CURSOR_VERSION', '1'),
    'mx_host' => strtolower(env('MX_HOST', 'mx.mailmm.test')),
    'previous_mx_hosts' => preg_split('/[\s,]+/', strtolower($history), flags: PREG_SPLIT_NO_EMPTY),
    'max_message_bytes' => env('MAILBOX_MAX_MESSAGE_BYTES', 10 * 1024 * 1024),
];
