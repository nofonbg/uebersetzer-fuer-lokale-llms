(() => {
  'use strict';

  /* ---------- Elements ---------- */
  const sourceText = document.getElementById('sourceText');
  const targetText = document.getElementById('targetText');
  const clearBtn = document.getElementById('clearBtn');
  const swapBtn = document.getElementById('swapBtn');
  const sourceBtn = document.getElementById('sourceBtn');
  const targetBtn = document.getElementById('targetBtn');
  const sourceLabel = document.getElementById('sourceLabel');
  const targetLabel = document.getElementById('targetLabel');
  const sourceDropdown = document.getElementById('sourceDropdown');
  const targetDropdown = document.getElementById('targetDropdown');
  const undoBtn = document.getElementById('undoBtn');
  const redoBtn = document.getElementById('redoBtn');
  const thumbsUp = document.getElementById('thumbsUp');
  const thumbsDown = document.getElementById('thumbsDown');
  const copyBtn = document.getElementById('copyBtn');
  const shareBtn = document.getElementById('shareBtn');
  const popup = document.getElementById('popup');
  const reasoningSwitch = document.getElementById('reasoningSwitch');
  const modelSelect = document.getElementById('modelSelect');
  const modelDot = document.getElementById('modelDot');
  const modelRefresh = document.getElementById('modelRefresh');
  const popupClose = document.getElementById('popupClose');
  const popupTabs = popup.querySelectorAll('.popup-tab');
  const alternativesPanel = document.getElementById('alternativesPanel');
  const dictionaryPanel = document.getElementById('dictionaryPanel');
  const alternativesList = document.getElementById('alternativesList');
  const alternativesStatus = document.getElementById('alternativesStatus');
  const dictionaryWord = document.getElementById('dictionaryWord');
  const dictionaryDefinition = document.getElementById('dictionaryDefinition');
  const dictionaryStatus = document.getElementById('dictionaryStatus');

  /* ---------- State ---------- */
  const state = {
    sourceLang: 'auto',          // 'auto' or a code
    targetLang: 'en',
    detectedLanguage: null,      // last detected source code
    autoTargetSwitched: false,   // Ziel wurde automatisch auf Deutsch umgeschaltet (erkanntes Englisch),
                                 // nicht vom Nutzer gewählt – erst dann kommt bei Deutsch-Erkennung
                                 // ein Rückschalten auf Englisch infrage
    sourceText: '',
    targetText: '',
    languages: [],               // [{code,name,targets}]
    history: [],                 // stack of snapshots
    historyIndex: -1,
    currentWord: null,           // {word, index, raw, clean}
    currentRange: null,          // {start, end} Token-Indexe der markierten Formulierung
    currentPopupTab: 'alternatives',
    synonymCache: new Map(),     // key: word+lang -> {alternatives, dictionary}
    feedback: loadFeedback(),    // { 'hash': 'up'|'down' }
    reasoning: loadReasoning(),  // true = Reasoning aktiv
    providers: [],               // [{id,label,kind,online,error,models:[...]}]
    provider: null,              // gewählter Provider (z. B. 'ollama')
    model: null,                 // gewähltes Modell
    modelLoading: false,         // lädt gerade ein Modell in den Speicher
  };

  function loadReasoning() {
    try { return localStorage.getItem('translator.reasoning') !== 'off'; }
    catch { return true; }
  }
  function saveReasoning() {
    try { localStorage.setItem('translator.reasoning', state.reasoning ? 'on' : 'off'); } catch {}
  }

  const DEBOUNCE_MS = 600;
  let debounceTimer = null;
  let translateRequestId = 0;
  let translateAbort = null;   // AbortController für die laufende Übersetzung
  let synonymRequestId = 0;
  let synonymAbort = null;     // AbortController für laufende Synonym-Anfrage
  let tokens = []; // current target tokens (parallel to targetText)
  // Drag-Markierung für Mehrwort-Formulierungen
  let dragStartIdx = null;     // Token-Index, bei dem der Drag begann
  let dragEndIdx = null;       // letzter überstrichener Token-Index
  let dragMoved = false;       // true => Nutzer hat mindestens ein Wort überstrichen
  let suppressNextOutsideClick = false; // Klick nach Drag nicht als „außen“ werten

  /* ---------- Helpers ---------- */
  function loadFeedback() {
    try { return JSON.parse(localStorage.getItem('translator.feedback')) || {}; }
    catch { return {}; }
  }
  function saveFeedback() {
    try { localStorage.setItem('translator.feedback', JSON.stringify(state.feedback)); } catch {}
  }
  function feedbackKey(text) {
    let h = 0;
    for (let i = 0; i < text.length; i++) h = (h * 31 + text.charCodeAt(i)) | 0;
    return String(h);
  }
  function escapeHtml(s) {
    return s.replace(/[&<>"']/g, c => ({'&':'&amp;','<':'&lt;','>':'&gt;','"':'&quot;',"'":'&#39;'}[c]));
  }
  function langName(code) {
    const l = state.languages.find(x => x.code === code);
    return l ? l.name : code;
  }

  /* ---------- Language dropdowns ---------- */
  function buildDropdown(container, items, current, onSelect, { allowAuto = false } = {}) {
    container.innerHTML = '';
    if (allowAuto) {
      const opt = document.createElement('div');
      opt.className = 'option auto-opt' + (current === 'auto' ? ' selected' : '');
      opt.dataset.code = 'auto';
      opt.innerHTML = `<span>Detect language</span>`;
      opt.addEventListener('click', () => { closeDropdowns(); onSelect('auto'); });
      container.appendChild(opt);
    }
    for (const item of items) {
      const opt = document.createElement('div');
      opt.className = 'option' + (item.code === current ? ' selected' : '');
      opt.dataset.code = item.code;
      opt.innerHTML = `<span>${escapeHtml(item.name)}</span><span class="opt-code">${escapeHtml(item.code)}</span>`;
      opt.addEventListener('click', () => { closeDropdowns(); onSelect(item.code); });
      container.appendChild(opt);
    }
  }

  function closeDropdowns() {
    sourceDropdown.hidden = true;
    targetDropdown.hidden = true;
    sourceBtn.setAttribute('aria-expanded', 'false');
    targetBtn.setAttribute('aria-expanded', 'false');
  }

  function toggleDropdown(btn, dropdown) {
    const isOpen = !dropdown.hidden;
    closeDropdowns();
    if (!isOpen) {
      dropdown.hidden = false;
      btn.setAttribute('aria-expanded', 'true');
    }
  }

  function targetLanguages() {
    const effCode = state.sourceLang === 'auto' ? (state.detectedLanguage || 'en') : state.sourceLang;
    const src = state.languages.find(l => l.code === effCode);
    if (src && Array.isArray(src.targets) && src.targets.length) {
      const filtered = state.languages.filter(l => src.targets.includes(l.code) && l.code !== effCode);
      if (filtered.length) return filtered;
    }
    return state.languages.filter(l => l.code !== effCode);
  }

  function renderLabels() {
    if (state.sourceLang === 'auto') {
      sourceLabel.textContent = state.detectedLanguage
        ? `${langName(state.detectedLanguage)} (detected)`
        : 'Detect language';
    } else {
      sourceLabel.textContent = langName(state.sourceLang);
    }
    targetLabel.textContent = langName(state.targetLang);
  }

  function refreshDropdowns() {
    const sourceItems = state.languages;
    buildDropdown(sourceDropdown, sourceItems, state.sourceLang, code => {
      state.sourceLang = code;
      state.autoTargetSwitched = false; // bewusste Wahl hebt automatischen Umschalter auf
      refreshDropdowns();
      renderLabels();
      triggerTranslation();
    }, { allowAuto: true });

    const targetItems = targetLanguages();
    buildDropdown(targetDropdown, targetItems, state.targetLang, code => {
      state.targetLang = code;
      state.autoTargetSwitched = false; // bewusste Wahl hebt automatischen Umschalter auf
      refreshDropdowns();
      renderLabels();
      triggerTranslation();
    });
  }

  /* ---------- Rendering ---------- */
  function renderTarget() {
    targetText.innerHTML = '';
    tokens = state.targetText.split(/(\s+)/);
    if (!state.targetText) {
      const ph = document.createElement('span');
      ph.className = 'placeholder';
      ph.textContent = 'Übersetzung erscheint hier';
      targetText.appendChild(ph);
      return;
    }
    tokens.forEach((tok, i) => {
      if (/^\s+$/.test(tok)) {
        targetText.appendChild(document.createTextNode(tok));
        return;
      }
      const clean = tok.replace(/^[^\p{L}\p{N}]+|[^\p{L}\p{N}]+$/gu, '');
      if (!clean) {
        targetText.appendChild(document.createTextNode(tok));
        return;
      }
      const span = document.createElement('span');
      span.className = 'word';
      span.textContent = tok;
      span.dataset.index = String(i);
      span.dataset.word = clean;
      span.addEventListener('click', e => {
        e.stopPropagation();
        if (suppressNextOutsideClick) { suppressNextOutsideClick = false; return; }
        openPopup(clean, span, i);
      });
      // Drag-Markierung: Mousedown beginnt, mouseenter über weitere Wörter
      // erweitert die Auswahl (mouseup wertet sie in openRangePopup aus).
      span.addEventListener('mousedown', e => {
        e.preventDefault(); // keine native Textauswahl
        suppressNextOutsideClick = false;
        dragStartIdx = i;
        dragEndIdx = i;
        dragMoved = false;
        highlightRange(i, i);
      });
      span.addEventListener('mouseenter', () => {
        if (dragStartIdx === null) return;
        dragMoved = true;
        dragEndIdx = i;
        highlightRange(dragStartIdx, dragEndIdx);
      });
      targetText.appendChild(span);
    });
  }

  /* ---------- Drag-Markierung (Mehrwort-Formulierungen) ---------- */
  function highlightRange(startIdx, endIdx) {
    const lo = Math.min(startIdx, endIdx);
    const hi = Math.max(startIdx, endIdx);
    targetText.querySelectorAll('.word').forEach(el => {
      const idx = Number(el.dataset.index);
      el.classList.toggle('selected', idx >= lo && idx <= hi);
    });
  }

  function openRangePopup(startIdx, endIdx) {
    // Rand-Satzzeichen (z. B. Punkt am Satzende) für die Nachfrage abschneiden
    const phrase = tokens.slice(startIdx, endIdx + 1).join('')
      .trim()
      .replace(/^[^\p{L}\p{N}]+|[^\p{L}\p{N}]+$/gu, '');
    if (!phrase) return;
    const span = targetText.querySelector(`.word[data-index="${startIdx}"]`);
    if (!span) return;
    // Klick nach dem Drag darf das Popup nicht sofort wieder schließen
    suppressNextOutsideClick = true;
    openPopup(phrase, span, startIdx, { start: startIdx, end: endIdx });
  }

  document.addEventListener('mouseup', () => {
    if (dragStartIdx === null) return;
    const start = dragStartIdx;
    const end = dragEndIdx;
    const moved = dragMoved;
    dragStartIdx = null;
    dragEndIdx = null;
    dragMoved = false;
    // Einfacher Klick (kein Drag) => der Click-Handler öffnet das Einzelwort-Popup
    if (!moved || start === end) return;
    openRangePopup(Math.min(start, end), Math.max(start, end));
  });

  function setTargetLoading(message = 'Wird übersetzt …') {
    tokens = [];
    targetText.innerHTML = '';
    const row = document.createElement('span');
    row.className = 'loading-row';
    const s = document.createElement('span');
    s.className = 'loading';
    s.textContent = message;
    row.appendChild(s);
    const cancel = document.createElement('button');
    cancel.className = 'cancel-btn';
    cancel.type = 'button';
    cancel.title = 'Abbrechen';
    cancel.setAttribute('aria-label', 'Abbrechen');
    cancel.innerHTML = '<svg viewBox="0 0 24 24" width="15" height="15" fill="currentColor" aria-hidden="true"><rect x="6" y="6" width="12" height="12" rx="2"/></svg>';
    cancel.addEventListener('click', e => {
      e.stopPropagation();
      cancelTranslation();
    });
    row.appendChild(cancel);
    targetText.appendChild(row);
  }

  function showTargetCancelled() {
    tokens = [];
    targetText.innerHTML = '';
    const s = document.createElement('span');
    s.className = 'cancelled-msg';
    s.textContent = 'Abgebrochen';
    targetText.appendChild(s);
  }

  function cancelTranslation() {
    if (translateAbort) {
      translateAbort.abort();
      translateAbort = null;
    }
  }

  function setTargetError(msg) {
    tokens = [];
    targetText.innerHTML = '';
    const s = document.createElement('span');
    s.className = 'error-msg';
    s.textContent = msg;
    targetText.appendChild(s);
  }

  /* ---------- History ---------- */
  function pushHistory() {
    const snap = {
      sourceText: state.sourceText,
      targetText: state.targetText,
      sourceLang: state.sourceLang,
      targetLang: state.targetLang,
      detectedLanguage: state.detectedLanguage,
    };
    // remove redo branch
    state.history = state.history.slice(0, state.historyIndex + 1);
    // avoid duplicate consecutive snapshots
    const last = state.history[state.history.length - 1];
    if (last && last.sourceText === snap.sourceText && last.targetText === snap.targetText
        && last.sourceLang === snap.sourceLang && last.targetLang === snap.targetLang) {
      return;
    }
    state.history.push(snap);
    if (state.history.length > 50) state.history.shift();
    state.historyIndex = state.history.length - 1;
    updateHistoryButtons();
  }

  function restoreSnapshot(snap) {
    state.sourceText = snap.sourceText;
    state.targetText = snap.targetText;
    state.sourceLang = snap.sourceLang;
    state.targetLang = snap.targetLang;
    state.detectedLanguage = snap.detectedLanguage;
    sourceText.value = snap.sourceText;
    closePopup();
    renderLabels();
    refreshDropdowns();
    renderTarget();
    updateFeedbackButtons();
  }

  function updateHistoryButtons() {
    undoBtn.disabled = state.historyIndex <= 0;
    redoBtn.disabled = state.historyIndex >= state.history.length - 1;
  }

  /* ---------- Model selection (LM Studio / Ollama) ---------- */
  function loadModelSelection() {
    try {
      const raw = localStorage.getItem('translator.model');
      if (raw) {
        const i = raw.indexOf('|');
        if (i > 0) return { provider: raw.slice(0, i), model: raw.slice(i + 1) };
      }
    } catch {}
    return null;
  }

  function saveModelSelection() {
    if (!state.provider || !state.model) return;
    try { localStorage.setItem('translator.model', `${state.provider}|${state.model}`); } catch {}
  }

  function findModel(providerId, modelId) {
    const p = state.providers.find(x => x.id === providerId);
    if (!p) return null;
    return p.models.find(m => m.id === modelId) || null;
  }

  function firstUsableSelection() {
    for (const p of state.providers) {
      if (!p.online) continue;
      const m = p.models.find(x => x.type === 'llm');
      if (m) return { provider: p.id, model: m.id };
    }
    return null;
  }

  // Auswahl: gespeicherte > aktueller Stand > Server-Standard > erstes Modell
  function resolveSelection(def) {
    const saved = loadModelSelection();
    if (saved && findModel(saved.provider, saved.model)) return saved;

    if (state.provider && state.model && findModel(state.provider, state.model)) {
      return { provider: state.provider, model: state.model };
    }

    if (def && def.provider && def.model && findModel(def.provider, def.model)) {
      return { provider: def.provider, model: def.model };
    }
    return firstUsableSelection();
  }

  function formatSize(bytes) {
    if (!bytes) return '';
    const gb = bytes / (1024 ** 3);
    return gb >= 1 ? `${gb.toFixed(1)} GB` : `${Math.round(bytes / (1024 ** 2))} MB`;
  }

  function renderModelOptions() {
    if (!modelSelect) return;
    modelSelect.innerHTML = '';
    let usable = 0;

    for (const p of state.providers) {
      const group = document.createElement('optgroup');
      const llms = p.models.filter(m => m.type === 'llm');
      group.label = p.online ? p.label : `${p.label} (nicht erreichbar)`;

      if (!p.online || llms.length === 0) {
        const o = document.createElement('option');
        o.disabled = true;
        o.textContent = p.online ? 'keine Modelle' : 'offline';
        group.appendChild(o);
      } else {
        for (const m of llms) {
          const o = document.createElement('option');
          o.value = `${p.id}|${m.id}`;
          const meta = m.params ? ` · ${m.params}` : (m.size ? ` · ${formatSize(m.size)}` : '');
          o.textContent = `${m.loaded ? '●' : '○'} ${m.label}${meta}`;
          group.appendChild(o);
        }
        usable++;
      }
      modelSelect.appendChild(group);
    }

    modelSelect.disabled = usable === 0;
    if (state.provider && state.model) {
      modelSelect.value = `${state.provider}|${state.model}`;
    }
  }

  function updateModelStatus() {
    if (!modelDot) return;
    const p = state.providers.find(x => x.id === state.provider);
    const m = p ? p.models.find(x => x.id === state.model) : null;
    let cls = '';
    let title = 'Kein Modell ausgewählt';
    if (state.modelLoading) {
      cls = 'loading';
      title = 'Modell wird geladen …';
    } else if (p && !p.online) {
      cls = 'offline';
      title = `${p.label} nicht erreichbar`;
    } else if (m) {
      cls = m.loaded ? 'loaded' : '';
      title = m.loaded ? `${m.label} ist geladen` : `${m.label} ist nicht geladen`;
    }
    modelDot.className = `model-dot ${cls}`.trim();
    modelDot.title = title;
  }

  async function refreshModels() {
    if (modelRefresh) modelRefresh.classList.add('spinning');
    try {
      const res = await fetch('api/models.php');
      const data = await res.json().catch(() => ({}));
      if (res.ok && Array.isArray(data.providers)) {
        state.providers = data.providers;
        const sel = resolveSelection(data.default);
        state.provider = sel ? sel.provider : null;
        state.model = sel ? sel.model : null;
        saveModelSelection();
        renderModelOptions();
      }
    } catch {}
    if (modelRefresh) modelRefresh.classList.remove('spinning');
    updateModelStatus();
  }

  async function loadSelectedModel() {
    if (!state.provider || !state.model || state.modelLoading) return;
    const provider = state.provider;
    const model = state.model;
    state.modelLoading = true;
    updateModelStatus();
    if (modelRefresh) modelRefresh.classList.add('spinning');
    try {
      const res = await fetch('api/model.php', {
        method: 'POST',
        headers: { 'Content-Type': 'application/json' },
        body: JSON.stringify({ provider, model, action: 'load' }),
      });
      const data = await res.json().catch(() => ({}));
      if (!res.ok || data.error) {
        showToast(`Laden fehlgeschlagen: ${data.error || res.status}`);
      }
    } catch {
      showToast('Laden fehlgeschlagen – Server nicht erreichbar');
    }
    state.modelLoading = false;
    if (modelRefresh) modelRefresh.classList.remove('spinning');
    await new Promise(r => setTimeout(r, 300));
    await refreshModels();
    const current = findModel(state.provider, state.model);
    if (current && !current.loaded) {
      showToast('Modell gemeldet, aber noch nicht als geladen erkannt');
    }
    if (state.sourceText && current && current.loaded) {
      doTranslate(state.sourceText);
    }
  }

  function onModelChange() {
    if (!modelSelect) return;
    const value = modelSelect.value;
    const i = value.indexOf('|');
    if (i <= 0) return;
    state.provider = value.slice(0, i);
    state.model = value.slice(i + 1);
    saveModelSelection();
    updateModelStatus();
    const m = findModel(state.provider, state.model);
    if (m && !m.loaded) {
      loadSelectedModel();
    } else if (state.sourceText) {
      doTranslate(state.sourceText);
    }
  }

  if (modelSelect) modelSelect.addEventListener('change', onModelChange);
  if (modelRefresh) modelRefresh.addEventListener('click', () => refreshModels());

  /* ---------- Translation ---------- */
  function triggerTranslation() {
    clearTimeout(debounceTimer);
    const text = sourceText.value.trim();
    if (!text) {
      // reset state
      state.sourceText = '';
      state.targetText = '';
      state.detectedLanguage = null;
      clearBtn.hidden = true;
      closePopup();
      setTargetError(''); // empty target
      targetText.innerHTML = '';
      const ph = document.createElement('span');
      ph.className = 'placeholder';
      ph.textContent = 'Übersetzung erscheint hier';
      targetText.appendChild(ph);
      renderLabels();
      return;
    }
    clearBtn.hidden = false;
    debounceTimer = setTimeout(() => doTranslate(text), DEBOUNCE_MS);
  }

  async function doTranslate(text) {
    const requestId = ++translateRequestId;
    // laufende Anfrage abbrechen und neue starten
    if (translateAbort) { translateAbort.abort(); translateAbort = null; }
    const controller = new AbortController();
    translateAbort = controller;

    if (!state.provider || !state.model) {
      setTargetError('Kein Modell ausgewählt – bitte oben ein Modell wählen.');
      updateFeedbackButtons();
      return;
    }
    // Noch nicht geladenes Modell zuerst in den Speicher holen.
    const selected = findModel(state.provider, state.model);
    if (selected && !selected.loaded && !state.modelLoading) {
      setTargetLoading('Modell wird geladen …');
      loadSelectedModel();
      return;
    }

    setTargetLoading();
    try {
      const res = await fetch('api/translate.php', {
        method: 'POST',
        headers: { 'Content-Type': 'application/json' },
        body: JSON.stringify({
          text,
          source: state.sourceLang,
          target: state.targetLang,
          reasoning: state.reasoning ? 'on' : 'off',
          provider: state.provider,
          model: state.model,
        }),
        signal: controller.signal,
      });
      // Erst als Text lesen, damit auch Nicht-JSON-Fehler (z. B. PHP-Warnungen
      // oder ein Proxy-Fehler) eine sinnvolle Meldung ergeben.
      const raw = await res.text();
      let data = {};
      try { data = raw ? JSON.parse(raw) : {}; } catch {}
      if (requestId !== translateRequestId) return; // stale
      if (!res.ok || (data && data.error)) {
        const detail = (data && data.error) || `HTTP ${res.status}`;
        setTargetError(`Übersetzung nicht möglich (${detail})`);
        state.targetText = '';
        updateFeedbackButtons();
        return;
      }
      state.sourceText = text;
      state.targetText = data.translatedText || '';
      // Keine Erkennung in dieser Antwort => alten Wert nicht stehen lassen.
      state.detectedLanguage = data.detectedLanguage || null;

      // Quelle Englisch (erkannt oder gewählt) => Ziel automatisch auf Deutsch,
      // außer der Nutzer hat ein anderes Ziel bewusst gewählt.
      const effSource = state.sourceLang === 'auto' ? (data.detectedLanguage || '') : state.sourceLang;
      let retarget = false;
      if (effSource === 'en' && state.targetLang === 'en') {
        state.targetLang = 'de';
        state.autoTargetSwitched = true;
        retarget = true;
      } else if (
        // Rückrichtung: Deutsch erkannt und das Ziel war automatisch auf
        // Deutsch umgeschaltet => wieder auf Englisch zurückschalten.
        state.sourceLang === 'auto' &&
        data.detectedLanguage === 'de' &&
        state.autoTargetSwitched &&
        state.targetLang === 'de'
      ) {
        state.targetLang = 'en';
        state.autoTargetSwitched = false;
        retarget = true;
      }
      if (retarget) {
        renderLabels();
        refreshDropdowns();
        doTranslate(text); // neu übersetzen – diese Anfrage wird dadurch stale
        return;
      }

      renderLabels();
      refreshDropdowns();
      renderTarget();
      pushHistory();
      updateFeedbackButtons();
    } catch (err) {
      if (requestId !== translateRequestId) return; // veraltet
      if (err && err.name === 'AbortError') {
        // Abbruch durch den Nutzer – neutrale Meldung, kein Fehler
        state.targetText = '';
        showTargetCancelled();
        updateFeedbackButtons();
        return;
      }
      const label = (state.providers.find(p => p.id === state.provider) || {}).label || 'Server';
      setTargetError(`Verbindungsfehler – ${label} nicht erreichbar.`);
      updateFeedbackButtons();
    }
  }

  /* ---------- Popup ---------- */
  function openPopup(cleanWord, span, index, range) {
    state.currentWord = { word: cleanWord, index, raw: span ? span.textContent : cleanWord };
    state.currentRange = range || null;
    document.querySelectorAll('.target-text .word.selected').forEach(el => el.classList.remove('selected'));
    if (range) {
      // Mehrwort-Markierung: alle Wörter des Bereichs hervorheben
      highlightRange(range.start, range.end);
    } else {
      span.classList.add('selected');
    }
    popup.hidden = false;
    popup.classList.remove('hidden');
    setPopupTab(state.currentPopupTab);
    positionPopup(span);
    fetchSynonyms(cleanWord);
  }

  function positionPopup(span) {
    const rect = span.getBoundingClientRect();
    const pw = 320;
    const margin = 12;
    let left = rect.left;
    left = Math.max(margin, Math.min(left, window.innerWidth - pw - margin));
    let top = rect.bottom + 8;
    // if not enough room below, place above
    const popupHeight = 320;
    if (top + popupHeight > window.innerHeight - margin) {
      top = Math.max(margin, rect.top - popupHeight - 8);
    }
    popup.style.left = `${left}px`;
    popup.style.top = `${top}px`;
  }

  function closePopup() {
    popup.hidden = true;
    document.querySelectorAll('.target-text .word.selected').forEach(el => el.classList.remove('selected'));
    state.currentWord = null;
    state.currentRange = null;
    // laufende Synonym-Anfrage abbrechen (Modell wird nicht weiter belastet)
    if (synonymAbort) { synonymAbort.abort(); synonymAbort = null; }
  }

  function setPopupTab(tab) {
    state.currentPopupTab = tab;
    popupTabs.forEach(t => t.classList.toggle('active', t.dataset.popupTab === tab));
    alternativesPanel.classList.toggle('hidden', tab !== 'alternatives');
    dictionaryPanel.classList.toggle('hidden', tab !== 'dictionary');
  }

  function fetchSynonyms(word) {
    const requestId = ++synonymRequestId;
    if (synonymAbort) { synonymAbort.abort(); synonymAbort = null; }
    const controller = new AbortController();
    synonymAbort = controller;
    const lang = state.targetLang;
    const key = `${word.toLowerCase()}::${lang}::${state.reasoning ? 'on' : 'off'}::${state.provider}/${state.model}`;
    const cached = state.synonymCache.get(key);

    alternativesList.innerHTML = '';
    alternativesStatus.textContent = '';
    alternativesStatus.className = 'popup-status';

    dictionaryWord.textContent = word;
    dictionaryDefinition.textContent = '';
    dictionaryStatus.textContent = '';
    dictionaryStatus.className = 'popup-status';

    if (cached) {
      renderSynonyms(cached);
      return;
    }

    // any render after the popup moved on to a different word is ignored
    const isStale = () => requestId !== synonymRequestId;

    alternativesStatus.textContent = 'Synonyme werden geladen …';
    dictionaryStatus.textContent = 'Definition wird geladen …';

    fetch('api/synonyms.php', {
      method: 'POST',
      headers: { 'Content-Type': 'application/json' },
      body: JSON.stringify({
        word,
        lang,
        reasoning: state.reasoning ? 'on' : 'off',
        provider: state.provider,
        model: state.model,
      }),
      signal: controller.signal,
    })
      .then(async r => {
        const raw = await r.text();
        let d = {};
        try { d = raw ? JSON.parse(raw) : {}; } catch {}
        return { ok: r.ok, status: r.status, data: d };
      })
      .then(({ ok, status, data }) => {
        if (isStale()) return;
        if (state.currentWord && state.currentWord.word.toLowerCase() !== word.toLowerCase()) return; // stale
        if (!ok || (data && data.error)) {
          const msg = (data && data.error) || `HTTP ${status}`;
          alternativesStatus.textContent = `Fehler: ${msg}`;
          alternativesStatus.className = 'popup-status error';
          dictionaryStatus.textContent = `Fehler: ${msg}`;
          dictionaryStatus.className = 'popup-status error';
          return;
        }
        const entry = {
          alternatives: data && Array.isArray(data.alternatives) ? data.alternatives : [],
          dictionary: data && typeof data.dictionary === 'string' ? data.dictionary : '',
        };
        state.synonymCache.set(key, entry);
        renderSynonyms(entry);
      })
      .catch(err => {
        if (isStale()) return;
        if (err && err.name === 'AbortError') return; // bewusst abgebrochen – stumm
        alternativesStatus.textContent = 'Verbindungsfehler';
        alternativesStatus.className = 'popup-status error';
        dictionaryStatus.textContent = 'Verbindungsfehler';
        dictionaryStatus.className = 'popup-status error';
      });
  }

  function renderSynonyms(entry) {
    alternativesList.innerHTML = '';
    alternativesStatus.textContent = '';
    if (!entry.alternatives.length) {
      alternativesStatus.textContent = 'Keine Synonyme gefunden';
      alternativesStatus.className = 'popup-status';
    } else {
      for (const alt of entry.alternatives) {
        const li = document.createElement('li');
        const word = document.createElement('span');
        word.textContent = alt;
        const ell = document.createElement('span');
        ell.className = 'ellipsis';
        ell.textContent = '…';
        li.appendChild(word);
        li.appendChild(ell);
        li.title = `Ersetzen durch „${alt}“`;
        li.addEventListener('click', e => {
          e.stopPropagation(); // verhindern, dass der Klick bis zum Dokument weiterläuft
          replaceWord(alt);
        });
        alternativesList.appendChild(li);
      }
    }
    dictionaryWord.textContent = state.currentWord ? state.currentWord.word : '';
    dictionaryStatus.textContent = '';
    if (entry.dictionary) {
      dictionaryDefinition.textContent = entry.dictionary;
    } else {
      dictionaryStatus.textContent = 'Keine Definition gefunden';
      dictionaryStatus.className = 'popup-status';
    }
  }

  function replaceWord(newWord) {
    if (!state.currentWord) return;
    const range = state.currentRange;
    // Mehrwort-Formulierung: gesamten Tokenbereich durch die neue
    // Alternative ersetzen (renderTarget teilt den Text anschließend neu).
    if (range && range.end > range.start) {
      if (range.start < 0 || range.end >= tokens.length) return;
      const next = tokens.slice(0, range.start).concat([newWord], tokens.slice(range.end + 1));
      state.targetText = next.join('');
      renderTarget();
      closePopup();
      pushHistory();
      updateFeedbackButtons();
      return;
    }
    const idx = state.currentWord.index;
    if (idx < 0 || idx >= tokens.length) return;
    const tok = tokens[idx];
    const prefix = tok.match(/^[^\p{L}\p{N}]*/u)[0];
    const suffix = tok.match(/[^\p{L}\p{N}]*$/u)[0];
    tokens[idx] = prefix + newWord + suffix;
    state.targetText = tokens.join('');
    renderTarget();
    // re-select the replaced word
    const span = targetText.querySelector(`.word[data-index="${idx}"]`);
    if (span) {
      span.classList.add('selected');
      state.currentWord = { word: newWord, index: idx, raw: span.textContent };
      state.currentRange = null;
      // refresh popup word display + fetch fresh alternatives for the new word
      fetchSynonyms(newWord);
      positionPopup(span);
    }
    pushHistory();
    updateFeedbackButtons();
  }

  /* ---------- Feedback / copy / share ---------- */
  function updateFeedbackButtons() {
    const key = feedbackKey(state.targetText);
    const fb = state.feedback[key];
    thumbsUp.classList.toggle('active', fb === 'up');
    thumbsDown.classList.toggle('active', fb === 'down');
  }

  function setFeedback(value) {
    if (!state.targetText) return;
    const key = feedbackKey(state.targetText);
    if (state.feedback[key] === value) {
      delete state.feedback[key];
    } else {
      state.feedback[key] = value;
    }
    saveFeedback();
    updateFeedbackButtons();
  }

  function copyTranslation() {
    if (!state.targetText) return;
    navigator.clipboard.writeText(state.targetText).then(() => {
      showToast('Kopiert!');
    }).catch(() => {
      showToast('Kopieren fehlgeschlagen');
    });
  }

  function shareTranslation() {
    if (!state.targetText) return;
    const text = `„${state.targetText}“`;
    if (navigator.share) {
      navigator.share({ text, title: 'Übersetzung' }).catch(() => {});
    } else {
      navigator.clipboard.writeText(text).then(() => showToast('Text kopiert – zum Teilen bereit')).catch(() => {});
    }
  }

  let toastTimer = null;
  function showToast(msg) {
    let toast = document.querySelector('.toast');
    if (!toast) {
      toast = document.createElement('div');
      toast.className = 'toast';
      document.body.appendChild(toast);
    }
    toast.textContent = msg;
    toast.classList.add('show');
    clearTimeout(toastTimer);
    toastTimer = setTimeout(() => toast.classList.remove('show'), 1800);
  }

  /* ---------- Events ---------- */
  sourceText.addEventListener('input', () => {
    state.sourceText = sourceText.value;
    triggerTranslation();
  });

  clearBtn.addEventListener('click', () => {
    sourceText.value = '';
    state.sourceText = '';
    triggerTranslation();
    sourceText.focus();
  });

  swapBtn.addEventListener('click', () => {
    const oldSource = state.sourceLang === 'auto'
      ? (state.detectedLanguage || 'de')
      : state.sourceLang;

    // Inhalte tauschen: rechtes Feld (Übersetzung) -> linkes Feld (Quelle),
    // linkes Feld (Quelle) -> rechtes Feld (Ziel)
    const oldSourceText = sourceText.value;
    const oldTargetText = state.targetText;

    // Quelle wieder auf "Sprache erkennen" stellen, damit Erkennung und der
    // Auto-Umschaltkreis (Englisch <-> Deutsch) nach dem Tausch weiterlaufen.
    state.sourceLang = 'auto';
    state.targetLang = oldSource;
    state.detectedLanguage = null;
    state.autoTargetSwitched = false; // Tausch ist eine bewusste Aktion
    sourceText.value = oldTargetText;
    state.sourceText = oldTargetText;
    state.targetText = oldSourceText;

    closePopup();
    renderLabels();
    refreshDropdowns();
    renderTarget();
    clearBtn.hidden = !sourceText.value.trim();
    pushHistory();
    updateFeedbackButtons();
    sourceText.focus();
    //Getauschten Text sofort neu übersetzen – die Spracherkennung läuft damit
    //direkt wieder an (Quelle steht ja auf "auto").
    triggerTranslation();
  });

  undoBtn.addEventListener('click', () => {
    if (state.historyIndex <= 0) return;
    state.historyIndex--;
    restoreSnapshot(state.history[state.historyIndex]);
    updateHistoryButtons();
  });

  redoBtn.addEventListener('click', () => {
    if (state.historyIndex >= state.history.length - 1) return;
    state.historyIndex++;
    restoreSnapshot(state.history[state.historyIndex]);
    updateHistoryButtons();
  });

  thumbsUp.addEventListener('click', () => setFeedback('up'));
  thumbsDown.addEventListener('click', () => setFeedback('down'));
  copyBtn.addEventListener('click', copyTranslation);
  shareBtn.addEventListener('click', shareTranslation);

  sourceBtn.addEventListener('click', e => { e.stopPropagation(); toggleDropdown(sourceBtn, sourceDropdown); });
  targetBtn.addEventListener('click', e => { e.stopPropagation(); toggleDropdown(targetBtn, targetDropdown); });

  document.addEventListener('click', () => {
    closeDropdowns();
  });
  document.addEventListener('click', e => {
    // Klick, der einen Drag abgeschlossen hat, wertet nicht als „außen“
    if (suppressNextOutsideClick) { suppressNextOutsideClick = false; return; }
    if (!popup.hidden && !popup.contains(e.target)) {
      closePopup();
    }
  });
  document.addEventListener('keydown', e => {
    if (e.key === 'Escape') {
      closeDropdowns();
      closePopup();
    }
  });

  popupClose.addEventListener('click', closePopup);
  popupTabs.forEach(tab => {
    tab.addEventListener('click', () => setPopupTab(tab.dataset.popupTab));
  });

  window.addEventListener('resize', () => {
    if (popup.hidden) return;
    if (!state.currentWord) { closePopup(); return; }
    const span = targetText.querySelector(`.word[data-index="${state.currentWord.index}"]`);
    if (span) { positionPopup(span); } else { closePopup(); }
  });

  /* ---------- Theme toggle ---------- */
  const themeToggle = document.getElementById('themeToggle');
  function currentTheme() {
    return document.documentElement.getAttribute('data-theme') === 'light' ? 'light' : 'dark';
  }
  function applyTheme(theme) {
    if (theme === 'light') {
      document.documentElement.setAttribute('data-theme', 'light');
    } else {
      document.documentElement.removeAttribute('data-theme');
    }
    try { localStorage.setItem('translator.theme', theme); } catch {}
    if (themeToggle) {
      themeToggle.title = theme === 'light' ? 'Zum Dunkeldesign wechseln' : 'Zum Helldesign wechseln';
      themeToggle.setAttribute('aria-label', themeToggle.title);
    }
  }
  if (themeToggle) {
    applyTheme(currentTheme());
    themeToggle.addEventListener('click', () => {
      applyTheme(currentTheme() === 'light' ? 'dark' : 'light');
    });
  }

  /* ---------- Reasoning toggle ---------- */
  function applyReasoning() {
    if (!reasoningSwitch) return;
    const on = state.reasoning !== false;
    reasoningSwitch.setAttribute('aria-checked', String(on));
    reasoningSwitch.title = on ? 'Reasoning des Modells deaktivieren' : 'Reasoning des Modells aktivieren';
    reasoningSwitch.setAttribute('aria-label', reasoningSwitch.title);
  }
  if (reasoningSwitch) {
    applyReasoning();
    reasoningSwitch.addEventListener('click', e => {
      e.stopPropagation(); // Klick nicht als „außen“ werten – Popup bleibt offen
      state.reasoning = !(state.reasoning !== false);
      saveReasoning();
      applyReasoning();
      // Aktuelle Übersetzung mit dem neuen Schalter neu holen
      if (state.sourceText) {
        doTranslate(state.sourceText);
      }
      // Offene Synonym-Popups neu laden, damit der Cache passt
      if (!popup.hidden && state.currentWord) {
        fetchSynonyms(state.currentWord.word);
      }
    });
  }

  /* ---------- Bootstrap ---------- */
  async function init() {
    try {
      const res = await fetch('api/languages.php');
      const data = await res.json().catch(() => ({}));
      if (res.ok && Array.isArray(data.languages)) {
        state.languages = data.languages;
      }
    } catch {}
    if (!state.languages.length) {
      // Minimal fallback list
      state.languages = [
        { code: 'en', name: 'English', targets: ['de','en'] },
        { code: 'de', name: 'German', targets: ['en','de'] },
      ];
    }
    renderLabels();
    refreshDropdowns();
    await refreshModels();

    // Start mit leeren Feldern
    sourceText.value = '';
    state.sourceText = '';
    state.targetText = '';
    renderTarget();
    clearBtn.hidden = true;
    updateHistoryButtons();
  }

  init();
})();
