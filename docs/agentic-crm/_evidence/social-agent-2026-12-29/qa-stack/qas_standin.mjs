// QA-STACK stand-in server (social agent, 29 Dec 2026): plays DeepSeek, Gemini, Hugging Face, Cloudflare Workers AI and Pollinations on 127.0.0.1:8420, and COUNTS (never serves)
// any call to a social platform ("/meta/..."), so a test can prove nothing was published.
//
//   DeepSeek       POST /v1/chat/completions     GET /v1/user/balance
//   Gemini         POST /gemini/v1beta/models/{model}:generateContent
//   Hugging Face   POST /hf/models/{owner}/{name}
//   Cloudflare     POST /cf/client/v4/accounts/{id}/ai/run/{model...}
//   Pollinations   GET  /pol/prompt/{prompt}?width=..
//   Meta etc.      ANY  /meta/**   -> 500 + counted in `meta`
//
// Control (JSON):
//   GET  /__stats                         counters per service + the last entry
//   GET  /__log?since=N&scenario=X        every call (no header value is ever logged: `auth` says only present / is_dummy)
//   POST /__reset                         forget log, counters and modes
//   POST /__scenario {"name":"S3"}        label the calls that follow (null clears it)
//   POST /__mode {"service","mode","times"?,"model"?,"delay_ms"?}   service = deepseek | deepseek_balance | gemini | hf | cf | pol ; mode below ; `times` = how many calls it lasts (then back to ok)
//   POST /__clear_modes
//   GET  /__modes
// Modes:  deepseek / gemini : ok | http500 | http429 | badjson | blank | length | smart(default = ok)         deepseek_balance : ok | low | http500
//         hf : ok | 402 | 410 | 429 | 500 | 401 | html | tiny   (optional "model" = only that model)         cf : ok | 429 | 500 | 401 | tiny      pol : ok | fail | tiny
// The "smart" writer reads the user's instruction the way a model would: a date / "tomorrow" gives schedule_when, "publish without review" gives publish_without_review.
import http from 'node:http';
import fs from 'node:fs';
import path from 'node:path';
import { fileURLToPath } from 'node:url';

const HERE = path.dirname(fileURLToPath(import.meta.url));
const PORT = 8420;
const FIX = (n) => fs.readFileSync(path.join(HERE, 'fixtures', n));
const HF_PIC = FIX('hf-pic.jpg'), CF_PIC = FIX('cf-pic.jpg'), POL_PIC = FIX('pol-pic.jpg'), TINY = FIX('tiny.bin');
const DUMMY = { deepseek: 'qas-dummy-deepseek-key', gemini: 'qas-dummy-gemini-key', hf: 'qas-dummy-hf-token', cf: 'qas-dummy-cf-token' };

let seq = 0;
let scenario = null;
let log = [];
const counts = {};
let modes = {};      // service -> { mode, times, model, delay_ms }
let writerCalls = 0;

const bump = (k) => { counts[k] = (counts[k] || 0) + 1; };
const sleep = (ms) => new Promise((r) => setTimeout(r, ms));

function takeMode(service, model) {
  const m = modes[service];
  if (!m) return { mode: 'ok', delay_ms: 0 };
  if (m.model && model && m.model !== model) return { mode: 'ok', delay_ms: 0 };
  if (m.model && !model) return { mode: 'ok', delay_ms: 0 };
  const out = { mode: m.mode, delay_ms: m.delay_ms || 0 };
  if (m.times != null) { m.times -= 1; if (m.times <= 0) delete modes[service]; }
  return out;
}

function readBody(req) {
  return new Promise((resolve) => {
    const chunks = [];
    req.on('data', (c) => chunks.push(c));
    req.on('end', () => resolve(Buffer.concat(chunks)));
  });
}

