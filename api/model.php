<?php
/**
 * POST /api/model.php
 *
 * Lädt ein Modell in den Speicher oder entlädt es.
 * Body: { "provider": "lmstudio"|"ollama", "model": "...", "action": "load"|"unload" }
 * Antwort: { "ok": true, "provider": "...", "model": "...", "action": "...", "detail": {...} }
 */
declare(strict_types=1);

header('Content-Type: application/json; charset=utf-8');
header('Cache-Control: no-store');

require_once __DIR__ . '/providers.php';

function fail(int $code, string $message): void
{
    http_response_code($code);
    echo json_encode(['error' => $message]);
    exit;
}

$body = json_decode(file_get_contents('php://input') ?: '', true);
if (!is_array($body)) {
    fail(400, 'Invalid JSON body');
}

$pid = isset($body['provider']) && is_string($body['provider']) ? $body['provider'] : '';
$model = isset($body['model']) && is_string($body['model']) ? trim($body['model']) : '';
$action = isset($body['action']) && is_string($body['action']) ? strtolower($body['action']) : 'load';

$provider = provider_by_id($pid);
if ($provider === null) {
    fail(400, 'Unknown provider');
}
if ($model === '' || mb_strlen($model) > 200) {
    fail(400, 'Model is required');
}
if (!in_array($action, ['load', 'unload'], true)) {
    fail(400, 'Invalid action');
}

$cfg = app_config();
$timeout = (int)($cfg['timeout_load'] ?? 300);

// PHP beendet Skripte sonst nach 30 s (max_execution_time) – große Modelle
// brauchen zum Laden deutlich länger. Limit passend zum Timeout anheben.
set_time_limit($timeout + 15);

$result = $action === 'load'
    ? load_model($provider, $model, $timeout)
    : unload_model($provider, $model, $timeout);

if (!$result['ok']) {
    $detail = $result['error'] !== null ? ': ' . $result['error'] : '';
    fail(502, 'Model ' . $action . ' failed (' . $provider['label'] . ')' . $detail);
}

echo json_encode([
    'ok' => true,
    'provider' => $pid,
    'model' => $model,
    'action' => $action,
    'detail' => $result['data'],
], JSON_UNESCAPED_UNICODE);
