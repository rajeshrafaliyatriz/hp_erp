#!/usr/bin/env bash
# verify_backend.sh: the integrator's own back-end checks (run from the hp_erp root; never touches dev or live).
# Output goes to docs/organization-management/_evidence/integrator/ and the summary lines are printed.
# The database is the in-memory sqlite of phpunit.xml, or the local scratch MariaDB where a check says so.
set -u
ROOT="$(cd "$(dirname "${BASH_SOURCE[0]}")/../../.." && pwd)"
cd "$ROOT" || exit 2
OUT=docs/organization-management/_evidence/integrator
SP="${OM_SCRATCH:-C:/Users/vivek/AppData/Local/Temp/claude/s/874180747743/scratchpad}"
mkdir -p "$OUT"

# 1. every changed or new PHP file must parse
git status --porcelain -uall | grep -E '\.php$' | grep -vE '^ ?D' | sed -E 's/^...//' | sed 's/^"//; s/"$//' | sort -u > "$OUT/php-files.txt"
: > "$OUT/php-l.txt"
bad=0
while IFS= read -r f; do
  [ -f "$f" ] || continue
  php -l "$f" >> "$OUT/php-l.txt" 2>&1 || bad=$((bad+1))
done < "$OUT/php-files.txt"
echo "php -l: $(wc -l < "$OUT/php-files.txt") file(s), $bad failure(s)  -> $OUT/php-l.txt"

# 2. Pint on the NEW php files only (an existing shared file keeps its own style; its diff is read by eye)
git status --porcelain -uall | grep -E '^\?\? .*\.php$' | sed -E 's/^...//' | sed 's/^"//; s/"$//' | grep -vE '^(tests/Fixtures|database/migrations/)' > "$OUT/pint-files.txt"
if [ -s "$OUT/pint-files.txt" ]; then
  # shellcheck disable=SC2046
  vendor/bin/pint --test $(tr '\n' ' ' < "$OUT/pint-files.txt") > "$OUT/pint.txt" 2>&1
  echo "pint --test on $(wc -l < "$OUT/pint-files.txt") new file(s): exit $?  -> $OUT/pint.txt"
else
  echo "pint: no new php files"
fi

# 3. targeted tests: the new test folders and the MariaDB 10.1 safety test
suites=()
for d in tests/Feature/EmployeeRecord tests/Feature/OrgProfile tests/Unit/EmployeeRecord tests/Unit/OrgProfile; do [ -d "$d" ] && suites+=("$d"); done
for d in "${suites[@]}"; do
  name="$(echo "$d" | tr '/' '_')"
  vendor/bin/phpunit "$d" > "$OUT/phpunit-$name.txt" 2>&1
  echo "phpunit $d: $(tail -3 "$OUT/phpunit-$name.txt" | tr '\n' ' ')"
done
vendor/bin/phpunit --filter MariaDb101SafetyTest > "$OUT/phpunit-mariadb101.txt" 2>&1
echo "phpunit MariaDb101SafetyTest: $(tail -3 "$OUT/phpunit-mariadb101.txt" | tr '\n' ' ')"

# 4. the route table after the build, compared with the table before it
APP_ENV=testing APP_KEY=base64:AAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAA= DB_CONNECTION=sqlite DB_DATABASE=:memory: \
  CACHE_STORE=array SESSION_DRIVER=array QUEUE_CONNECTION=sync php artisan route:list --json > "$SP/routes-after.json" 2> "$SP/routes-after.err"
python -I -X utf8 docs/organization-management/_evidence/route_diff.py "$SP/routes-before.json" "$SP/routes-after.json" \
  docs/organization-management/_evidence/expected-new-routes.txt > "$OUT/route-diff.txt" 2>&1
echo "route diff: exit $?  -> $OUT/route-diff.txt"
grep -E '^(before|ADDED|REMOVED|MIDDLEWARE|EXPECTED|UNEXPECTED)' "$OUT/route-diff.txt"
