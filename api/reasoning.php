<?php
/**
 * Hilfsfunktion: wie lässt sich „Reasoning abschalten“ beim geladenen Modell
 * am besten umsetzen?
 *
 * Jedes Modell unterstützt unterschiedliche Reasoning-Stufen (z. B.
 * "low"/"medium"/"high"/"xhigh" oder nur "off"/"on"). Schauen wir uns die
 * Capabilities über die native LM-Studio-API an und wählen die kleinste
 * unterstützte Stufe (bei Schalter-Modellen "off").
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

    if (!is_array($allowed) || $allowed === []) {
        return 'low'; // Sicherer Fallback (kleinste Stufe bei Stufenmodellen)
    }
    if (in_array('off', $allowed, true)) {
        return 'off';
    }
    if (in_array('none', $allowed, true)) {
        return 'none';
    }
    return $allowed[0]; // kleinste Stufe (z. B. "low")
}
