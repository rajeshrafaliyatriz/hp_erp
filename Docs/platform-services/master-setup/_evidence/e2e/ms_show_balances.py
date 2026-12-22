import sys
from ms_api import call
for who in sys.argv[1:]:
    s, r = call(who, 'GET', '/api/leave/balances')
    print(who, {t['leave_type']: (t['total'], t['used'], t['remaining']) for t in r['data']['leave_types']})
