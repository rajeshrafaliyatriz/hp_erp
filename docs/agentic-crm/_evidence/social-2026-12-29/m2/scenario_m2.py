"""YouTube in the composer (track M2), laptop widths only: 1440, 1280, 1024. The API is answered by page.route fixtures (nothing reaches a real backend). Usage: python scenario_m2.py [state ...]"""
import os
import sys
sys.path.insert(0, r'C:\Users\MILAN\AppData\Local\Temp\claude\c--Users-MILAN-Downloads-hp-erp\8d09326b-a769-4256-9619-a4b42a033709\scratchpad\c2')
import common
from playwright.sync_api import sync_playwright

# the clone's own dev server, and the evidence folder of this track
common.BASE = 'http://localhost:3120/social-harness/composer'
common.EVIDENCE = r'C:\Users\MILAN\Downloads\hp_erp\Docs\agentic-crm\_evidence\social-2026-12-29\m2'
common.CORS['access-control-allow-origin'] = 'http://localhost:3120'
common.ACCOUNTS[5] = ('youtube', 'Triz Academy Channel')
from common import new_page, open_harness, shot, shot_element, SCRATCH

MEDIA = os.path.join(SCRATCH, 'media')
DESCRIPTION = ("A walk through our school: the labs, the library and the playground.\n\nCome to the open day on Saturday 16 January, 10 am to 1 pm, and meet our teachers.\n\n"
               "Bring your child, bring your questions. Tea and snacks are on us.")
TITLE = 'Open day 2027: a walk through our school'
YT, FB, IG, LI = 'YouTube Channel', 'Facebook Page', 'Instagram Professional account', 'LinkedIn Company page'


class Api(common.Api):
    """The server of these checks: it also keeps the title and the answer about children, as the real one does."""

    def post_json(self, post_id, fields, files, status='draft'):
        post = super().post_json(post_id, fields, files, status)
        title = (fields.get('title') or [''])[0].strip()
        post['title'] = title or None
        post['made_for_kids'] = (fields.get('made_for_kids') or ['0'])[0] == '1'
        return post


def choose(page, *labels):
    for label in labels:
        page.locator('label', has_text=label).click()


def make_page(p, width, height, query, api=None):
    browser, context, page, api = new_page(p, width, height, api=api or Api())
    open_harness(page, query)
    return browser, page, api


def fill_youtube(page, title=TITLE, clip='clip.mp4'):
    page.fill('textarea', DESCRIPTION)
    page.set_input_files('input[type="file"]', os.path.join(MEDIA, clip))
    page.wait_for_timeout(1500)
    page.locator('[data-section="youtube"] input[type="text"]').fill(title)
    page.get_by_role('button', name='Tomorrow 9:00 am').click()


def state_composer(p):
    """The whole composer for a YouTube video at the three laptop widths."""
    for width, height in ((1440, 900), (1280, 800), (1024, 768)):
        browser, page, api = make_page(p, width, height, 'as=admin&post=none&accounts=four')
        choose(page, YT)
        fill_youtube(page)
        page.wait_for_timeout(500)
        print(shot(page, 'm2-youtube-composer-%d.png' % width))
        browser.close()


def state_empty_checks(p):
    """Only the channel chosen: what is still missing, and where."""
    browser, page, api = make_page(p, 1440, 900, 'as=admin&post=none&accounts=four')
    choose(page, YT)
    page.fill('textarea', DESCRIPTION)
    page.get_by_role('button', name='Tomorrow 9:00 am').click()
    page.wait_for_timeout(400)
    print(shot(page, 'm2-youtube-empty-checks-1440.png'))
    browser.close()


def state_photo_refused(p):
    """A photo chosen while YouTube is the only channel: refused at once, in the media section."""
    browser, page, api = make_page(p, 1440, 900, 'as=admin&post=none&accounts=four')
    choose(page, YT)
    page.set_input_files('input[type="file"]', os.path.join(SCRATCH, 'media', 'photo.jpg'))
    page.wait_for_timeout(500)
    print(page.locator('[data-section="media"]').inner_text().replace('\n', ' / ')[:300])
    print(shot_element(page, '[data-section="media"]', 'm2-youtube-photo-refused-1440.png'))
    browser.close()


