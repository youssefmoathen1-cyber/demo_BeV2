#!/bin/sh
# MMC ClinicFlow — تهيئة الحاوية: كتابة .env.local ثم استيراد البذرة إن لزم
set -eu

ROOT=/var/www/html

printf '%s\n' \
  "DB_HOST=${DB_HOST:-localhost}" \
  "DB_PORT=${DB_PORT:-3306}" \
  "DB_NAME=${DB_NAME:-becenter_demo}" \
  "DB_USER=${DB_USER:-root}" \
  "DB_PASS=${DB_PASS:-}" \
  "DB_CHARSET=utf8mb4" \
  "APP_ENV=${APP_ENV:-production}" \
  "APP_DEBUG=${APP_DEBUG:-false}" \
  "APP_URL=${APP_URL:-http://localhost/}" \
  "TELEGRAM_BOT_TOKEN=" \
  "TELEGRAM_SSL_VERIFY=true" \
  "JWT_SECRET=${JWT_SECRET:-demo_only_change_me}" \
  "GATEWAY_TOKEN=${GATEWAY_TOKEN:-demo_local_token}" \
  > "$ROOT/.env.local"

if [ "${AUTO_IMPORT:-1}" = "1" ]; then
  echo "[demo] waiting for database ${DB_HOST} ..."
  i=0
  while [ "$i" -lt 60 ]; do
    if mysqladmin ping -h "${DB_HOST}" -u"${DB_USER}" -p"${DB_PASS}" --silent >/dev/null 2>&1; then
      break
    fi
    i=$((i + 1))
    sleep 2
  done

  if mysql -h "${DB_HOST}" -u"${DB_USER}" -p"${DB_PASS}" "${DB_NAME}" \
      -e "SELECT 1 FROM patients LIMIT 1" >/dev/null 2>&1; then
    echo "[demo] database already seeded — skipping import"
  else
    echo "[demo] importing schema ..."
    mysql -h "${DB_HOST}" -u"${DB_USER}" -p"${DB_PASS}" "${DB_NAME}" < "$ROOT/Database/01_schema.sql"
    echo "[demo] importing seed data ..."
    mysql -h "${DB_HOST}" -u"${DB_USER}" -p"${DB_PASS}" "${DB_NAME}" < "$ROOT/Database/02_seed_demo.sql"
    echo "[demo] import done"
  fi
fi

exec "$@"
