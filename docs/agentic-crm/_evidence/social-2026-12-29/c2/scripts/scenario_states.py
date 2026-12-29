"""Many states of the composer, one screenshot each, in a fresh page every time. Usage: python scenario_states.py [state ...] (no argument = all)."""
import sys, os
sys.path.insert(0, r'C:\Users\MILAN\AppData\Local\Temp\claude\c--Users-MILAN-Downloads-hp-erp\8d09326b-a769-4256-9619-a4b42a033709\scratchpad\c2')
from playwright.sync_api import sync_playwright
from common import *

MEDIA = os.path.join(SCRATCH, 'media')
TEXT = ("Open day is on Saturday 16 January, 10 am to 1 pm.\n\nCome and meet our teachers, see the labs and the library, and ask us anything about next year.\n\n"
        "Bring your child, bring your questions. Tea and snacks are on us.\n\n#OpenDay #Admissions2027")
LONG = ('Our open day is the best way to see the school at work. ' * 60)[:2400]
FB, IG, LI = 'Facebook Page', 'Instagram Professional account', 'LinkedIn Company page'


def choose(page, *labels):
    for label in labels:
        page.locator('label', has_text=label).click()


def state_instagram_blocked(p):
    browser, context, page, api = new_page(p, 1440, 900)
    open_harness(page, 'as=admin&post=none')
    choose(page, IG)
    page.fill('textarea', TEXT)
    page.get_by_role('button', name='Tomorrow 9:00 am').click()
    page.get_by_role('tab', name='Instagram').click()
    page.wait_for_timeout(400)
    print(shot(page, 'b-instagram-no-media-blocked-1440.png'))
    browser.close()


def state_long_text(p):
    browser, context, page, api = new_page(p, 1440, 900)
    open_harness(page, 'as=admin&post=none&accounts=all')
    choose(page, IG, LI)
    page.fill('textarea', LONG)
    page.set_input_files('input[type="file"]', os.path.join(MEDIA, 'photo.jpg'))
    page.wait_for_timeout(700)
    page.get_by_role('button', name='Next Monday 9:00 am').click()
    print(shot(page, 'c-text-2400-instagram-linkedin-1440.png'))
    browser.close()


def state_long_video(p):
    browser, context, page, api = new_page(p, 1440, 900)
    open_harness(page, 'as=admin&post=none&accounts=all&probe=long')
    choose(page, FB, IG, LI)
    page.fill('textarea', TEXT)
    page.set_input_files('input[type="file"]', os.path.join(MEDIA, 'clip.mp4'))
    page.wait_for_timeout(1500)
    page.get_by_role('button', name='Tomorrow 9:00 am').click()
    print(shot(page, 'd-video-too-long-1440.png'))
    browser.close()


def state_short_video(p):
    browser, context, page, api = new_page(p, 1440, 900)
    open_harness(page, 'as=admin&post=none&accounts=all')
    choose(page, FB, IG, LI)
    page.fill('textarea', TEXT)
    page.set_input_files('input[type="file"]', os.path.join(MEDIA, 'short.mp4'))
    page.wait_for_timeout(1500)
    print(shot(page, 'd2-video-1-second-1440.png'))
    browser.close()


def state_upload_progress(p):
    browser, context, page, api = new_page(p, 1440, 900)
    open_harness(page, 'as=admin&post=none&stub=upload')
    choose(page, FB)
    page.fill('textarea', TEXT)
    page.set_input_files('input[type="file"]', os.path.join(MEDIA, 'photo.jpg'))
    page.wait_for_timeout(700)
    page.get_by_role('button', name='Save draft').click()
    page.wait_for_timeout(700)
    print(shot(page, 'e-upload-in-progress-1440.png'))
    page.get_by_role('button', name='Cancel upload').click()
    page.wait_for_timeout(600)
    print(shot(page, 'e2-upload-cancelled-1440.png'))
    browser.close()


