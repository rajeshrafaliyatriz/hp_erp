from ms_api import call, ms, short
s, d = ms('a_admin', 'GET', '/areas/leave.policy')
lwp = {t['name']: t['id'] for t in d['data']['pickers']['leave_types']}['Leave Without Pay']
s, r = call('a_meera', 'POST', '/api/leave/requests', {'leave_type_id': lwp, 'day_type': 'full', 'from_date': '2026-11-23', 'to_date': '2026-11-27', 'comment': 'unpaid, ms e2e'})
print('apply', s, short(r, 200)); lid = (r.get('data') or {}).get('id') or r.get('id')
s, r = call('a_admin', 'POST', f'/api/leave/requests/{lid}/decision', {'status': 'approved_lwp', 'comment': 'approved as unpaid'})
print('decide approved_lwp', s, short(r, 160))
