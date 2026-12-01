<?php
// Secrets must be configured in Render Environment Variables, never committed.
function ar_whatsapp_env(string $name, bool $required = true, string $default = ''): string {
    $value = getenv($name);
    if ($value === false || trim((string)$value) === '') {
        if ($required) throw new RuntimeException('Missing environment variable: ' . $name);
        return $default;
    }
    return trim((string)$value);
}
function ar_whatsapp_verify_token(): string {
    return ar_whatsapp_env('WHATSAPP_VERIFY_TOKEN');
}
function ar_whatsapp_config(): array {
    return [
        'access_token' => ar_whatsapp_env('WHATSAPP_ACCESS_TOKEN'),
        'phone_number_id' => ar_whatsapp_env('WHATSAPP_PHONE_NUMBER_ID'),
        'app_secret' => ar_whatsapp_env('WHATSAPP_APP_SECRET'),
        'graph_version' => ar_whatsapp_env('WHATSAPP_GRAPH_VERSION', false, 'v24.0'),
        'openai_api_key' => ar_whatsapp_env('OPENAI_API_KEY'),
        'openai_model' => ar_whatsapp_env('OPENAI_MODEL', false, 'gpt-5-mini'),
    ];
}