def state_refused_upload(p):
    browser, context, page, api = new_page(p, 1440, 900)
    api.create_mode = 'too_large'
    open_harness(page, 'as=admin&post=none')
    choose(page, FB)
    page.fill('textarea', TEXT)
    page.set_input_files('input[type="file"]', os.path.join(MEDIA, 'clip.mp4'))
    page.wait_for_timeout(1200)
    page.get_by_role('button', name='Save draft').click()
    page.wait_for_timeout(900)
    print(shot(page, 'f-upload-refused-413-1440.png'))
    api.create_mode = 'refuse'
    page.get_by_role('button', name='Save draft').click()
    page.wait_for_timeout(900)
    print(shot(page, 'f2-upload-refused-422-1440.png'))
    browser.close()


def state_writer(p):
    browser, context, page, api = new_page(p, 1440, 900)
    open_harness(page, 'as=writer&post=none')
    choose(page, FB, IG)
    page.fill('textarea', TEXT)
    page.set_input_files('input[type="file"]', os.path.join(MEDIA, 'photo.jpg'))
    page.wait_for_timeout(700)
    page.get_by_role('button', name='Next Monday 9:00 am').click()
    print(shot(page, 'g-writer-1440.png'))
    page.get_by_role('button', name='Submit for approval').click()
    page.wait_for_timeout(900)
    print(shot(page, 'g2-writer-submitted-1440.png'))
    browser.close()


def state_edit_scheduled(p):
    browser, context, page, api = new_page(p, 1440, 900)
    open_harness(page, 'as=admin&post=scheduled')
    print(shot(page, 'h-edit-scheduled-admin-1440.png'))
    browser.close()
    browser, context, page, api = new_page(p, 1440, 900)
    open_harness(page, 'as=writer&post=scheduled')
    print(shot(page, 'h2-edit-scheduled-writer-1440.png'))
    browser.close()


def state_failed(p):
    browser, context, page, api = new_page(p, 1440, 900)
    open_harness(page, 'as=admin&post=failed')
    print(shot(page, 'i-edit-failed-admin-1440.png'))
    browser.close()


def state_publish_result(p):
    for mode, name in (('publish_ok', 'j-published'), ('publish_partial', 'j2-published-partly'), ('publish_fail', 'j3-publish-failed')):
        browser, context, page, api = new_page(p, 1440, 900)
        api.release_mode = mode
        open_harness(page, 'as=admin&post=none&accounts=all')
        choose(page, FB, LI)
        page.fill('textarea', TEXT)
        page.set_input_files('input[type="file"]', os.path.join(MEDIA, 'photo.jpg'))
        page.wait_for_timeout(700)
        page.locator('label', has_text='Publish now').click()
        page.get_by_role('button', name='Publish now').click()
        page.wait_for_timeout(500)
        print(shot(page, 'j0-publish-now-question-1440.png', full=False)) if mode == 'publish_ok' else None
        page.locator('[role="alertdialog"]').get_by_role('button', name='Publish now').click()
        page.wait_for_timeout(1200)
        print(shot(page, '%s-1440.png' % name, full=False))
        browser.close()


def state_queued(p):
    browser, context, page, api = new_page(p, 1440, 900)
    api.release_mode = 'queued'
    open_harness(page, 'as=admin&post=none&accounts=all')
    choose(page, FB, LI)
    page.fill('textarea', TEXT)
    page.set_input_files('input[type="file"]', os.path.join(MEDIA, 'clip.mp4'))
    page.wait_for_timeout(1500)
    page.locator('label', has_text='Publish now').click()
    page.get_by_role('button', name='Publish now').click()
    page.wait_for_timeout(400)
    page.locator('[role="alertdialog"]').get_by_role('button', name='Publish now').click()
    page.wait_for_timeout(1200)
    print(shot(page, 'j4-video-queued-1440.png', full=False))
    browser.close()


def state_past_time(p):
    browser, context, page, api = new_page(p, 1440, 900)
    open_harness(page, 'as=admin&post=none')
    choose(page, FB)
    page.fill('textarea', TEXT)
    page.fill('input[type="date"]', '2026-12-20')
    page.fill('input[type="time"]', '09:00')
    page.wait_for_timeout(400)
    page.locator('[data-section="when"]').scroll_into_view_if_needed()
    print(shot_element(page, '[data-section="when"]', 'r-past-time-when-section.png'))
    page.locator('[data-section="checks"]').scroll_into_view_if_needed()
    print(shot_element(page, '[data-section="checks"]', 'r2-past-time-checks.png'))
    browser.close()


