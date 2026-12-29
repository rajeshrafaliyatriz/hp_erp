// Realistic fixture data for the Social Media Publishing workspace (track C1). No network, no real account: this only produces JSON that the Playwright route handlers answer with.
// Usage:  node fixtures.mjs 2026-12-29T09:00:00Z   -> prints { accounts, posts } built around that "now" (all clock times are Asia/Kolkata, the owner's zone).
// The same builder is imported by harness.py through the JSON it prints, so the screenshots and the replay always use the same posts.

const IST = 330 // minutes east of UTC
const FB = 'facebook_page'
const IG = 'instagram_business'
const LI = 'linkedin'
const YT = 'youtube'
const ACCOUNT_IDS = { [FB]: 11, [LI]: 12, [IG]: 13, [YT]: 14 }
const ACCOUNT_NAMES = { [FB]: 'Acme Academy', [LI]: 'Acme Learning', [IG]: 'acme.academy', [YT]: 'Acme Channel' }

const capabilities = (platform) => platform === YT ? ({
  text: false, image: false, video: true, link: true, max_chars: 3000, image_types: [], video_types: ['video/mp4'], min_video_seconds: null, max_video_seconds: null,
  title: { required: true, max_chars: 100 }, made_for_kids: true,
}) : ({
  text: platform !== IG, image: true, video: true, link: platform !== IG, max_chars: platform === IG ? 2200 : 3000,
  image_types: platform === IG ? ['image/jpeg'] : ['image/jpeg', 'image/png'], video_types: ['video/mp4', 'video/quicktime'],
  min_video_seconds: platform === FB ? null : 3, max_video_seconds: platform === FB ? 14400 : platform === IG ? 900 : 1800,
})

