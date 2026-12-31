// Copies stdin to a log file line by line with every token value removed.
//   node logscrub.mjs <logfile>
// PHP's built-in web server writes each request line WITH its query string, and the g2gv0 front end sends `token=<Sanctum token>` in the query string of every call
// (services/social/index.ts: qs()). Without this filter a browser run (track Q2) would leave live Sanctum tokens in the server log.
import fs from 'node:fs';
import readline from 'node:readline';

const out = fs.createWriteStream(process.argv[2], { flags: 'a' });
const clean = (line) => line
  .replace(/([?&](?:access_|refresh_|id_)?token=)[^&\s"'#]+/gi, '$1[redacted]')
  .replace(/(Bearer\s+)[A-Za-z0-9._|~+\/=-]+/g, '$1[redacted]')
  .replace(/(authorization["':= ]+)[^\s"',]+/gi, '$1[redacted]');
const rl = readline.createInterface({ input: process.stdin, crlfDelay: Infinity });
rl.on('line', (line) => out.write(clean(line) + '\n'));
rl.on('close', () => out.end());
