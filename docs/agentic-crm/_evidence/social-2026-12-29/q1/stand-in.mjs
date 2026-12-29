// Stand-in for Facebook, Instagram and LinkedIn: Social Media Publishing round 2, track Q1.
// Node 22, no dependencies.  Listens on 127.0.0.1:8200 ONLY and answers exactly the calls the publishers make (see app/Domain/Social/{MetaPublisher,LinkedInPublisher}.php).
//
//   * It never contacts a platform.  The only outbound request it ever makes is a GET of a media file that is on the local media server (127.0.0.1:8300), the way Meta would
//     fetch an image or a video; any other address is REFUSED (and counted).
//   * A request whose Host header is not 127.0.0.1:8200 is answered HTTP 500 with a loud console line and counted (`host_refusals`): a mistake can never post anywhere real.
//   * It keeps a log of every platform call at GET /__log: method, path, query, whether an Authorization header was present (never its value: only the first 10 hex characters of its
//     SHA-256, "fp", so a test can tell the publish token from the read token), the body fields, the answer, which failure rule (if any) shaped the answer, the scenario that was active.
//
// Control endpoints (not logged as platform calls)
//   GET  /__log?scenario=X&since=N   the log (entries have a growing "n")      POST /__reset            forget log, rules, posts, uploads, counters
//   POST /__scenario {name}          label the next calls                      GET  /__stats            counters
//   POST /__fail {match, times, ...} misbehave for the next N matching calls   GET  /__rules            the rules still waiting
//   POST /__seed_post {...}          put a post "already on the account"       POST /__config {...}     (reserved)
//
// A failure rule: {match: "<regex tested against 'METHOD /path'>", query?: "<substring of the query string>", body?: "<substring of the body>", times: N,
//                  preset?: "<name>", or mode: "status"|"processing"|"error"|"drop"|"timeout", status?, body_json?, headers?, create?: bool, delay_ms?, message?, subcode?}
//   status      answer with `status` and `body_json`        slow  answer normally after delay_ms (default 4000)
//   processing  a STATUS READ answers "still processing"       error  a STATUS READ answers "failed" (message / subcode)
//   drop        close the connection without an answer         timeout  wait delay_ms (default 35000) and then close the connection
//   create:true the call is carried out on the platform first, and only the ANSWER is lost (the unclear case); default: nothing is created

import http from 'node:http';
import crypto from 'node:crypto';

const PORT = 8200;
const BIND = '127.0.0.1';
const EXPECTED_HOST = '127.0.0.1:8200';
const MEDIA_ORIGIN = 'http://127.0.0.1:8300';
const PART = 4194304; // LinkedIn video parts are 4 MiB

let seq = 0;
let log = [];
let rules = [];
let scenario = null;
let counters = { host_refusals: 0, media_refusals: 0, unhandled: 0, outside_scenario: 0, token_in_url_or_body: 0, started_at: new Date().toISOString() };
let ids = 5000;
let store = fresh();

function fresh() {
  return {
    fbPosts: [],            // {id, page, message, link, kind, created_time, image?}
    fbVideos: new Map(),    // id -> {id, page, description, created_time, file}
    igContainers: new Map(),// id -> {id, ig, kind, caption, url, fetch, state, published}
    igMedia: [],            // {id, ig, caption, timestamp, permalink, container}
    liImages: new Map(),    // urn -> {urn, owner, uploaded, bytes, sha256, state}
    liVideos: new Map(),    // urn -> {urn, owner, size, parts: [{first,last,uploaded,etag,bytes,sha}], finalized, state}
    liPosts: [],            // {id, author, commentary, content, createdAt}
  };
}

const sha = (buf) => crypto.createHash('sha256').update(buf).digest('hex');
const fp = (token) => sha(token).slice(0, 10);
const nextId = () => ++ids;
const iso = (ms = Date.now()) => new Date(ms).toISOString();

