<?php
/**
 * Gemeinsame Helfer für die Anbindung lokaler LLM-Server.
 *
 * Unterstützt werden zwei "Arten" (config: kind):
 *   - lmstudio: native REST-API (/api/v1/models, load/unload)
 *               + OpenAI-kompatibles /v1/chat/completions
 *   - ollama:   native API (/api/tags, /api/ps, /api/chat)
 *
 * Der Client schickt nur Provider-ID und Modell-ID. Basis-URLs kommen
 * ausschließlich aus der Konfiguration (kein SSRF über Client-Daten).
 */
declare(strict_types=1);

// Warnungen dürfen die JSON-Antworten der Endpunkte nicht zerstören (sonst
// kann das Frontend die Antwort nicht mehr parsen). Sie landen im PHP-Log.
ini_set('display_errors', '0');
ini_set('log_errors', '1');

/**
 * Überschreibt $base rekursiv mit $override. Listen (z. B. Endpunkt-Pfade)
 * werden dabei komplett ersetzt statt elementweise verschmolzen – sonst
 * blieben bei einer lokalen Überschreibung alte Einträge übrig.
 */
function merge_config(array $base, array $override): array
{
    foreach ($override as $key => $value) {
        if (
            is_array($value) && !array_is_list($value)
            && isset($base[$key]) && is_array($base[$key])
        ) {
            $base[$key] = merge_config($base[$key], $value);
        } else {
            $base[$key] = $value;
        }
    }
    return $base;
}

function app_config(): array
{
    static $cfg = null;
    if ($cfg !== null) {
        return $cfg;
    }
    $cfg = require __DIR__ . '/config.php';
    if (!is_array($cfg)) {
        $cfg = [];
    }
    // Lokale, nicht versionierte Überschreibungen (z. B. andere Adresse).
    $local = __DIR__ . '/config.local.php';
    if (is_file($local)) {
        $override = require $local;
        if (is_array($override)) {
            $cfg = merge_config($cfg, $override);
        }
    }
    return $cfg;
}

/**
 * @return array<string, array{id:string,label:string,kind:string,base:string,default_model:string,endpoints:array<string,mixed>}>
 */
function providers(): array
{
    $cfg = app_config();
    $list = [];
    foreach (($cfg['providers'] ?? []) as $id => $p) {
        if (!is_array($p) || empty($p['base']) || !is_string($p['base'])) {
            continue;
        }
        $base = rtrim((string)$p['base'], '/');
        // Optional mit /v1 am Ende angeben (übliche Schreibweise bei LM Studio).
        // Intern werden die API-Pfade selbst angehängt, daher hier entfernen.
        if (preg_match('~/v1$~i', $base)) {
            $base = rtrim(substr($base, 0, -3), '/');
        }
        $list[(string)$id] = [
            'id' => (string)$id,
            'label' => (string)($p['label'] ?? $id),
            'kind' => (string)($p['kind'] ?? 'lmstudio'),
            'base' => $base,
            'default_model' => (string)($p['default_model'] ?? ''),
            // Rohwerte; werden von provider_endpoints() aufgelöst.
            'endpoints' => is_array($p['endpoints'] ?? null) ? $p['endpoints'] : [],
        ];
    }
    return $list;
}

function provider_by_id(string $id): ?array
{
    $all = providers();
    return $all[$id] ?? null;
}

/**
 * API-Pfade eines Providers, inklusive Fallback-Reihenfolge.
 *
 * Die Defaults hängen von "kind" ab. Über 'endpoints' in der Config lassen
 * sie sich pro Provider überschreiben (einzelner Pfad als String oder eine
 * Liste von Pfaden). Das ist die Stelle, an der ein API-Versionswechsel
 * (z. B. LM Studio v2) ohne Code-Änderung abgefangen werden kann.
 *
 * @return array<string, string[]>
 */
