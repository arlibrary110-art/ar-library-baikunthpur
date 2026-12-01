<?php
require_once __DIR__ . '/config.php';
require_once __DIR__ . '/http.php';
function ar_whatsapp_send_text(string $to, string $message): array {
    $cfg = ar_whatsapp_config();
    $url = 'https://graph.facebook.com/' . $cfg['graph_version'] . '/' . rawurlencode($cfg['phone_number_id']) . '/messages';
    return ar_http_json($url, ['Authorization: Bearer ' . $cfg['access_token']], [
        'messaging_product' => 'whatsapp', 'to' => $to, 'type' => 'text',
        'text' => ['body' => mb_substr($message, 0, 4000), 'preview_url' => false],
    ], 30);
}
