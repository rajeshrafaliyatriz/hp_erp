#!/bin/bash
# Runs one UI-check scenario against DEV: starts the backend (127.0.0.1:8000) and the front end (localhost:3001, never 3000), runs the browser check,
# removes every row the check could have left behind, and stops ONLY the servers it started.
#
#   UI_EMAIL=demo.branch1.admin@g2g-demo.example UI_PW=<the demo password> bash docs/organization-structure/_check/run-ui-check.sh step7
#
# The demo accounts live on DEV only (tenant 19 = "G2G Demo Branch 1"). Nothing here touches db3/live.
SCENARIO=${1:?scenario name, e.g. step7}
HERE="$(cd "$(dirname "$0")" && pwd)"
HP="$(cd "$HERE/../../.." && pwd)"
FRONT=/c/Users/MILAN/Downloads/g2gv0
cd "$HP" || exit 1

listening() { netstat -ano | grep -E "[:.]$1 .*LISTENING" | head -1; }
killport() { local pid; pid=$(netstat -ano | grep -E "[:.]$1 .*LISTENING" | awk '{print $NF}' | head -1); [ -n "$pid" ] && taskkill //PID "$pid" //F >/dev/null 2>&1; }

cleanup_rows() {
  php artisan tinker --execute="
\$uids = DB::table('tbluser')->where('sub_institute_id',19)->where('email','like','ui.test%')->pluck('id')->all();
DB::table('s_mobility_transfers')->whereIn('user_id',\$uids)->delete();
DB::table('tbluser')->whereIn('id',\$uids)->delete();
\$ids = DB::table('hrms_departments')->where('sub_institute_id',19)->whereIn('department',['Sales','Org Wide HR','Accounts'])->pluck('id')->all();
DB::table('s_user_jobrole')->whereIn('department_id',\$ids)->delete();
DB::table('hrms_departments')->whereIn('id',\$ids)->delete();
DB::table('org_locations')->where('sub_institute_id',19)->whereIn('name',['Adajan','Pal','Savarkundla'])->delete();
echo 'cleaned: '.count(\$uids).' employees, '.count(\$ids).' departments';" 2>&1 | tail -1
}

mkdir -p "$HERE/_out"
STARTED_API=0; STARTED_FRONT=0
[ -z "$(listening 8000)" ] && { (php artisan serve --host=127.0.0.1 --port=8000 > "$HERE/_out/serve.log" 2>&1 &); STARTED_API=1; }
if [ -z "$(listening 3001)" ]; then
  (cd "$FRONT" && node node_modules/next/dist/bin/next dev -p 3001 > "$HERE/_out/next.log" 2>&1 &); STARTED_FRONT=1
fi
sleep 8
echo "servers: api=$( [ -n "$(listening 8000)" ] && echo up || echo DOWN ) front=$( [ -n "$(listening 3001)" ] && echo up || echo DOWN )"

cleanup_rows   # start from a clean slate
node "$HERE/ui-check.cjs" "$SCENARIO"; CODE=$?
cleanup_rows

[ $STARTED_FRONT = 1 ] && killport 3001
[ $STARTED_API = 1 ] && killport 8000
echo "stopped what this run started. exit=$CODE"
exit $CODE