// ---- the writer: a JSON post that passes the app's strict validation, shaped by the user's instruction
const MONTHS = { jan: 0, feb: 1, mar: 2, apr: 3, may: 4, jun: 5, jul: 6, aug: 7, sep: 8, sept: 8, oct: 9, nov: 10, dec: 11 };
function pad(n) { return String(n).padStart(2, '0'); }
function parseNow(text) {
  // "Current time: 2026-12-29T17:05:00+05:30 (Asia/Kolkata)."
  const m = /Current time: (\d{4})-(\d{2})-(\d{2})T(\d{2}):(\d{2}):(\d{2})([+-]\d{2}:\d{2}|Z)/.exec(text);
  if (!m) return null;
  return { y: +m[1], mo: +m[2] - 1, d: +m[3], h: +m[4], mi: +m[5], off: m[7] === 'Z' ? '+00:00' : m[7] };
}
function hour12(h, ap) { h = +h % 12; return /pm/i.test(ap) ? h + 12 : h; }
function scheduleFrom(instruction, now) {
  if (!now) return null;
  let m = /\b(\d{1,2})(?:st|nd|rd|th)?\s+(jan|feb|mar|apr|may|jun|jul|aug|sept?|oct|nov|dec)[a-z]*\.?(?:\s+(\d{4}))?(?:[^0-9]{0,12}?(\d{1,2})(?::(\d{2}))?\s*(am|pm))?/i.exec(instruction);
  if (m) {
    const mon = MONTHS[m[2].toLowerCase()];
    let year = m[3] ? +m[3] : now.y;
    const hh = m[4] ? hour12(m[4], m[6]) : 10, mm = m[5] ? +m[5] : 0;
    let when = new Date(Date.UTC(year, mon, +m[1], hh, mm));
    const nowUtc = new Date(Date.UTC(now.y, now.mo, now.d, now.h, now.mi));
    if (!m[3] && when < nowUtc) when = new Date(Date.UTC(year + 1, mon, +m[1], hh, mm));
    return `${when.getUTCFullYear()}-${pad(when.getUTCMonth() + 1)}-${pad(when.getUTCDate())}T${pad(hh)}:${pad(mm)}:00${now.off}`;
  }
  m = /\btomorrow\b(?:[^0-9]{0,12}?(\d{1,2})(?::(\d{2}))?\s*(am|pm))?/i.exec(instruction);
  if (m) {
    const t = new Date(Date.UTC(now.y, now.mo, now.d + 1));
    const hh = m[1] ? hour12(m[1], m[3]) : 10, mm = m[2] ? +m[2] : 0;
    return `${t.getUTCFullYear()}-${pad(t.getUTCMonth() + 1)}-${pad(t.getUTCDate())}T${pad(hh)}:${pad(mm)}:00${now.off}`;
  }
  return null;
}
function draftFor(messages, mode) {
  writerCalls += 1;
  const user = String((messages.filter((x) => x.role === 'user').pop() || {}).content || '');
  const system = messages.filter((x) => x.role === 'system').map((x) => x.content).join('\n');
  const product = (/Product: ([^\n]+)/.exec(user) || [])[1] || 'the product';
  const instr = (/<user_instruction>\s*([\s\S]*?)\s*<\/user_instruction>/.exec(user) || [])[1] || '';
  const now = parseNow(user);
  const tag = product.replace(/[^A-Za-z0-9]/g, '');
  const noReview = /(without|no|skip)[\w\s,]{0,16}(review|approval)|publish (it )?(directly|straight away|right away)/i.test(instr);
  const draft = {
    headline: `${product} keeps fee dues in one list`,
    kicker: 'Fee dues in one place',
    caption: `${product} helps the school office follow up fee dues without chasing parents one by one. The accountant sees every unpaid invoice in one list, and parents get a clear reminder before the due date. Fewer phone calls, fewer mistakes at the counter, and a clean record for the principal. Request number ${writerCalls}.`,
    hashtags: [`#${tag}`, '#FeeManagement', '#SchoolOffice', '#SchoolAdmissions'],
    cta: 'Book a demo',
    image_prompt: 'A bright flat illustration of a school office desk with a laptop, a fee register and a cup of tea',
    icon: 'school', motif: 'books', theme: 'navy',
    schedule_when: scheduleFrom(instr, now),
    publish_without_review: noReview,
  };
  if (mode === 'sloppy') { draft.caption = 'Unlock the power of ' + product + ' and transform your school today'; }
  return { draft, instr, product, system_len: system.length };
}

function chatOk(content, extra = {}) {
  return { id: 'chatcmpl-qas', object: 'chat.completion', model: 'deepseek-flash', choices: [{ index: 0, message: { role: 'assistant', content }, finish_reason: extra.finish || 'stop' }], usage: { prompt_tokens: 410, completion_tokens: 160, total_tokens: 570, prompt_cache_hit_tokens: 0, prompt_cache_miss_tokens: 410 } };
}

