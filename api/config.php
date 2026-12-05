<?php
/**
 * Zentrale Konfiguration.
 *
 * Hier werden die lokalen LLM-Server (Provider) eingetragen. Das aktive Modell
 * wird NICHT hier festgelegt, sondern im Frontend über das Modell-Dropdown
 * gewählt (die Auswahl landet in localStorage).
 *
 * Lokale Abweichungen (z. B. andere Adresse auf dem eigenen Rechner) gehören in
 * api/config.local.php – diese Datei ist per .gitignore ausgeschlossen und wird
 * über die Werte hier gelegt. Vorlage: api/config.local.php.example
 *
 * Beispiel-Adressen (mit oder ohne /v1 am Ende – beides wird akzeptiert):
 *   'http://127.0.0.1:1234'      LM Studio auf demselben Rechner
 *   'http://192.168.1.50:1234'   LM Studio im lokalen Netzwerk
 *   'http://127.0.0.1:11434'     Ollama auf demselben Rechner
 *
 * 'kind' steuert, welche API angesprochen wird:
 *   'lmstudio' – native REST-API (Modellliste + Laden/Entladen) und
 *                OpenAI-kompatibles /v1/chat/completions
 *   'ollama'   – native Ollama-API (/api/tags, /api/ps, /api/chat)
 *
 * Die API-Pfade haben Defaults (siehe provider_endpoints() in providers.php).
 * Ändert eine Server-Version ihre Pfade, lassen sie sich pro Provider unter
 * 'endpoints' überschreiben – ohne Code-Änderung:
 *   'endpoints' => ['models' => '/api/v2/models', 'chat' => '/v1/chat/completions']
 * Für GET-Pfade ist auch eine Liste (Fallback-Reihenfolge) erlaubt.
 */
return [
    'providers' => [
        'lmstudio' => [
            'label' => 'LM Studio',
            'kind' => 'lmstudio',
            // Basis-URL; ein /v1 am Ende ist erlaubt und wird intern entfernt
            // (die API-Pfade werden selbst angehängt).
            'base' => 'http://127.0.0.1:1234/v1',
            // Wird nur benutzt, wenn im Frontend noch nichts gewählt wurde.
            'default_model' => '',
            // Optional: abweichende API-Pfade, z. B. nach einem Versionswechsel.
            // 'endpoints' => [
            //     'models' => '/api/v2/models',
            //     'chat'   => '/v1/chat/completions',
            //     'load'   => '/api/v2/models/load',
            //     'unload' => '/api/v2/models/unload',
            // ],
        ],
        'ollama' => [
            'label' => 'Ollama',
            'kind' => 'ollama',
            'base' => 'http://127.0.0.1:11434',
            'default_model' => '',
            // Optional: abweichende API-Pfade.
            // 'endpoints' => [
            //     'models'   => '/api/tags',
            //     'running'  => '/api/ps',
            //     'chat'     => '/api/chat',
            //     'generate' => '/api/generate',
            // ],
        ],
    ],

    // Provider, der beim ersten Start vorausgewählt wird.
    'default_provider' => 'lmstudio',

    // Zeitlimits pro Anfrage in Sekunden.
    'timeout_translate' => 120,
    'timeout_synonyms' => 90,
    'timeout_models' => 8,      // Modellliste (soll schnell sein)
    'timeout_load' => 300,      // Modell laden kann bei großen Modellen dauern
];
