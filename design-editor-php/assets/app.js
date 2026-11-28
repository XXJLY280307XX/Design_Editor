// Design Editor front end: plain ES module, no build step.
const $ = (id) => document.getElementById(id);
const el = (tag, attrs = {}, ...kids) => {
  const n = document.createElement(tag);
  for (const [k, v] of Object.entries(attrs)) {
    if (k === 'class') n.className = v;
    else if (k.startsWith('on')) n.addEventListener(k.slice(2), v);
    else if (v === true) n.setAttribute(k, '');
    else if (v !== false && v != null) n.setAttribute(k, v);
  }
  for (const c of kids.flat()) if (c != null) n.append(c.nodeType ? c : document.createTextNode(String(c)));
  return n;
};

async function api(path, { method = 'GET', body, form } = {}) {
  const headers = { 'X-Requested-With': 'design-editor' };
  let payload;
  if (form) payload = form;
  else if (body !== undefined) { headers['Content-Type'] = 'application/json'; payload = JSON.stringify(body); }
  const res = await fetch('api' + path, { method, headers, body: payload, credentials: 'same-origin' });
  const data = await res.json().catch(() => ({}));
  if (res.status === 401 && path !== '/auth/login') showAuth();
  if (!res.ok) throw new Error(data.error || 'Request failed');
  return data;
}

// ---------------- state ----------------
const S = {
  me: null, cat: null, step: 1, unit: 'xtract', input: null, aux: null, job: null, busy: false,
  params: { preset: 'logo', prompt: '', layers: 6, tier: '2k', family: 'MyFont' },
  tool: 'none', pick: null, target: '#c2185b', tol: 25, hidden: new Set(), polling: 0,
};
const canvas = $('canvas');
const ctx = canvas.getContext('2d', { willReadFrequently: true });
let history = [], hIdx = -1;

const setMsg = (t = '') => { $('msg').textContent = t; };
const hexToRgb = (h) => [1, 3, 5].map((i) => parseInt(h.slice(i, i + 2), 16));
const unitDef = () => S.cat.units.find((u) => u.key === S.unit);
function costOf(def, p) {
  const [type, v] = def.cost;
  return type === 'flat' ? v : type === 'perLayer' ? v * p.layers : v[p.tier];
}

// ---------------- auth ----------------
let mode = 'login';
function showAuth() { S.polling++; $('app').hidden = true; $('auth').hidden = false; }
$('auth-toggle').onclick = () => {
  mode = mode === 'login' ? 'register' : 'login';
  $('auth-submit').textContent = mode === 'login' ? 'Sign in' : 'Create account';
  $('auth-toggle').textContent = mode === 'login' ? 'New here? Create an account' : 'Have an account? Sign in';
  $('auth-error').textContent = '';
};
$('auth-form').onsubmit = async (e) => {
  e.preventDefault(); $('auth-error').textContent = ''; $('auth-submit').disabled = true;
  try {
    await api('/auth/' + mode, { method: 'POST', body: { email: $('auth-email').value, password: $('auth-pass').value } });
    $('auth-pass').value = ''; await boot();
  } catch (err) { $('auth-error').textContent = err.message; }
  $('auth-submit').disabled = false;
};
$('signout').onclick = async () => { await api('/auth/logout', { method: 'POST' }); location.reload(); };

async function refreshMe() {
  S.me = await api('/me');
  $('credits').textContent = S.me.credits;
  $('email').textContent = S.me.email;
  updateCostUi();
}

// ---------------- canvas + history ----------------
function syncHistoryButtons() {
  $('undo').disabled = hIdx <= 0;
  $('redo').disabled = hIdx >= history.length - 1;
  $('eraser').disabled = hIdx < 0;
}
function snapshot() {
  history = history.slice(0, hIdx + 1);
  history.push(ctx.getImageData(0, 0, canvas.width, canvas.height));
  if (history.length > 30) history.shift();
  hIdx = history.length - 1; syncHistoryButtons();
}
function restore(i) {
  const d = history[i]; if (!d) return;
  canvas.width = d.width; canvas.height = d.height; ctx.putImageData(d, 0, 0);
  hIdx = i; S.pick = null; syncHistoryButtons();
}
function loadToCanvas(url, fresh = false) {
  return new Promise((resolve, reject) => {
    const img = new Image();
    img.onload = () => {
      if (fresh) { history = []; hIdx = -1; }
      canvas.width = img.naturalWidth; canvas.height = img.naturalHeight;
      ctx.clearRect(0, 0, canvas.width, canvas.height); ctx.drawImage(img, 0, 0);
      canvas.hidden = false; $('dropzone').hidden = true; snapshot(); resolve();
    };
    img.onerror = () => reject(new Error('Could not load that image'));
    img.src = url;
  });
}
$('undo').onclick = () => restore(hIdx - 1);
$('redo').onclick = () => restore(hIdx + 1);