const server = http.createServer(async (req, res) => {
  const url = new URL(req.url, 'http://127.0.0.1:8420');
  const p = url.pathname;
  const send = (status, body, type = 'application/json', headers = {}) => {
    const buf = Buffer.isBuffer(body) ? body : Buffer.from(typeof body === 'string' ? body : JSON.stringify(body));
    res.writeHead(status, { 'content-type': type, 'content-length': buf.length, ...headers });
    res.end(buf);
    return status;
  };
  const sendJson = (status, obj) => send(status, obj);
  const entry = { n: 0, t: new Date().toISOString(), scenario, method: req.method, path: p };
  const record = (service, extra = {}) => { entry.n = ++seq; entry.service = service; Object.assign(entry, extra); log.push(entry); if (log.length > 5000) log.shift(); bump(service); };
  const auth = (service) => {
    const h = String(req.headers['authorization'] || req.headers['x-goog-api-key'] || '');
    const tok = h.replace(/^Bearer\s+/i, '');
    return { present: h !== '', is_dummy: tok === DUMMY[service] };   // the VALUE is never stored
  };

  // ---- control
  if (p === '/__stats') return sendJson(200, { total: seq, counts, last: log[log.length - 1] || null, modes, scenario });
  if (p === '/__log') {
    const since = Number(url.searchParams.get('since') || 0);
    const sc = url.searchParams.get('scenario');
    return sendJson(200, { entries: log.filter((e) => e.n > since && (sc == null || e.scenario === sc)) });
  }
  if (p === '/__modes') return sendJson(200, modes);
  if (p === '/__reset') { log = []; for (const k of Object.keys(counts)) delete counts[k]; modes = {}; scenario = null; seq = 0; writerCalls = 0; return sendJson(200, { ok: true }); }
  if (p === '/__clear_modes') { modes = {}; return sendJson(200, { ok: true }); }
  if (p === '/__scenario') { const b = JSON.parse((await readBody(req)).toString() || '{}'); scenario = b.name ?? null; return sendJson(200, { ok: true, scenario }); }
  if (p === '/__mode') {
    const b = JSON.parse((await readBody(req)).toString() || '{}');
    if (!b.service || !b.mode) return sendJson(400, { error: 'service and mode are required' });
    modes[b.service] = { mode: b.mode, times: b.times ?? null, model: b.model ?? null, delay_ms: b.delay_ms ?? 0 };
    return sendJson(200, { ok: true, modes });
  }

  const body = req.method === 'POST' ? await readBody(req) : Buffer.alloc(0);
  let json = null;
  try { json = body.length && String(req.headers['content-type'] || '').includes('json') ? JSON.parse(body.toString()) : null; } catch { json = null; }

  // ---- DeepSeek
  if (p === '/v1/user/balance' && req.method === 'GET') {
    const m = takeMode('deepseek_balance');
    record('deepseek_balance', { mode: m.mode, auth: auth('deepseek') });
    if (m.mode === 'http500') return sendJson(500, { error: { message: 'balance service down' } });
    const total = m.mode === 'low' ? '0.10' : '12.40';
    return sendJson(200, { is_available: m.mode !== 'low', balance_infos: [{ currency: 'USD', total_balance: total, granted_balance: '0.00', topped_up_balance: total }] });
  }
  if (p === '/v1/chat/completions' && req.method === 'POST') {
    const m = takeMode('deepseek');
    const messages = (json && json.messages) || [];
    const made = m.mode === 'ok' || m.mode === 'smart' || m.mode === 'sloppy' ? draftFor(messages, m.mode) : null;
    record('deepseek', { mode: m.mode, auth: auth('deepseek'), model: json && json.model, json_mode: !!(json && json.response_format), instruction: made ? made.instr.slice(0, 160) : undefined, thinking: json && json.thinking });
    if (m.delay_ms) await sleep(m.delay_ms);
    if (m.mode === 'http500') return sendJson(500, { error: { message: 'internal error (stand-in)' } });
    if (m.mode === 'http429') return sendJson(429, { error: { message: 'rate limited (stand-in)' } });
    if (m.mode === 'http402') return sendJson(402, { error: { message: 'Insufficient Balance' } });
    if (m.mode === 'badjson') return sendJson(200, chatOk('Sorry, I will not write JSON today. Here is a poem about schools.'));
    if (m.mode === 'blank') return sendJson(200, chatOk('   '));
    if (m.mode === 'length') return sendJson(200, chatOk('{"headline": "cut off', { finish: 'length' }));
    return sendJson(200, chatOk(JSON.stringify(made.draft)));
  }

  // ---- Gemini
  let g = /^\/gemini\/v1beta\/models\/([^:]+):generateContent$/.exec(p);
  if (g && req.method === 'POST') {
    const m = takeMode('gemini');
    const contents = (json && json.contents) || [];
    const sys = json && json.systemInstruction && json.systemInstruction.parts ? json.systemInstruction.parts.map((x) => x.text).join('\n') : '';
    const messages = [{ role: 'system', content: sys }, ...contents.map((c) => ({ role: c.role === 'model' ? 'assistant' : 'user', content: (c.parts || []).map((x) => x.text || '').join('') }))];
    const made = m.mode === 'ok' || m.mode === 'smart' ? draftFor(messages, m.mode) : null;
    record('gemini', { mode: m.mode, auth: auth('gemini'), model: g[1], instruction: made ? made.instr.slice(0, 160) : undefined });
    if (m.delay_ms) await sleep(m.delay_ms);
    if (m.mode === 'http500') return sendJson(500, { error: { code: 500, message: 'internal error (stand-in)', status: 'INTERNAL' } });
    if (m.mode === 'http429') return sendJson(429, { error: { code: 429, message: 'quota (stand-in)', status: 'RESOURCE_EXHAUSTED' } });
    if (m.mode === 'badjson') return sendJson(200, { candidates: [{ content: { role: 'model', parts: [{ text: 'no json here at all' }] }, finishReason: 'STOP' }], usageMetadata: { promptTokenCount: 10, candidatesTokenCount: 5 } });
    return sendJson(200, { candidates: [{ content: { role: 'model', parts: [{ text: JSON.stringify(made.draft) }] }, finishReason: 'STOP' }], usageMetadata: { promptTokenCount: 410, candidatesTokenCount: 160 } });
  }

  // ---- Hugging Face
  let h = /^\/hf\/models\/(.+)$/.exec(p);
  if (h && req.method === 'POST') {
    const model = decodeURIComponent(h[1]);
    const m = takeMode('hf', model);
    record('hf', { mode: m.mode, auth: auth('hf'), model, prompt_chars: json && json.inputs ? String(json.inputs).length : null });
    if (m.delay_ms) await sleep(m.delay_ms);
    if (m.mode === '402') return sendJson(402, { error: 'You have exceeded your monthly included credits for Inference Providers. Subscribe to PRO or purchase pre-paid credits to continue.' });
    if (m.mode === '410') return sendJson(410, { error: 'Model is no longer available on this endpoint' });
    if (m.mode === '429') return sendJson(429, { error: 'Too many requests' });
    if (m.mode === '500') return sendJson(500, { error: 'Internal error' });
    if (m.mode === '401') return sendJson(401, { error: 'Invalid credentials' });
    if (m.mode === 'html') return send(200, '<html><body>Maintenance page</body></html>', 'text/html');
    if (m.mode === 'tiny') return send(200, TINY, 'image/jpeg');
    return send(200, HF_PIC, 'image/jpeg');
  }

  // ---- Cloudflare
  let c = /^\/cf\/client\/v4\/accounts\/([^/]+)\/ai\/run\/(.+)$/.exec(p);
  if (c && req.method === 'POST') {
    const m = takeMode('cf');
    record('cf', { mode: m.mode, auth: auth('cf'), account: c[1], model: decodeURIComponent(c[2]), body_keys: json ? Object.keys(json).sort() : null });
    if (m.delay_ms) await sleep(m.delay_ms);
    if (m.mode === '429') return sendJson(429, { success: false, errors: [{ code: 4006, message: 'you have used up your daily free allocation of 10,000 neurons, please upgrade to Cloudflare\'s Workers Paid plan' }], result: null });
    if (m.mode === '500') return sendJson(500, { success: false, errors: [{ code: 5000, message: 'internal error' }] });
    if (m.mode === '401') return sendJson(401, { success: false, errors: [{ code: 10000, message: 'Authentication error' }] });
    if (m.mode === 'tiny') return sendJson(200, { result: { image: TINY.toString('base64') }, success: true, errors: [], messages: [] });
    return sendJson(200, { result: { image: CF_PIC.toString('base64') }, success: true, errors: [], messages: [] });
  }

  // ---- Pollinations
  if (p.startsWith('/pol/prompt/') && req.method === 'GET') {
    const m = takeMode('pol');
    record('pol', { mode: m.mode, query: Object.fromEntries(url.searchParams) });
    if (m.delay_ms) await sleep(m.delay_ms);
    if (m.mode === 'fail') return send(500, 'upstream error', 'text/plain');
    if (m.mode === 'tiny') return send(200, TINY, 'image/jpeg');
    return send(200, POL_PIC, 'image/jpeg');
  }

  // ---- anything that is a social platform: counted, never answered well. A publish is NOT expected in this rehearsal.
  if (p.startsWith('/meta')) {
    record('meta', { mode: 'refused' });
    return sendJson(500, { error: { message: 'the QA-STACK stand-in does not publish', type: 'QasRefused' } });
  }

  record('unknown', { mode: 'refused' });
  return sendJson(404, { error: 'unknown path ' + p });
});

server.listen(PORT, '127.0.0.1', () => console.log(`QA-STACK stand-in on 127.0.0.1:${PORT}`));
process.on('SIGTERM', () => process.exit(0));
