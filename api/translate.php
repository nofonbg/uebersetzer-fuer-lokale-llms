<?php
/**
 * Übersetzung über LM Studio (inkling).
 * POST { "text": "...", "source": "auto"|"de"|..., "target": "en" }
 * Gibt zurück: { "translatedText": "...", "detectedLanguage": "de"|null, "source": "de" }
 */
declare(strict_types=1);

header('Content-Type: application/json; charset=utf-8');
header('Cache-Control: no-store');

require_once __DIR__ . '/providers.php';
$config = app_config();
// PHP beendet Skripte sonst nach 30 s (max_execution_time) – auf Windows zählt
// dabei auch die Wartezeit auf das Modell. Limit an unser Timeout anpassen.
// Zwei Versuche (JSON-Prompt + Klartext-Fallback) können jeweils bis zum
// Timeout dauern.
set_time_limit((int)($config['timeout_translate'] ?? 120) * 2 + 15);

function fail(int $code, string $message): void
{
    http_response_code($code);
    echo json_encode(['error' => $message]);
    exit;
}

/**
 * Übersetzung und erkannte Sprache aus einer Modellantwort lesen.
 *
 * Unterstützt reines JSON, JSON innerhalb von Text/Code-Fences und reinen
 * Text (manche Übersetzungsmodelle ignorieren die JSON-Anweisung).
 *
 * @return array{translation:string, detected:?string}
 */
function parse_translation_output(string $content): array
{
    $translation = '';
    $detected = null;

    $parsed = json_decode($content, true);
    if (!is_array($parsed)) {
        $start = strpos($content, '{');
        $end = strrpos($content, '}');
        if ($start !== false && $end !== false && $end > $start) {
            $parsed = json_decode(substr($content, $start, $end - $start + 1), true);
        }
    }
    if (is_array($parsed)) {
        if (isset($parsed['translation']) && is_string($parsed['translation'])) {
            $translation = trim($parsed['translation']);
        }
        if (isset($parsed['detected']) && is_string($parsed['detected'])) {
            $detected = strtolower(trim($parsed['detected']));
        }
    }

    // Fallback: aus dem Rohinhalt extrahieren.
    if ($translation === '') {
        if (preg_match('/"translation"\s*:\s*"((?:[^"\\\\]|\\\\.)*)"/', $content, $m)) {
            $translation = trim(stripslashes($m[1]));
        }
        if (preg_match('/"detected"\s*:\s*"([a-z]{2,3})"/', $content, $m)) {
            $detected = strtolower($m[1]);
        }
    }

    // Manche Modelle antworten nur mit dem übersetzten Text.
    if ($translation === '') {
        $plain = trim($content);
        $plain = preg_replace('/^```[a-zA-Z0-9_-]*\s*|\s*```$/', '', $plain) ?? $plain;
        $plain = trim($plain, " \t\n\r\"'");
        if ($plain !== '' && !preg_match('/^\s*[{\[]/', $plain)) {
            $translation = $plain;
        }
    }

    // Platzhalter aus dem Prompt (z. B. "<the translated text>") sind keine Übersetzung.
    if ($translation !== '' && preg_match('/^<[^>]*(text|translation|target|source)[^>]*>$/i', $translation)) {
        $translation = '';
    }

    return ['translation' => $translation, 'detected' => $detected];
}

$langs = require __DIR__ . '/lang.php';
$nameByCode = [];
$validCodes = [];
foreach ($langs as $l) {
    $nameByCode[$l['code']] = $l['name'];
    $validCodes[] = $l['code'];
}

$body = json_decode(file_get_contents('php://input') ?: '', true);
if (!is_array($body)) {
    fail(400, 'Invalid JSON body');
}

$text = isset($body['text']) && is_string($body['text']) ? trim($body['text']) : '';
$source = isset($body['source']) && is_string($body['source']) ? $body['source'] : 'auto';
$target = isset($body['target']) && is_string($body['target']) ? $body['target'] : 'en';

if ($text === '') {
    fail(400, 'Text is required');
}
if (mb_strlen($text) > 20000) {
    fail(400, 'Text too long (max 20000 chars)');
}
if (!in_array($target, $validCodes, true)) {
    fail(400, 'Invalid target language');
}
if ($source !== 'auto' && !in_array($source, $validCodes, true)) {
    fail(400, 'Invalid source language');
}

$selection = selection_from_body($body);
$provider = $selection['conf'];
if ($provider === null) {
    fail(500, 'No provider configured');
}
if ($selection['model'] === '') {
    fail(400, 'No model selected');
}

$targetName = $nameByCode[$target];