// ---------------------------------------------------------------- failure presets (the platforms' own words)
const FB = (status, code, message, extra = {}) => ({ status, body_json: { error: { message, type: 'OAuthException', code, fbtrace_id: 'Q1TRACE' + code, ...extra } } });
const LI = (status, message, extra = {}) => ({ status, body_json: { message, status, ...extra } });
const PRESETS = {
  fb_token_expired: FB(400, 190, 'Error validating access token: Session has expired on Tuesday, 29-Dec-26 10:00:00 PST. The current time is Tuesday, 29-Dec-26 13:00:00 PST.', { error_subcode: 463 }),
  fb_permission: FB(403, 200, '(#200) Requires pages_manage_posts permission to manage the object'),
  fb_media_rejected: FB(400, 324, '(#324) Missing or invalid image file'),
  fb_video_unfetchable: FB(400, 389, 'Unable to fetch video file from URL.'),
  fb_policy: FB(400, 368, 'The action attempted has been deemed abusive or is otherwise disallowed'),
  fb_duplicate: FB(400, 506, 'Duplicate status message'),
  fb_rate_limit: FB(400, 4, '(#4) Application request limit reached'),
  fb_http500: FB(500, 2, 'An unexpected error has occurred. Please retry your request later.', { is_transient: true }),
  ig_daily_limit: FB(400, 9, 'The daily limit for publishing was reached', { error_subcode: 2207042 }),
  li_token_expired: LI(401, 'Invalid access token', { serviceErrorCode: 65601, code: 'REVOKED_ACCESS_TOKEN' }),
  li_permission: LI(403, 'ACCESS_DENIED', { code: 'ACCESS_DENIED' }),
  li_media_rejected: LI(422, 'Invalid image urn:li:image:X for media id'),
  li_duplicate: LI(422, 'Content is a duplicate of urn:li:share:123'),
  li_rate_limit: LI(429, 'Resource level throttle limit for calls to this resource is reached.'),
  li_http500: LI(500, 'Internal Server Error'),
  li_conflict: LI(409, 'A write conflict occurred. Retry the request.'),
};

// ---------------------------------------------------------------- helpers
function readBody(req) {
  return new Promise((resolve, reject) => {
    const chunks = [];
    req.on('data', (c) => chunks.push(c));
    req.on('end', () => resolve(Buffer.concat(chunks)));
    req.on('error', reject);
  });
}

function parseBody(req, raw) {
  const type = String(req.headers['content-type'] || '').split(';')[0].trim().toLowerCase();
  if (raw.length === 0) return { fields: null, kind: 'empty' };
  if (type === 'application/x-www-form-urlencoded') {
    const fields = {};
    for (const [k, v] of new URLSearchParams(raw.toString('utf8'))) fields[k] = v;
    return { fields, kind: 'form' };
  }
  if (type === 'application/json') {
    try { return { fields: JSON.parse(raw.toString('utf8')), kind: 'json' }; } catch { return { fields: null, kind: 'bad_json' }; }
  }
  return { fields: { bytes: raw.length, sha256: sha(raw) }, kind: 'binary' };
}

const SECRET_NAMES = new Set(['access_token', 'client_secret', 'token', 'refresh_token', 'code']);
function redact(value, flag) {
  if (Array.isArray(value)) return value.map((v) => redact(v, flag));
  if (value && typeof value === 'object') {
    const out = {};
    for (const [k, v] of Object.entries(value)) {
      if (SECRET_NAMES.has(k.toLowerCase())) { out[k] = '[redacted]'; flag.found = true; } else out[k] = redact(v, flag);
    }
    return out;
  }
  return value;
}

/** Meta would cURL the media itself: do the same, but ONLY from the local media server. */
function fetchMedia(url) {
  return new Promise((resolve) => {
    let u;
    try { u = new URL(url); } catch { counters.media_refusals++; console.error(`!!! REFUSED to fetch a media URL that is not even a URL: ${String(url).slice(0, 80)}`); return resolve({ ok: false, status: 0, reason: 'bad_url' }); }
    if (u.origin !== MEDIA_ORIGIN) {
      counters.media_refusals++;
      console.error(`!!! REFUSED to fetch media from ${u.origin} (the stand-in only fetches ${MEDIA_ORIGIN}): ${u.pathname}`);
      return resolve({ ok: false, status: 0, reason: 'not_local', origin: u.origin });
    }
    const req = http.get(u, { headers: { 'user-agent': 'facebookexternalhit/1.1 (Q1 stand-in)' } }, (res) => {
      const hash = crypto.createHash('sha256');
      let bytes = 0;
      res.on('data', (c) => { bytes += c.length; hash.update(c); });
      res.on('end', () => resolve({ ok: res.statusCode === 200, status: res.statusCode, ctype: res.headers['content-type'] || null, bytes, sha256: hash.digest('hex'), url: u.pathname }));
      res.on('error', () => resolve({ ok: false, status: res.statusCode, reason: 'read_error' }));
    });
    req.on('error', (e) => resolve({ ok: false, status: 0, reason: 'connect_error:' + e.code }));
    req.setTimeout(20000, () => { req.destroy(); resolve({ ok: false, status: 0, reason: 'timeout' }); });
  });
}

