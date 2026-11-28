<?php
/**
 * Translate static UI copy through the loopback-only local model service.
 */

declare(strict_types=1);

require_once __DIR__ . '/../config/config.php';
require_once __DIR__ . '/../includes/auth.php';
require_once __DIR__ . '/../includes/csrf.php';

header('Content-Type: application/json; charset=utf-8');
header('Cache-Control: no-store');

function translation_response(int $status, array $data): void {
    http_response_code($status);
    echo json_encode($data, JSON_UNESCAPED_UNICODE | JSON_INVALID_UTF8_SUBSTITUTE);
    exit;
}

if (($_SERVER['REQUEST_METHOD'] ?? '') !== 'POST') {
    header('Allow: POST');
    translation_response(405, ['success' => false, 'error' => 'Method not allowed.']);
}

if (!is_logged_in()) {
    translation_response(401, ['success' => false, 'error' => 'Sign in to translate the interface.']);
}

validate_csrf();

$rawBody = file_get_contents('php://input');
if (!is_string($rawBody) || strlen($rawBody) > 65536) {
    translation_response(413, ['success' => false, 'error' => 'Translation request is too large.']);
}

$data = json_decode($rawBody, true);
$targetLanguage = is_array($data) ? ($data['target_language'] ?? null) : null;
$texts = is_array($data) ? ($data['texts'] ?? null) : null;

if (!is_string($targetLanguage) || !in_array($targetLanguage, ['en', 'hi', 'gu'], true)) {
    translation_response(400, ['success' => false, 'error' => 'Choose English, Hindi, or Gujarati.']);
}
if (!is_array($texts) || count($texts) < 1 || count($texts) > 32) {
    translation_response(400, ['success' => false, 'error' => 'Invalid interface text batch.']);
}
foreach ($texts as $text) {
    if (!is_string($text) || trim($text) === '' || mb_strlen($text, 'UTF-8') > 400) {
        translation_response(400, ['success' => false, 'error' => 'Invalid interface text.']);
    }
}

set_time_limit(0);
$payload = json_encode(
    ['target_language' => $targetLanguage, 'texts' => array_values($texts)],
    JSON_UNESCAPED_UNICODE | JSON_INVALID_UTF8_SUBSTITUTE
);
if (!is_string($payload)) {
    translation_response(500, ['success' => false, 'error' => 'Could not prepare translation request.']);
}

session_write_close();
$client = curl_init('http://127.0.0.1:8765/translate');
if ($client === false) {
    translation_response(503, ['success' => false, 'error' => 'Local translator is unavailable.']);
}

curl_setopt_array($client, [
    CURLOPT_POST => true,
    CURLOPT_POSTFIELDS => $payload,
    CURLOPT_HTTPHEADER => ['Content-Type: application/json', 'Accept: application/json'],
    CURLOPT_RETURNTRANSFER => true,
    CURLOPT_CONNECTTIMEOUT => 3,
    CURLOPT_TIMEOUT => 600,
    CURLOPT_FOLLOWLOCATION => false,
]);

$responseBody = curl_exec($client);
$curlError = curl_error($client);
$status = (int)curl_getinfo($client, CURLINFO_RESPONSE_CODE);
curl_close($client);

if (!is_string($responseBody)) {
    error_log('Local UI translation request failed: ' . $curlError);
    translation_response(503, ['success' => false, 'error' => 'Local translator is unavailable.']);
}

$response = json_decode($responseBody, true);
if (!is_array($response)) {
    error_log('Local UI translator returned invalid JSON.');
    translation_response(502, ['success' => false, 'error' => 'Local translator returned an invalid response.']);
}
if ($status < 200 || $status >= 300 || empty($response['success'])) {
    $message = is_string($response['error'] ?? null)
        ? $response['error']
        : 'Local translation failed.';
    translation_response($status >= 400 && $status <= 599 ? $status : 502, [
        'success' => false,
        'error' => $message,
    ]);
}
if (!is_array($response['translations'] ?? null) || count($response['translations']) !== count($texts)) {
    error_log('Local UI translator returned a mismatched translation count.');
    translation_response(502, ['success' => false, 'error' => 'Local translator returned an invalid response.']);
}
foreach ($response['translations'] as $translation) {
    if (!is_string($translation)) {
        error_log('Local UI translator returned a non-text translation.');
        translation_response(502, ['success' => false, 'error' => 'Local translator returned an invalid response.']);
    }
}

translation_response(200, [
    'success' => true,
    'translations' => array_values($response['translations']),
]);
