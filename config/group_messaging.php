<?php

// Group MMS (Telnyx). Off unless enabled AND the domain AND the number are listed.
$list = fn (?string $value) => array_values(array_filter(array_map('trim', explode(',', (string) $value))));

return [
    'enabled' => (bool) env('GROUP_SMS_ENABLED', false),
    // Comma-separated domain UUIDs.
    'domains' => $list(env('GROUP_SMS_DOMAINS')),
    // Comma-separated local numbers in E.164.
    'numbers' => $list(env('GROUP_SMS_NUMBERS')),
];
