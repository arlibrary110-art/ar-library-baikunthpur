<?php
// Uses PHP streams so the existing Dockerfile does not need the cURL extension.
function ar_http_json(string $url, array $headers, array $payload, int $timeout = 35): array {
    $headers[] = 'Content-Type: application/json';
    $context = stream_context_create(['http' => [
        'method' => 'POST',
        'header' => implode("\r\n", $headers),
        'content' => json_encode($payload, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES),
        'timeout' => $timeout,
        'ignore_errors' => true,
    ]]);
    $body = @file_get_contents($url, false, $context);
    $status = 0;
    foreach (($http_response_header ?? []) as $header) {
        if (preg_match('/^HTTP\/\S+\s+(\d{3})/', $header, $m)) $status = (int)$m[1];
    }
    if ($body === false) throw new RuntimeException('HTTP request failed; check outbound network and TLS configuration.');
    $decoded = json_decode($body, true);
    if ($status < 200 || $status >= 300) throw new RuntimeException('Remote API returned HTTP ' . $status . ': ' . substr($body, 0, 1500));
    if (!is_array($decoded)) throw new RuntimeException('Remote API returned invalid JSON.');
    return $decoded;
}
