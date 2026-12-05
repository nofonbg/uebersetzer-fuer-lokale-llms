<?php
/**
 * Hilfsfunktion: wie lässt sich „Reasoning abschalten“ beim geladenen Modell
 * am besten umsetzen?
 *
 * Jedes Modell unterstützt unterschiedliche Reasoning-Stufen (z. B.
 * "low"/"medium"/"high"/"xhigh" oder nur "off"/"on"). Schauen wir uns die
 * Capabilities über die native LM-Studio-API an und wählen die kleinste
 * unterstützte Stufe.
 *
 * Wichtig: Der OpenAI-kompatible Endpunkt /v1/chat/completions akzeptiert
 * NICHT "off"/"on", sondern nur "none"/"minimal"/"low"/"medium"/"high"/"xhigh".
 * Die native API (/api/v1/models) meldet dagegen "off"/"on". Wir normalisieren
 * daher: "off" -> "none", "on" -> "medium".
 *
 * Liefert den Wert, der als "reasoning_effort" im Chat-Completions-Request
 * gesetzt wird, oder null, wenn keine Einstellung nötig ist.
 */

// providers.php liefert http_get_first(); die Datei wird vor dem Aufruf geladen.
if (!function_exists('http_get_first')) {
    require_once __DIR__ . '/providers.php';
}

/**
 * Ermittelt die Reasoning-Stufe für „aus“-Zustand.
 *
 * @param string   $base       Basis-URL des LM-Servers (ohne /v1)
 * @param string[] $modelPaths Endpunkt-Pfade der Modellliste (Fallback-Reihenfolge)
 * @param string   $model      Modell-ID, wie sie in der Config/Frontend steht
 */
function resolveReasoningEffort(string $base, array $modelPaths, string $model): ?string
{
    $res = http_get_first($base, $modelPaths, 10);
    $data = $res['ok'] ? $res['data'] : null;

    $allowed = null;
    foreach ((is_array($data) && isset($data['models']) && is_array($data['models'])) ? $data['models'] : [] as $m) {
        if (!is_array($m)) {
            continue;
        }
        if (($m['key'] ?? $m['id'] ?? '') === $model) {
            $allowed = $m['capabilities']['reasoning']['allowed_options'] ?? null;
            break;
        }
    }

    // Werte, die der OpenAI-kompatible Endpunkt akzeptiert
    $valid = ['none', 'minimal', 'low', 'medium', 'high', 'xhigh'];

    // Normalisierung: native API meldet "off"/"on", der OpenAI-Endpunkt erwartet "none"/"medium"
    $normalize = ['off' => 'none', 'on' => 'medium'];

    if (!is_array($allowed) || $allowed === []) {
        return 'none'; // Sicherer Fallback: Reasoning aus
    }

    $normalized = array_map(fn($o) => $normalize[$o] ?? $o, $allowed);

    // "off"/"none" bevorzugen (Reasoning aus)
    if (in_array('none', $normalized, true)) {
        return 'none';
    }

    // Kleinste unterstützte Stufe, die der Endpunkt akzeptiert
    foreach ($normalized as $opt) {
        if (in_array($opt, $valid, true)) {
            return $opt;
        }
    }

    return 'none'; // Fallback: Reasoning aus
}
