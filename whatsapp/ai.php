<?php
require_once __DIR__ . '/config.php';
require_once __DIR__ . '/http.php';
function ar_ai_reply(string $userMessage, string $verifiedContext = ''): string {
    $cfg = ar_whatsapp_config();
    $instructions = 'You are the official AR Library Baikunthpur WhatsApp assistant. Reply in simple Hindi or Hinglish matching the user. Help new visitors with general enquiries. Never invent fees, timings, seat availability, or policies. For member-specific information, only use verified backend context explicitly provided. If information is missing, say library staff must confirm it. Keep replies concise.';
    $result = ar_http_json('https://api.openai.com/v1/responses',
        ['Authorization: Bearer ' . $cfg['openai_api_key']],
        ['model' => $cfg['openai_model'], 'instructions' => $instructions,
         'input' => "User message:\n{$userMessage}\n\nVerified context:\n{$verifiedContext}"], 45);
    if (!empty($result['output_text'])) return trim($result['output_text']);
    $text = '';
    foreach (($result['output'] ?? []) as $item) foreach (($item['content'] ?? []) as $part) {
        if (($part['type'] ?? '') === 'output_text') $text .= ($part['text'] ?? '');
    }
    return trim($text) ?: 'माफ़ कीजिए, अभी जवाब उपलब्ध नहीं है। कृपया थोड़ी देर बाद प्रयास करें।';
}