function provider_endpoints(array $provider): array
{
    $isOllama = ($provider['kind'] ?? 'lmstudio') === 'ollama';

    $defaults = $isOllama
        ? [
            'models' => ['/api/tags'],
            'running' => ['/api/ps'],
            'chat' => ['/api/chat'],
            'generate' => ['/api/generate'],
        ]
        : [
            // v1 ist aktuell; v0 bleibt als Fallback für ältere Versionen.
            'models' => ['/api/v1/models', '/api/v0/models'],
            'chat' => ['/v1/chat/completions'],
            'load' => ['/api/v1/models/load'],
            'unload' => ['/api/v1/models/unload'],
        ];

    $custom = $provider['endpoints'] ?? null;
    if (!is_array($custom)) {
        return $defaults;
    }

    foreach ($custom as $name => $value) {
        // Nur bekannte Pfade überschreiben – Tippfehler bleiben wirkungslos.
        if (!is_string($name) || !array_key_exists($name, $defaults)) {
            continue;
        }
        $paths = is_string($value) ? [$value] : (is_array($value) ? $value : []);
        $clean = [];
        foreach ($paths as $path) {
            if (is_string($path) && $path !== '') {
                $clean[] = str_starts_with($path, '/') ? $path : '/' . $path;
            }
        }
        if ($clean !== []) {
            $defaults[$name] = $clean;
        }
    }

    return $defaults;
}

/** Erster (bzw. einziger) Pfad eines Endpunkts als vollständige URL. */
function endpoint_url(array $provider, string $name): string
{
    $paths = provider_endpoints($provider);
    return $provider['base'] . ($paths[$name][0] ?? '');
}

/** @return array{provider:string, model:string} */
function default_selection(): array
{
    $cfg = app_config();
    $all = providers();
    $id = (string)($cfg['default_provider'] ?? '');
    if (!isset($all[$id])) {
        $id = (string)(array_key_first($all) ?? '');
    }
    return [
        'provider' => $id,
        'model' => $id !== '' ? ($all[$id]['default_model'] ?? '') : '',
    ];
}

/**
 * Provider + Modell aus dem Request-Body lesen und gegen die Konfiguration
 * prüfen. Unbekannte Provider fallen auf den Standard-Provider zurück.
 *
 * @return array{provider:string, model:string, conf:?array}
 */
function selection_from_body(array $body): array
{
    $def = default_selection();

    $pid = isset($body['provider']) && is_string($body['provider']) ? $body['provider'] : $def['provider'];
    $conf = provider_by_id($pid);
    if ($conf === null) {
        $pid = $def['provider'];
        $conf = provider_by_id($pid);
    }

    $model = isset($body['model']) && is_string($body['model']) ? trim($body['model']) : '';
    if ($model === '' || mb_strlen($model) > 200) {
        $model = $def['model'];
    }
    if ($model === '' && $conf !== null) {
        $model = $conf['default_model'];
    }

    return ['provider' => $pid, 'model' => $model, 'conf' => $conf];
}

/** Fehlertext aus einer JSON-Antwort ziehen (OpenAI, Ollama, LM Studio). */
function extract_error(string $raw): ?string
{
    $data = json_decode($raw, true);
    if (!is_array($data)) {
        return null;
    }
    if (isset($data['error']) && is_string($data['error']) && $data['error'] !== '') {
        return $data['error'];
    }
    if (isset($data['error']['message']) && is_string($data['error']['message'])) {
        return $data['error']['message'];
    }
    foreach (['message', 'detail'] as $key) {
        if (isset($data[$key]) && is_string($data[$key]) && $data[$key] !== '') {
            return $data[$key];
        }
    }
    return null;
}

