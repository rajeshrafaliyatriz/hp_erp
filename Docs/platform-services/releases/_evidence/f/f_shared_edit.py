"""
Track F: the additive lines in the five shared files of g2gv0, applied in one pass at the very end.

Each file is read as bytes, an anchor that must be present exactly once is found, the new text is put in with the file's OWN line endings (registry.ts and the launcher are CRLF, the rest LF),
and the file is written back at once. Nothing else is touched: every other byte of the file, including other sessions' uncommitted lines, is preserved. Run with `python -I`.
"""
import sys

ROOT = "C:/Users/MILAN/Downloads/g2gv0/"


def edit(path, steps):
    raw = open(ROOT + path, "rb").read()
    crlf = b"\r\n" in raw
    nl = "\r\n" if crlf else "\n"
    text = raw.decode("utf-8")
    for anchor, new in steps:
        anchor = anchor.replace("\n", nl)
        new = new.replace("\n", nl)
        count = text.count(anchor)
        if count != 1:
            sys.exit(f"{path}: the anchor is present {count} times, expected once:\n{anchor!r}")
        text = text.replace(anchor, new, 1)
    open(ROOT + path, "wb").write(text.encode("utf-8"))
    print(f"{path}: written ({'CRLF' if crlf else 'LF'})")


# 1. The registry entry, immediately before What's coming.
edit("packages/platform-services-core/src/registry.ts", [(
    "  {\n    id: 'platform.whats-coming',\n",
    """  {
    /*
     * What changed in each version of the product, for everybody, and the place where platform owners write it. Reading needs no right of its own: the server leaves out every change and
     * doc that belongs to a module the person cannot open, so there is nothing to gate here. It is not a tile of any module's strip: it is about the whole product.
     */
    id: 'platform.releases',
    slug: 'releases',
    name: 'Releases',
    section: 'setup',
    icon: 'ScrollText',
    purpose: 'See what changed in each version of the product, which modules it touches, and read the docs of that version.',
    whyCentral:
      'A product that changes every week needs one place that says what changed and what to do about it. Notes kept inside each module would be written, found and kept up to date in a different way in every one.',
    todayInG2g:
      'One page. The current version comes first, then earlier and upcoming ones. Each version lists its changes by type (new features, improvements, fixes, security, deprecated, removed) with the module each belongs to, says when an administrator has to do something, and has docs of its own. A person sees only the changes and docs of modules they can open. Search finds a change or a doc in any version. Platform owners write releases and their docs in an editor, schedule or publish them, and can withdraw one with a reason.',
    toBuild: [],
    status: 'live',
    destination: { kind: 'own-route', href: '/platform-services/releases' },
    phase: 3,
  },
  {
    id: 'platform.whats-coming',
""",
)])

# 2. The glyph.
edit("lib/platform/icons.tsx", [
    ("  Network,\n  ShieldCheck,\n", "  Network,\n  ScrollText,\n  ShieldCheck,\n"),
    ("  'platform-administration': LayoutDashboard,\n  'whats-coming': MapIcon,\n", "  'platform-administration': LayoutDashboard,\n  releases: ScrollText,\n  'whats-coming': MapIcon,\n"),
])

# 3. The tile needs no right.
edit("components/shell/gtg-platform-services-launcher.tsx", [(
    "      return true\n    case 'workflow':\n",
    """      return true
    case 'releases':
      // Reading releases needs no right of its own: the server leaves out every change and doc of a module the person cannot open, so a person with nothing to read sees a plain sentence.
      return true
    case 'workflow':
""",
)])

# 4. The pinned launcher test: the column cap goes from eight to nine (as Master setup raised it from seven to eight), and a person with no right now sees two tiles.
edit("lib/ui-regression/platform-launcher-panel.test.tsx", [
    (
        "    // Eight, not seven, since Master setup joined the Setup column (Master Setup plan, decision D8): the AI list beside it is still cut 7 + 6 and the panel is still two columns.\n"
        "    assert.ok(expected.length === 2 && expected.every((n) => n >= 1 && n <= 8), `${expected} rows: no column of the platform section is taller than eight`)\n",
        "    // Nine, not eight, since Releases joined the Setup column (Releases effort, 23 Dec 2026); it was eight, not seven, when Master setup joined it (Master Setup plan, decision D8). The AI list beside it is still cut 7 + 6 and the panel is still two columns.\n"
        "    assert.ok(expected.length === 2 && expected.every((n) => n >= 1 && n <= 9), `${expected} rows: no column of the platform section is taller than nine`)\n",
    ),
    (
        "  it('gives a person with no Platform Services right one tile, Onboarding, and the panel draws it', async () => {\n",
        "  it('gives a person with no Platform Services right two tiles, Onboarding and Releases, and the panel draws them', async () => {\n",
    ),
    (
        "    assert.deepEqual(columns.map((column) => column.labels), [['Onboarding']])\n",
        "    assert.deepEqual(columns.map((column) => column.labels), [['Onboarding', 'Releases']])\n",
    ),
    (
        "    assert.ok(k.one('button[title=\"Onboarding\"]'), 'the tile is on the page')\n    assert.equal(k.all('button[title]').length, 1, 'and it is the only one')\n",
        "    assert.ok(k.one('button[title=\"Onboarding\"]'), 'the Onboarding tile is on the page')\n    assert.ok(k.one('button[title=\"Releases\"]'), 'and so is the Releases tile')\n    assert.equal(k.all('button[title]').length, 2, 'and they are the only two')\n",
    ),
])

# 5. The pinned registry test: a person with no right now sees Onboarding and Releases.
edit("lib/platform/registry-onboarding.test.tsx", [
    (
        "  it('draws Onboarding for a person with no Platform Services right at all, and nothing else of the platform column', async () => {\n",
        "  it('draws Onboarding and Releases for a person with no Platform Services right at all, and nothing else of the platform column', async () => {\n",
    ),
    (
        "    assert.deepEqual(visible(NO_RIGHTS), ['Onboarding'])\n",
        "    assert.deepEqual(visible(NO_RIGHTS), ['Onboarding', 'Releases'])\n",
    ),
    (
        "    assert.equal(asksFor('onboarding'), true)\n    assert.equal(asksFor('onboarding', ALL_RIGHTS), true)\n",
        "    assert.equal(asksFor('onboarding'), true)\n    assert.equal(asksFor('onboarding', ALL_RIGHTS), true)\n    assert.equal(asksFor('releases'), true, 'reading releases needs no right: the server leaves out what the person may not open')\n    assert.equal(asksFor('releases', ALL_RIGHTS), true)\n",
    ),
])
print("done")
