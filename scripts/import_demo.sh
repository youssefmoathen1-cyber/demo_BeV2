#!/usr/bin/env bash
# MMC ClinicFlow — تركيب النسخة التجريبية
# الاستخدام: bash scripts/import_demo.sh [db_name] [db_user] [db_pass]
set -euo pipefail

DB_NAME="${1:-becenter_demo}"
DB_USER="${2:-root}"
DB_PASS="${3:-}"
ROOT="$(cd "$(dirname "${BASH_SOURCE[0]}")/.." && pwd)"

AUTH=(-u "$DB_USER")
if [ -n "$DB_PASS" ]; then AUTH+=("-p$DB_PASS"); fi

echo "== إنشاء قاعدة البيانات: $DB_NAME =="
mysql "${AUTH[@]}" --default-character-set=utf8mb4 -e "CREATE DATABASE IF NOT EXISTS \`$DB_NAME\` CHARACTER SET utf8mb4 COLLATE utf8mb4_general_ci;"

echo "== استيراد البنية =="
mysql "${AUTH[@]}" --default-character-set=utf8mb4 "$DB_NAME" < "$ROOT/Database/01_schema.sql"

echo "== استيراد البيانات التجريبية =="
mysql "${AUTH[@]}" --default-character-set=utf8mb4 "$DB_NAME" < "$ROOT/Database/02_seed_demo.sql"

echo "تم. تحقق من البيانات:"
mysql "${AUTH[@]}" --default-character-set=utf8mb4 "$DB_NAME" -e "SELECT (SELECT COUNT(*) FROM patients) AS patients, (SELECT COUNT(*) FROM visit_procedures) AS procedures, (SELECT COUNT(*) FROM receivables) AS receipts, (SELECT COUNT(*) FROM disbursements) AS vouchers;"
