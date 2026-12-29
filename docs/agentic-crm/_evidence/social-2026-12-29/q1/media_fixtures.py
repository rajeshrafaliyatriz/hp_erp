"""The files the Q1 scenarios upload.  Real JPEG / PNG pictures (Pillow) and structurally real MP4 / MOV files: a file type box, a media box of random bytes and a movie box with a
movie header and a picture track (the same layout tests/Feature/Concerns/BuildsSocialWorld::movie() builds), so the server's own checks (file type from the bytes, picture size,
length from the header) read them like any real file.  They are written outside the repository (the scratch folder) and are never committed.

    python media_fixtures.py <folder>          makes them all and prints name, size, sha256
"""
import hashlib
import io
import os
import struct
import sys

from PIL import Image, ImageDraw


def box(kind: bytes, payload: bytes) -> bytes:
    return struct.pack('>I', 8 + len(payload)) + kind + payload


def movie(seconds=12, width=1080, height=1920, brand=b'isom', mdat_bytes=4000) -> bytes:
    duration = int(seconds * 1000)
    mvhd = box(b'mvhd', b'\x00\x00\x00\x00' + struct.pack('>IIII', 0, 0, 1000, duration) + b'\x00' * 80)
    matrix = struct.pack('>9I', 0x00010000, 0, 0, 0, 0x00010000, 0, 0, 0, 0x40000000)

    def tkhd(w, h):
        return box(b'tkhd', b'\x00\x00\x00\x03' + struct.pack('>IIIII', 0, 0, 1, 0, duration) + b'\x00' * 8 + struct.pack('>4H', 0, 0, 0, 0) + matrix + struct.pack('>II', w << 16, h << 16))

    moov = box(b'moov', mvhd + box(b'trak', tkhd(0, 0)) + box(b'trak', tkhd(width, height)))
    ftyp = box(b'ftyp', brand + struct.pack('>I', 512) + brand + b'iso2')
    mdat = box(b'mdat', os.urandom(mdat_bytes))
    return ftyp + mdat + moov


def picture(size=(1080, 1080), label='Q1', fmt='JPEG') -> bytes:
    img = Image.new('RGB', size, (30, 90, 160))
    d = ImageDraw.Draw(img)
    for i in range(0, size[0], 90):
        d.rectangle([i, 0, i + 44, size[1]], fill=(40 + (i % 180), 120, 200 - (i % 120)))
    d.text((40, 40), f'{label} {os.urandom(4).hex()}', fill=(255, 255, 255))
    out = io.BytesIO()
    img.save(out, format=fmt, **({'quality': 88} if fmt == 'JPEG' else {}))
    return out.getvalue()


def make_all(folder: str) -> dict:
    os.makedirs(folder, exist_ok=True)
    jpeg = picture(label='q1-jpeg')
    files = {
        'pic.jpg': jpeg,
        'pic2.jpg': picture(label='q1-jpeg-2'),
        'pic.png': picture(label='q1-png', fmt='PNG'),
        'fake.jpg': picture(label='q1-not-a-jpeg', fmt='PNG'),                    # a PNG named .jpg: refused by the server (type comes from the bytes)
        'big.jpg': jpeg + b'\x00' * (8 * 1024 * 1024 + 700000 - len(jpeg)),    # a real JPEG plus padding: 8.7 MiB, over the 8 MiB limit
        'reel.mp4': movie(seconds=12),
        'li-video.mp4': movie(seconds=20, mdat_bytes=9 * 1000 * 1000),         # about 9 MB: LinkedIn is told to send 3 parts of 4 MiB
        'short.mp4': movie(seconds=1),
        'long.mp4': movie(seconds=1200),                                        # 20 minutes by its header: over Instagram's 15
        'clip.mov': movie(seconds=12, brand=b'qt  '),
        'huge.mp4': movie(seconds=30, mdat_bytes=31 * 1024 * 1024),            # over the 30 MB video limit of this rehearsal
        'note.gif': b'GIF89a' + b'\x00' * 40,
    }
    manifest = {}
    for name, data in files.items():
        path = os.path.join(folder, name)
        with open(path, 'wb') as handle:
            handle.write(data)
        manifest[name] = {'path': path, 'bytes': len(data), 'sha256': hashlib.sha256(data).hexdigest()}
    return manifest


if __name__ == '__main__':
    target = sys.argv[1] if len(sys.argv) > 1 else '.'
    for name, info in make_all(target).items():
        print(f"{name:14s} {info['bytes']:>10d} bytes  sha256 {info['sha256'][:16]}")
