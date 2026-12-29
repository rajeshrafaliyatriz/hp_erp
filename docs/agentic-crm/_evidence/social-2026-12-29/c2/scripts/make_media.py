"""Makes real test files for the uploader: a JPEG, a PNG, a 4 second MP4 (recorded in Edge from a canvas) and a too-short 1 second one."""
import base64, os, sys
sys.path.insert(0, r'C:\Users\MILAN\AppData\Local\Temp\claude\c--Users-MILAN-Downloads-hp-erp\8d09326b-a769-4256-9619-a4b42a033709\scratchpad\c2')
from playwright.sync_api import sync_playwright
from common import SCRATCH

OUT = os.path.join(SCRATCH, 'media')
os.makedirs(OUT, exist_ok=True)

DRAW = '''(w, h) => {
  const c = document.createElement('canvas'); c.width = w; c.height = h
  const x = c.getContext('2d')
  x.fillStyle = '#dbe7fb'; x.fillRect(0, 0, w, h)
  x.fillStyle = '#2f5fd0'; x.fillRect(w*0.08, h*0.55, w*0.84, h*0.33)
  x.fillStyle = '#ffffff'; for (let i = 0; i < 3; i++) x.fillRect(w*(0.16 + i*0.24), h*0.62, w*0.2, h*0.17)
  x.fillStyle = '#f4b73f'; x.beginPath(); x.arc(w/2, h*0.3, h*0.14, 0, Math.PI*2); x.fill()
  x.fillStyle = '#1b2a52'; x.font = 'bold ' + Math.round(h*0.09) + 'px Arial'; x.textAlign = 'center'; x.fillText('Open day', w/2, h*0.33)
  return c
}'''

RECORD = '''async (args) => {
  const [w, h, ms] = args
  const draw = ''' + DRAW + '''
  const c = draw(w, h)
  const ctx = c.getContext('2d')
  const stream = c.captureStream(24)
  const type = ['video/mp4;codecs=avc1', 'video/mp4'].find((t) => MediaRecorder.isTypeSupported(t))
  if (!type) return { type: null }
  const rec = new MediaRecorder(stream, { mimeType: type })
  const chunks = []
  rec.ondataavailable = (e) => chunks.push(e.data)
  const done = new Promise((r) => (rec.onstop = r))
  rec.start()
  const t0 = performance.now()
  await new Promise((resolve) => {
    const tick = () => {
      const t = (performance.now() - t0) / 1000
      ctx.fillStyle = '#' + Math.floor(0x2f5fd0 + t * 4000).toString(16).padStart(6, '0'); ctx.fillRect(0, h*0.9, w * Math.min(1, t / (ms/1000)), h*0.1)
      if (performance.now() - t0 < ms) requestAnimationFrame(tick); else resolve()
    }
    tick()
  })
  rec.stop(); await done
  const blob = new Blob(chunks, { type })
  const buf = new Uint8Array(await blob.arrayBuffer())
  let s = ''; for (let i = 0; i < buf.length; i += 0x8000) s += String.fromCharCode.apply(null, buf.subarray(i, i + 0x8000))
  return { type, b64: btoa(s) }
}'''

with sync_playwright() as p:
    browser = p.chromium.launch(channel='msedge', headless=True)
    page = browser.new_page()
    page.goto('about:blank')
    for name, mime in (('photo.jpg', 'image/jpeg'), ('photo.png', 'image/png')):
        data = page.evaluate('([w, h, mime]) => (' + DRAW + ')(w, h).toDataURL(mime, 0.9)', [1080, 1080, mime])
        with open(os.path.join(OUT, name), 'wb') as f:
            f.write(base64.b64decode(data.split(',', 1)[1]))
        print(name, os.path.getsize(os.path.join(OUT, name)))
    data = page.evaluate('([w, h, mime]) => (' + DRAW + ')(w, h).toDataURL(mime, 0.9)', [1920, 1080, 'image/jpeg'])
    with open(os.path.join(OUT, 'wide.jpg'), 'wb') as f:
        f.write(base64.b64decode(data.split(',', 1)[1]))
    for name, ms in (('clip.mp4', 4000), ('short.mp4', 1000)):
        result = page.evaluate(RECORD, [1280, 720, ms])
        if not result.get('type'):
            print(name, 'NO mp4 recording support in this browser')
            continue
        with open(os.path.join(OUT, name), 'wb') as f:
            f.write(base64.b64decode(result['b64']))
        print(name, result['type'], os.path.getsize(os.path.join(OUT, name)))
    browser.close()
