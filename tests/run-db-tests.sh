#!/usr/bin/env bash
# Run the full test suite, including database tests, against a throwaway MariaDB/MySQL instance.
# Needs mariadbd or mysqld on PATH (Homebrew: brew install mariadb). Nothing outside a temp directory is touched.
set -euo pipefail

ROOT="$(cd "$(dirname "$0")/.." && pwd)"
TMP="$(mktemp -d)"
PORT="${TWTK_TEST_DB_PORT:-33977}"
SERVER="$(command -v mariadbd || command -v mysqld)"
INSTALL="$(command -v mariadb-install-db || command -v mysql_install_db || true)"

cleanup() {
	if [[ -f "${TMP}/pid" ]]; then kill "$(cat "${TMP}/pid")" 2>/dev/null || true; fi
	sleep 1
	rm -rf "${TMP}"
}
trap cleanup EXIT

if [[ -n "${INSTALL}" ]]; then
	"${INSTALL}" --no-defaults --datadir="${TMP}/data" --auth-root-authentication-method=normal >/dev/null 2>&1
else
	"${SERVER}" --no-defaults --initialize-insecure --datadir="${TMP}/data" >/dev/null 2>&1
fi

"${SERVER}" --no-defaults --datadir="${TMP}/data" --port="${PORT}" --bind-address=127.0.0.1 \
	--socket="${TMP}/sock" --pid-file="${TMP}/pid" --skip-networking=0 >"${TMP}/server.log" 2>&1 &

for _ in $(seq 1 60); do
	if mysql --no-defaults -h127.0.0.1 -P"${PORT}" -uroot -e 'SELECT 1' >/dev/null 2>&1; then break; fi
	sleep 1
done
mysql --no-defaults -h127.0.0.1 -P"${PORT}" -uroot -e 'CREATE DATABASE IF NOT EXISTS twtk_test'

export TWTK_TEST_DB_HOST=127.0.0.1 TWTK_TEST_DB_PORT="${PORT}" TWTK_TEST_DB_USER=root TWTK_TEST_DB_PASS= TWTK_TEST_DB_NAME=twtk_test
cd "${ROOT}"
vendor/bin/phpunit "$@"