const graphErr = (status, code, message, extra = {}) => ({ status, body: { error: { message, type: 'OAuthException', code, fbtrace_id: 'Q1TRACE' + code, ...extra } } });
const liErr = (status, message, extra = {}) => ({ status, body: { message, status, ...extra } });
const json = (status, body, headers = {}, kind = null) => ({ status, body, headers, kind });

function takeRule(key, search, rawBody) {
  for (const rule of rules) {
    if (rule.times <= 0) continue;
    if (!new RegExp(rule.match).test(key)) continue;
    if (rule.query && !search.includes(rule.query)) continue;
    if (rule.body && !rawBody.includes(rule.body)) continue;
    rule.times -= 1;
    return rule;
  }
  return null;
}

// ---------------------------------------------------------------- Meta Graph
async function graph(method, path, url, entry, body, auth) {
  const m = path.match(/^\/v\d+\.\d+\/(.+)$/);
  const rest = m[1];
  const q = url.searchParams;
  const parts = rest.split('/');
  const f = body.fields || {};

  if (!auth.present) return json(400, { error: { message: 'An active access token must be used to query information about the current user.', type: 'OAuthException', code: 2500 } });

  if (method === 'POST' && parts.length === 2 && parts[1] === 'feed') {
    const page = parts[0];
    if (!f.message && !f.link) return json(400, graphErr(400, 100, '(#100) The parameter message is required').body);
    const n = nextId();
    const post = { id: `${page}_${n}`, page, message: f.message ?? null, link: f.link ?? null, kind: 'feed', created_time: iso() };
    return { status: 200, body: { id: post.id }, headers: {}, create: () => store.fbPosts.unshift(post), kind: 'fb_feed' };
  }
  if (method === 'POST' && parts.length === 2 && parts[1] === 'photos') {
    const page = parts[0];
    const fetched = await fetchMedia(f.url);
    entry.media_fetch = fetched;
    if (!fetched.ok || !/^image\/(jpeg|png)$/.test(String(fetched.ctype))) return graphErr(400, 324, '(#324) Missing or invalid image file');
    const n = nextId();
    const photo = String(n * 7);
    const post = { id: `${page}_${n}`, page, message: f.caption ?? null, link: null, kind: 'photo', created_time: iso(), image: fetched };
    return { status: 200, body: { id: photo, post_id: post.id }, headers: {}, create: () => store.fbPosts.unshift(post), kind: 'fb_photo' };
  }
  if (method === 'POST' && parts.length === 2 && parts[1] === 'videos') {
    const page = parts[0];
    const fetched = await fetchMedia(f.file_url);
    entry.media_fetch = fetched;
    if (!fetched.ok || !/^video\/(mp4|quicktime)$/.test(String(fetched.ctype))) return graphErr(400, 389, 'Unable to fetch video file from URL.');
    if (f.published !== 'true') return graphErr(400, 100, '(#100) this stand-in only knows published=true');
    const id = String(nextId() * 11);
    const video = { id, page, description: f.description ?? null, created_time: iso(), file: fetched };
    return { status: 200, body: { id, success: true }, headers: {}, create: () => store.fbVideos.set(id, video), kind: 'fb_video_create' };
  }
  if (method === 'POST' && parts.length === 2 && parts[1] === 'media') {
    const ig = parts[0];
    const reel = f.media_type === 'REELS';
    const url2 = reel ? f.video_url : f.image_url;
    if (reel && !f.video_url) return graphErr(400, 100, '(#100) video_url is required for REELS');
    if (!reel && !f.image_url) return graphErr(400, 100, '(#100) image_url is required');
    const fetched = await fetchMedia(url2);
    entry.media_fetch = fetched;
    const id = String(nextId() * 13);
    let state = 'FINISHED';
    let status = 'Finished';
    if (!fetched.ok) { state = 'ERROR'; status = 'Error: Media upload has failed with error code 2207052'; }
    else if (!reel && fetched.ctype !== 'image/jpeg') { state = 'ERROR'; status = 'Error: Media upload has failed with error code 2207005'; }
    else if (reel && !/^video\/(mp4|quicktime)$/.test(String(fetched.ctype))) { state = 'ERROR'; status = 'Error: Media upload has failed with error code 2207026'; }
    const container = { id, ig, kind: reel ? 'reel' : 'image', caption: f.caption ?? '', url: url2, fetch: fetched, state, status, published: false, share_to_feed: f.share_to_feed ?? null };
    return { status: 200, body: { id }, headers: {}, create: () => store.igContainers.set(id, container), kind: 'ig_container_create' };
  }
  if (method === 'POST' && parts.length === 2 && parts[1] === 'media_publish') {
    const ig = parts[0];
    const c = store.igContainers.get(String(f.creation_id));
    if (!c || c.ig !== ig) return graphErr(400, 100, '(#100) Invalid creation_id', { error_subcode: 2207008 });
    if (c.published) { entry.note = 'duplicate_publish'; return graphErr(400, 100, 'Media has already been published', { error_subcode: 2207020 }); }
    if (c.state !== 'FINISHED') return graphErr(400, 9007, 'The media is not ready for publishing, please wait for a moment', { error_subcode: 2207027 });
    const id = String(nextId() * 17);
    const code = crypto.randomBytes(5).toString('hex');
    const media = { id, ig, caption: c.caption, timestamp: iso(), permalink: `https://www.instagram.com/${c.kind === 'reel' ? 'reel' : 'p'}/${code}/`, container: c.id };
    return { status: 200, body: { id }, headers: {}, create: () => { c.published = true; store.igMedia.unshift(media); }, kind: 'ig_publish' };
  }
  if (method === 'GET' && parts.length === 2 && parts[1] === 'feed') {
    const list = store.fbPosts.filter((p) => p.page === parts[0]).slice(0, Number(q.get('limit') || 25))
      .map((p) => ({ id: p.id, message: p.message, created_time: p.created_time, permalink_url: `https://www.facebook.com/${p.page}/posts/${p.id.split('_')[1]}`, from: { id: p.page } }));
    return json(200, { data: list }, {}, 'fb_list');
  }
  if (method === 'GET' && parts.length === 2 && parts[1] === 'videos') {
    const list = [...store.fbVideos.values()].filter((v) => v.page === parts[0]).reverse().map((v) => ({
      id: v.id, description: v.description, created_time: v.created_time, permalink_url: `/${v.page}/videos/${v.id}/`, status: { video_status: 'ready' } }));
    return json(200, { data: list }, {}, 'fb_video_list');
  }
  if (method === 'GET' && parts.length === 2 && parts[1] === 'media') {
    const list = store.igMedia.filter((x) => x.ig === parts[0]).slice(0, Number(q.get('limit') || 25)).map((x) => ({ id: x.id, caption: x.caption, timestamp: x.timestamp, permalink: x.permalink }));
    return json(200, { data: list }, {}, 'ig_list');
  }
  if (method === 'GET' && parts.length === 1) {
    const id = parts[0];
    const fields = String(q.get('fields') || '');
    if (store.fbVideos.has(id)) {
      const v = store.fbVideos.get(id);
      if (fields.includes('status')) return json(200, { status: { video_status: 'ready', uploading_phase: { status: 'complete' }, processing_phase: { status: 'complete' }, publishing_phase: { status: 'complete' } }, id }, {}, 'fb_video_status');
      return json(200, { permalink_url: `/${v.page}/videos/${v.id}/`, id }, {}, 'fb_permalink');
    }
    if (store.igContainers.has(id)) {
      const c = store.igContainers.get(id);
      return json(200, { status_code: c.published ? 'PUBLISHED' : c.state, status: c.status, id }, {}, 'ig_container_status');
    }
    const media = store.igMedia.find((x) => x.id === id);
    if (media) return json(200, { permalink: media.permalink, id }, {}, 'ig_permalink');
    const post = store.fbPosts.find((p) => p.id === id);
    if (post) return json(200, { permalink_url: `https://www.facebook.com/${post.page}/posts/${post.id.split('_')[1]}`, id }, {}, 'fb_permalink');
  }
  return null;
}

