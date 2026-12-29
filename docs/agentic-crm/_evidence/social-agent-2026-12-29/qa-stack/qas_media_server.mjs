// Static media server for the Q1 rehearsal: serves the folder the app writes uploads to (DO_SPACES_LOCAL_ROOT) on 127.0.0.1:8430, read-only,
// so that (a) the stand-in can "fetch" a post's image or video the way Meta does and (b) a browser (track Q2) can show a saved file.
//   node media-server.mjs [root]        default root: D:\dev\e2e-social-agent\media
//   GET /__log   the requests it served (method, path, status, user agent, range)
import http from 'node:http';
import fs from 'node:fs';
import path from 'node:path';

const ROOT = path.resolve(process.argv[2] || process.env.QAS_MEDIA_ROOT || 'D:\\dev\\e2e-social\\media');
const PORT = 8430;
const TYPES = { '.jpg': 'image/jpeg', '.jpeg': 'image/jpeg', '.png': 'image/png', '.mp4': 'video/mp4', '.mov': 'video/quicktime', '.gif': 'image/gif', '.txt': 'text/plain' };
const ALLOWED_HOSTS = new Set(['127.0.0.1:8430', 'localhost:8430']);
let seq = 0;
const log = [];

const server = http.createServer((req, res) => {
  const entry = { n: ++seq, t: new Date().toISOString(), method: req.method, ua: req.headers['user-agent'] || null, range: req.headers.range || null };
  const finish = (status, headers = {}, body = null) => {
    entry.status = status;
    log.push(entry);
    if (log.length > 2000) log.shift();
    res.writeHead(status, { 'access-control-allow-origin': '*', ...headers });
    body ? body.pipe(res) : res.end();
  };
  const host = String(req.headers.host || '');
  const url = new URL(req.url, 'http://127.0.0.1:8430');
  entry.path = url.pathname;
  if (!ALLOWED_HOSTS.has(host)) { console.error(`!!! media server refused host ${host}`); return finish(500); }
  if (url.pathname === '/__log') { const body = JSON.stringify({ root: ROOT, entries: log }); res.writeHead(200, { 'content-type': 'application/json' }); return res.end(body); }
  if (req.method !== 'GET' && req.method !== 'HEAD') return finish(405, { allow: 'GET, HEAD' });
  let rel;
  try { rel = decodeURIComponent(url.pathname); } catch { return finish(400); }
  const file = path.resolve(ROOT, '.' + rel);
  if (file !== ROOT && !file.startsWith(ROOT + path.sep)) return finish(403);
  fs.stat(file, (err, stat) => {
    if (err || !stat.isFile()) return finish(404);
    const type = TYPES[path.extname(file).toLowerCase()] || 'application/octet-stream';
    const base = { 'content-type': type, 'accept-ranges': 'bytes', 'cache-control': 'no-store' };
    const range = /^bytes=(\d*)-(\d*)$/.exec(String(req.headers.range || ''));
    if (range && (range[1] !== '' || range[2] !== '')) {
      let start = range[1] === '' ? Math.max(0, stat.size - Number(range[2])) : Number(range[1]);
      let end = range[1] === '' || range[2] === '' ? stat.size - 1 : Math.min(Number(range[2]), stat.size - 1);
      if (start > end || start >= stat.size) return finish(416, { 'content-range': `bytes */${stat.size}` });
      return finish(206, { ...base, 'content-range': `bytes ${start}-${end}/${stat.size}`, 'content-length': end - start + 1 }, req.method === 'HEAD' ? null : fs.createReadStream(file, { start, end }));
    }
    finish(200, { ...base, 'content-length': stat.size }, req.method === 'HEAD' ? null : fs.createReadStream(file));
  });
});

fs.mkdirSync(ROOT, { recursive: true });
server.listen(PORT, '127.0.0.1', () => console.log(`QA-STACK media server on 127.0.0.1:${PORT} serving ${ROOT}`));
process.on('SIGTERM', () => process.exit(0));