def state_saved_hint(p):
    browser, context, page, api = new_page(p, 1440, 900)
    open_harness(page, 'as=admin&post=none')
    choose(page, FB)
    page.fill('textarea', TEXT)
    page.get_by_role('button', name='Save draft').click()
    page.wait_for_timeout(900)
    print(shot(page, 'r3-saved-draft-with-hint-1440.png', full=False))
    browser.close()


def state_narrow(p):
    browser, context, page, api = new_page(p, 390, 844)
    open_harness(page, 'as=admin&post=none&accounts=all')
    choose(page, FB, LI)
    page.fill('textarea', TEXT)
    page.set_input_files('input[type="file"]', os.path.join(MEDIA, 'photo.jpg'))
    page.wait_for_timeout(700)
    page.get_by_role('button', name='Tomorrow 9:00 am').click()
    print(shot(page, 'k-390-write-step-full.png'))
    page.evaluate('window.scrollTo(0, 0)')
    page.get_by_role('button', name='Preview').click()
    page.wait_for_timeout(500)
    print(shot(page, 'k2-390-preview-step.png', full=False))
    browser.close()


def state_frame(p):
    browser, context, page, api = new_page(p, 1440, 900)
    open_harness(page, 'as=admin&post=none&accounts=all&frame=700')
    choose(page, FB, IG)
    page.fill('textarea', TEXT)
    page.set_input_files('input[type="file"]', os.path.join(MEDIA, 'photo.jpg'))
    page.wait_for_timeout(700)
    print(shot(page, 'l-shell-width-700-write-step.png', full=False))
    page.get_by_role('button', name='Preview').click()
    page.wait_for_timeout(500)
    print(shot(page, 'l2-shell-width-700-preview-step.png', full=False))
    browser.close()


def state_dark(p):
    browser, context, page, api = new_page(p, 1440, 900, scheme='dark')
    page.add_init_script("localStorage.setItem('gtg-theme', 'dark'); document.documentElement.classList.add('dark')")
    open_harness(page, 'as=admin&post=none&accounts=all')
    page.evaluate("document.documentElement.classList.add('dark')")
    choose(page, FB, IG)
    page.fill('textarea', TEXT)
    page.set_input_files('input[type="file"]', os.path.join(MEDIA, 'photo.jpg'))
    page.wait_for_timeout(700)
    page.get_by_role('button', name='Tomorrow 9:00 am').click()
    print(shot(page, 'm-dark-1440.png'))
    browser.close()


def state_expiring(p):
    browser, context, page, api = new_page(p, 1440, 900)
    open_harness(page, 'as=admin&post=none&accounts=expiring')
    choose(page, IG)
    print(shot(page, 'n-account-expiring-1440.png', full=False))
    browser.close()


def state_refused_several(p):
    """The server lists every rule the post breaks: all of them are shown in the bar at the bottom, at a wide and a narrow screen; one rule alone is shown as a plain sentence."""
    for width, height, mode, name in ((1440, 900, 'refuse_many', 's-refused-several-1440.png'), (390, 844, 'refuse_many', 's2-refused-several-390.png'), (1440, 900, 'refuse_one', 's3-refused-one-1440.png')):
        browser, context, page, api = new_page(p, width, height)
        api.release_mode = mode
        open_harness(page, 'as=admin&post=none&accounts=all')
        choose(page, FB, IG, LI)
        page.fill('textarea', TEXT)
        page.set_input_files('input[type="file"]', os.path.join(MEDIA, 'clip.mp4'))
        page.wait_for_timeout(1500)
        page.get_by_role('button', name='Tomorrow 9:00 am').click()
        page.get_by_role('button', name='Schedule post').click()
        page.wait_for_timeout(900)
        alert = page.locator('[role="alert"]').first
        print(name, '| alert text:', alert.inner_text().replace('\n', ' / ')[:400], '| list items:', page.locator('[role="alert"] li').count(), '| page errors:', page.errors)
        print(shot(page, name, full=False))
        browser.close()


STATES = {name[6:]: fn for name, fn in globals().items() if name.startswith('state_')}

if __name__ == '__main__':
    wanted = sys.argv[1:] or list(STATES)
    with sync_playwright() as p:
        for name in wanted:
            print('==', name)
            STATES[name](p)
