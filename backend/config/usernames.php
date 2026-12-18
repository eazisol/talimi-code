<?php

return [
    // Minimum days between two username changes (Platform Settings: communication.username_change_days).
    'change_days' => 30,
    // Reserved words nobody may take (compared case-insensitively).
    'reserved' => [
        'admin', 'administrator', 'support', 'talimi', 'tali', 'root', 'system', 'staff', 'moderator',
        'official', 'help', 'security', 'billing', 'payments', 'api', 'null', 'undefined', 'anonymous',
        'mentor', 'provider', 'student', 'teacher',
    ],
];
