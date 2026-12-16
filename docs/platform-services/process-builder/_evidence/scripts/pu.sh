#!/bin/bash
# One PHPUnit run under one hold of the shared lock: pu.sh <phpunit args...>  (print the tail only)
LOCK=/d/g2g-wpa1-work/phpunit.lock
for i in $(seq 1 20000); do
  if mkdir "$LOCK" 2>/dev/null; then break; fi
  if [ -n "$(find "$LOCK" -maxdepth 0 -mmin +20 2>/dev/null)" ]; then rmdir "$LOCK" 2>/dev/null; fi
  sleep 0.3
done
trap 'rmdir "$LOCK" 2>/dev/null' EXIT
cd /c/Users/MILAN/Downloads/hp_erp || exit 2
/c/xampp/php/php vendor/phpunit/phpunit/phpunit --colors=never --no-progress "$@" 2>&1 | tail -${PU_TAIL:-14}