if ($source === 'auto') {
    $systemPrompt = 'You are a translation assistant. Given a source text and a target language, return ONLY a JSON object with no markdown, no explanation, no code fences, in exactly this shape: {"detected":"<ISO 639-1 code of the language the source text is written in>","translation":"<the translated text>"}. Preserve the original line breaks and punctuation. Do not add any commentary or notes.';
    $userPrompt = "Target language: $target ($targetName)\nText:\n$text";
} else {
    $sourceName = $nameByCode[$source];
    $systemPrompt = 'You are a translation assistant. Given a source text and a target language, return ONLY a JSON object with no markdown, no explanation, no code fences, in exactly this shape: {"detected":"<ISO 639-1 code of the source language>","translation":"<the translated text>"}. The source language is given to you explicitly; do not re-detect it. Preserve the original line breaks and punctuation. Do not add any commentary or notes.';
    $userPrompt = "Source language: $source ($sourceName)\nTarget language: $target ($targetName)\nText:\n$text";
}

$messages = [
    ['role' => 'system', 'content' => $systemPrompt],
    ['role' => 'user', 'content' => $userPrompt],
];

// Reasoning-Schalter: "off" => Reasoning so weit wie möglich abschalten
// (LM Studio: kleinste Stufe, Ollama: think=false).
$reasoning = isset($body['reasoning']) && is_string($body['reasoning']) ? strtolower($body['reasoning']) : 'on';
$result = chat_stream($provider, $selection['model'], $messages, [
    'temperature' => 0.2,
    'max_tokens' => 3000,
    'reasoning' => $reasoning !== 'off',
], (int)$config['timeout_translate']);

if ($result['aborted']) {
    // Client hat die Anfrage abgebrochen – nichts zu senden, leise beenden.
    exit;
}

$content = $result['content'];
if ($result['error'] !== null || $content === '') {
    $detail = $result['error'];
    if ($detail === null && $result['raw'] !== '') {
        $detail = extract_error($result['raw']);
    }
    fail(502, 'Language model unavailable (' . $provider['label'] . ')' . ($detail ? ': ' . $detail : ''));
}

$parsedOut = parse_translation_output($content);
$translation = $parsedOut['translation'];
$detected = $parsedOut['detected'];

// Manche Modelle (z. B. TranslateGemma) kommen mit dem JSON-Prompt nicht
// zurecht und liefern Platzhalter oder gar nichts. Dann einmal mit einem
// reinen Übersetzungs-Prompt versuchen.
if ($translation === '') {
    if ($source === 'auto') {
        $retryPrompt = "Translate the following text to $targetName ($target). "
            . "Output only the translation, without explanations or commentary.\n\n\n$text";
    } else {
        $retryPrompt = "You are a professional $sourceName ($source) to $targetName ($target) translator. "
            . "Your goal is to accurately convey the meaning and nuances of the original $sourceName text "
            . "while adhering to $targetName grammar, vocabulary, and cultural sensitivities.\n"
            . "Produce only the $targetName translation, without any additional explanations or commentary. "
            . "Please translate the following $sourceName text into $targetName:\n\n\n$text";
    }

    $retry = chat_stream($provider, $selection['model'], [
        ['role' => 'user', 'content' => $retryPrompt],
    ], [
        'temperature' => 0.2,
        'max_tokens' => 3000,
        'reasoning' => $reasoning !== 'off',
    ], (int)$config['timeout_translate']);

    if ($retry['aborted']) {
        // Client hat abgebrochen – nichts zu senden, leise beenden.
        exit;
    }

    $retryOut = $retry['error'] === null && $retry['content'] !== ''
        ? parse_translation_output($retry['content'])
        : ['translation' => '', 'detected' => null];
    $translation = $retryOut['translation'];
    if ($detected === null && $retryOut['detected'] !== null) {
        $detected = $retryOut['detected'];
    }

    if ($translation === '') {
        $detail = $retry['error'];
        if ($detail === null && $retry['raw'] !== '') {
            $detail = extract_error($retry['raw']);
        }
        fail(502, 'Translation failed – model returned no usable output' . ($detail ? ': ' . $detail : ''));
    }
}

// Erkennung nur akzeptieren, wenn sie plausibel ist.
if (!is_string($detected) || !preg_match('/^[a-z]{2,3}$/', $detected)) {
    $detected = $source === 'auto' ? null : $source;
}
if ($source !== 'auto') {
    $detected = $source;
}

echo json_encode([
    'translatedText' => $translation,
    'detectedLanguage' => $detected,
    'source' => $source === 'auto' ? ($detected ?? 'auto') : $source,
]);