// eraser + colour picker pointer handling
let drawing = false;
const point = (e) => {
  const r = canvas.getBoundingClientRect();
  return [(e.clientX - r.left) * (canvas.width / r.width), (e.clientY - r.top) * (canvas.height / r.height)];
};
function erase(x, y) {
  ctx.save(); ctx.globalCompositeOperation = 'destination-out'; ctx.beginPath();
  ctx.arc(x, y, Math.max(6, canvas.width / 60), 0, Math.PI * 2); ctx.fill(); ctx.restore();
}
canvas.addEventListener('pointerdown', (e) => {
  const [x, y] = point(e);
  if (S.tool === 'pick') {
    const p = ctx.getImageData(Math.floor(x), Math.floor(y), 1, 1).data;
    S.pick = [p[0], p[1], p[2]]; previewColor(); updateColorUi();
  } else if (S.tool === 'erase') { drawing = true; canvas.setPointerCapture(e.pointerId); erase(x, y); }
});
canvas.addEventListener('pointermove', (e) => { if (drawing) erase(...point(e)); });
canvas.addEventListener('pointerup', () => { if (drawing) { drawing = false; snapshot(); } });
function setTool(t) {
  S.tool = t; canvas.classList.toggle('crosshair', t !== 'none');
  $('eraser').setAttribute('aria-pressed', String(t === 'erase'));
}
$('eraser').onclick = () => { cancelColor(); setTool(S.tool === 'erase' ? 'none' : 'erase'); renderPanel(); };

// ---------------- Change Color (UNIT-03), fully client-side ----------------
function previewColor() {
  if (!S.pick || hIdx < 0) return;
  const base = history[hIdx];
  const out = new ImageData(new Uint8ClampedArray(base.data), base.width, base.height);
  const t = hexToRgb(S.target), lim = S.tol * 4.41, d = out.data;
  for (let i = 0; i < d.length; i += 4) {
    if (d[i + 3] === 0) continue;
    const dist = Math.hypot(d[i] - S.pick[0], d[i + 1] - S.pick[1], d[i + 2] - S.pick[2]);
    if (dist > lim) continue;
    const w = dist <= lim * 0.7 ? 1 : (lim - dist) / (lim * 0.3);   // soft edge
    for (let k = 0; k < 3; k++) d[i + k] = d[i + k] * (1 - w) + t[k] * w;
  }
  ctx.putImageData(out, 0, 0);
}
function commitColor() { snapshot(); S.pick = null; updateColorUi(); }
function cancelColor() { if (S.pick && hIdx >= 0) restore(hIdx); S.pick = null; }
let colorUi = {};
function updateColorUi() {
  if (!colorUi.apply) return;
  colorUi.apply.disabled = colorUi.cancel.disabled = !S.pick;
  colorUi.sw.style.background = S.pick ? `rgb(${S.pick.join(',')})` : 'transparent';
  colorUi.pickBtn.setAttribute('aria-pressed', String(S.tool === 'pick'));
}

// ---------------- upload ----------------
async function upload(file, as) {
  setMsg('');
  try {
    const fd = new FormData(); fd.append('file', file);
    const r = await api('/upload', { method: 'POST', form: fd });
    if (as === 'aux') { S.aux = r; renderPanel(); return; }
    S.input = r; S.job = null; S.aux = null;
    await loadToCanvas(r.url, true); goStep(2);
  } catch (e) { setMsg(e.message); }
}
$('file-main').onchange = (e) => e.target.files[0] && upload(e.target.files[0], 'input');

// ---------------- run a unit ----------------
function currentParams() {
  const p = { ...S.params };
  if (S.unit === 'mockup') p.template_path = S.aux?.path;
  if (S.unit === 'unwrap' && S.aux) p.back_path = S.aux.path;
  return p;
}
async function run() {
  if (!S.input || S.busy) return;
  S.busy = true; setMsg(''); S.job = null; renderPanel();
  const token = ++S.polling;
  try {
    const r = await api('/jobs', { method: 'POST', body: { unit: S.unit, params: currentParams(), inputPath: S.input.path } });
    await refreshMe(); goStep(3);
    for (;;) {
      await new Promise((s) => setTimeout(s, 1500));
      if (token !== S.polling) return;               // signed out or a newer run started
      S.job = await api('/jobs/' + r.job_id); renderPanel();
      if (S.job.status === 'done' || S.job.status === 'failed') { await refreshMe(); break; }
    }
  } catch (e) { setMsg(e.message); }
  S.busy = false; renderPanel();
}