// ---------------------------------------------------------------- LinkedIn
function liLookupUrn(path, prefix) {
  return decodeURIComponent(path.slice(prefix.length));
}

async function linkedin(method, path, url, entry, body, auth, headers) {
  if (!/^\d{6}$/.test(String(headers['linkedin-version'] || ''))) return liErr(400, 'Missing or invalid Linkedin-Version header', { code: 'VERSION_MISSING' });
  if (headers['x-restli-protocol-version'] !== '2.0.0') return liErr(400, 'Missing X-Restli-Protocol-Version: 2.0.0', { code: 'MISSING_PROTOCOL' });
  if (!auth.present || auth.scheme !== 'Bearer') return liErr(401, 'Empty oauth2 access token', { serviceErrorCode: 65600, code: 'EMPTY_ACCESS_TOKEN' });
  const f = body.fields || {};
  const action = url.searchParams.get('action');
  const ORG = /^urn:li:organization:\d+$/;

  if (method === 'POST' && path === '/rest/images' && action === 'initializeUpload') {
    const owner = f?.initializeUploadRequest?.owner;
    if (!ORG.test(String(owner))) return liErr(400, 'Invalid owner', { code: 'INVALID_URN_TYPE' });
    const n = nextId();
    const urn = `urn:li:image:Q1IMG${n}`;
    return { status: 200, body: { value: { uploadUrlExpiresAt: Date.now() + 3600000, uploadUrl: `http://${EXPECTED_HOST}/dms-uploads/img/${n}?x=1`, image: urn } }, headers: {},
      create: () => store.liImages.set(urn, { urn, owner, uploaded: false, state: 'WAITING_UPLOAD', n }), kind: 'li_image_init' };
  }
  if (method === 'GET' && path.startsWith('/rest/images/')) {
    const urn = liLookupUrn(path, '/rest/images/');
    const img = store.liImages.get(urn);
    if (!img) return liErr(404, 'Could not find entity');
    return json(200, { id: urn, status: img.uploaded ? 'AVAILABLE' : 'WAITING_UPLOAD' }, {}, 'li_asset_status');
  }
  if (method === 'POST' && path === '/rest/videos' && action === 'initializeUpload') {
    const req = f?.initializeUploadRequest || {};
    if (!ORG.test(String(req.owner)) || !Number.isInteger(req.fileSizeBytes) || req.fileSizeBytes < 1) return liErr(400, 'Invalid initializeUploadRequest', { code: 'INVALID_VALUE_FOR_FIELD' });
    const n = nextId();
    const urn = `urn:li:video:Q1VID${n}`;
    const instructions = [];
    for (let first = 0, k = 0; first < req.fileSizeBytes; first += PART, k++) {
      const last = Math.min(first + PART, req.fileSizeBytes) - 1;
      instructions.push({ uploadUrl: `http://${EXPECTED_HOST}/dms-uploads/vid/${n}?part=${k}`, firstByte: first, lastByte: last });
    }
    return { status: 200, body: { value: { uploadUrlsExpireAt: Date.now() + 3600000, video: urn, uploadInstructions: instructions, uploadToken: '' } }, headers: {},
      create: () => store.liVideos.set(urn, { urn, owner: req.owner, size: req.fileSizeBytes, parts: instructions.map((i) => ({ first: i.firstByte, last: i.lastByte, uploaded: false, etag: null, bytes: 0, sha: null })), finalized: false, n }), kind: 'li_video_init' };
  }
  if (method === 'POST' && path === '/rest/videos' && action === 'finalizeUpload') {
    const req = f?.finalizeUploadRequest || {};
    const v = store.liVideos.get(String(req.video));
    if (!v) return liErr(404, 'Could not find entity');
    const etags = v.parts.map((p) => p.etag);
    const given = Array.isArray(req.uploadedPartIds) ? req.uploadedPartIds : [];
    if (v.parts.some((p) => !p.uploaded)) return liErr(400, 'Not every part was uploaded', { code: 'INVALID_VALUE_FOR_FIELD' });
    if (given.length !== etags.length || given.some((g, i) => g !== etags[i])) { entry.note = 'finalize_etag_mismatch'; return liErr(400, 'uploadedPartIds do not match the parts that were uploaded', { code: 'INVALID_VALUE_FOR_FIELD' }); }
    return { status: 200, body: {}, headers: {}, create: () => { v.finalized = true; }, kind: 'li_video_finalize' };
  }
  if (method === 'GET' && path.startsWith('/rest/videos/')) {
    const urn = liLookupUrn(path, '/rest/videos/');
    const v = store.liVideos.get(urn);
    if (!v) return liErr(404, 'Could not find entity');
    return json(200, { id: urn, status: v.finalized ? 'AVAILABLE' : 'WAITING_UPLOAD' }, {}, 'li_asset_status');
  }
  if (method === 'POST' && path === '/rest/posts') {
    const p = f || {};
    if (!ORG.test(String(p.author))) return liErr(400, 'Invalid author', { code: 'INVALID_URN_TYPE' });
    if (typeof p.commentary !== 'string') return liErr(400, 'commentary is required', { code: 'MISSING_FIELD' });
    if (p.visibility !== 'PUBLIC') return liErr(400, 'visibility must be PUBLIC here', { code: 'INVALID_VALUE_FOR_FIELD' });
    if (p.distribution?.feedDistribution !== 'MAIN_FEED') return liErr(400, 'distribution.feedDistribution must be MAIN_FEED', { code: 'INVALID_VALUE_FOR_FIELD' });
    if (p.lifecycleState !== 'PUBLISHED') return liErr(400, 'lifecycleState must be PUBLISHED', { code: 'INVALID_VALUE_FOR_FIELD' });
    const mediaId = p.content?.media?.id;
    if (mediaId) {
      const asset = store.liImages.get(mediaId) || store.liVideos.get(mediaId);
      const ready = asset && (asset.uploaded || asset.finalized);
      if (!ready) return liErr(400, `Invalid media id ${mediaId}`, { code: 'INVALID_VALUE_FOR_FIELD' });
    } else if (p.content?.article) {
      if (!p.content.article.source || !p.content.article.title) return liErr(400, 'article.source and article.title are required', { code: 'MISSING_FIELD' });
    }
    const n = nextId();
    const post = { id: `urn:li:share:${n}`, author: p.author, commentary: p.commentary, content: p.content ?? null, lifecycleState: 'PUBLISHED', visibility: p.visibility, createdAt: Date.now(), publishedAt: Date.now() };
    return { status: 201, body: '', headers: { 'x-restli-id': post.id }, create: () => store.liPosts.unshift(post), kind: 'li_post' };
  }
  if (method === 'GET' && path === '/rest/posts') {
    if (headers['x-restli-method'] !== 'FINDER' || url.searchParams.get('q') !== 'author') return liErr(400, 'This stand-in only answers the author finder (X-RestLi-Method: FINDER, q=author)');
    const author = url.searchParams.get('author');
    const elements = store.liPosts.filter((x) => x.author === author).slice(0, Number(url.searchParams.get('count') || 10)).map((x) => ({
      id: x.id, author: x.author, commentary: x.commentary, lifecycleState: x.lifecycleState, visibility: x.visibility, createdAt: x.createdAt, publishedAt: x.publishedAt }));
    return json(200, { elements, paging: { start: 0, count: elements.length, total: elements.length } }, {}, 'li_list');
  }
  return null;
}

