#!/bin/sh
set -eu
: "${BACKUP_PASSPHRASE:?Export BACKUP_PASSPHRASE used to encrypt this backup}"
archive=${1:?Usage: scripts/restore.sh backups/myvault-....tar.gz.mvlt}
[ -f "$archive" ] || { echo 'Backup file not found.' >&2; exit 2; }
printf 'This replaces MyVAULT database contents, uploaded files and .env configuration. Type RESTORE to continue: '
read answer
[ "$answer" = RESTORE ] || { echo 'Cancelled.'; exit 1; }
BACKUP_DIR=${BACKUP_DIR:-./backups} scripts/backup.sh
tmp=$(mktemp -d)
restore_safe=1
restart_web() { if [ "$restore_safe" = 1 ]; then docker compose start web >/dev/null 2>&1 || true; fi; }
cleanup() { restart_web; rm -rf "$tmp"; }
trap cleanup EXIT INT TERM
docker compose stop web
docker compose exec -T -e BACKUP_PASSPHRASE app php scripts/backup-crypto.php decrypt < "$archive" > "$tmp/archive.tar.gz"
gzip -t "$tmp/archive.tar.gz"
tar -xzf "$tmp/archive.tar.gz" -C "$tmp"
[ -s "$tmp/database.sql" ] && [ -d "$tmp/uploads" ] && [ -s "$tmp/.env" ] || { echo 'Archive contents are incomplete.' >&2; exit 1; }
new_db_password=$(sed -n 's/^DB_PASSWORD=//p' "$tmp/.env")
new_root_password=$(sed -n 's/^DB_ROOT_PASSWORD=//p' "$tmp/.env")
case "$new_db_password$new_root_password" in *[!a-zA-Z0-9_-]*) echo 'Archived DB passwords must use only letters, digits, underscore or dash.' >&2; exit 1;; esac
[ "${#new_db_password}" -ge 32 ] && [ "${#new_root_password}" -ge 32 ] || { echo 'Archived DB passwords must contain at least 32 characters.' >&2; exit 1; }
# After this point, a failed import must leave the web frontend stopped for manual recovery.
restore_safe=0
docker compose exec -T db sh -c 'mariadb -u myvault -p"$MARIADB_PASSWORD" myvault' < "$tmp/database.sql"
docker compose exec -T app sh -c 'find /var/lib/myvault/uploads -mindepth 1 -maxdepth 1 -exec rm -rf {} +'
tar -C "$tmp" -cf - uploads | docker compose exec -T app tar -C /var/lib/myvault -xf -
# Match the restored Compose credentials to the restored .env; SQL metacharacters are rejected above.
{ printf "ALTER USER 'myvault'@'%%' IDENTIFIED BY '%s';\n" "$new_db_password"; printf "ALTER USER 'root'@'localhost' IDENTIFIED BY '%s';\nFLUSH PRIVILEGES;\n" "$new_root_password"; } | docker compose exec -T db sh -c 'mariadb -u root -p"$MARIADB_ROOT_PASSWORD"'
cp "$tmp/.env" .env
chmod 600 .env
docker compose up -d --no-deps --force-recreate app
docker compose exec -T app php bin/console doctrine:migrations:status --no-interaction
restore_safe=1
echo 'Restore command completed. Confirm login and open sample files before returning the NAS to service.'