export function buildFixtures(nowIso) {
  const now = new Date(nowIso)
  const istNow = new Date(now.getTime() + IST * 60000)
  const midnight = Date.UTC(istNow.getUTCFullYear(), istNow.getUTCMonth(), istNow.getUTCDate()) - IST * 60000
  const at = (days, time) => {
    const [h, m] = time.split(':').map(Number)
    return new Date(midnight + days * 86400000 + (h * 60 + m) * 60000).toISOString()
  }
  const inDays = (days) => new Date(now.getTime() + days * 86400000).toISOString()

  const accounts = [
    { id: 11, platform: FB, name: 'Acme Academy', account_name: 'Acme Academy', ready: true, publish_status: 'granted', publish_error: null, publish_expires_at: inDays(58), needs_reconnect: false, capabilities: capabilities(FB) },
    { id: 12, platform: LI, name: 'Acme Learning', account_name: 'Acme Learning', ready: true, publish_status: 'granted', publish_error: null, publish_expires_at: inDays(5), needs_reconnect: true, capabilities: capabilities(LI) },
    { id: 14, platform: YT, name: 'Acme Channel', account_name: 'Acme Channel', ready: true, publish_status: 'granted', publish_error: null, publish_expires_at: inDays(40), needs_reconnect: false, capabilities: capabilities(YT) },
    { id: 13, platform: IG, name: 'acme.academy', account_name: 'acme.academy', ready: false, publish_status: 'expired', publish_error: 'The permission to publish ended.', publish_expires_at: inDays(-3), needs_reconnect: true, capabilities: capabilities(IG) },
  ]

  const people = { 1: 'Alex Rao', 2: 'Priya Nair', 9: 'Maya Shah' }
  const posts = []
  let nextTarget = 1

  // spec: [id, status, dayOffset|null, 'HH:MM'|null, platforms, message, extra]
  const specs = [
    [1, 'published', -19, '09:30', [FB, LI], 'Admissions for the 2027 batch are open. Book a campus visit this Saturday and meet our faculty in person.', { image: true, by: 9 }],
    [2, 'published', -16, '18:00', [FB, IG, LI], 'Our students won the state robotics challenge. Proud of every one of them, and of the mentors who stayed late all term.', { image: true, by: 2 }],
    [3, 'published', -14, '11:00', [LI], 'We are hiring a placement coordinator. Details and how to apply are in the link.', { link: 'https://acme.example/careers/placement-coordinator', by: 9 }],
    [4, 'published', -12, '10:00', [FB, IG], 'Open day photos are up. Find yourself in the album and tag a friend.', { image: true, by: 9 }],
    [5, 'published', -10, '19:00', [FB], 'A walk through our new science lab, with the teachers who designed it.', { video: true, by: 2 }],
    [6, 'published', -8, '09:00', [LI], 'Five things employers look for in a fresher: a short read from our placement head.', { by: 9 }],
    [7, 'published', -6, '12:30', [FB, IG, LI], 'Winter break notice: the campus is closed from 24 to 31 December. Classes resume on 4 January.', { by: 2 }],
    [8, 'published', -5, '17:00', [IG], 'Lab day highlights.', { image: true, by: 9 }],
    [9, 'failed', -4, '10:30', [FB, LI], 'Alumni meet 2027: save the date! Registration opens next week.', { by: 9, failedPlatform: LI, errorCode: 'token_expired', error: 'The permission to publish ended. Publishing for this account has to be renewed.' }],
    [10, 'needs_check', -2, '11:00', [FB, IG], 'Scholarship test results are out. Check your result on the student portal.', { by: 2, doubtPlatform: IG }],
    [11, 'publishing', 0, 'now', [FB, LI], 'Live now: our principal talks about the new curriculum and answers your questions.', { by: 9 }],
    [12, 'scheduled', 1, '10:30', [FB, IG, LI], 'Admissions close on 15 January. Last chance to apply for the 2027 batch: the link is below.', { image: true, link: 'https://acme.example/admissions', by: 9 }],
    [13, 'scheduled', 2, '09:00', [LI], 'Webinar: how to choose a career after Class 12. Thursday, 6 pm. Free for everyone.', { by: 2 }],
    [14, 'scheduled', 3, '09:00', [FB], 'Good morning! Today\'s tip: plan your study week on Sunday evening.', { by: 9 }],
    [15, 'scheduled', 3, '12:00', [IG], 'Lab day: what our students built this week.', { image: true, by: 9 }],
    [16, 'scheduled', 3, '15:30', [FB, LI], 'Parent-teacher meeting on Saturday. Please confirm your slot with the class teacher.', { by: 2 }],
    [17, 'scheduled', 3, '18:00', [LI], 'Meet our faculty: Dr. Rao on teaching with projects instead of tests.', { video: true, by: 9 }],
    [18, 'scheduled', 3, '20:00', [FB, IG], 'Evening quiz tonight at 8! Answer in the comments.', { by: 2 }],
    [19, 'scheduled', 6, '10:00', [FB, IG, LI], 'Republic Day celebrations at the campus: flag hoisting at 8 am, everyone welcome.', { by: 9 }],
    [20, 'scheduled', 8, '11:00', [FB], 'Our library now opens until 9 pm on weekdays.', { by: 2 }],
    [21, 'scheduled', 12, '09:30', [LI], 'Alumni spotlight: from our first batch to a founder. Read her story.', { by: 9 }],
    [22, 'scheduled', 15, '10:00', [FB, LI], 'Sports day is on the 15th. Volunteers, please sign up at the front desk.', { by: 2 }],
    [23, 'approved', 4, '09:00', [FB, LI], 'Tips for the board exams from our toppers. Share with a friend who is preparing.', { by: 9, planned: true }],
    [24, 'approved', 10, '14:00', [IG], 'A day in the life of a first-year student.', { image: true, by: 2, planned: true }],
    [25, 'pending_approval', 5, '16:00', [FB], 'Counselling sessions are open for parents. Book a slot this week.', { by: 9, planned: true }],
    [26, 'pending_approval', 7, '10:00', [LI, FB], 'Our placement report 2026 is ready. Highlights: 92 per cent placed, average package up 14 per cent.', { by: 9, planned: true }],
    [27, 'pending_approval', 14, '09:00', [FB, IG], 'Spring semester begins. Welcome back, everyone!', { by: 2, planned: true }],
    [28, 'draft', 2, '14:00', [FB], 'Idea: a reel about how our students use the maker space after class.', { by: 9, planned: true }],
    [29, 'draft', 16, '11:00', [LI], 'Draft: panel on careers in data and AI, with three alumni.', { by: 9, planned: true }],
    [30, 'draft', 20, '10:00', [FB, IG, LI], 'Draft: our founders\' day message.', { by: 2, planned: true }],
    [31, 'draft', null, null, [FB], 'Idea: a short video on a day in the life of a student.', { by: 9 }],
    [32, 'pending_approval', null, null, [LI], 'Our teachers\' day wishes: a thank-you to every educator.', { by: 2 }],
    [33, 'approved', null, null, [FB, IG], 'Back to school: welcome message from the principal.', { image: true, by: 9 }],
    [34, 'draft', -3, '10:00', [FB], 'Draft that was never sent: festival greetings.', { by: 9, planned: true }],
    [40, 'scheduled', 2, '17:00', [YT], 'A short film about teaching with projects instead of tests. Dr. Rao explains how his class works.', { video: true, by: 9, title: 'Meet our faculty: Dr. Rao on teaching with projects', kids: false }],
    [41, 'published', -6, '16:00', [YT, FB], 'A tour of the new science lab, with the teachers who designed it. Made for our youngest students.', { video: true, by: 2, title: 'A walk through our new science lab', kids: true }],
    [42, 'pending_approval', 6, '11:00', [YT], 'What to expect on open day: where to park, who to meet, what to ask.', { video: true, by: 9, planned: true, title: 'Open day 2027: what to expect', kids: false }],
    [43, 'failed', -3, '12:00', [YT, LI], 'Placement season starts. A short guide for final-year students.', { video: true, by: 2, title: 'Placement season: a guide for final-year students', kids: false, failedPlatform: YT, errorCode: 'permission', error: 'The channel did not allow this upload. Check the channel permissions on YouTube.' }],
    [45, 'draft', null, null, [YT], 'A student shows a day on campus, from the first bell to the last.', { video: true, by: 9, title: 'A day on campus: a student vlog', kids: false }],
    [44, 'draft', 9, '10:00', [YT, FB, IG, LI], 'A message from our principal on Founders Day, for every network.', { video: true, by: 9, planned: true, title: 'Founders Day: a message from our principal', kids: false }],
  ]

  for (const [id, status, day, time, platforms, message, extra] of specs) {
    const when = time === null ? null : time === 'now' ? new Date(now.getTime() - 2 * 60000).toISOString() : at(day, time)
    const decided = ['scheduled', 'publishing', 'published', 'failed', 'needs_check'].includes(status)
    const dated = status === 'approved' || status === 'pending_approval' || status === 'draft'
    const targets = platforms.map((platform) => {
      const base = { id: nextTarget++, connector_id: ACCOUNT_IDS[platform], platform, account_name: ACCOUNT_NAMES[platform], status: 'pending', permalink: null, published_at: null, error: null, error_code: null, attempts: 0, next_attempt_at: null }
      if (status === 'published') return { ...base, status: 'published', published_at: when, permalink: `https://example.test/${platform}/post-${id}` }
      if (status === 'publishing') return platform === FB ? { ...base, status: 'publishing', attempts: 1 } : base
      if (status === 'failed') return platform === extra.failedPlatform ? { ...base, status: 'failed', attempts: 1, error: extra.error, error_code: extra.errorCode } : { ...base, status: 'published', published_at: when, permalink: `https://example.test/${platform}/post-${id}` }
      if (status === 'needs_check') return platform === extra.doubtPlatform ? { ...base, status: 'needs_check', attempts: 1, error: 'The network did not confirm the post. Check the account.', error_code: 'interrupted' } : { ...base, status: 'published', published_at: when, permalink: `https://example.test/${platform}/post-${id}` }
      return base
    })
    const locked = status === 'publishing' || status === 'published' || targets.some((t) => ['publishing', 'published', 'needs_check'].includes(t.status))
    const media = extra.video
      ? { kind: 'video', url: 'https://media.fixtures.test/video.mp4', mime: 'video/mp4', size: 6_400_000, width: 1280, height: 720, duration_ms: 42_000 }
      : extra.image ? { kind: 'image', url: `https://media.fixtures.test/post-${id}.jpg`, mime: 'image/jpeg', size: 820_000, width: 1600, height: 900, duration_ms: null } : null
    const createdAt = new Date(new Date(when ?? now).getTime() - 4 * 86400000).toISOString()
    posts.push({
      id, message, title: extra.title ?? null, made_for_kids: extra.kids ?? false, link_url: extra.link ?? null, image_url: media?.kind === 'image' ? media.url : null, media, status, content_hash: `hash-${id}`, decision_note: null,
      created_by: extra.by, created_by_name: people[extra.by], approved_by_name: decided || status === 'approved' ? 'Alex Rao' : null, approved_at: decided || status === 'approved' ? new Date(new Date(createdAt).getTime() + 86400000).toISOString() : null,
      scheduled_for: decided ? when : null, planned_for: dated && when ? when : null, created_at: createdAt, updated_at: createdAt,
      targets, deletable: !(decided || status === 'approved'), locked,
    })
  }
  return { accounts, posts, people }
}

if (process.argv[1] && process.argv[1].endsWith('fixtures.mjs')) {
  process.stdout.write(JSON.stringify(buildFixtures(process.argv[2] ?? new Date().toISOString())))
}