/** The upload addresses LinkedIn hands out (they are NOT under /rest and the video ones refuse a token). */
async function uploads(method, path, url, entry, body, rawBuf, auth) {
  let m = path.match(/^\/dms-uploads\/img\/(\d+)$/);
  if (m && method === 'PUT') {
    const img = [...store.liImages.values()].find((x) => String(x.n) === m[1]);
    if (!img) return liErr(404, 'Unknown upload address');
    if (!auth.present) return liErr(401, 'The picture upload needs the access token (LinkedIn documents this)', { code: 'EMPTY_ACCESS_TOKEN' });
    return { status: 201, body: '', headers: {}, create: () => { img.uploaded = true; img.bytes = rawBuf.length; img.sha256 = sha(rawBuf); }, kind: 'li_image_put' };
  }
  m = path.match(/^\/dms-uploads\/vid\/(\d+)$/);
  if (m && method === 'PUT') {
    const v = [...store.liVideos.values()].find((x) => String(x.n) === m[1]);
    if (!v) return liErr(404, 'Unknown upload address');
    if (auth.present) { entry.note = 'token_sent_on_video_part'; return liErr(401, 'The video upload does not accept an OAuth token (LinkedIn documents this)', { code: 'UNAUTHORIZED' }); }
    const k = Number(url.searchParams.get('part'));
    const part = v.parts[k];
    if (!part) return liErr(404, 'Unknown part');
    const expected = part.last - part.first + 1;
    if (rawBuf.length !== expected) { entry.note = `part_length_${rawBuf.length}_expected_${expected}`; return liErr(400, `Part ${k} must be ${expected} bytes`, { code: 'INVALID_VALUE_FOR_FIELD' }); }
    const etag = `"${sha(rawBuf).slice(0, 16)}"`;
    return { status: 200, body: '', headers: { ETag: etag }, create: () => { part.uploaded = true; part.etag = etag.replaceAll('"', ''); part.bytes = rawBuf.length; part.sha = sha(rawBuf); }, kind: 'li_video_part' };
  }
  return null;
}

