<?php

return [
    // Sensitive matching filters (e.g. provider gender) stay OFF until the client approves the policy. While off, a saved
    // gender preference is stored but never applied, and provider gender is never used for ranking or filtering.
    'sensitive_filters_enabled' => (bool) env('ASSISTANT_SENSITIVE_FILTERS_ENABLED', false),
];
