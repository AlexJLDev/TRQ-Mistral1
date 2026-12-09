/* TRQ – Workout Builder (séances structurées à la watts ou à la FC, façon TrainingPeaks) */
(() => {
'use strict';
const CFG = window.WO_CFG;
const $ = (s, r = document) => r.querySelector(s);
const $$ = (s, r = document) => [...r.querySelectorAll(s)];
const uid = () => Math.random().toString(36).slice(2, 9);
const pad = n => String(n).padStart(2, '0');
const r1 = v => Math.round(v * 10) / 10;
const esc = s => String(s).replace(/[&<>"']/g, c => ({'&': '&amp;', '<': '&lt;', '>': '&gt;', '"': '&quot;', "'": '&#39;'}[c]));

const KINDS = {warmup: 'Échauffement', work: 'Effort', rest: 'Récupération', cooldown: 'Retour au calme', steady: 'Endurance / palier'};
const ZONES = {
  power: [['Z1', 45, 55, '#94a3b8'], ['Z2', 56, 75, '#0ea5e9'], ['Z3', 76, 90, '#10b981'], ['Z4', 91, 105, '#f59e0b'], ['Z5', 106, 120, '#f97316'], ['Z6', 121, 150, '#f43f5e'], ['Z7', 151, 175, '#a855f7']],
  hr:    [['Z1', 60, 81, '#94a3b8'], ['Z2', 82, 89, '#0ea5e9'], ['Z3', 90, 93, '#10b981'], ['Z4', 94, 99, '#f59e0b'], ['Z5', 100, 106, '#ef4444']],
};
const zoneIdx = (p, mode) => mode === 'hr'
  ? (p < 81 ? 0 : p < 90 ? 1 : p < 94 ? 2 : p < 100 ? 3 : 4)
  : (p > 150 ? 6 : p > 120 ? 5 : p > 105 ? 4 : p > 90 ? 3 : p > 75 ? 2 : p > 55 ? 1 : 0);
const zoneColor = (p, mode) => ZONES[mode][zoneIdx(p, mode)][3];

const DEF = {
  power: {warmup: {dur: 600, lo: 50, hi: 75, ramp: true}, work: {dur: 300, lo: 100, hi: 100, ramp: false}, rest: {dur: 180, lo: 55, hi: 55, ramp: false}, cooldown: {dur: 600, lo: 65, hi: 45, ramp: true}, steady: {dur: 1800, lo: 65, hi: 75, ramp: false}},
  hr:    {warmup: {dur: 600, lo: 65, hi: 82, ramp: true}, work: {dur: 300, lo: 95, hi: 99, ramp: false}, rest: {dur: 180, lo: 70, hi: 75, ramp: false}, cooldown: {dur: 600, lo: 82, hi: 65, ramp: true}, steady: {dur: 1800, lo: 82, hi: 89, ramp: false}},
};
const S = (kind, dur, lo, hi, ramp = false) => ({kind, dur, lo, hi: hi ?? lo, ramp});
const TEMPLATES = {
  power: {
    'Endurance Z2 · 90 min': [S('warmup', 600, 50, 65, true), S('steady', 4200, 65, 75), S('cooldown', 600, 60, 45, true)],
    'Sweet Spot · 3×15 min': [S('warmup', 900, 50, 75, true), {reps: 3, steps: [S('work', 900, 88, 93), S('rest', 300, 55)]}, S('cooldown', 600, 60, 45, true)],
    'Seuil · 2×20 min': [S('warmup', 900, 50, 75, true), {reps: 2, steps: [S('work', 1200, 95, 100), S('rest', 480, 55)]}, S('cooldown', 600, 60, 45, true)],
    'VO2max · 5×5 min': [S('warmup', 900, 50, 75, true), {reps: 5, steps: [S('work', 300, 115, 120), S('rest', 300, 50)]}, S('cooldown', 600, 60, 45, true)],
    'Over-Under · 3×12 min': [S('warmup', 900, 50, 75, true), {reps: 3, steps: [S('work', 180, 95), S('work', 180, 105), S('work', 180, 95), S('work', 180, 105), S('rest', 300, 55)]}, S('cooldown', 600, 60, 45, true)],
    'Sprints · 8×30 s': [S('warmup', 900, 50, 75, true), {reps: 8, steps: [S('work', 30, 150), S('rest', 150, 50)]}, S('cooldown', 600, 60, 45, true)],
    'Pyramide': [S('warmup', 900, 50, 75, true), S('work', 60, 120), S('rest', 60, 50), S('work', 120, 115), S('rest', 120, 50), S('work', 180, 110), S('rest', 180, 50), S('work', 120, 115), S('rest', 120, 50), S('work', 60, 120), S('cooldown', 600, 60, 45, true)],
  },
  hr: {
    'Endurance FC · 60 min': [S('warmup', 600, 65, 82, true), S('steady', 2400, 82, 89), S('cooldown', 600, 82, 65, true)],
    'Tempo FC · 3×10 min': [S('warmup', 900, 65, 82, true), {reps: 3, steps: [S('work', 600, 90, 93), S('rest', 300, 70, 75)]}, S('cooldown', 600, 82, 65, true)],
    'Seuil FC · 4×8 min': [S('warmup', 900, 65, 82, true), {reps: 4, steps: [S('work', 480, 95, 99), S('rest', 240, 70, 75)]}, S('cooldown', 600, 82, 65, true)],
  },
};

/* ---------------- état ---------------- */
let W;
let selId = null;
const thr = () => (W.mode === 'power' ? CFG.ftp : CFG.lthr);
const unitLabel = () => (W.mode === 'power' ? (W.unit === 'abs' ? 'W' : '% FTP') : (W.unit === 'abs' ? 'bpm' : '% LTHR'));
const toDisp = p => (W.unit === 'abs' ? Math.round(p * thr() / 100) : r1(p));
const fromDisp = v => (W.unit === 'abs' ? v * 100 / thr() : v);

const mk = kind => ({_id: uid(), kind, ...DEF[W.mode][kind]});
const mkRepeat = () => ({_id: uid(), reps: 5, steps: [mk('work'), mk('rest')]});
function hydrate(list) {
  return (list || []).map(s => s.steps ? {_id: uid(), reps: s.reps || 2, steps: hydrate(s.steps)} : {_id: uid(), kind: s.kind || 'work', dur: s.dur || 60, lo: s.lo ?? 100, hi: s.hi ?? s.lo ?? 100, ramp: !!s.ramp, cad: s.cad});
}
function blank() {
  W = {id: null, name: 'Nouvelle séance', sport: 'ride', mode: 'power', unit: 'pct', notes: '', steps: []};
  W.steps = [mk('warmup'), mkRepeat(), mk('cooldown')];
}
function loadFrom(o) {
  W = {id: o.id || null, name: o.name || 'Séance', sport: o.sport || 'ride', mode: o.mode === 'hr' ? 'hr' : 'power', unit: o.unit === 'abs' ? 'abs' : 'pct', notes: o.notes || '', steps: hydrate(o.structure)};
}

/* ---------------- durées ---------------- */
const fmtDur = s => { s = Math.round(s); const h = Math.floor(s / 3600), m = Math.floor(s % 3600 / 60), x = s % 60; return h ? `${h}:${pad(m)}:${pad(x)}` : `${m}:${pad(x)}`; };
function parseDur(t) {
  t = String(t).trim().toLowerCase(); let m;
  if (!t) return null;
  if ((m = t.match(/^(\d+):(\d{1,2}):(\d{1,2})$/))) return +m[1] * 3600 + +m[2] * 60 + +m[3];
  if ((m = t.match(/^(\d+):(\d{1,2})$/))) return +m[1] * 60 + +m[2];
  if ((m = t.match(/^(\d+)h(?:(\d+)m?)?$/))) return +m[1] * 3600 + (+m[2] || 0) * 60;
  if ((m = t.match(/^(\d+)m(?:(\d+)s?)?$/))) return +m[1] * 60 + (+m[2] || 0);
  if ((m = t.match(/^(\d+)s$/))) return +m[1];
  if (/^\d+(\.\d+)?$/.test(t)) return Math.round(parseFloat(t) * 60);
  return null;
}
const icuDur = s => s < 60 ? `${s}s` : (s % 3600 === 0 ? `${s / 3600}h` : (s % 60 ? `${Math.floor(s / 60)}m${pad(s % 60)}` : `${s / 60}m`));

/* ---------------- calculs ---------------- */
function expand() {
  const segs = [];
  const add = (s, label) => segs.push({id: s._id, kind: s.kind, dur: s.dur, ramp: !!s.ramp, lo: s.lo, hi: s.hi, cad: s.cad,
    a: s.ramp ? s.lo : (s.lo + s.hi) / 2, b: s.ramp ? s.hi : (s.lo + s.hi) / 2, label});
  W.steps.forEach(st => {
    if (st.steps) for (let r = 0; r < st.reps; r++) st.steps.forEach((c, i) => add(c, r === 0 && i === 0 ? `${st.reps}×` : null));
    else add(st);
  });
  return segs;
}
function metrics(segs) {
  const pct = []; segs.forEach(s => { for (let t = 0; t < s.dur; t++) pct.push(s.a + (s.b - s.a) * (t + 0.5) / s.dur); });
  const n = pct.length; if (!n) return null;
  const zt = new Array(ZONES[W.mode].length).fill(0); pct.forEach(p => zt[zoneIdx(p, W.mode)]++);
  const m = {dur: n, zones: zt};
  if (W.mode === 'power') {
    const w = pct.map(p => p * CFG.ftp / 100); let win = 0, s4 = 0, c = 0, sum = 0;
    w.forEach((x, i) => { sum += x; win += x; if (i >= 30) win -= w[i - 30]; if (i >= 29) { s4 += (win / 30) ** 4; c++; } });
    m.avg = sum / n; m.np = n < 30 ? m.avg : (s4 / c) ** 0.25; m.if = m.np / CFG.ftp; m.tss = n / 3600 * m.if * m.if * 100; m.kj = sum / 1000;
  } else {
    const rest = CFG.rest, L = CFG.lthr; let sq = 0, sum = 0, mx = 0;
    pct.forEach(p => { const b = p * L / 100, f = Math.max(0, (b - rest) / (L - rest)); sq += f * f; sum += b; mx = Math.max(mx, b); });
    m.avg = sum / n; m.max = mx; m.if = Math.sqrt(sq / n); m.tss = sq / 3600 * 100;
  }
  return m;
}

/* ---------------- textes d'export ---------------- */
function tgtText(s) {
  const lo = Math.min(s.lo, s.hi), hi = Math.max(s.lo, s.hi), a = s.ramp ? s.lo : lo, b = s.ramp ? s.hi : hi;
  const f = v => (W.mode === 'power' && W.unit === 'abs') ? Math.round(v * CFG.ftp / 100) : r1(v);
  const body = (a === b || (!s.ramp && lo === hi)) ? `${f(a)}` : `${f(a)}-${f(b)}`;
  const suf = W.mode === 'power' ? (W.unit === 'abs' ? 'w' : '%') : '% LTHR';
  return `${s.ramp ? 'ramp ' : ''}${body}${suf}${s.cad ? ` ${s.cad}rpm` : ''}`;
}
const stepLine = s => `- ${icuDur(s.dur)} ${tgtText(s)}`;
function toText() {
  const out = [];
  if (W.notes.trim()) out.push(W.notes.trim(), '');
  W.steps.forEach(st => {
    if (st.steps) { out.push('', `Main Set ${st.reps}x`); st.steps.forEach(c => out.push(stepLine(c))); out.push(''); }
    else out.push(stepLine(st));
  });
  return out.join('\n').replace(/\n{3,}/g, '\n\n').trim() + '\n';
}
const xml = s => esc(s);
function toZwo() {
  const segs = expand(), c = s => s.cad ? ` Cadence="${s.cad}"` : '';
  const body = segs.map(s => s.ramp
    ? `    <${s.kind === 'warmup' ? 'Warmup' : s.kind === 'cooldown' ? 'Cooldown' : 'Ramp'} Duration="${s.dur}" PowerLow="${r1(s.a) / 100}" PowerHigh="${r1(s.b) / 100}"${c(s)}/>`
    : `    <SteadyState Duration="${s.dur}" Power="${Math.round(s.a * 10) / 1000}"${c(s)}/>`).join('\n');
  return `<?xml version="1.0" encoding="UTF-8"?>\n<workout_file>\n  <author>TRQ</author>\n  <name>${xml(W.name)}</name>\n  <description>${xml(W.notes)}</description>\n  <sportType>bike</sportType>\n  <tags/>\n  <workout>\n${body}\n  </workout>\n</workout_file>\n`;
}
function courseData(valFn) {
  let t = 0; const rows = [];
  expand().forEach(s => { rows.push(`${(t / 60).toFixed(2)}\t${valFn(s.a)}`); t += s.dur; rows.push(`${(t / 60).toFixed(2)}\t${valFn(s.b)}`); });
  return rows.join('\n');
}
const toMrc = () => `[COURSE HEADER]\nVERSION = 2\nUNITS = ENGLISH\nDESCRIPTION = ${W.name}\nFILE NAME = ${W.name}.mrc\nMINUTES PERCENT\n[END COURSE HEADER]\n[COURSE DATA]\n${courseData(p => r1(p))}\n[END COURSE DATA]\n`;
const toErg = () => `[COURSE HEADER]\nVERSION = 2\nUNITS = ENGLISH\nDESCRIPTION = ${W.name}\nFILE NAME = ${W.name}.erg\nFTP = ${CFG.ftp}\nMINUTES WATTS\n[END COURSE HEADER]\n[COURSE DATA]\n${courseData(p => Math.round(p * CFG.ftp / 100))}\n[END COURSE DATA]\n`;
function download(name, text, mime = 'text/plain') {
  const a = document.createElement('a'); a.href = URL.createObjectURL(new Blob([text], {type: mime + ';charset=utf-8'}));
  a.download = name; document.body.appendChild(a); a.click(); a.remove(); setTimeout(() => URL.revokeObjectURL(a.href), 2000);
}
const fileBase = () => (W.name || 'seance').normalize('NFD').replace(/[\u0300-\u036f]/g, '').replace(/[^a-z0-9]+/gi, '_').replace(/^_|_$/g, '') || 'seance';

/* ---------------- édition (DOM) ---------------- */
function find(id, list = W.steps, parent = null) {
  for (let i = 0; i < list.length; i++) {
    if (list[i]._id === id) return {st: list[i], list, idx: i, parent};
    if (list[i].steps) { const r = find(id, list[i].steps, list[i]); if (r) return r; }
  }
  return null;
}
function stepRow(s, inBlock) {
  const lab = W.mode === 'power' ? 'Puissance' : 'FC';
  const zs = ZONES[W.mode].map((z, i) => `<button type="button" class="rounded px-1.5 py-0.5 text-[10px] font-semibold text-white" style="background:${z[3]}" data-act="zone" data-z="${i}" title="${lab} ${z[0]} : ${z[1]}–${z[2]} %">${z[0]}</button>`).join('');
  return `<div class="wo-step rounded-lg border bg-card p-3 space-y-2 ${inBlock ? 'ml-4' : ''}" data-id="${s._id}" tabindex="-1">
    <div class="flex items-center gap-2">
      <span class="wo-dot size-2.5 shrink-0 rounded-full" style="background:${zoneColor((s.lo + s.hi) / 2, W.mode)}"></span>
      <select class="select h-8 min-w-0 flex-1 text-sm" data-f="kind" aria-label="Type d'étape">${Object.entries(KINDS).map(([k, v]) => `<option value="${k}" ${k === s.kind ? 'selected' : ''}>${v}</option>`).join('')}</select>
      <input class="input h-8 w-20 shrink-0 text-sm tabular-nums" data-f="dur" value="${fmtDur(s.dur)}" title="Durée : mm:ss, h:mm:ss, 10m, 90s…" aria-label="Durée">
      <span class="inline-flex shrink-0 gap-0.5">
        <button type="button" class="btn" data-variant="ghost" data-size="icon-sm" data-act="up" title="Monter">↑</button>
        <button type="button" class="btn" data-variant="ghost" data-size="icon-sm" data-act="down" title="Descendre">↓</button>
        <button type="button" class="btn" data-variant="ghost" data-size="icon-sm" data-act="dup" title="Dupliquer">⧉</button>
        <button type="button" class="btn" data-variant="ghost" data-size="icon-sm" data-act="del" title="Supprimer">✕</button>
      </span>
    </div>
    <div class="flex flex-wrap items-center gap-x-3 gap-y-2">
      <span class="inline-flex items-center gap-1">
        <input class="input h-8 w-[4.5rem] text-sm tabular-nums" type="number" step="any" data-f="lo" value="${toDisp(s.lo)}" aria-label="${s.ramp ? 'Début' : 'Minimum'}">
        <span class="text-muted-foreground">→</span>
        <input class="input h-8 w-[4.5rem] text-sm tabular-nums" type="number" step="any" data-f="hi" value="${toDisp(s.hi)}" aria-label="${s.ramp ? 'Fin' : 'Maximum'}">
        <span class="text-xs text-muted-foreground">${unitLabel()}</span>
      </span>
      <label class="inline-flex items-center gap-1 text-xs"><input type="checkbox" data-f="ramp" ${s.ramp ? 'checked' : ''}> Rampe</label>
    </div>
    <div class="flex flex-wrap items-center gap-1"><span class="mr-1 text-[10px] uppercase tracking-wide text-muted-foreground">Zone</span>${zs}${W.mode === 'power' ? `<span class="flex-1"></span><input class="input h-7 w-16 text-xs" type="number" min="30" max="200" data-f="cad" placeholder="rpm" value="${s.cad || ''}" title="Cadence cible (optionnelle)" aria-label="Cadence">` : ''}</div>
  </div>`;
}
function renderSteps() {
  const box = $('#woSteps');
  box.innerHTML = W.steps.map(st => st.steps
    ? `<div class="wo-step rounded-lg border-2 border-dashed bg-muted/30 p-3 space-y-2" data-id="${st._id}" tabindex="-1">
         <div class="flex flex-wrap items-center gap-2">
           <span class="text-sm font-semibold">🔁 Répéter</span>
           <input class="input h-8 w-16 text-sm tabular-nums" type="number" min="1" max="99" data-f="reps" value="${st.reps}" aria-label="Nombre de répétitions"><span class="text-sm">fois</span>
           <span class="flex-1"></span>
           <span class="inline-flex gap-0.5">
             <button type="button" class="btn" data-variant="ghost" data-size="icon-sm" data-act="up" title="Monter">↑</button>
             <button type="button" class="btn" data-variant="ghost" data-size="icon-sm" data-act="down" title="Descendre">↓</button>
             <button type="button" class="btn" data-variant="ghost" data-size="icon-sm" data-act="dup" title="Dupliquer le bloc">⧉</button>
             <button type="button" class="btn" data-variant="ghost" data-size="icon-sm" data-act="del" title="Supprimer le bloc">✕</button>
           </span>
         </div>
         ${st.steps.map(c => stepRow(c, true)).join('')}
         <button type="button" class="btn ml-4" data-size="sm" data-variant="outline" data-act="addin">＋ Étape dans le bloc</button>
       </div>`
    : stepRow(st, false)).join('') || '<p class="rounded-lg border border-dashed p-6 text-center text-sm text-muted-foreground">Aucune étape. Ajoutez-en avec les boutons ci-dessous, ou choisissez un modèle.</p>';
}

/* ---------------- aperçu ---------------- */
function drawChart(segs, m) {
  const box = $('#woChart'), tip = $('#woTip');
  if (!box) return;
  const total = segs.reduce((s, x) => s + x.dur, 0);
  if (!total) { box.innerHTML = '<p class="py-16 text-center text-sm text-muted-foreground">Ajoutez des étapes pour voir le profil.</p>'; return; }
  const Wd = 900, H = 300, mg = {l: 52, r: 30, t: 20, b: 30}, iw = Wd - mg.l - mg.r, ih = H - mg.t - mg.b, sx = iw / total;
  const peak = Math.max(110, ...segs.map(s => Math.max(s.a, s.b, s.hi, s.lo))) * 1.1;
  const y = p => mg.t + ih - p / peak * ih;
  let s = `<svg viewBox="0 0 ${Wd} ${H}" style="display:block;width:100%;height:auto" role="img" aria-label="Profil de la séance">`;
  const maxD = toDisp(peak), stepD = [10, 20, 25, 50, 100, 150, 200].find(v => maxD / v <= 5) || 200;
  for (let v = 0; v <= maxD; v += stepD) {
    const p = fromDisp(v);
    s += `<line x1="${mg.l}" x2="${Wd - mg.r}" y1="${y(p)}" y2="${y(p)}" stroke="var(--border)"/><text x="${mg.l - 8}" y="${y(p) + 4}" text-anchor="end" font-size="11" style="fill:var(--muted-foreground)">${v}</text>`;
  }
  s += `<text x="${mg.l - 8}" y="${mg.t - 8}" text-anchor="end" font-size="10" style="fill:var(--muted-foreground)">${unitLabel()}</text>`;
  const stepT = [60, 120, 300, 600, 900, 1800, 3600, 7200].find(t => total / t <= 10) || 7200;
  for (let t = 0; t <= total; t += stepT) s += `<text x="${mg.l + t * sx}" y="${H - 8}" text-anchor="middle" font-size="11" style="fill:var(--muted-foreground)">${fmtDur(t)}</text>`;
  s += `<line x1="${mg.l}" x2="${Wd - mg.r}" y1="${y(100)}" y2="${y(100)}" stroke="#ef4444" stroke-dasharray="5 4" opacity=".7"/><text x="${Wd - mg.r}" y="${y(100) - 4}" text-anchor="end" font-size="10" fill="#ef4444">${W.mode === 'power' ? 'FTP' : 'LTHR'}</text>`;
  let t0 = 0;
  segs.forEach((g, i) => {
    const x0 = mg.l + t0 * sx, x1 = x0 + g.dur * sx, col = zoneColor((g.a + g.b) / 2, W.mode), sel = g.id === selId;
    const stroke = sel ? ' stroke="var(--foreground)" stroke-width="2"' : '';
    if (g.ramp) s += `<polygon data-i="${i}" points="${x0},${y(0)} ${x0},${y(g.a)} ${x1},${y(g.b)} ${x1},${y(0)}" fill="${col}" opacity=".92"${stroke}/>`;
    else {
      const hi = Math.max(g.lo, g.hi), lo = Math.min(g.lo, g.hi);
      s += `<g data-i="${i}">` + (hi > lo ? `<rect x="${x0}" y="${y(hi)}" width="${Math.max(0.5, x1 - x0)}" height="${y(lo) - y(hi)}" fill="${col}" opacity=".45"/>` : '')
        + `<rect x="${x0}" y="${y(lo)}" width="${Math.max(0.5, x1 - x0)}" height="${y(0) - y(lo)}" fill="${col}" opacity=".92"${stroke}/></g>`;
    }
    if (g.label) s += `<text x="${x0 + 2}" y="${mg.t - 6}" font-size="11" font-weight="700" style="fill:var(--foreground)">${g.label}</text>`;
    t0 += g.dur;
  });
  box.innerHTML = s + '</svg>';
  $$('[data-i]', box).forEach(el => {
    const g = segs[+el.dataset.i];
    if (!g) return;
    el.style.cursor = 'pointer';
    el.onmousemove = e => {
      if (!tip) return;
      const r = box.getBoundingClientRect(), disp = v => W.mode === 'power' ? `${r1(v)} % (${Math.round(v * CFG.ftp / 100)} W)` : `${r1(v)} % (${Math.round(v * CFG.lthr / 100)} bpm)`;
      tip.innerHTML = `<b>${KINDS[g.kind]}</b> · ${fmtDur(g.dur)}<br>${g.ramp ? `${disp(g.a)} → ${disp(g.b)}` : (g.lo === g.hi ? disp(g.lo) : `${disp(Math.min(g.lo, g.hi))} – ${disp(Math.max(g.lo, g.hi))}`)}`;
      tip.style.display = 'block';
      tip.style.left = Math.min(e.clientX - r.left + 14, r.width - tip.offsetWidth - 4) + 'px';
      tip.style.top = Math.max(0, e.clientY - r.top - tip.offsetHeight - 12) + 'px';
    };
    el.onmouseleave = () => { if (tip) tip.style.display = 'none'; };
    el.onclick = () => focusStep(g.id);
  });
}
function drawSummary(m) {
  const tiles = $('#woTiles'), zb = $('#woZones');
  if (!m) { tiles.innerHTML = ''; zb.innerHTML = ''; return; }
  const t = (l, v, sub = '') => `<div class="rounded-lg border p-3"><p class="text-[10px] uppercase tracking-wide text-muted-foreground">${l}</p><p class="text-xl font-semibold tabular-nums">${v}</p>${sub ? `<p class="text-[11px] text-muted-foreground">${sub}</p>` : ''}</div>`;
  tiles.innerHTML = t('Durée', fmtDur(m.dur)) + t(W.mode === 'power' ? 'TSS' : 'TSS (FC)', Math.round(m.tss)) + t('IF', m.if.toFixed(2))
    + (W.mode === 'power' ? t('NP', Math.round(m.np) + ' W', `Moy. ${Math.round(m.avg)} W · ${Math.round(m.kj)} kJ`) : t('FC moy.', Math.round(m.avg) + ' bpm', `Max ${Math.round(m.max)} bpm`));
  const zs = ZONES[W.mode];
  zb.innerHTML = `<div class="flex h-3 overflow-hidden rounded-full bg-muted">${m.zones.map((n, i) => n ? `<span title="${zs[i][0]} · ${fmtDur(n)}" style="width:${n / m.dur * 100}%;background:${zs[i][3]}"></span>` : '').join('')}</div>`
    + `<div class="mt-2 flex flex-wrap gap-x-3 gap-y-1 text-[11px] text-muted-foreground">${m.zones.map((n, i) => n ? `<span><span class="inline-block size-2 rounded-full align-middle" style="background:${zs[i][3]}"></span> ${zs[i][0]} ${fmtDur(n)}</span>` : '').join('')}</div>`;
}
let saveTimer;
function refresh() {
  const segs = expand(), m = metrics(segs);
  drawChart(segs, m); drawSummary(m);
  $('#woWarn').textContent = (W.mode === 'power' && !CFG.hasFtp) ? '⚠️ FTP non renseigné : 250 W utilisé par défaut (Paramètres).' : (W.mode === 'hr' && !CFG.hasLthr ? '⚠️ Seuil FC non renseigné : 170 bpm utilisé par défaut (Paramètres).' : '');
  W._m = m; W._segs = segs;
  clearTimeout(saveTimer);
  saveTimer = setTimeout(() => { if (!W.id) try { localStorage.setItem('cyclolab_wo_draft', JSON.stringify(strip())); } catch (e) {} }, 400);
}
function strip() { return {id: W.id, name: W.name, sport: W.sport, mode: W.mode, unit: W.unit, notes: W.notes, structure: JSON.parse(JSON.stringify(W.steps, (k, v) => k === '_id' ? undefined : v))}; }
function focusStep(id) {
  selId = id; const row = $(`.wo-step[data-id="${id}"]`);
  if (row) { row.scrollIntoView({block: 'center', behavior: 'smooth'}); row.classList.remove('wo-flash'); void row.offsetWidth; row.classList.add('wo-flash'); }
  refresh();
}

/* ---------------- sync formulaire ↔ état ---------------- */
function syncControls() {
  $('#woName').value = W.name; $('#woSport').value = W.sport; $('#woNotes').value = W.notes;
  $$('[data-mode]').forEach(b => b.dataset.variant = b.dataset.mode === W.mode ? '' : 'outline');
  $$('[data-unit]').forEach(b => { b.dataset.variant = b.dataset.unit === W.unit ? '' : 'outline'; b.textContent = b.dataset.unit === 'pct' ? (W.mode === 'power' ? '% FTP' : '% LTHR') : (W.mode === 'power' ? 'Watts' : 'bpm'); });
  $$('[data-mode],[data-unit]').forEach(b => { if (!b.dataset.variant) b.removeAttribute('data-variant'); });
  const tpl = $('#woTemplates'); tpl.innerHTML = '<option value="">Modèles…</option>' + Object.keys(TEMPLATES[W.mode]).map(k => `<option>${esc(k)}</option>`).join('');
  const hr = W.mode === 'hr'; ['woDlZwo', 'woDlMrc', 'woDlErg'].forEach(id => { const b = $('#' + id); b.disabled = hr; b.title = hr ? 'Formats puissance uniquement' : ''; });
  $('#woModeHint').textContent = hr ? 'Cibles en % du seuil FC (LTHR). Export texte intervals.icu uniquement.' : 'Cibles en % FTP ou en watts. Exports texte intervals.icu, .zwo, .mrc, .erg.';
}
function fullRender() { syncControls(); renderSteps(); refresh(); }

function bind() {
  $('#woName').oninput = e => { W.name = e.target.value; refresh(); };
  $('#woSport').onchange = e => { W.sport = e.target.value; refresh(); };
  $('#woNotes').oninput = e => { W.notes = e.target.value; refresh(); };
  $$('[data-mode]').forEach(b => b.onclick = () => {
    if (b.dataset.mode === W.mode) return;
    if (W.steps.length && !confirm('Les cibles actuelles (en %) seront conservées telles quelles : vérifiez-les après le changement. Continuer ?')) return;
    W.mode = b.dataset.mode; W.unit = 'pct'; fullRender();
  });
  $$('[data-unit]').forEach(b => b.onclick = () => { W.unit = b.dataset.unit; fullRender(); });
  $('#woTemplates').onchange = e => {
    const t = TEMPLATES[W.mode][e.target.value]; if (!t) return;
    if (W.steps.length > 3 && !confirm('Remplacer les étapes actuelles par ce modèle ?')) { e.target.value = ''; return; }
    W.steps = hydrate(t); W.name = e.target.value.replace(/ ·.*/, '') + (e.target.value.includes('·') ? ' ' + e.target.value.split('· ')[1] : ''); fullRender();
  };
  $$('[data-add]').forEach(b => b.onclick = () => { W.steps.push(b.dataset.add === 'repeat' ? mkRepeat() : mk(b.dataset.add)); renderSteps(); refresh(); });

  const box = $('#woSteps');
  const rowOf = el => el.closest('.wo-step');
  box.addEventListener('input', e => {
    const el = e.target, f = el.dataset.f, row = rowOf(el); if (!f || !row) return;
    const r = find(row.dataset.id); if (!r) return; const s = r.st;
    if (f === 'dur') { const v = parseDur(el.value); if (v) s.dur = v; el.toggleAttribute('aria-invalid', !v); }
    else if (f === 'lo' || f === 'hi') { const v = parseFloat(el.value); if (isFinite(v) && v >= 0) { s[f] = fromDisp(v); const d = $('.wo-dot', row); if (d) d.style.background = zoneColor((s.lo + s.hi) / 2, W.mode); } }
    else if (f === 'cad') s.cad = parseInt(el.value) || undefined;
    else if (f === 'reps') s.reps = Math.max(1, Math.min(99, parseInt(el.value) || 1));
    selId = s._id; refresh();
  });
  box.addEventListener('change', e => {
    const el = e.target, f = el.dataset.f, row = rowOf(el); if (!f || !row) return;
    const r = find(row.dataset.id); if (!r) return; const s = r.st;
    if (f === 'dur') el.value = fmtDur(s.dur);
    if (f === 'kind') { s.kind = el.value; refresh(); }
    if (f === 'ramp') { s.ramp = el.checked; renderSteps(); refresh(); }
  });
  box.addEventListener('focusin', e => { const row = rowOf(e.target); if (row && selId !== row.dataset.id) { selId = row.dataset.id; refresh(); } });
  box.addEventListener('click', e => {
    const btn = e.target.closest('[data-act]'); if (!btn) return;
    const row = rowOf(btn), r = find(row.dataset.id); if (!r) return; const {list, idx} = r, act = btn.dataset.act;
    if (act === 'up' && idx > 0) [list[idx - 1], list[idx]] = [list[idx], list[idx - 1]];
    else if (act === 'down' && idx < list.length - 1) [list[idx + 1], list[idx]] = [list[idx], list[idx + 1]];
    else if (act === 'dup') list.splice(idx + 1, 0, hydrate([JSON.parse(JSON.stringify(r.st))])[0]);
    else if (act === 'del') list.splice(idx, 1);
    else if (act === 'addin') r.st.steps.push(mk('work'));
    else if (act === 'zone') { const z = ZONES[W.mode][+btn.dataset.z]; r.st.lo = z[1]; r.st.hi = z[2]; r.st.ramp = false; }
    renderSteps(); refresh();
  });

  /* export / enregistrement / planification */
  $('#woExportBtn').onclick = () => { $('#woText').value = toText(); $('#woExportDlg').showModal(); };
  $('#woCopy').onclick = async () => { try { await navigator.clipboard.writeText($('#woText').value); } catch (e) { $('#woText').select(); document.execCommand('copy'); } $('#woCopy').textContent = 'Copié ✓'; setTimeout(() => $('#woCopy').textContent = 'Copier le texte', 1500); };
  $('#woDlTxt').onclick = () => download(fileBase() + '.txt', toText());
  $('#woDlZwo').onclick = () => download(fileBase() + '.zwo', toZwo(), 'application/xml');
  $('#woDlMrc').onclick = () => download(fileBase() + '.mrc', toMrc());
  $('#woDlErg').onclick = () => download(fileBase() + '.erg', toErg());
  $('#woNew').onclick = () => { if (W.steps.length && !confirm('Abandonner la séance en cours ?')) return; try { localStorage.removeItem('cyclolab_wo_draft'); } catch (e) {} if (W.id) { location.href = '?p=workouts'; return; } blank(); fullRender(); };

  const toast = (msg, bad) => { const t = $('#woToast'); t.textContent = msg; t.className = 'fixed bottom-4 right-4 z-[60] max-w-sm rounded-lg border px-4 py-3 text-sm shadow-lg ' + (bad ? 'bg-destructive text-white' : 'bg-card'); t.style.display = 'block'; clearTimeout(t._t); t._t = setTimeout(() => t.style.display = 'none', 4500); };
  const payload = extra => ({id: W.id, name: W.name.trim() || 'Séance', sport: W.sport, mode: W.mode, unit: W.unit, notes: W.notes, structure: strip().structure,
    profile: W._segs.map(s => [s.dur, r1(s.lo), r1(s.hi), s.ramp ? 1 : 0]), duration: W._m ? W._m.dur : 0, tss: W._m ? r1(W._m.tss) : 0, if: W._m ? +W._m.if.toFixed(3) : null, text: toText(), ...extra});
  const guard = () => { if (!W._m) { toast('Ajoutez au moins une étape.', true); return false; } return true; };
  $('#woSave').onclick = async () => {
    if (!guard()) return;
    try { const j = await call('workout_save', {data: JSON.stringify(payload())}); try { localStorage.removeItem('cyclolab_wo_draft'); } catch (e) {} location.href = `?p=workouts&id=${j.id}&saved=1`; }
    catch (e) { toast(e.message, true); }
  };
  $('#woPlanBtn').onclick = () => { if (!guard()) return; $('#woPlanMsg').textContent = ''; $('#woPlanDlg').showModal(); };
  $('#woPlanGo').onclick = async () => {
    const date = $('#woPlanDate').value, push = $('#woPush').checked; if (!date) return;
    $('#woPlanGo').disabled = true; $('#woPlanMsg').textContent = '';
    try {
      const j = await call('workout_plan', {data: JSON.stringify(payload({date, push, workout_id: W.id}))});
      $('#woPlanDlg').close();
      toast(j.icu ? (j.icu.ok ? 'Planifiée au calendrier et envoyée à intervals.icu ✓' : 'Planifiée au calendrier. Envoi intervals.icu impossible : ' + j.icu.error) : 'Séance planifiée au calendrier ✓', j.icu && !j.icu.ok);
    } catch (e) { $('#woPlanMsg').textContent = e.message; }
    $('#woPlanGo').disabled = false;
  };
  window.deleteWorkout = async id => { if (!confirm('Supprimer cette séance de la bibliothèque ?')) return; try { await call('workout_delete', {id}); location.href = '?p=workouts'; } catch (e) { alert(e.message); } };
}

/* ---------------- démarrage ---------------- */
function init() {
  if (CFG.workout) loadFrom(CFG.workout);
  else {
    let d = null; try { d = JSON.parse(localStorage.getItem('cyclolab_wo_draft') || 'null'); } catch (e) {}
    if (d && d.structure && d.structure.length) loadFrom(d); else blank();
  }
  $('#woPlanDate').value = CFG.planDate || CFG.today;
  bind(); fullRender();
  if (location.hash === '#plan') $('#woPlanBtn').click();
  window.addEventListener('resize', () => refresh());
}
let started = false;
const start = () => { if (!started) { started = true; init(); } };
if (document.readyState === 'loading') document.addEventListener('DOMContentLoaded', start); else start();
})();