// ---------------------------------------------------------------- failure rules applied to a handler result
function applyRule(rule, result, entry) {
  entry.rule = rule.preset || rule.mode;
  const preset = rule.preset ? PRESETS[rule.preset] : null;
  if (rule.preset && !preset) return { status: 500, body: { message: `unknown preset ${rule.preset}` }, headers: {} };
  const mode = rule.mode || 'status';
  if (mode === 'processing') {
    const bodies = { fb_video_status: { status: { video_status: 'processing', processing_phase: { status: 'in_progress' } }, id: 'x' }, ig_container_status: { status_code: 'IN_PROGRESS', status: 'In Progress', id: 'x' }, li_asset_status: { status: 'PROCESSING', id: 'x' } };
    if (result && bodies[result.kind]) return { status: 200, body: bodies[result.kind], headers: {}, kind: result.kind, skipCreate: true };
    return result;
  }
  if (mode === 'error') {
    const message = rule.message || 'Resolution too low. Video must have a minimum resolution of 540p.';
    const bodies = {
      fb_video_status: { status: { video_status: 'error', processing_phase: { status: 'error', error: { message } } }, id: 'x' },
      ig_container_status: { status_code: 'ERROR', status: `Error: Media upload has failed with error code ${rule.subcode || 2207026}`, id: 'x' },
      li_asset_status: { status: 'PROCESSING_FAILED', processingFailureReason: rule.message || 'Unsupported codec', id: 'x' },
    };
    if (result && bodies[result.kind]) return { status: 200, body: bodies[result.kind], headers: {}, kind: result.kind, skipCreate: true };
    return result;
  }
  const status = rule.status ?? preset?.status ?? 500;
  const body = rule.body_json ?? preset?.body_json ?? { message: 'Q1 stand-in failure' };
  return { status, body, headers: rule.headers || {}, override: true, mode };
}

