<?php
require_once __DIR__ . '/config.php';
if ($_SERVER['REQUEST_METHOD'] === 'GET') {
    try {
        $mode = $_GET['hub_mode'] ?? $_GET['hub.mode'] ?? '';
        $token = $_GET['hub_verify_token'] ?? $_GET['hub.verify_token'] ?? '';
        $challenge = $_GET['hub_challenge'] ?? $_GET['hub.challenge'] ?? '';
        if ($mode === 'subscribe' && hash_equals(ar_whatsapp_verify_token(), (string)$token)) {
            http_response_code(200); header('Content-Type: text/plain'); echo $challenge; exit;
        }
        http_response_code(403); echo 'Forbidden'; exit;
    } catch (Throwable $e) { error_log('AR WhatsApp verify: ' . $e->getMessage()); http_response_code(500); echo 'Configuration error'; exit; }
}
if ($_SERVER['REQUEST_METHOD'] !== 'POST') { http_response_code(405); exit; }

$raw = file_get_contents('php://input');
try {
    $cfg = ar_whatsapp_config();
    $signature = $_SERVER['HTTP_X_HUB_SIGNATURE_256'] ?? '';
    $expected = 'sha256=' . hash_hmac('sha256', $raw, $cfg['app_secret']);
    if ($signature === '' || !hash_equals($expected, $signature)) { http_response_code(403); echo 'Invalid signature'; exit; }
    $event = json_decode($raw, true);
    if (!is_array($event)) { http_response_code(400); echo 'Invalid JSON'; exit; }

    // Process the event synchronously in this first test version. Configure a
    // queue/worker before production-scale traffic; do not assume delivery is exactly once.
    require_once __DIR__ . '/send_message.php';
    require_once __DIR__ . '/ai.php';
    $handled = false;
    foreach (($event['entry'] ?? []) as $entry) foreach (($entry['changes'] ?? []) as $change) {
        $value = $change['value'] ?? [];
        foreach (($value['messages'] ?? []) as $message) {
            if (($message['type'] ?? '') !== 'text') continue;
            $from = preg_replace('/\D+/', '', (string)($message['from'] ?? ''));
            $body = trim((string)($message['text']['body'] ?? ''));
            if ($from === '' || $body === '') continue;
            // Phase 1 only: general AI enquiries. Member data lookup is NOT yet wired.
            $reply = ar_ai_reply($body, 'No verified member record was looked up for this message.');
            ar_whatsapp_send_text($from, $reply);
            $handled = true;
        }
    }
    http_response_code(200); header('Content-Type: text/plain'); echo 'EVENT_RECEIVED';
} catch (Throwable $e) {
    error_log('AR Library WhatsApp webhook: ' . $e->getMessage());
    http_response_code(500); echo 'Webhook processing failed';
}
