<?php
/**
 * GET /api/models.php
 *
 * Liefert alle konfigurierten Provider mit ihren Modellen:
 * {
 *   "providers": [
 *     { "id": "lmstudio", "label": "LM Studio", "kind": "lmstudio",
 *       "online": true, "error": null,
 *       "models": [ { "id": "...", "label": "...", "type": "llm",
 *                     "loaded": true, "size": 123, "params": "7B" } ] },
 *     { "id": "ollama", "label": "Ollama", "kind": "ollama", "online": false,
 *       "error": "not reachable", "models": [] }
 *   ],
 *   "default": { "provider": "lmstudio", "model": "..." }
 * }
 *
 * Ein nicht erreichbarer Provider ist kein Fehler – er wird mit
 * "online": false ausgeliefert, damit das Frontend ihn anzeigen kann.
 */
declare(strict_types=1);

header('Content-Type: application/json; charset=utf-8');
header('Cache-Control: no-store');

require_once __DIR__ . '/providers.php';

$cfg = app_config();
$timeout = (int)($cfg['timeout_models'] ?? 8);
$list = providers();

// PHP beendet Skripte sonst nach 30 s (max_execution_time) – auf Windows zählt
// dabei auch die Wartezeit auf die Server. Jeder Provider wird einzeln
// abgefragt, daher das Limit an deren Anzahl ausrichten.
set_time_limit((count($list) + 1) * $timeout + 15);

$providers = [];
foreach ($list as $provider) {
    $result = list_models($provider, $timeout);
    $providers[] = [
        'id' => $provider['id'],
        'label' => $provider['label'],
        'kind' => $provider['kind'],
        'online' => $result['error'] === null,
        'error' => $result['error'],
        'models' => $result['models'],
    ];
}

echo json_encode([
    'providers' => $providers,
    'default' => default_selection(),
], JSON_UNESCAPED_UNICODE);
