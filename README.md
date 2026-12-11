# Übersetzer (lokale LLMs)

Eine Translate-Web-App: Text links eingeben, Übersetzung rechts sehen,
Wörter im Zieltext anklicken und Synonyme bzw. eine Wörterbuchdefinition anzeigen lassen.

Alle Übersetzungen, Erkennungen und Synonyme laufen über **lokale LLM-Server**
(OpenAI-kompatibel bzw. nativ). Unterstützt werden **LM Studio** und **Ollama**;
es wird **kein** externes Übersetzungs-Backend (z. B. LibreTranslate) nötig.

![Übersetzer – Screen](docs/translator.jpg)

## Ablauf

1. Quelltext eingeben → Sprache wird automatisch erkannt („German (detected)“)
2. Übersetzung erscheint debounced (~600 ms nach dem Tippen) rechts
3. Klick auf ein Wort im Zieltext → Pop-up mit zwei Tabs:
   - **Alternatives** – 3–5 Synonyme / Alternativen, Klick ersetzt das Wort
   - **Dictionary** – kurze Definition in der Zielsprache
4. Undo/Redo, Feedback (Daumen hoch/runter, localStorage), Kopieren und Teilen
5. Abbruch der laufenden Übersetzung über den Abbrechen-Button im Zielfeld

## Modellwahl (LM Studio / Ollama)

Im Kopfbereich sitzt ein **Modell-Dropdown**. Es zeigt alle Modelle beider
Anbieter, gruppiert nach Server:

- `●` = Modell ist geladen, `○` = noch nicht geladen
- Anbieter ohne Verbindung erscheinen als „(nicht erreichbar)“
- Beim Wechsel auf ein nicht geladenes Modell wird es automatisch geladen
  (Status-Punkt wird gelb) und die aktuelle Übersetzung neu geholt
- Der runde Pfeil lädt die Modellliste neu
- Die Auswahl wird in `localStorage` (`translator.model`) gespeichert

Die Modellliste kommt von `api/models.php`, Laden/Entladen übernimmt
`api/model.php` (LM Studio: `/api/v1/models/load|unload`, Ollama: `keep_alive`).

## Reasoning-Schalter

Rechts oben im Kopfbereich sitzt ein Schalter „Reasoning“ (an = Default). Er wirkt auf alle
Anfragen an das Modell (Übersetzung **und** Synonyme) und wird in `localStorage`
(`translator.reasoning`) gespeichert.

**Wichtig:** Der OpenAI-kompatible Endpunkt (`/v1/chat/completions`) akzeptiert **nicht** `off`/`on`,
sondern nur `none`, `minimal`, `low`, `medium`, `high`, `xhigh`. Die native LM-Studio-API
(`/api/v1/models`) meldet dagegen `off`/`on`. Der Schalter „aus“ sendet daher `none`
(Reasoning aus), sofern das Modell das unterstützt. Ist `none` nicht erlaubt, wird die kleinste
unterstützte Stufe gesendet (z. B. `low`).

Bei **Ollama** wird stattdessen `think: false` gesetzt. Das funktioniert auch bei
Denk-Modellen (z. B. Qwen3) und ist der Grund, warum Ollama über die native
`/api/chat`-API angesprochen wird (die OpenAI-kompatible Schnittstelle ignoriert
den Reasoning-Schalter).

## Abbruchfunktion

Während einer Übersetzung erscheint im Zielfeld ein **Abbrechen**-Button (stoppt die Anzeige „Wird übersetzt …“).
Beim Klick:

- wird die Frontend-Anfrage per `AbortController` abgebrochen,
- beendet der PHP-Proxy die laufende Anfrage an das Modell (Streaming + Prüfung des
  Client-Verbindungsabbruchs), sodass die Generierung sofort stoppt.

Das Zielfeld zeigt danach neutral „Abgebrochen“ — kein Fehler, kein History-Eintrag.
Achtung: „Sofort stoppen“ ist best-effort — ist das Modell gerade mit der Verarbeitung
des Prompts beschäftigt, endet es erst nach dem Prompt (Modell-Verhalten).

## Architektur

```
index.html        Gerüst (Tabs, Sprachleiste, Quell-/Ziel-Panels, Pop-up, Untermenü)
style.css         Screenshot-nahe Optik, Dark Mode (Default) + Light Mode (umschaltbar, localStorage)
app.js            Frontend-Logik (Debounce, Modellwahl, Wort-Renderer, Pop-up, History, Feedback)
api/config.php    ⭐ Zentrale Konfiguration: Provider (Adressen), Timeouts
api/config.local.php.example  Vorlage für lokale Adressen (wird nicht versioniert)
api/providers.php Gemeinsame Helfer: Provider-Auflösung, Modellliste, Streaming, Laden/Entladen
api/models.php    GET  – Modelle beider Anbieter inkl. Ladezustand
api/model.php     POST – Modell laden/entladen
api/reasoning.php Hilfsfunktion: Reasoning-Stufe für LM Studio ermitteln
api/translate.php Übersetzung + Sprach-Erkennung
api/synonyms.php  Synonyme + Definition
api/languages.php Statische Sprachliste (liefert { languages: [...] })
api/lang.php      Die Sprachliste selbst (35 Sprachen)
```