// ---------------- panels ----------------
function goStep(n) {
  S.step = n;
  document.querySelectorAll('.rail > button').forEach((b) => {
    if (+b.dataset.step === n) b.setAttribute('aria-current', 'step'); else b.removeAttribute('aria-current');
  });
  $('export').hidden = n !== 4; if (n === 4) renderExport();
  renderPanel();
}
document.querySelectorAll('.rail > button').forEach((b) => {
  b.onclick = () => { const n = +b.dataset.step; if (n === 1 || S.input) { n === 1 && $('file-main').click(); goStep(n === 1 ? S.step : n); } };
});

let costBtn, costWarn;
function updateCostUi() {
  if (!costBtn || !S.cat || !S.me) return;
  const def = unitDef(), cost = costOf(def, S.params);
  costBtn.textContent = S.busy ? 'Working…' : `Run ${def.label}, ${cost} credits`;
  const needAux = S.unit === 'mockup' && !S.aux;
  costBtn.disabled = !S.input || S.busy || needAux || cost > S.me.credits;
  costWarn.textContent = cost > S.me.credits ? `You need ${cost - S.me.credits} more credits.` : needAux ? 'Upload a garment template first.' : '';
}

function field(label, control, hint) {
  return el('label', { class: 'block' }, label, control, hint ? el('span', { class: 'hint' }, hint) : null);
}
function renderPanel() {
  const p = $('panel'); p.replaceChildren(); costBtn = costWarn = null; colorUi = {};
  if (!S.cat) return;
  if (S.step === 3) return renderResult(p);
  if (S.step === 4) { p.append(el('p', { class: 'mute' }, 'Download your files below the canvas. Credits are only kept for jobs that finish.')); return; }

  const sel = el('select', { class: 'field', onchange: (e) => { cancelColor(); setTool('none'); S.unit = e.target.value; renderPanel(); } },
    S.cat.units.map((u) => el('option', { value: u.key, selected: u.key === S.unit }, (u.code ? u.code + ': ' : '') + u.label)));
  const def = unitDef();
  p.append(field('Unit', sel), el('p', { class: 'mute' }, def.blurb));

  const set = (k) => (e) => { S.params[k] = e.target.type === 'range' ? +e.target.value : e.target.value; updateCostUi(); };
  if (S.unit === 'grabber') p.append(field('Extract', el('select', { class: 'field', onchange: set('preset') },
    S.cat.presets.map((x) => el('option', { value: x, selected: x === S.params.preset }, x.replace('_', ' '))))));
  if (S.unit === 'custom_grabber') {
    const count = el('span', { class: 'hint' }, `${S.params.prompt.length}/${S.cat.maxPrompt}`);
    const ta = el('textarea', { class: 'field', maxlength: S.cat.maxPrompt, placeholder: 'Player name on the back, sponsor logo on the chest',
      oninput: (e) => { S.params.prompt = e.target.value; count.textContent = `${e.target.value.length}/${S.cat.maxPrompt}`; } });
    ta.value = S.params.prompt; p.append(field('What should be removed?', ta), count);
  }
  if (S.unit === 'convert2layer') {
    const lab = el('span', {}, `Colour layers: ${S.params.layers}`);
    p.append(el('label', { class: 'block' }, lab, el('input', { type: 'range', min: 2, max: S.cat.maxLayers, value: S.params.layers,
      oninput: (e) => { set('layers')(e); lab.textContent = `Colour layers: ${e.target.value}`; } })));
  }
  if (S.unit === 'upscale') p.append(el('fieldset', { class: 'row' }, el('legend', {}, 'Output size'),
    Object.entries(def.cost[1]).map(([t, c]) => el('label', {}, el('input', { type: 'radio', name: 'tier', checked: S.params.tier === t,
      onchange: () => { S.params.tier = t; updateCostUi(); } }), ` ${t.toUpperCase()} (${c} cr)  `))));
  if (S.unit === 'fontgen') p.append(field('Font name', el('input', { class: 'field', value: S.params.family, oninput: set('family') }),
    'The photo must show A–Z, then 0–9, left to right, top to bottom.'));
  if (S.unit === 'mockup' || S.unit === 'unwrap') p.append(field(S.unit === 'mockup' ? 'Garment template (required)' : 'Back view (optional)',
    el('input', { class: 'field', type: 'file', accept: 'image/jpeg,image/png,image/webp', onchange: (e) => e.target.files[0] && upload(e.target.files[0], 'aux') }),
    S.aux ? 'Uploaded.' : null));

  if (S.unit === 'changecolor') return renderColorPanel(p);
  costBtn = el('button', { class: 'btn primary wide', onclick: run });
  costWarn = el('p', { class: 'warn' });
  p.append(costBtn, costWarn); updateCostUi();
}

