#!/usr/bin/env bash
set -euo pipefail
umask 077

BASE_DIR="/home/renato/Área de trabalho/SERVICES/mediawiki"
ENV_FILE="$BASE_DIR/.env"
BACKUP_DIR="$BASE_DIR/backup"
DB_CONTAINER="mediawiki-db"

mkdir -p "$BACKUP_DIR"

if [ -f "$ENV_FILE" ]; then
  set -a
  source "$ENV_FILE"
  set +a
fi

DB_NAME="${MARIADB_DATABASE:-mediawiki}"
DB_ROOT_PW="${MARIADB_ROOT_PASSWORD:-$(docker exec "$DB_CONTAINER" printenv MARIADB_ROOT_PASSWORD)}"
STAMP="$(date +%F_%H%M)"
OUT_FILE="$BACKUP_DIR/db_${STAMP}.sql.gz"

docker exec "$DB_CONTAINER" mariadb-dump \
  -u root -p"$DB_ROOT_PW" \
  --single-transaction --routines --triggers \
  "$DB_NAME" | gzip >"$OUT_FILE"

# Cópia do LocalSettings.php junto com o dump (contém senha e chaves; fica 600).
if [ -f "$BASE_DIR/LocalSettings.php" ]; then
  cp "$BASE_DIR/LocalSettings.php" "$BACKUP_DIR/LocalSettings_${STAMP}.php"
fi

find "$BACKUP_DIR" \( -name "db_*.sql.gz" -o -name "LocalSettings_*.php" \) \
  -type f -mtime +14 -delete