/** @return array{ok:bool,status:int,data:mixed,error:?string} */
function http_get_json(string $url, int $timeout): array
{
    $ch = curl_init($url);
    curl_setopt_array($ch, [
        CURLOPT_RETURNTRANSFER => true,
        CURLOPT_CONNECTTIMEOUT => min(5, max(1, $timeout)),
        CURLOPT_TIMEOUT => $timeout,
        CURLOPT_HTTPHEADER => ['Accept: application/json'],
    ]);
    $raw = curl_exec($ch);
    $err = curl_error($ch);
    $status = (int)curl_getinfo($ch, CURLINFO_RESPONSE_CODE);
    curl_close($ch);

    if ($raw === false) {
        return ['ok' => false, 'status' => 0, 'data' => null, 'error' => $err !== '' ? $err : 'not reachable'];
    }
    $data = json_decode((string)$raw, true);
    if ($status >= 400) {
        return ['ok' => false, 'status' => $status, 'data' => $data, 'error' => extract_error((string)$raw) ?? ('HTTP ' . $status)];
    }
    if (!is_array($data)) {
        return ['ok' => false, 'status' => $status, 'data' => null, 'error' => 'invalid JSON response'];
    }
    return ['ok' => true, 'status' => $status, 'data' => $data, 'error' => null];
}

/**
 * Probiert GET-Pfade der Reihe nach (Fallback, z. B. API-Versionen) und
 * liefert die erste erfolgreiche Antwort. Ist der Server nicht erreichbar,
 * wird nicht weiter probiert.
 *
 * @param string[] $paths
 * @return array{ok:bool,status:int,data:mixed,error:?string}
 */
function http_get_first(string $base, array $paths, int $timeout): array
{
    $last = ['ok' => false, 'status' => 0, 'data' => null, 'error' => 'no endpoint configured'];
    foreach ($paths as $path) {
        $last = http_get_json($base . $path, $timeout);
        if ($last['ok'] || $last['status'] === 0) {
            return $last;
        }
    }
    return $last;
}

/** @return array{ok:bool,status:int,data:mixed,error:?string} */
function http_post_json(string $url, array $payload, int $timeout): array
{
    $ch = curl_init($url);
    curl_setopt_array($ch, [
        CURLOPT_POST => true,
        CURLOPT_HTTPHEADER => ['Content-Type: application/json', 'Accept: application/json'],
        CURLOPT_POSTFIELDS => json_encode($payload, JSON_UNESCAPED_UNICODE),
        CURLOPT_RETURNTRANSFER => true,
        CURLOPT_CONNECTTIMEOUT => min(5, max(1, $timeout)),
        CURLOPT_TIMEOUT => $timeout,
    ]);
    $raw = curl_exec($ch);
    $err = curl_error($ch);
    $status = (int)curl_getinfo($ch, CURLINFO_RESPONSE_CODE);
    curl_close($ch);

    if ($raw === false) {
        return ['ok' => false, 'status' => 0, 'data' => null, 'error' => $err !== '' ? $err : 'not reachable'];
    }
    $data = json_decode((string)$raw, true);
    if ($status >= 400) {
        return ['ok' => false, 'status' => $status, 'data' => $data, 'error' => extract_error((string)$raw) ?? ('HTTP ' . $status)];
    }
    return ['ok' => true, 'status' => $status, 'data' => $data, 'error' => null];
}

/**
 * Modellliste eines Providers, normalisiert.
 *
 * @return array{models:array<int,array{id:string,label:string,type:string,loaded:bool,size:?int,params:?string}>, error:?string}
 */
