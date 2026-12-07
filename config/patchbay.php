<?php

/*
 * `php artisan patchbay:change` (smartpbx/patchbay#4386). Off until a tenant is listed.
 */
return [
    // Comma-separated domain UUIDs that Patchbay may change. Empty = every change is refused.
    'change_domains' => array_values(array_filter(array_map(
        'trim',
        explode(',', strtolower((string) env('PATCHBAY_CHANGE_DOMAINS', '')))
    ))),

    // Backups and request ids, one 0600 file per change.
    'change_store' => storage_path('app/patchbay-changes'),

    // Where the FreeSWITCH Lua scripts read the cache method and location from.
    'fusion_config' => '/etc/fusionpbx/config.conf',

    // How long the standby node waits for the replicated row, and for a new greeting file.
    'standby_wait_seconds' => 15,
    'standby_file_wait_seconds' => 45,
];
