#!/bin/sh
set -eu
umask 077
: "${BACKUP_PASSPHRASE:?Export BACKUP_PASSPHRASE (20+ characters) before running}"
if [ "${#BACKUP_PASSPHRASE}" -lt 20 ]; then echo 'BACKUP_PASSPHRASE must contain at least 20 characters.' >&2; exit 2; fi
[ -r .env ] || { echo 'The deployment .env file is required for a restorable backup.' >&2; exit 2; }
out_dir=${BACKUP_DIR:-./backups}
keep_days=${BACKUP_RETENTION_DAYS:-30}
mkdir -p "$out_dir"
tmp=$(mktemp -d)
out="$out_dir/myvault-$(date -u +%Y%m%dT%H%M%SZ).tar.gz.mvlt"
partial="$out.tmp.$$"
trap 'rm -rf "$tmp"; rm -f "$partial"' EXIT INT TERM
# Dump through the private Docker network, then collect private uploads and restore-critical environment values.
docker compose exec -T db sh -c 'mariadb-dump --single-transaction --routines --triggers -u myvault -p"$MARIADB_PASSWORD" myvault' > "$tmp/database.sql"
docker compose exec -T app tar -C /var/lib/myvault -cf - uploads | tar -xf - -C "$tmp"
cp .env "$tmp/.env"
tar -C "$tmp" -czf "$tmp/backup.tar.gz" database.sql uploads .env
gzip -t "$tmp/backup.tar.gz"
docker compose exec -T -e BACKUP_PASSPHRASE app php scripts/backup-crypto.php encrypt < "$tmp/backup.tar.gz" > "$partial"
[ -s "$partial" ] || { echo 'Encryption produced an empty archive.' >&2; exit 1; }
mv "$partial" "$out"
find "$out_dir" -type f -name 'myvault-*.tar.gz.mvlt' -mtime "+$keep_days" -delete
printf 'Encrypted backup written to %s\n' "$out"
