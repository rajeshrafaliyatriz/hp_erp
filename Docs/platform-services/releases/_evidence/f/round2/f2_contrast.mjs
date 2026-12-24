// Contrast of the colours this screen uses, from the tokens in app/globals.css (hsl values copied from there), WCAG 2.x relative luminance.
// color-mix(in oklab, A p%, B) is computed the way CSS does it: both colours to OKLab, linear interpolation, back to sRGB.
const hsl = (h, s, l) => { s /= 100; l /= 100; const k = n => (n + h / 30) % 12; const a = s * Math.min(l, 1 - l); const f = n => l - a * Math.max(-1, Math.min(k(n) - 3, Math.min(9 - k(n), 1))); return [f(0), f(8), f(4)] }
const lin = c => (c <= 0.04045 ? c / 12.92 : ((c + 0.055) / 1.055) ** 2.4)
const gam = c => (c <= 0.0031308 ? 12.92 * c : 1.055 * c ** (1 / 2.4) - 0.055)
const lum = ([r, g, b]) => 0.2126 * lin(r) + 0.7152 * lin(g) + 0.0722 * lin(b)
const ratio = (a, b) => { const [x, y] = [lum(a), lum(b)].sort((p, q) => q - p); return (x + 0.05) / (y + 0.05) }
const toOklab = ([r, g, b]) => { const [R, G, B] = [r, g, b].map(lin); const l = Math.cbrt(0.4122214708 * R + 0.5363325363 * G + 0.0514459929 * B), m = Math.cbrt(0.2119034982 * R + 0.6806995451 * G + 0.1073969566 * B), s = Math.cbrt(0.0883024619 * R + 0.2817188376 * G + 0.6299787005 * B); return [0.2104542553 * l + 0.793617785 * m - 0.0040720468 * s, 1.9779984951 * l - 2.428592205 * m + 0.4505937099 * s, 0.0259040371 * l + 0.7827717662 * m - 0.808675766 * s] }
const fromOklab = ([L, a, b]) => { const l = (L + 0.3963377774 * a + 0.2158037573 * b) ** 3, m = (L - 0.1055613458 * a - 0.0638541728 * b) ** 3, s = (L - 0.0894841775 * a - 1.291485548 * b) ** 3; return [4.0767416621 * l - 3.3077115913 * m + 0.2309699292 * s, -1.2684380046 * l + 2.6097574011 * m - 0.3413193965 * s, -0.0041960863 * l - 0.7034186147 * m + 1.707614701 * s].map(gam).map(c => Math.max(0, Math.min(1, c))) }
const mix = (a, pct, b) => { const A = toOklab(a), B = toOklab(b); return fromOklab(A.map((v, i) => v * pct / 100 + B[i] * (1 - pct / 100))) }

const light = { bg: hsl(210, 40, 98), card: hsl(0, 0, 100), muted: hsl(210, 20, 96), fg: hsl(222, 47, 11), mutedFg: hsl(215, 20, 45), primary: hsl(221, 83, 53), destructive: hsl(0, 84, 50), white: [1, 1, 1], black: [0, 0, 0] }
const dark = { bg: hsl(222, 47, 4), card: hsl(222, 47, 7), muted: hsl(217, 33, 10), fg: hsl(210, 40, 98), mutedFg: hsl(215, 20, 70), primary: hsl(221, 83, 56), destructive: hsl(0, 84, 50), white: [1, 1, 1], black: [0, 0, 0] }
const row = (name, a, b) => console.log(`${name.padEnd(58)} ${ratio(a, b).toFixed(2)} : 1`)

for (const [theme, t] of [['light', light], ['dark', dark]]) {
  console.log(`--- ${theme}`)
  row('foreground on card', t.fg, t.card)
  row('foreground on background', t.fg, t.bg)
  row('muted-foreground on card', t.mutedFg, t.card)
  row('muted-foreground on background', t.mutedFg, t.bg)
  row('muted-foreground on muted', t.mutedFg, t.muted)
  row('primary (the current version number) on card', t.primary, t.card)
  row('primary (a link) on background', t.primary, t.bg)
  row('white on primary (the primary button)', t.white, t.primary)
  row('destructive text on card (shared Field error text)', t.destructive, t.card)
  row('white on destructive (the shared destructive button)', t.white, t.destructive)
  const errText = mix(t.destructive, 55, t.fg)
  row('error text: mix(destructive 55%, foreground) on card', errText, t.card)
  row('error text: mix(destructive 55%, foreground) on background', errText, t.bg)
  for (const p of [60, 65, 70, 75]) row(`white on mix(destructive ${p}%, black)`, t.white, mix(t.destructive, p, t.black))
}

console.log('--- link colour options (dark theme: primary mixed toward white)')
for (const p of [80, 70, 65, 60, 55]) {
  const c = mix(dark.primary, p, dark.white)
  row(`mix(primary ${p}%, white) on background`, c, dark.bg)
  row(`mix(primary ${p}%, white) on card`, c, dark.card)
}
console.log('--- link colour in light stays primary: 4.96 on background, 5.20 on card')

// ── Round 2 (23 December): the focus of fields and buttons ─────────────────────────────────────────────────────────────────────────────
// Tokens copied from app/globals.css: --ring is var(--primary); --border and --input as below. CSS composites a colour with an alpha over what is behind it in sRGB, not in linear light.
const over = (fg, alpha, bg) => fg.map((c, i) => c * alpha + bg[i] * (1 - alpha))
const border = { light: hsl(214, 32, 78), dark: hsl(215, 28, 28) }
const input = { light: hsl(214, 32, 66), dark: hsl(215, 28, 38) }
console.log('')
console.log('=== Focus indicators (WCAG 1.4.11 asks 3 : 1 against what is next to them)')
for (const [theme, t] of [['light', light], ['dark', dark]]) {
  console.log(`--- ${theme}`)
  row('resting border of a field (--input) on page background', input[theme], t.bg)
  row('resting border of a field (--input) on card', input[theme], t.card)
  row('OLD field focus: border primary/50 on page background', over(t.primary, 0.5, t.bg), t.bg)
  row('OLD field focus: border primary/50 on card', over(t.primary, 0.5, t.card), t.card)
  row('OLD button focus: ring-ring/50 on page background', over(t.primary, 0.5, t.bg), t.bg)
  row('OLD textarea focus: ring-ring/20 on page background', over(t.primary, 0.2, t.bg), t.bg)
  row('OLD invalid field focus: ring destructive/20 on page background', over(t.destructive, 0.2, t.bg), t.bg)
  row('NEW focus ring (ring-ring = primary, solid) on page background', t.primary, t.bg)
  row('NEW focus ring on card', t.primary, t.card)
  row('NEW focus ring on muted (a hovered row)', t.primary, t.muted)
}
