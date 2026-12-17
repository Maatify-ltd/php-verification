#!/usr/bin/env bash
# Reproduces the experiments in this folder. Needs Docker, PHP >= 8.4 (pdo_mysql, pcntl, posix) and the Host's vendor/.
# Nothing here touches the project: it starts a throw-away MariaDB container and a local TCP proxy, then removes both.
set -euo pipefail
cd "$(dirname "$0")"
docker rm -f m1-mariadb >/dev/null 2>&1 || true
docker run -d --name m1-mariadb -e MARIADB_ROOT_PASSWORD=m1test -e MARIADB_DATABASE=m1 -p 127.0.0.1:33907:3306 mariadb:11.4 >/dev/null
for _ in $(seq 1 40); do docker exec m1-mariadb mariadb -uroot -pm1test -e 'select 1' >/dev/null 2>&1 && break; sleep 2; done
echo pass > proxy.mode
python3 -I proxy.py & PROXY=$!
trap 'kill $PROXY 2>/dev/null || true; docker rm -f m1-mariadb >/dev/null 2>&1 || true; rm -f proxy.mode child.out' EXIT
sleep 1
for f in exp1_basic_consume exp2_races_and_network exp3_lazy_reset_first_attempt exp4_reconciliation; do
  echo "== $f"; php "$f.php"
done
