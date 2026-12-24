/* The flow diagram: an inline SVG made only from the front-matter `flow:` list (3 to 8 short step names). One box per name, an arrow between neighbours, nothing else:
 * no step is added, merged or renamed. Up to 5 boxes sit in one row; 6 to 8 wrap into two rows joined by an elbow arrow. Colours are the product's own tokens
 * (CSS variables defined in the page style, which copy g2gv0/app/globals.css). */

const { esc } = require('./markdown.cjs')

const CHAR_W = 7.1 // average advance of Geist Medium at 13px, measured on the rendered PDF and kept slightly high so a label never touches the border
const LINE_H = 15.5

function wrap(label, maxChars) {
  const words = label.split(/\s+/)
  const lines = []
  let cur = ''
  for (const w of words) {
    if (!cur) cur = w
    else if ((cur + ' ' + w).length <= maxChars) cur += ' ' + w
    else { lines.push(cur); cur = w }
  }
  if (cur) lines.push(cur)
  return lines
}

function flowSvg(flow, width = 722) {
  const n = flow.length
  const gap = 28
  const perRow = n <= 5 ? n : Math.ceil(n / 2)
  const rows = n <= 5 ? 1 : 2
  const boxW = Math.floor((width - (perRow - 1) * gap) / perRow)
  const maxChars = Math.floor((boxW - 22) / CHAR_W)
  const wrapped = flow.map((f) => wrap(f, maxChars))
  const maxLines = Math.min(3, Math.max(...wrapped.map((w) => w.length)))
  for (const w of wrapped) if (w.length > 3) w.length = 3 // lint already limits the label to 30 characters; a longer one is cut visibly, never overflows
  const boxH = Math.max(52, 22 + maxLines * LINE_H)
  const rowGap = 38
  const padTop = 12 // room for the number badge that sits on the top-left corner
  const height = padTop + rows * boxH + (rows - 1) * rowGap + 4

  const parts = []
  const pos = (i) => {
    const r = i < perRow ? 0 : 1
    const c = r === 0 ? i : i - perRow
    return { x: c * (boxW + gap), y: padTop + r * (boxH + rowGap), r, c }
  }

  // arrows first, so boxes sit on top of their ends
  for (let i = 0; i < n - 1; i++) {
    const a = pos(i)
    const b = pos(i + 1)
    if (a.r === b.r) {
      const x1 = a.x + boxW + 3
      const x2 = b.x - 4
      const y = a.y + boxH / 2
      parts.push(`<path d="M${x1} ${y} H${x2 - 1}" class="fl-line"/><path d="M${x2 - 6} ${y - 4.5} L${x2} ${y} L${x2 - 6} ${y + 4.5}" class="fl-head"/>`)
    } else {
      const x1 = a.x + boxW / 2
      const y1 = a.y + boxH + 3
      const ym = a.y + boxH + rowGap / 2
      const x2 = b.x + boxW / 2
      const y2 = b.y - 4
      parts.push(`<path d="M${x1} ${y1} V${ym} H${x2} V${y2 - 1}" class="fl-line"/><path d="M${x2 - 4.5} ${y2 - 6} L${x2} ${y2} L${x2 + 4.5} ${y2 - 6}" class="fl-head"/>`)
    }
  }

  for (let i = 0; i < n; i++) {
    const p = pos(i)
    const lines = wrapped[i]
    const textH = lines.length * LINE_H
    const y0 = p.y + (boxH - textH) / 2 + 11.2
    const tspans = lines.map((l, k) => `<tspan x="${p.x + boxW / 2}" y="${(y0 + k * LINE_H).toFixed(1)}">${esc(l)}</tspan>`).join('')
    parts.push(
      `<g><rect x="${p.x}" y="${p.y}" width="${boxW}" height="${boxH}" rx="8" class="fl-box"/>` +
        `<text class="fl-label" text-anchor="middle">${tspans}</text>` +
        // 23 Dec 2026: no number on the boxes. A cold reader found that boxes 1-6 do not match steps 1-11 of the same guide; the arrows already show the order.
        '</g>',
    )
  }

  const aria = 'Process flow: ' + flow.join('; then ')
  return `<svg class="flow" viewBox="-6 -2 ${width + 12} ${height + 4}" width="${width}" height="${height + 4}" role="img" aria-label="${esc(aria)}" xmlns="http://www.w3.org/2000/svg"><title>${esc(aria)}</title>${parts.join('')}</svg>`
}

module.exports = { flowSvg }
