/* dirks3n – Termine aus normalen deutschen Sätzen (regelbasiert, ohne KI, ohne Server)
 * "Zahnarzt Dienstag 16 Uhr", "Training morgen 18:30 für 90 min", "jeden Montag und Mittwoch 7 Uhr Laufen"
 * Ergebnis: { title, day, from, to, all_day, duration, repeat_rule, category, reminder_min, location, parts[], confidence, missing[] }
 * Läuft im Browser (window.D3NL) und in Node (Tests: private/tests/nlparse.test.js).
 */
(function (root) {
  'use strict';

  const WD = { montag: 1, dienstag: 2, mittwoch: 3, donnerstag: 4, freitag: 5, samstag: 6, sonnabend: 6, sonntag: 7 };
  const WD_SHORT = { mo: 1, di: 2, mi: 3, do: 4, fr: 5, sa: 6, so: 7 };
  const WD_NAME = ['', 'Mo', 'Di', 'Mi', 'Do', 'Fr', 'Sa', 'So'];
  const MONTH = { januar: 1, jan: 1, jänner: 1, februar: 2, feb: 2, märz: 3, maerz: 3, mär: 3, mrz: 3, april: 4, apr: 4, mai: 5, juni: 6, jun: 6, juli: 7, jul: 7,
    august: 8, aug: 8, september: 9, sep: 9, sept: 9, oktober: 10, okt: 10, november: 11, nov: 11, dezember: 12, dez: 12 };
  const NUM = { ein: 1, eine: 1, einen: 1, einer: 1, eins: 1, zwei: 2, drei: 3, vier: 4, fünf: 5, fuenf: 5, sechs: 6, sieben: 7, acht: 8, neun: 9, zehn: 10, elf: 11, zwölf: 12, zwoelf: 12,
    dreizehn: 13, vierzehn: 14, fünfzehn: 15, zwanzig: 20, dreißig: 30, dreissig: 30, vierzig: 40, fünfundvierzig: 45, sechzig: 60, neunzig: 90 };
  const WDRE = '(montags?|dienstags?|mittwochs?|donnerstags?|freitags?|samstags?|sonnabends?|sonntags?|mo|di|mi|do|fr|sa|so)';
  const MONRE = '(januar|jan|jänner|februar|feb|märz|maerz|mär|mrz|april|apr|mai|juni|jun|juli|jul|august|aug|september|sept|sep|oktober|okt|november|nov|dezember|dez)';
  const NUMRE = '(\\d+(?:[.,]\\d+)?|' + Object.keys(NUM).sort((a, b) => b.length - a.length).join('|') + ')';

  const pad = (n) => String(n).padStart(2, '0');
  const iso = (d) => `${d.getFullYear()}-${pad(d.getMonth() + 1)}-${pad(d.getDate())}`;
  const addDays = (d, n) => { const x = new Date(d.getFullYear(), d.getMonth(), d.getDate() + n, 12); return x; };
  const wdOf = (d) => ((d.getDay() + 6) % 7) + 1; // 1 = Montag
  const toNum = (s) => { if (s == null) return NaN; const k = String(s).toLowerCase(); return NUM[k] != null ? NUM[k] : parseFloat(k.replace(',', '.')); };
  const wdNum = (s) => { const k = s.toLowerCase().replace(/s$/, ''); return WD[k] || WD_SHORT[k] || WD[k + 's'] || null; };
  const hm = (m) => `${pad(Math.floor(m / 60) % 24)}:${pad(m % 60)}`;

  /**
   * @param {string} text
   * @param {Date} [now] Bezugszeit (Standard: jetzt)
   */
  function parse(text, now) {
    now = now || new Date();
    const today = new Date(now.getFullYear(), now.getMonth(), now.getDate(), 12);
    const nowMin = now.getHours() * 60 + now.getMinutes();
    let s = ' ' + String(text || '').replace(/\s+/g, ' ').trim() + ' ';
    const parts = [];
    const r = { title: '', day: null, from: null, to: null, all_day: false, duration: null, repeat_rule: '', category: 'termin', reminder_min: null, location: '', parts, confidence: 0, missing: [] };
    let day = null; let dayExplicitWd = null; let fromMin = null; let toMin = null; let dur = null; let part = null; let ampm = null;

    // Teil herausnehmen (durch Leerzeichen ersetzen, damit der Titel übrig bleibt)
    // Abgelehnte Treffer überspringen und weitersuchen (z. B. "So ein …" ist kein Sonntag)
    const take = (re, fn) => {
      const g = new RegExp(re.source, re.flags.includes('g') ? re.flags : re.flags + 'g');
      for (const m of s.matchAll(g)) {
        if (fn(m) === false) continue;
        s = s.slice(0, m.index) + ' ' + s.slice(m.index + m[0].length);
        return true;
      }
      return false;
    };
    const L = () => s.toLowerCase();

    // ---------- Ort mit @ oder "Ort:"
    take(/\s(?:@\s?|ort:\s?)([^,;]+?)(?=\s(?:um|ab|von|am|für|fuer|mit|bis)\s|[,;]|\s*$)/i, (m) => { r.location = m[1].trim(); parts.push('Ort ' + r.location); });

    // ---------- Erinnerung
    take(/\s(?:mit\s+)?erinnerung\s+(?:(\d+|eine?|einen)\s*(min(?:uten?)?|std\.?|stunden?|h|tag(?:e|en)?)\s+)?(?:vorher|davor|vor\s?her)?/i, (m) => {
      const n = m[1] ? toNum(m[1]) : 15; const u = (m[2] || 'min').toLowerCase();
      r.reminder_min = Math.round(n * (u.startsWith('st') || u === 'h' ? 60 : u.startsWith('tag') ? 1440 : 1)); parts.push(`Erinnerung ${r.reminder_min} min vorher`);
    }) || take(/\s(?:erinnere?\s+mich|erinner\s+mich)\s+(\d+|eine?|einen)\s*(min(?:uten?)?|std\.?|stunden?|h|tag(?:e|en)?)\s+(?:vorher|davor)/i, (m) => {
      const n = toNum(m[1]); const u = m[2].toLowerCase();
      r.reminder_min = Math.round(n * (u.startsWith('st') || u === 'h' ? 60 : u.startsWith('tag') ? 1440 : 1)); parts.push(`Erinnerung ${r.reminder_min} min vorher`);
    });

    // ---------- Wiederholung
    const rep = (rule, label) => { r.repeat_rule = rule; parts.push(label); };
    take(/\s(?:jeden|jede[nm]?)\s+werktag|\swerktags/i, () => rep('wd:12345', 'werktags'))
      || take(/\s(?:jeden|jede[nm]?)\s+tag\b|\stäglich|\staeglich/i, () => rep('daily', 'täglich'))
      || take(/\s(?:alle\s+(?:2|zwei)\s+wochen|jede\s+zweite\s+woche|zweiwöchentlich|14-?tägig)/i, () => rep('biweekly', 'alle 2 Wochen'))
      || take(/\s(?:jeden\s+monat|monatlich)/i, () => rep('monthly', 'monatlich'))
      || take(/\s(?:jedes\s+jahr|jährlich|jaehrlich)/i, () => rep('yearly', 'jährlich'))
      || take(new RegExp('\\s(?:jeden|jede[nm]?|immer)\\s+' + WDRE + '((?:\\s*(?:,|und|u\\.|&)\\s*' + WDRE + ')*)(?=[\\s,.]|$)', 'i'), (m) => {
        const all = (m[0].match(new RegExp('\\b' + WDRE + '\\b', 'gi')) || []).map(wdNum).filter(Boolean);
        const ds = [...new Set(all)].sort();
        if (!ds.length) return false;
        rep('wd:' + ds.join(''), 'jeden ' + ds.map((d) => WD_NAME[d]).join(', '));
        dayExplicitWd = ds[0];
      })
      || take(new RegExp('\\s(montags|dienstags|mittwochs|donnerstags|freitags|samstags|sonntags)((?:\\s*(?:,|und|&)\\s*(?:montags|dienstags|mittwochs|donnerstags|freitags|samstags|sonntags))*)(?=[\\s,.]|$)', 'i'), (m) => {
        const ds = [...new Set((m[0].match(/(montag|dienstag|mittwoch|donnerstag|freitag|samstag|sonntag)s/gi) || []).map(wdNum))].sort();
        rep('wd:' + ds.join(''), 'jeden ' + ds.map((d) => WD_NAME[d]).join(', '));
        dayExplicitWd = ds[0];
      })
      || take(new RegExp('\\s' + WDRE + '((?:\\s*(?:,|und|&)\\s*' + WDRE + ')+)(?=[\\s,.]|$)', 'i'), (m) => {
        const ds = [...new Set((m[0].match(new RegExp('\\b' + WDRE + '\\b', 'gi')) || []).map(wdNum).filter(Boolean))].sort();
        if (ds.length < 2) return false;
        rep('wd:' + ds.join(''), 'jeden ' + ds.map((d) => WD_NAME[d]).join(', '));
        dayExplicitWd = ds[0];
      })
      || take(/\s(?:jede\s+woche|wöchentlich|woechentlich)/i, () => rep('weekly', 'wöchentlich'));

    // ---------- Ganztägig
    take(/\s(?:ganztägig|ganztaegig|ganzer\s+tag|den\s+ganzen\s+tag|all\s?day)/i, () => { r.all_day = true; parts.push('ganztägig'); });

    // ---------- Dauer ("für 90 min", "2 Stunden", "eine halbe Stunde", "anderthalb Stunden", "1,5 h")
    take(/\s(?:für|fuer|dauer:?)?\s*(?:eine\s+)?(halbe|dreiviertel)\s+stunde/i, (m) => { dur = m[1].toLowerCase() === 'halbe' ? 30 : 45; })
      || take(/\s(?:für|fuer|dauer:?)?\s*(anderthalb|eineinhalb|1\s?½)\s+stunden?/i, () => { dur = 90; })
      || take(new RegExp('\\s(?:für|fuer|dauer:?)?\\s*' + NUMRE + '\\s*(?:-\\s*)?(stunden?|std\\.?|h)(?:\\s+und\\s+' + NUMRE + '\\s*(?:minuten?|min\\.?))?(?=[\\s,.]|$)', 'i'), (m) => {
        const n = toNum(m[1]); if (!(n > 0 && n <= 24)) return false;
        if (/^h$/i.test(m[2]) && !/für|fuer|dauer/i.test(m[0]) && Number.isInteger(n) && !/\d\s*uhr|\d:\d|\b(um|ab|gegen)\s+\d|halb|viertel/i.test(s)) return false; // "9h" = 9 Uhr
        dur = Math.round(n * 60) + (m[3] ? toNum(m[3]) : 0);
      })
      || take(new RegExp('\\s(?:für|fuer|dauer:?)?\\s*' + NUMRE + '\\s*(?:-\\s*)?(minuten|min\\.?|m)(?=[\\s,.]|$)', 'i'), (m) => {
        const n = toNum(m[1]); if (!(n > 0 && n <= 1440)) return false; dur = Math.round(n);
      });
    if (dur) parts.push(`Dauer ${dur} min`);

    // ---------- Tageszeit-Wörter (bestimmen vormittags/nachmittags)
    const PART = [[/\s(?:früh|frueh|morgens|in\s+der\s+früh|am\s+morgen)(?=[\s,.]|$)/i, 'morgens', 8 * 60], [/\s(?:vormittags?|am\s+vormittag)(?=[\s,.]|$)/i, 'vormittags', 10 * 60],
      [/\s(?:mittags?|zu\s+mittag|am\s+mittag)(?=[\s,.]|$)/i, 'mittags', 12 * 60], [/\s(?:nachmittags?|am\s+nachmittag)(?=[\s,.]|$)/i, 'nachmittags', 15 * 60],
      [/\s(?:abends?|am\s+abend)(?=[\s,.]|$)/i, 'abends', 19 * 60], [/\s(?:nachts|in\s+der\s+nacht)(?=[\s,.]|$)/i, 'nachts', 22 * 60]];
    // "heute Abend", "morgen früh" erst als Tag+Teil erkennen
    const dayWord = (m, n, label) => { day = addDays(today, n); parts.push(label); };
    take(/\sübermorgen|\suebermorgen/i, (m) => dayWord(m, 2, 'übermorgen'))
      || take(/\smorgen(?=\s+(?:früh|frueh|vormittag|mittag|nachmittag|abend|nacht|um|ab|von|\d|[a-zäöü])|[\s,.]|$)/i, (m) => {
        // "morgens" ist kein Tag; "morgen" allein schon
        dayWord(m, 1, 'morgen');
      })
      || take(/\sheute(?=[\s,.]|$)/i, (m) => dayWord(m, 0, 'heute'));
    for (const [re, label, def] of PART) { if (take(re, () => { part = { label, def }; })) break; }

    // ---------- Uhrzeiten
    const ampmFix = (h, explicitPart) => {
      if (explicitPart) {
        if (['nachmittags', 'abends'].includes(explicitPart) && h < 12) return h + 12;
        if (explicitPart === 'nachts' && h >= 7 && h < 12) return h + 12;
        if (explicitPart === 'mittags' && h <= 3) return h + 12;
        return h;
      }
      return h;
    };
    const timeRe = '(\\d{1,2})(?:[:.](\\d{2}))?';
    // Bereich: "16-17 Uhr", "von 14 bis 16 Uhr", "14:00–15:30"
    take(new RegExp('\\s(?:von\\s+|um\\s+|ab\\s+)?' + timeRe + '\\s*(?:uhr\\s*)?(?:-|–|bis)\\s*' + timeRe + '\\s*(?:uhr)?(?=[\\s,.]|$)', 'i'), (m) => {
      const h1 = +m[1]; const h2 = +m[3];
      if (h1 > 24 || h2 > 24 || (m[2] && +m[2] > 59) || (m[4] && +m[4] > 59)) return false;
      if (!m[2] && !m[4] && !/uhr|von|bis|um|ab/i.test(m[0])) return false; // "3-4" ohne Uhr könnte etwas anderes sein
      fromMin = h1 * 60 + (+m[2] || 0); toMin = h2 * 60 + (+m[4] || 0); ampm = 'range';
    })
      // "halb 5", "viertel nach 3", "viertel vor 8", "dreiviertel 8"
      || take(/\s(?:um\s+)?halb\s+(\d{1,2}|ein|eins|zwei|drei|vier|fünf|sechs|sieben|acht|neun|zehn|elf|zwölf)(?:\s*uhr)?(?=[\s,.]|$)/i, (m) => { const h = toNum(m[1]); if (!(h >= 1 && h <= 24)) return false; fromMin = (h - 1) * 60 + 30; ampm = 'word'; })
      || take(/\s(?:um\s+)?viertel\s+nach\s+(\d{1,2}|ein|eins|zwei|drei|vier|fünf|sechs|sieben|acht|neun|zehn|elf|zwölf)(?:\s*uhr)?(?=[\s,.]|$)/i, (m) => { const h = toNum(m[1]); if (!(h >= 0 && h <= 24)) return false; fromMin = h * 60 + 15; ampm = 'word'; })
      || take(/\s(?:um\s+)?viertel\s+vor\s+(\d{1,2}|ein|eins|zwei|drei|vier|fünf|sechs|sieben|acht|neun|zehn|elf|zwölf)(?:\s*uhr)?(?=[\s,.]|$)/i, (m) => { const h = toNum(m[1]); if (!(h >= 1 && h <= 24)) return false; fromMin = (h - 1) * 60 + 45; ampm = 'word'; })
      || take(/\s(?:um\s+)?(?:drei\s?viertel)\s+(\d{1,2}|ein|eins|zwei|drei|vier|fünf|sechs|sieben|acht|neun|zehn|elf|zwölf)(?:\s*uhr)?(?=[\s,.]|$)/i, (m) => { const h = toNum(m[1]); if (!(h >= 1 && h <= 24)) return false; fromMin = (h - 1) * 60 + 45; ampm = 'word'; })
      // "16 Uhr", "16:30", "um 9", "ab 18 Uhr", "9h", "16.30 Uhr", "8 Uhr 30"
      || take(new RegExp('\\s(?:um|ab|gegen)?\\s*(\\d{1,2})(?:[:.](\\d{2}))?\\s*(uhr|h)(?:\\s*(\\d{2}))?(?=[\\s,.]|$)', 'i'), (m) => {
        const h = +m[1]; const mi = +(m[2] || m[4] || 0); if (h > 24 || mi > 59) return false; fromMin = h * 60 + mi; ampm = 'uhr';
      })
      || take(new RegExp('\\s(?:um|ab|gegen)?\\s*(\\d{1,2})[:](\\d{2})(?=[\\s,.]|$)', 'i'), (m) => {
        const h = +m[1]; const mi = +m[2]; if (h > 24 || mi > 59) return false; fromMin = h * 60 + mi; ampm = 'colon';
      })
      || take(/\s(?:um|ab|gegen)\s+(\d{1,2})(?:\.(\d{2}))?(?=[\s,]|\.?\s|$)/i, (m) => {
        const h = +m[1]; const mi = +(m[2] || 0); if (h > 24 || mi > 59) return false; fromMin = h * 60 + mi; ampm = 'um';
      })
      || take(/\s(?:um|ab|gegen)\s+(ein|eins|zwei|drei|vier|fünf|sechs|sieben|acht|neun|zehn|elf|zwölf)(?:\s*uhr)?(?=[\s,.]|$)/i, (m) => { fromMin = toNum(m[1]) * 60; ampm = 'um'; });
    // Tageszeit-Wort nach der Uhrzeit ("8 Uhr abends") – zweiter Versuch
    if (!part) for (const [re, label, def] of PART) { if (take(re, () => { part = { label, def }; })) break; }
    if (fromMin != null) {
      let h = Math.floor(fromMin / 60); const mi = fromMin % 60;
      const h2 = ampmFix(h, part && part.label);
      if (h2 !== h) { h = h2; }
      else if (!part && h >= 1 && h <= 6 && ampm !== 'colon') h += 12; // "um 5" / "halb 4" = nachmittags (für Termine üblich)
      if (h === 24) h = 0;
      const shift = h * 60 + mi - fromMin;
      fromMin = h * 60 + mi;
      if (toMin != null) { toMin += shift; if (toMin <= fromMin && toMin + 720 > fromMin) toMin += 720; toMin = Math.min(toMin, 24 * 60 - 1); }
    } else if (part && !r.all_day) {
      fromMin = part.def; parts.push(part.label);
    }

    // ---------- Datum
    if (!day) {
      take(/\s(\d{4})-(\d{2})-(\d{2})(?=[\s,.]|$)/, (m) => { day = new Date(+m[1], +m[2] - 1, +m[3], 12); })
        || take(/\s(?:am\s+|den\s+)?(\d{1,2})\.(\d{1,2})\.(\d{2,4})?(?=[\s,]|$)/, (m) => {
          const d = +m[1]; const mo = +m[2]; if (d < 1 || d > 31 || mo < 1 || mo > 12) return false;
          let y = m[3] ? +m[3] : today.getFullYear(); if (y < 100) y += 2000;
          let x = new Date(y, mo - 1, d, 12); if (!m[3] && x < addDays(today, -1)) x = new Date(y + 1, mo - 1, d, 12);
          day = x;
        })
        || take(new RegExp('\\s(?:am\\s+|den\\s+)?(\\d{1,2})\\.?\\s+' + MONRE + '\\.?(?:\\s+(\\d{4}))?(?=[\\s,.]|$)', 'i'), (m) => {
          const d = +m[1]; const mo = MONTH[m[2].toLowerCase()]; if (!mo || d < 1 || d > 31) return false;
          const y = m[3] ? +m[3] : today.getFullYear(); let x = new Date(y, mo - 1, d, 12); if (!m[3] && x < addDays(today, -1)) x = new Date(y + 1, mo - 1, d, 12);
          day = x;
        })
        || take(new RegExp('\\s(?:(am|diesen|kommenden|nächsten|naechsten|übernächsten|uebernaechsten|nächste[rn]?|kommende[rn]?)\\s+)?' + WDRE + '\\.?(?:\\s+in\\s+(?:einer|1)\\s+woche|\\s+nächste\\s+woche)?(?:\\s+(\\d{1,2})(?=[\\s,]|$))?(?=[\\s,.]|$)', 'i'), (m) => {
          const raw = m[2]; const pre = (m[1] || '').toLowerCase();
          const after = s.slice(m.index + m[0].length);
          if (raw.length === 2 && !pre && !m[3] && !/^\.?\s*(?:,|und\b|$)/i.test(after) && !/^\./.test(after)) return false;
          // kurze Formen nur, wenn eindeutig (groß geschrieben oder mit "am"/Zeit)
          if (raw.length === 2) {
            if (!/^[A-ZÄÖÜ]/.test(raw) && !pre) return false;
            if (raw.toLowerCase() === 'so' && !pre && !/^So$/.test(raw)) return false;
          }
          if (/s$/i.test(raw) && raw.length > 3) return false; // "montags" ist Wiederholung (oben)
          const w = wdNum(raw); if (!w) return false;
          if (m[3] && fromMin == null) { let h = +m[3]; if (h > 23) return false; if (h >= 1 && h <= 6) h += 12; fromMin = h * 60; }
          let n = (w - wdOf(today) + 7) % 7;
          if (n === 0 && (pre.startsWith('nächst') || pre.startsWith('naechst') || pre.startsWith('kommend') || (fromMin != null && fromMin <= nowMin) || fromMin == null)) n = 7;
          if (pre.startsWith('über') || pre.startsWith('ueber') || /in\s+(einer|1)\s+woche|nächste\s+woche/i.test(m[0])) n += 7;
          day = addDays(today, n);
        })
        || take(new RegExp('\\s(?:in|nach)\\s+' + NUMRE + '\\s+(tag(?:e|en)?|woche(?:n)?|monat(?:e|en)?)(?=[\\s,.]|$)', 'i'), (m) => {
          const n = toNum(m[1]); const u = m[2].toLowerCase(); if (!(n > 0)) return false;
          if (u.startsWith('tag')) day = addDays(today, n);
          else if (u.startsWith('woche')) day = addDays(today, 7 * n);
          else { day = new Date(today.getFullYear(), today.getMonth() + n, today.getDate(), 12); }
        })
        || take(/\s(?:übernächste|uebernaechste)\s+woche/i, () => { day = addDays(today, 8 - wdOf(today) + 7); })
        || take(/\s(?:nächste|naechste|kommende)\s+woche/i, () => { day = addDays(today, 8 - wdOf(today)); })
        || take(/\s(?:am\s+|nächstes\s+|naechstes\s+|dieses\s+)?wochenende/i, () => { const n = (6 - wdOf(today) + 7) % 7; day = addDays(today, n); });
    }
    if (day && !parts.some((p) => ['heute', 'morgen', 'übermorgen'].includes(p))) parts.unshift(`${WD_NAME[wdOf(day)]}, ${day.getDate()}.${day.getMonth() + 1}.`);
    if (!day && dayExplicitWd) { const n = (dayExplicitWd - wdOf(today) + 7) % 7; day = addDays(today, n === 0 && fromMin != null && fromMin <= nowMin ? 7 : n); }
    if (!day && r.repeat_rule && !dayExplicitWd) day = today;

    // ---------- Kategorie
    const low = L();
    if (/fu(ß|ss)ball/.test(low) && /spiel|match|turnier|pokal/.test(low)) r.category = 'football_match';
    else if (/fu(ß|ss)ball|mannschaftstraining|vereinstraining/.test(low)) r.category = 'football_training';
    else if (/\b(spiel|punktspiel|testspiel|pokalspiel)\b/.test(low) && /\b(gegen|vs)\b/.test(low)) r.category = 'football_match';
    else if (/yoga|mobility|dehnen|stretching/.test(low)) r.category = 'yoga';
    else if (/training|gym|fitness|laufen|joggen|lauf\b|krafttraining|workout|schwimmen|radfahren|sport/.test(low)) r.category = 'sport';
    else if (/arbeit|schicht|job|minijob|nebenjob|praktikum/.test(low)) r.category = 'arbeit';

    // ---------- Titel aufräumen
    let t = s.replace(/[,;]+/g, ' ').replace(/(^|\s)[.:]+(?=\s|$)/g, ' ').replace(/\s+/g, ' ').trim();
    const filler = /^(?:am|um|ab|von|bis|für|fuer|zum|zur|mit|und|den|dem|die|der|in|im|nächsten|naechsten|kommenden|diesen|termin:?|neuer termin:?|bitte|eintragen:?|trag(?:e)?\s+ein:?)\s+/i;
    const fillerEnd = /\s+(?:am|um|ab|von|bis|für|fuer|zum|zur|mit|und|den|dem|in|im|nächsten|naechsten|kommenden|diesen|eintragen|ein|bitte)$/i;
    for (let i = 0; i < 6; i++) { const t2 = t.replace(filler, '').replace(fillerEnd, '').trim(); if (t2 === t) break; t = t2; }
    t = t.replace(/^[-–:.]+|[-–:]+$/g, '').trim();
    if (t) t = t.charAt(0).toUpperCase() + t.slice(1);
    r.title = t;

    // ---------- Zusammenbauen
    if (fromMin != null && !r.all_day) {
      r.from = hm(fromMin);
      const len = toMin != null ? Math.max(5, toMin - fromMin) : (dur || 60);
      r.duration = len;
      r.to = hm(Math.min(fromMin + len, 24 * 60 - 1));
      if (toMin != null) parts.push(`${r.from}–${r.to}`); else parts.push(`${r.from} Uhr`);
      if (!day) { day = fromMin > nowMin ? today : addDays(today, 1); parts.unshift(fromMin > nowMin ? 'heute' : 'morgen'); }
    } else if (day || r.repeat_rule) {
      r.all_day = true;
      if (!parts.includes('ganztägig')) parts.push('ganztägig');
      r.duration = null;
    }
    r.day = day ? iso(day) : null;

    if (!r.title) r.missing.push('Titel');
    if (!r.day) r.missing.push('Tag');
    r.confidence = r.title && r.day ? (fromMin != null || r.all_day && /ganztägig/.test(parts.join(' ')) ? 0.95 : 0.7) : (r.title ? 0.3 : 0.1);
    if (r.title.length > 80) r.confidence = Math.min(r.confidence, 0.5);
    return r;
  }

  /** Kurzbeschreibung für "Verstanden als: …" */
  function describe(r) {
    if (!r) return '';
    const d = r.day ? new Date(r.day + 'T12:00:00') : null;
    const dayTxt = d ? `${WD_NAME[wdOf(d)]}, ${d.getDate()}.${d.getMonth() + 1}.` : 'ohne Datum';
    const time = r.all_day ? 'ganztägig' : (r.from ? `${r.from}–${r.to}` : '');
    const rep = r.repeat_rule ? ({ daily: 'täglich', weekly: 'wöchentlich', biweekly: 'alle 2 Wochen', monthly: 'monatlich', yearly: 'jährlich' }[r.repeat_rule]
      || (r.repeat_rule.startsWith('wd:') ? 'jeden ' + r.repeat_rule.slice(3).split('').map((x) => WD_NAME[+x]).join(', ') : '')) : '';
    return [r.title || '(ohne Titel)', dayTxt, time, rep, r.location ? 'Ort: ' + r.location : '', r.reminder_min != null ? `Erinnerung ${r.reminder_min} min vorher` : ''].filter(Boolean).join(' · ');
  }

  const api = { parse, describe };
  if (typeof module !== 'undefined' && module.exports) module.exports = api;
  else root.D3NL = api;
})(typeof window !== 'undefined' ? window : globalThis);