function list_models(array $provider, int $timeout): array
{
    $endpoints = provider_endpoints($provider);

    if ($provider['kind'] === 'ollama') {
        $tags = http_get_first($provider['base'], $endpoints['models'], $timeout);
        if (!$tags['ok']) {
            return ['models' => [], 'error' => $tags['error']];
        }

        $loaded = [];
        $ps = http_get_first($provider['base'], $endpoints['running'], $timeout);
        if ($ps['ok'] && isset($ps['data']['models']) && is_array($ps['data']['models'])) {
            foreach ($ps['data']['models'] as $m) {
                if (isset($m['name']) && is_string($m['name'])) {
                    $loaded[$m['name']] = true;
                }
            }
        }

        $models = [];
        foreach (($tags['data']['models'] ?? []) as $m) {
            if (!is_array($m) || !isset($m['name']) || !is_string($m['name']) || $m['name'] === '') {
                continue;
            }
            $id = $m['name'];
            // Ollama liefert keinen Typ in /api/tags – Embedding-Modelle am Namen erkennen.
            $type = preg_match('/(embed|bge|minilm|gte-|\/e5|e5-)/i', $id) ? 'embedding' : 'llm';
            $models[] = [
                'id' => $id,
                'label' => $id,
                'type' => $type,
                'loaded' => isset($loaded[$id]),
                'size' => isset($m['size']) ? (int)$m['size'] : null,
                'params' => isset($m['details']['parameter_size']) ? (string)$m['details']['parameter_size'] : null,
            ];
        }
        return ['models' => $models, 'error' => null];
    }

    // LM Studio: native Modell-API. Standard ist v1 (0.4+) mit v0-Fallback;
    // die Pfade kommen aus der Config und supporten so einen Versionswechsel.
    $res = http_get_first($provider['base'], $endpoints['models'], $timeout);
    if (!$res['ok']) {
        return ['models' => [], 'error' => $res['error']];
    }

    $models = [];
    // v1 liefert "models", v0 "data" – beide Formen werden unterstützt.
    $rawModels = $res['data']['models'] ?? $res['data']['data'] ?? [];
    foreach ($rawModels as $m) {
        if (!is_array($m)) {
            continue;
        }
        $id = (string)($m['key'] ?? $m['id'] ?? '');
        if ($id === '') {
            continue;
        }
        $loaded = array_key_exists('loaded_instances', $m)
            ? !empty($m['loaded_instances'])
            : (($m['state'] ?? '') === 'loaded');
        $models[] = [
            'id' => $id,
            'label' => (string)($m['display_name'] ?? $id),
            'type' => (($m['type'] ?? 'llm') === 'llm') ? 'llm' : 'other',
            'loaded' => $loaded,
            'size' => isset($m['size_bytes']) ? (int)$m['size_bytes'] : null,
            'params' => isset($m['params_string']) ? (string)$m['params_string'] : null,
        ];
    }
    return ['models' => $models, 'error' => null];
}

/**
 * Chat-Anfrage streamend ausführen.
 *
 * Für LM Studio wird /v1/chat/completions (SSE) benutzt, für Ollama die native
 * /api/chat (NDJSON) – nur dort lässt sich Reasoning sauber per "think" schalten.
 * Die Pfade sind über die Provider-Config änderbar (provider_endpoints()).
 * Bricht der Client ab (Abbrechen-Button), wird die Verbindung zum Modell
 * geschlossen, damit die Generierung stoppt.
 *
 * @param array{reasoning?:bool, temperature?:float, max_tokens?:int} $opts
 * @return array{content:string, aborted:bool, error:?string, status:int, raw:string}
 */