function renderColorPanel(p) {
  const pickBtn = el('button', { class: 'btn ghost wide', disabled: hIdx < 0, onclick: () => { setTool(S.tool === 'pick' ? 'none' : 'pick'); updateColorUi(); } }, 'Pick a colour on the canvas');
  const sw = el('span', { class: 'swatch', 'aria-label': 'Picked colour' });
  const target = el('input', { type: 'color', value: S.target, oninput: (e) => { S.target = e.target.value; previewColor(); } });
  const lab = el('span', {}, `Tolerance: ${S.tol}`);
  const tol = el('input', { type: 'range', min: 0, max: 100, value: S.tol, oninput: (e) => { S.tol = +e.target.value; lab.textContent = `Tolerance: ${S.tol}`; previewColor(); } });
  const apply = el('button', { class: 'btn primary', onclick: commitColor }, 'Apply');
  const cancel = el('button', { class: 'btn ghost', onclick: cancelColor }, 'Cancel');
  p.append(pickBtn, el('div', { class: 'row' }, sw, el('label', {}, 'Replace with ', target)), el('label', { class: 'block' }, lab, tol), el('div', { class: 'row' }, apply, cancel));
  colorUi = { pickBtn, sw, apply, cancel }; updateColorUi();
}

function renderResult(p) {
  const j = S.job;
  if (!j) { p.append(el('p', { class: 'mute' }, 'Waiting for the worker…')); return; }
  if (j.status === 'failed') { p.append(el('p', { class: 'warn', role: 'alert' }, `Job failed: ${j.error || 'unknown error'}. Your credits were refunded.`)); return; }
  if (j.status !== 'done') { p.append(el('p', {}, j.status === 'queued' ? 'Queued…' : 'Processing…')); return; }
  p.append(el('p', {}, el('b', {}, 'Done.')));
  j.files.filter((f) => f.kind === 'image').forEach((f) =>
    p.append(el('button', { class: 'btn ghost wide', onclick: () => loadToCanvas(f.url).catch((e) => setMsg(e.message)) }, `Show ${f.name} on canvas`)));
  const layers = j.files.filter((f) => f.kind === 'layer');
  if (layers.length) {
    const grid = el('div', { class: 'layers' });
    layers.forEach((f) => {
      const thumb = el('div', { class: 'layer-thumb checker' }); thumb.style.backgroundImage = `url("${f.url}")`;
      grid.append(el('label', {}, thumb, el('input', { type: 'checkbox', checked: !S.hidden.has(f.name),
        onchange: () => (S.hidden.has(f.name) ? S.hidden.delete(f.name) : S.hidden.add(f.name)) }), ' ', f.hex || ''));
    });
    p.append(grid, el('button', { class: 'btn ghost wide', onclick: previewStack }, 'Preview selected layers'));
  }
  p.append(el('button', { class: 'btn primary wide', onclick: () => goStep(4) }, 'Continue to export'));
}

async function previewStack() {
  const files = (S.job?.files || []).filter((f) => f.kind === 'layer' && !S.hidden.has(f.name));
  const imgs = await Promise.all(files.map((f) => new Promise((res, rej) => { const i = new Image(); i.onload = () => res(i); i.onerror = rej; i.src = f.url; })));
  if (!imgs.length) return;
  canvas.width = imgs[0].naturalWidth; canvas.height = imgs[0].naturalHeight;
  ctx.clearRect(0, 0, canvas.width, canvas.height); imgs.forEach((i) => ctx.drawImage(i, 0, 0)); snapshot();
}

function renderExport() {
  const names = { image: 'PNG', layer: 'Layer PNG', psd: 'Layered PSD', svg: 'SVG vector', font: 'TTF font' };
  const box = $('export-links'); box.replaceChildren(
    el('button', { class: 'btn primary', onclick: () => canvas.toBlob((b) => {
      const a = el('a', { href: URL.createObjectURL(b), download: 'design.png' }); a.click(); URL.revokeObjectURL(a.href);
    }) }, 'Download canvas as PNG'),
    ...(S.job?.files || []).map((f) => el('a', { class: 'btn ghost', href: f.url, download: f.name }, `${names[f.kind] || 'File'}: ${f.name}`)));
}

$('make-key').onclick = async () => {
  try {
    const r = await api('/keys', { method: 'POST', body: {} });
    $('key-out').hidden = false; $('key-out').textContent = 'Copy it now. It is shown once: ' + r.key;
  } catch (e) { setMsg(e.message); }
};

// ---------------- boot ----------------
async function boot() {
  try {
    S.cat = S.cat || await api('/units');
    await refreshMe();
  } catch { return showAuth(); }
  $('auth').hidden = true; $('app').hidden = false; goStep(S.step);
}
boot();