def state_title_problems(p):
    """A title that is too long, then one with < in it."""
    browser, page, api = make_page(p, 1440, 900, 'as=admin&post=none&accounts=four')
    choose(page, YT)
    box = page.locator('[data-section="youtube"] input[type="text"]')
    box.fill('x' * 112)
    page.wait_for_timeout(300)
    print(shot_element(page, '[data-section="youtube"]', 'm2-youtube-title-too-long-1440.png'))
    box.fill('Open <day>')
    page.wait_for_timeout(300)
    print(shot_element(page, '[data-section="youtube"]', 'm2-youtube-title-brackets-1440.png'))
    browser.close()


def state_mixed(p):
    """A video to all four networks: the four previews and one list of checks."""
    browser, page, api = make_page(p, 1440, 900, 'as=admin&post=none&accounts=four')
    choose(page, FB, IG, LI, YT)
    fill_youtube(page)
    page.get_by_role('tab', name='YouTube').click()
    page.wait_for_timeout(500)
    print(shot(page, 'm2-youtube-all-networks-1440.png'))
    page.get_by_role('radio', name='Yes').check()
    print('kids answer after the click:', page.get_by_role('radio', name='Yes').is_checked())
    browser.close()


def state_edit(p):
    """A saved YouTube draft opened for editing: the title and the answer come back."""
    browser, page, api = make_page(p, 1440, 900, 'as=admin&post=youtube&accounts=four')
    print('title box:', page.locator('[data-section="youtube"] input[type="text"]').input_value(), '| No checked:', page.get_by_role('radio', name='No').is_checked())
    print(shot(page, 'm2-youtube-edit-1440.png'))
    browser.close()


def state_send(p):
    """Schedule, then publish now (a video is queued by the server's clock): the title and the answer travel with the post."""
    api = Api()
    browser, page, api = make_page(p, 1440, 900, 'as=admin&post=none&accounts=youtube', api=api)
    choose(page, YT)
    fill_youtube(page)
    page.get_by_role('radio', name='Yes').check()
    page.get_by_role('button', name='Schedule post').click()
    page.wait_for_timeout(1200)
    create = [c for c in api.calls if c['method'] == 'POST' and c['path'].startswith('posts') and 'fields' in c][0]
    print('sent title:', create['fields'].get('title'), '| made_for_kids:', create['fields'].get('made_for_kids'), '| files:', list(create['files']))
    print(shot(page, 'm2-youtube-scheduled-1440.png', full=False))
    browser.close()
    api = Api()
    api.release_mode = 'queued'
    browser, page, api = make_page(p, 1440, 900, 'as=admin&post=none&accounts=youtube', api=api)
    choose(page, YT)
    fill_youtube(page)
    page.locator('label', has_text='Publish now').click()
    page.get_by_role('button', name='Publish now').click()
    page.wait_for_timeout(400)
    page.locator('[role="alertdialog"]').get_by_role('button', name='Publish now').click()
    page.wait_for_timeout(1200)
    print(shot(page, 'm2-youtube-queued-1440.png', full=False))
    browser.close()


def state_waiting(p):
    """A post that is WAITING for approval is released by an administrator in one step: the approver's hash goes with the release."""
    api = Api()
    browser, page, api = make_page(p, 1440, 900, 'as=admin&post=waiting&accounts=four', api=api)
    seeded = api.post_json(44, {'connector_ids[]': ['1', '2'], 'message': ['Open day']}, {}, status='pending_approval')
    seeded['content_hash'] = 'hash-41'
    page.get_by_role('button', name='Tomorrow 9:00 am').click()
    page.get_by_role('button', name='Schedule post').click()
    page.wait_for_timeout(1000)
    release = [c for c in api.calls if c['path'].endswith('/release')][-1]
    print('release body:', release['body'])
    browser.close()


STATES = {name[6:]: fn for name, fn in globals().items() if name.startswith('state_')}

if __name__ == '__main__':
    wanted = sys.argv[1:] or list(STATES)
    with sync_playwright() as p:
        for name in wanted:
            print('==', name)
            STATES[name](p)
