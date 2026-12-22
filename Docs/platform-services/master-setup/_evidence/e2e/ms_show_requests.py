import sys
from ms_api import call
for who in sys.argv[1:]:
    s, r = call(who, 'GET', '/api/leave/requests?per_page=50')
    print(who, [(x['id'], x['leave_type'], x['status'], x['from_date'], x['to_date'], x['days']) for x in r['data']])
