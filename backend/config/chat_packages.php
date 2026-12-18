<?php

return [
    // What counts against a message package is NOT decided with the client yet, so counting is blocked (null) until it is:
    //   'student_messages' - every message the student sends in the conversation
    //   'provider_replies' - every reply the provider sends in the conversation
    'counting_rule' => env('CHAT_PACKAGE_COUNTING_RULE'), // null = blocked: nothing is consumed

    // A package can only become active after a CONFIRMED payment. Real payments are disabled, so this stays false: the service
    // refuses to activate any package. Only a future, approved payment webhook may switch it on.
    'payment_confirmation_enabled' => (bool) env('CHAT_PACKAGE_PAYMENT_CONFIRMATION_ENABLED', false),

    'max_messages' => 1000,
];
