#!/usr/bin/env node
/* Re-mint the three-hour dev sign-in tokens for the four synthetic demo people (see ../hg_mint_sessions.php). Since 23 Dec 2026 minting is ADDITIVE (an old token
 * that is still valid stays valid), so this no longer waits for the one-browser lock and can run at any time, also while walks are queued or running.   node hg_remint.cjs
 * The tokens are never printed. Dev database only; the script refuses any other connection and any person who is not a g2g-demo.example address. */
'use strict'
const { execFileSync } = require('child_process')
const path = require('path')
const lib = require('./hg_browser_lib.cjs')
;(async () => {
  const php = path.resolve(__dirname, '..', 'hg_mint_sessions.php')
  const out = execFileSync('php', [php, lib.SESSION], { encoding: 'utf8' })
  console.log(out.trim())
})().catch((e) => { console.error(String(e.message || e)); process.exit(1) })