// ---------------------------------------------------------------- the server
function send(res, status, body, headers = {}) {
  const isText = typeof body === 'string';
  const payload = isText ? body : JSON.stringify(body);
  res.writeHead(status, { 'content-type': isText ? 'text/plain' : 'application/json', 'content-length': Buffer.byteLength(payload), ...headers });
  res.end(payload);
}

const server = http.createServer(async (req, res) => {
  const started = Date.now();
  let raw;
  try { raw = await readBody(req); } catch { return req.socket.destroy(); }
  const host = String(req.headers.host || '');
  const url = new URL(req.url, `http://${EXPECTED_HOST}`);
  const path = url.pathname;
  const method = req.method;

  // ---- the refusal that makes a mistake harmless
  if (host !== EXPECTED_HOST) {
    counters.host_refusals++;
    console.error(`!!! REFUSED a request addressed to host "${host}" (${method} ${path}): this stand-in answers 127.0.0.1:8200 only. NOTHING was sent anywhere.`);
    log.push({ n: ++seq, t: iso(), refused: true, host, method, path, scenario });
    return send(res, 500, { message: `Q1 stand-in: host ${host} is not 127.0.0.1:8200`, refused: true });
  }

  // ---- control
  if (path.startsWith('/__')) {
    const body = raw.length ? (() => { try { return JSON.parse(raw.toString('utf8')); } catch { return {}; } })() : {};
    if (path === '/__log' && method === 'GET') {
      const since = Number(url.searchParams.get('since') || 0);
      const only = url.searchParams.get('scenario');
      let list = log.filter((e) => e.n > since);
      if (only !== null) list = list.filter((e) => (only === '' ? e.scenario == null : e.scenario === only));
      return send(res, 200, { entries: list, last: seq, count: list.length });
    }
    if (path === '/__reset' && method === 'POST') {
      // everything starts again, the counters too: a run reads them at its end ("this run sent nothing to a wrong host")
      log = []; rules = []; store = fresh(); scenario = null;
      counters = { host_refusals: 0, media_refusals: 0, unhandled: 0, outside_scenario: 0, token_in_url_or_body: 0, started_at: counters.started_at, reset_at: new Date().toISOString() };
      return send(res, 200, { reset: true, last: seq });
    }
    if (path === '/__scenario' && method === 'POST') { scenario = body.name ?? null; return send(res, 200, { scenario, last: seq }); }
    if (path === '/__stats') return send(res, 200, { ...counters, scenario, entries: log.length, last: seq, rules_left: rules.filter((r) => r.times > 0).length });
    if (path === '/__rules' && method === 'GET') return send(res, 200, { rules });
    if (path === '/__fail' && method === 'POST') {
      if (!body.match) return send(res, 400, { message: 'match is required' });
      try { new RegExp(body.match); } catch { return send(res, 400, { message: 'match is not a valid regex' }); }
      rules.push({ times: 1, ...body });
      return send(res, 200, { added: true, rules_left: rules.filter((r) => r.times > 0).length });
    }
    if (path === '/__clear_rules' && method === 'POST') { rules = []; return send(res, 200, { cleared: true }); }
    if (path === '/__seed_post' && method === 'POST') {
      const when = iso(Date.now() - (Number(body.created_minutes_ago ?? 0) * 60000));
      if (body.platform === 'facebook') {
        const n = nextId();
        const post = { id: `${body.page}_${n}`, page: String(body.page), message: body.message, link: null, kind: 'feed', created_time: when };
        store.fbPosts.unshift(post);
        return send(res, 200, { id: post.id });
      }
      if (body.platform === 'linkedin') {
        const n = nextId();
        const t = Date.now() - (Number(body.created_minutes_ago ?? 0) * 60000);
        const post = { id: `urn:li:share:${n}`, author: body.author, commentary: body.commentary, content: null, lifecycleState: 'PUBLISHED', visibility: 'PUBLIC', createdAt: t, publishedAt: t };
        store.liPosts.unshift(post);
        return send(res, 200, { id: post.id });
      }
      return send(res, 400, { message: 'platform must be facebook or linkedin' });
    }
    return send(res, 404, { message: 'unknown control endpoint' });
  }

  // ---- a platform call
  const authHeader = String(req.headers.authorization || '');
  const auth = { present: authHeader !== '', scheme: authHeader.split(' ')[0] || null, fp: authHeader.includes(' ') ? fp(authHeader.slice(authHeader.indexOf(' ') + 1)) : null };
  const body = parseBody(req, raw);
  const flag = { found: false };
  const entry = {
    n: ++seq, t: iso(), scenario, method, path, query: Object.fromEntries(url.searchParams), auth,
    headers: { 'linkedin-version': req.headers['linkedin-version'] ?? null, 'x-restli-protocol-version': req.headers['x-restli-protocol-version'] ?? null, 'x-restli-method': req.headers['x-restli-method'] ?? null, 'content-type': req.headers['content-type'] ?? null },
    body: redact(body.fields, flag), body_kind: body.kind,
  };
  if (flag.found || url.searchParams.has('access_token')) { entry.token_in_url_or_body = true; counters.token_in_url_or_body++; console.error(`!!! a token travelled in the URL or the body of ${method} ${path}`); }
  if (scenario == null) { counters.outside_scenario++; entry.outside_scenario = true; }
  log.push(entry);

  const key = `${method} ${path}`;
  const rule = takeRule(key, url.search, raw.toString('latin1'));
  let result = null;
  try {
    if (/^\/v\d+\.\d+\//.test(path)) result = await graph(method, path, url, entry, body, auth);
    else if (path.startsWith('/rest/')) result = await linkedin(method, path, url, entry, body, auth, req.headers);
    else if (path.startsWith('/dms-uploads/')) result = await uploads(method, path, url, entry, body, raw, auth);
  } catch (e) {
    console.error('!!! stand-in handler error', e);
    result = { status: 500, body: { message: 'stand-in handler error: ' + e.message }, headers: {} };
    entry.note = 'handler_error';
  }
  if (!result) {
    counters.unhandled++;
    entry.unhandled = true;
    console.error(`!!! UNHANDLED call: ${key}`);
    entry.status = 404;
    return send(res, 404, { message: `Q1 stand-in does not know ${key}` });
  }

  let final = result;
  if (rule && rule.mode === 'slow') {
    // the platform answers normally, only slowly: lets a test hold one worker inside the visible call while another tries to take the same post
    entry.rule = 'slow';
    await new Promise((r) => setTimeout(r, Number(rule.delay_ms ?? 4000)));
    if (result.create) result.create();
  } else if (rule) {
    const shaped = applyRule(rule, result, entry);
    final = shaped;
    // create:true = the platform did the work, only the answer is lost
    if (shaped.override && rule.create && result.create) result.create();
    if (shaped.override && !rule.create) { /* nothing is created */ }
    if (!shaped.override && shaped.skipCreate) { /* a status read: nothing to create */ }
    if (!shaped.override && !shaped.skipCreate && result.create) result.create();
    if (rule.mode === 'drop' || rule.mode === 'timeout') {
      entry.status = 0;
      entry.dropped = true;
      entry.dur_ms = Date.now() - started;
      if (rule.mode === 'timeout') await new Promise((r) => setTimeout(r, Number(rule.delay_ms ?? 35000)));
      entry.dur_ms = Date.now() - started;
      return req.socket.destroy();
    }
  } else if (result.create) {
    result.create();
  }
  entry.status = final.status;
  entry.kind = result.kind ?? null;
  entry.dur_ms = Date.now() - started;
  if (final.body === '' || final.body === undefined) {
    res.writeHead(final.status, { 'content-length': 0, ...(final.headers || {}) });
    return res.end();
  }
  return send(res, final.status, final.body, final.headers || {});
});

server.keepAliveTimeout = 5000;
server.listen(PORT, BIND, () => console.log(`Q1 stand-in listening on ${BIND}:${PORT} (answers Host ${EXPECTED_HOST} only)`));
process.on('SIGTERM', () => process.exit(0));