Die App ist eine statische Seite + kleine PHP-Endpunkte (kein Build-Schritt, kein Framework).
Die PHP-Endpunkte wirken als Proxy, damit die Server-Adressen serverseitig bleiben
(kein CORS, keine URL im Browser). Der Browser schickt nur Provider- und Modell-ID;
unbekannte Werte werden gegen die Konfiguration geprüft.

## Konfiguration

**Die einzige Stelle, die du anpassen musst, ist: `api/config.php`:**

```php
return [
    'providers' => [
        'lmstudio' => [
            'label' => 'LM Studio',
            'kind' => 'lmstudio',
            'base' => 'http://127.0.0.1:1234/v1',
            'default_model' => '',
        ],
        'ollama' => [
            'label' => 'Ollama',
            'kind' => 'ollama',
            'base' => 'http://127.0.0.1:11434',
            'default_model' => '',
        ],
    ],
    'default_provider' => 'lmstudio',
    'timeout_translate' => 120,
    'timeout_synonyms' => 90,
    'timeout_models' => 8,
    'timeout_load' => 300,
];
```

### Eigene Adressen ohne Repo-Änderung

Für Abweichungen auf dem eigenen Rechner **`api/config.php` nicht anfassen**, sondern:

1. `api/config.local.php.example` nach `api/config.local.php` kopieren
2. dort nur die abweichenden Werte eintragen, z. B.:

```php
return [
    'providers' => [
        'lmstudio' => ['base' => 'http://127.0.0.1:1234/v1'],
    ],
];
```

`api/config.local.php` ist per `.gitignore` ausgeschlossen und wird über die
Standardwerte gelegt. Das Modell wird ohnehin im Frontend gewählt — in der
Konfiguration steht nur der Startwert.

### Was einzutragen ist

- **`base`** — Basis-URL des Servers. Ein `/v1` am Ende ist **optional** und wird
  intern entfernt (die API-Pfade werden selbst angehängt):
  - `http://127.0.0.1:1234` oder `http://127.0.0.1:1234/v1` — LM Studio lokal
  - `http://192.168.1.50:1234/v1` — LM Studio im LAN (Beispiel)
  - `http://127.0.0.1:11434` — Ollama
- **`kind`** — `lmstudio` oder `ollama` (steuert API-Pfade und Reasoning-Verhalten).
- **`default_model`** — Startwert, falls im Frontend noch nichts gewählt wurde.
- **`endpoints`** — optional, überschreibt einzelne API-Pfade (siehe unten).
- **Timeouts** — `timeout_translate`/`timeout_synonyms` pro Anfrage,
  `timeout_models` für die Modellliste, `timeout_load` fürs Laden großer Modelle.

### API-Pfade und Versionswechsel

Die Pfade haben Defaults im Code (`provider_endpoints()` in `api/providers.php`):

| Provider  | `models`                                    | `chat`                 | Laden/Entladen                          |
| --------- | ------------------------------------------- | ---------------------- | --------------------------------------- |
| LM Studio | `/api/v1/models`, Fallback `/api/v0/models` | `/v1/chat/completions` | `/api/v1/models/load` bzw. `.../unload` |
| Ollama    | `/api/tags`                                 | `/api/chat`            | `/api/generate` (`keep_alive`)          |

Führt eine Server-Version neue Pfade ein (z. B. `/api/v2/models`), lässt sich das
pro Provider in der Config überschreiben — ohne Code-Änderung:

```php
'lmstudio' => [
    'base' => 'http://127.0.0.1:1234',
    'endpoints' => [
        'models' => '/api/v2/models',
        'chat'   => '/v1/chat/completions',
        'load'   => '/api/v2/models/load',
        'unload' => '/api/v2/models/unload',
    ],
],
```

Bei GET-Pfaden (`models`, `running`) ist auch eine Liste erlaubt; sie wird der
Reihe nach probiert:

```php
'endpoints' => ['models' => ['/api/v2/models', '/api/v1/models']],
```

Ein einzelner String ersetzt die komplette Liste. Listen in
`api/config.local.php` werden dabei vollständig ersetzt, nicht elementweise
verschmolzen.

## Anforderungen

- PHP 8.1+ mit `curl`-Erweiterung (z. B. MAMP)
- Apache/HTTP-Server mit DocumentRoot
- LM Studio und/oder Ollama mit mindestens einem geladenen/installierten Modell

## Hinweise

- Die Übersetzungsqualität hängt am gewählten Modell — im Dropdown umschalten.
- `api/languages.php` liefert eine statische Liste. Neue Sprachen → `api/lang.php` erweitern.
- Fehler (z. B. Server nicht erreichbar) werden als `{ "error": "..." }` mit HTTP 502
  zurückgegeben; das Frontend zeigt die Meldung im Zielfeld an.
- Beide Server konkurrieren um denselben VRAM. Ein großes Ollama-Modell kann ein
  LM-Studio-Modell verdrängen — der Status-Punkt zeigt, was gerade geladen ist.
