<?php

declare(strict_types=1);

return [
    'enabled' => filter_var(env('LLM_ENABLED', false), FILTER_VALIDATE_BOOLEAN),
    'base_url' => rtrim((string) env('LLM_BASE_URL', 'https://api.openai.com/v1'), '/'),
    'api_key' => (string) env('LLM_API_KEY', ''),
    'model' => (string) env('LLM_MODEL', 'gpt-4o-mini'),
    'timeout_seconds' => (int) env('LLM_TIMEOUT_SECONDS', 15),
    'max_retries' => (int) env('LLM_MAX_RETRIES', 2),
    'force_failure' => filter_var(env('LLM_FORCE_FAILURE', false), FILTER_VALIDATE_BOOLEAN),
];