function chat_stream(array $provider, string $model, array $messages, array $opts, int $timeout): array
{
    $reasoning = !empty($opts['reasoning']);
    $temperature = isset($opts['temperature']) ? (float)$opts['temperature'] : 0.2;
    $maxTokens = isset($opts['max_tokens']) ? (int)$opts['max_tokens'] : 3000;
    $kind = $provider['kind'];
    $endpoints = provider_endpoints($provider);

    if ($kind === 'ollama') {
        $payload = [
            'model' => $model,
            'messages' => $messages,
            'stream' => true,
            'options' => [
                'temperature' => $temperature,
                'num_predict' => $maxTokens,
            ],
        ];
        if (!$reasoning) {
            $payload['think'] = false;
        }
        $url = endpoint_url($provider, 'chat');
    } else {
        $payload = [
            'model' => $model,
            'messages' => $messages,
            'max_tokens' => $maxTokens,
            'temperature' => $temperature,
            'stream' => true,
        ];
        if (!$reasoning) {
            require_once __DIR__ . '/reasoning.php';
            $effort = resolveReasoningEffort($provider['base'], $endpoints['models'], $model);
            if ($effort !== null) {
                $payload['reasoning_effort'] = $effort;
            }
        }
        $url = endpoint_url($provider, 'chat');
    }

    $content = '';
    $buffer = '';
    $rawAll = '';
    $aborted = false;

    $ch = curl_init($url);
    curl_setopt_array($ch, [
        CURLOPT_POST => true,
        CURLOPT_HTTPHEADER => [
            'Content-Type: application/json',
            'Accept: text/event-stream, application/x-ndjson, application/json',
        ],
        CURLOPT_POSTFIELDS => json_encode($payload, JSON_UNESCAPED_UNICODE),
        CURLOPT_RETURNTRANSFER => false,
        CURLOPT_CONNECTTIMEOUT => 5,
        CURLOPT_TIMEOUT => $timeout,
        CURLOPT_WRITEFUNCTION => function ($ch, $data) use (&$content, &$buffer, &$rawAll, &$aborted, $kind) {
            if (connection_aborted()) {
                $aborted = true;
                return 0; // Verbindung zum Modell kappen
            }
            if (strlen($rawAll) < 4000) {
                $rawAll .= $data; // nur für Fehlermeldungen
            }
            $buffer .= $data;
            $lines = explode("\n", $buffer);
            $buffer = array_pop($lines); // unvollständige Zeile behalten
            foreach ($lines as $line) {
                $line = trim($line);
                if ($line === '') {
                    continue;
                }
                if ($kind === 'ollama') {
                    $obj = json_decode($line, true);
                    if (is_array($obj) && isset($obj['message']['content']) && is_string($obj['message']['content'])) {
                        $content .= $obj['message']['content'];
                    }
                    continue;
                }
                if ($line === 'data: [DONE]') {
                    continue;
                }
                if (strncmp($line, 'data: ', 6) === 0) {
                    $chunk = json_decode(substr($line, 6), true);
                    if (!is_array($chunk)) {
                        continue;
                    }
                    $delta = $chunk['choices'][0]['delta']['content'] ?? null;
                    if (is_string($delta) && $delta !== '') {
                        $content .= $delta;
                        continue;
                    }
                    // Fallback: nicht gestreamte Antwort
                    $msgContent = $chunk['choices'][0]['message']['content'] ?? null;
                    if (is_string($msgContent) && $msgContent !== '') {
                        $content .= $msgContent;
                    }
                }
            }
            return strlen($data);
        },
    ]);
    $ok = curl_exec($ch);
    $errno = curl_errno($ch);
    $err = curl_error($ch);
    $status = (int)curl_getinfo($ch, CURLINFO_RESPONSE_CODE);
    curl_close($ch);

    return [
        'content' => $content,
        'aborted' => $aborted,
        'error' => (!$ok || $errno) ? ($err !== '' ? $err : 'request failed') : null,
        'status' => $status,
        'raw' => $rawAll,
    ];
}

/** @return array{ok:bool,status:int,data:mixed,error:?string} */
function load_model(array $provider, string $model, int $timeout): array
{
    if ($provider['kind'] === 'ollama') {
        return http_post_json(endpoint_url($provider, 'generate'), [
            'model' => $model,
            'keep_alive' => '10m',
            'stream' => false,
        ], $timeout);
    }
    return http_post_json(endpoint_url($provider, 'load'), [
        'model' => $model,
    ], $timeout);
}

/** @return array{ok:bool,status:int,data:mixed,error:?string} */
function unload_model(array $provider, string $model, int $timeout): array
{
    if ($provider['kind'] === 'ollama') {
        return http_post_json(endpoint_url($provider, 'generate'), [
            'model' => $model,
            'keep_alive' => 0,
            'stream' => false,
        ], $timeout);
    }
    return http_post_json(endpoint_url($provider, 'unload'), [
        'instance_id' => $model,
    ], $timeout);
}
