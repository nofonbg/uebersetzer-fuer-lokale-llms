<?php
/**
 * Proxy to LM Studio (chat completions) for synonyms + dictionary definition.
 * POST { "word": "suggestions", "lang": "en" }
 * Returns { "alternatives": ["..."], "dictionary": "..." }
 */
declare(strict_types=1);

header('Content-Type: application/json; charset=utf-8');
header('Cache-Control: no-store');

require_once __DIR__ . '/providers.php';
$config = app_config();
// Siehe translate.php: max_execution_time an das eigene Timeout anpassen.
set_time_limit((int)($config['timeout_synonyms'] ?? 90) + 15);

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

$word = isset($body['word']) && is_string($body['word']) ? trim($body['word']) : '';
$lang = isset($body['lang']) && is_string($body['lang']) ? $body['lang'] : 'en';

if ($word === '') {
    fail(400, 'Word is required');
}
// Mehrwort-Eingabe = Formulierung/Phrase => eigene Anfrage (synonyme
// Umschreibungen inkl. idiomatischer Alternativen).
$isPhrase = preg_match('/\S+\s+\S+/u', $word) === 1;
if (mb_strlen($word) > ($isPhrase ? 200 : 60)) {
    fail(400, $isPhrase ? 'Phrase too long' : 'Word too long');
}
if (!preg_match('/^[a-z]{2,3}$/', $lang)) {
    fail(400, 'Invalid language');
}

$selection = selection_from_body($body);
$provider = $selection['conf'];
if ($provider === null) {
    fail(500, 'No provider configured');
}
if ($selection['model'] === '') {
    fail(400, 'No model selected');
}

if ($isPhrase) {
    $systemPrompt = 'You are a linguistic assistant. Given a phrase (multiple words) and its language, return ONLY a JSON object with no markdown, no explanation, no code fences, in exactly this shape: ' .
        '{"alternatives":["alt1","alt2","alt3","alt4","alt5"],"dictionary":"one concise explanation of what the phrase means in that language"}. ' .
        'Provide 3 to 5 natural alternative phrasings that could replace the given phrase in the same context — genuine synonyms or idiomatic expressions, not spelling variants and not the phrase itself. ' .
        'The dictionary entry must be a single short sentence (max 25 words) explaining the meaning of the phrase, written in the language of the phrase, with no quotation marks.';
    $userPrompt = 'Phrase: "' . $word . '"\nLanguage: ' . $lang . '\nReturn only the JSON object.';
} else {
    $systemPrompt = 'You are a linguistic assistant. Given a single word and its language, return ONLY a JSON object with no markdown, no explanation, no code fences, in exactly this shape: ' .
        '{"alternatives":["syn1","syn2","syn3","syn4","syn5"],"dictionary":"one concise definition of the word in that language"}. ' .
        'Provide 3 to 5 genuine synonyms or close alternative words (not the word itself, not spelling variants), each on its own entry. ' .
        'The dictionary entry must be a single short sentence (max 25 words), written in the language of the word, with no quotation marks.';

    $userPrompt = 'Word: "' . $word . '"\nLanguage: ' . $lang . '\nReturn only the JSON object.';
}

$messages = [
    ['role' => 'system', 'content' => $systemPrompt],
    ['role' => 'user', 'content' => $userPrompt],
];

// Reasoning-Schalter: "off" => Reasoning so weit wie möglich abschalten.
$reasoning = isset($body['reasoning']) && is_string($body['reasoning']) ? strtolower($body['reasoning']) : 'on';
$result = chat_stream($provider, $selection['model'], $messages, [
    'temperature' => 0.3,
    'max_tokens' => 1200,
    'reasoning' => $reasoning !== 'off',
], (int)$config['timeout_synonyms']);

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

// Try direct parse first, then extract the outermost JSON object.
$parsed = json_decode($content, true);
if (!is_array($parsed)) {
    $start = strpos($content, '{');
    $end = strrpos($content, '}');
    if ($start !== false && $end !== false && $end > $start) {
        $parsed = json_decode(substr($content, $start, $end - $start + 1), true);
    }
}

$alternatives = [];
$dictionary = '';

if (is_array($parsed)) {
    if (isset($parsed['alternatives']) && is_array($parsed['alternatives'])) {
        foreach ($parsed['alternatives'] as $alt) {
            if (is_string($alt)) {
                $alt = trim($alt);
                if ($alt !== '' && mb_strtolower($alt) !== mb_strtolower($word)) {
                    $alternatives[] = $alt;
                }
            }
        }
    }
    if (isset($parsed['dictionary']) && is_string($parsed['dictionary'])) {
        $dictionary = trim($parsed['dictionary']);
    }
}

// Fallback: line-based extraction if parsing failed entirely.
if ($alternatives === [] && $dictionary === '') {
    $lines = preg_split('/\r\n|\r|\n/', $content);
    foreach ($lines as $line) {
        $line = trim($line);
        $line = preg_replace('/^["\'\s\-\*]+|["\'\s\-\*]+$/', '', $line);
        if ($line === '') {
            continue;
        }
        if (preg_match('/^dictionary\s*[:：]\s*(.+)$/i', $line, $m)) {
            $dictionary = trim($m[1], " \"'.");
            continue;
        }
        if (preg_match('/^alternatives\s*[:：]\s*(.+)$/i', $line, $m)) {
            $parts = preg_split('/[,;]/', $m[1]);
            foreach ($parts as $p) {
                $p = trim($p, " \"'[]");
                if ($p !== '' && mb_strtolower($p) !== mb_strtolower($word)) {
                    $alternatives[] = $p;
                }
            }
            continue;
        }
        // Einzelnes Wort oder (bei Phrasen-Eingabe) auch mehrwortige Zeilen
        $linePattern = $isPhrase
            ? '/^["\']?[a-zA-ZäöüÄÖÜß][a-zA-ZäöüÄÖÜß\-\s]{1,200}["\']?$/u'
            : '/^["\']?([a-zA-ZäöüÄÖÜß][a-zA-ZäöüÄÖÜß\-]{1,40})["\']?$/u';
        if (preg_match($linePattern, $line)) {
            $alternatives[] = $line;
        }
    }
}

$alternatives = array_values(array_unique(array_slice($alternatives, 0, 5)));

echo json_encode([
    'alternatives' => $alternatives,
    'dictionary' => $dictionary,
]);
