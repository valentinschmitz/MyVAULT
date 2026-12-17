# MyVAULT

MyVAULT is a self-hosted application for keeping a private inventory of personal assets and project stock, tracking cash operations separately from estimated values, and storing documents outside the public web root.

## Current application

- Dark responsive Twig interface with dashboard, category pages, lists, item cards, history, statistics and administration screens.
- Permanent **Bien personnel** and **Documents** categories; project categories can be added, renamed, archived or removed by the administrator.
- Decimal money parsing and MariaDB `DECIMAL(12,2)` storage. Expenses do not reduce asset valuations. Item forms record operations, valuation snapshots and quantity movements separately; additional income and expense entries can be linked to an item or recorded at category level.
- Per-category permissions checked on the server for reading, creating, editing, deleting, downloading and managing rights.
- Argon2id passwords, one-time first administrator setup, CSRF validation, login throttling, session cookies, account deactivation and login audit events.
- Optional TOTP second factor, encrypted TOTP secrets, replay checks, single-use recovery codes and password change with cross-device session revocation.
- Private file volume, randomized file names, MIME/signature checks for images and common documents, protected downloads and CSRF-protected deletion/rename.
- Encrypted streaming backup archive with authenticated XChaCha20-Poly1305 frames, Argon2id-derived key, retention cleanup and a restore script.
- MariaDB migrations, Nginx/PHP-FPM containers, Caddy TLS profile, health checks and internal database network.

## Architecture

A small Symfony 7.4 LTS monolith serves Twig and local JavaScript/CSS through Nginx and PHP-FPM. Doctrine DBAL sends prepared SQL to MariaDB; schema changes are versioned in `migrations/`. Uploaded files use the persistent `/var/lib/myvault/uploads` volume and are served only through an authenticated controller. Caddy can terminate HTTPS and obtain certificates for a public DNS name.

## Requirements

- Docker Engine and Docker Compose v2.
- For a public installation with the included TLS proxy: a DNS name pointing to the NAS, with inbound TCP 80/443 available for certificate issuance.
- For development without Docker: PHP 8.4+, Composer 2, PDO MySQL, ZIP, Sodium, and a MariaDB 11.4 instance.

## Server deployment

1. Copy `.env.example` to `.env`. Set fresh random values for `APP_SECRET`, `DB_PASSWORD` and `DB_ROOT_PASSWORD`; use hexadecimal values for the two database passwords (for example `openssl rand -hex 32`). Keep this file private and stable. `APP_SECRET` must remain unchanged after enabling TOTP because it encrypts the stored TOTP secrets.
2. Set `MYVAULT_DOMAIN` to the DNS name used for the installation. Keep `TRUSTED_PROXIES=172.29.240.2` when using the bundled Caddy service.
3. Start the stack and TLS proxy:

   ```sh
   docker compose --profile tls up --build -d
   ```

   The database has no published host port. Only Caddy publishes ports 80 and 443; the application and database communicate over private Docker networks. If those ports already belong to a NAS reverse proxy, use that proxy instead, attach it to the `myvault_edge` network, and set `TRUSTED_PROXIES` to the proxy address. Do not publish the Nginx port to the Internet without TLS.

4. Open `https://MYVAULT_DOMAIN/setup` and create the first administrator. Setup closes automatically after the first account is created. The password must have at least 14 characters.
5. Sign in, visit **Sécurité**, and configure TOTP. Save the recovery codes outside MyVAULT.

Migrations run before PHP-FPM starts. Persistent data lives in the `database`, `uploads`, `caddy_data` and `caddy_config` Docker volumes.

## Local development

The local overlay publishes plain HTTP only to loopback (`127.0.0.1:8080`):

```sh
docker compose -f compose.yaml -f compose.local.yaml up --build -d
```

Open `http://127.0.0.1:8080/setup`. This overlay is for local development and must not be used as an Internet-facing deployment.

For PHP development on the host:

```sh
composer install
php bin/console doctrine:migrations:migrate
symfony server:start
```

Set `DATABASE_URL`, `APP_SECRET`, `PRIVATE_STORAGE_DIR` and `DEFAULT_URI` in the local environment first.

## User access

An administrator creates accounts from **Utilisateurs** and assigns one or more category permissions. Users explicitly granted `manage` may administer category rights for other secondary accounts; they cannot modify their own rights or grant administrator privileges. Rights are checked on each server request; hiding a link in the interface is not treated as authorization. Disabled accounts are rejected on their next request. Sessions expire after one hour of inactivity or twelve hours total. Password changes, user deactivation and the **Fermer toutes les sessions** action revoke other sessions at their next request. The audit trail is read-only in the application and visible to administrators.

## Documents and images

Files are stored in the private uploads volume with unpredictable storage names. The current upload limit is 20 MiB per file. Supported formats are PDF, JPEG, PNG, WebP, TXT, CSV, DOCX and XLSX. Documents can be grouped into named folders and associated with an item in the same category. Images attached to items accept JPEG, PNG and WebP. Browser previews are only offered for those raster formats; other files download as attachments. The application rejects SVG and executable formats. A NAS-level or offline malware scan is still recommended for imported files.

## Backup and restore

Set `BACKUP_PASSPHRASE` to a unique passphrase of at least 20 characters in the shell or NAS task environment. Do not commit it or put it in this repository.

```sh
export BACKUP_PASSPHRASE='a-long-unique-secret-kept-off-the-NAS'
BACKUP_DIR=/path/on/nas/myvault-backups BACKUP_RETENTION_DAYS=30 scripts/backup.sh
```

Each archive contains a MariaDB dump, uploaded files and the deployment `.env`, encrypted as a streaming authenticated archive. The restore script restores those Compose database credentials before recreating PHP-FPM. Keep a copy of the passphrase and backups off the NAS. Schedule `scripts/backup.sh` with the NAS task scheduler or cron and alert on a non-zero exit status.

Restore is destructive and requires typing `RESTORE`. It first creates a fresh encrypted pre-restore backup, stops the web service during the restore, validates the encrypted archive while decrypting, imports the database and replaces uploaded files:

```sh
export BACKUP_PASSPHRASE='the-same-secret-used-for-that-archive'
scripts/restore.sh /path/to/myvault-YYYYMMDDTHHMMSSZ.tar.gz.mvlt
```

After a restore, sign in and open several files. Periodically test restoration on an isolated copy of the Compose stack and separate volumes.

## Updates

1. Make and verify an encrypted backup.
2. Pull the updated source and inspect migration changes.
3. Rebuild and restart with `docker compose --profile tls up --build -d`.
4. Check `docker compose ps` and `docker compose logs app db web caddy`.

Database migrations are versioned. Do not remove the database or upload volumes during routine updates.

## Tests and checks

```sh
SYMFONY_PHPUNIT_VERSION=11.5 composer test
php bin/console lint:container
php bin/console lint:twig templates
docker compose --profile tls config --quiet
```

The repository includes unit tests for decimal money handling, category permission isolation, account activation, session-version revocation and TOTP/recovery-code primitives. Docker HTTP smoke tests exercised login, category/list/item flows, linked and standalone finance entries, stock and valuation histories, dashboards and statistics, audit screens, category permissions, read-only isolation, 31-item pagination, multi-image upload, protected document upload/download/preview/deletion, and anonymous file-access denial. An isolated Compose project verified encrypted database and file restoration on schema version 4. These checks do not replace an independent security audit or production TLS validation.

## Current scope and known limitations

- Statistics currently cover period-filtered monthly cash flows, cumulative cash balance, current estimated value versus purchase cost and potential gains by category, stock movements, and active/sold stock by category. Dormant stock means an active item not modified in 90 days. A full historical portfolio curve and a project profit/loss report combining item valuations with operating cash flows are not included yet.
- Documents can be grouped into folders and linked to an item. Inline preview and browser image cards are limited to JPEG, PNG and WebP; PDF and office documents download as attachments. The server does not yet generate optimized thumbnails or scan files for malware.
- Backups are encrypted and restorable, but scheduling and off-site replication are configured through the NAS task scheduler or another host backup system.
- Audit events are read-only to application accounts. A database administrator can still alter the database; installations that need tamper-evident audit retention should forward events to a separately controlled log service.
- The automated PHPUnit suite is focused on security and domain primitives. HTTP and backup/restore paths were also exercised against isolated Docker stacks, but this is not a comprehensive integration suite or independent penetration test.

## Environment variables

See [`.env.example`](.env.example). Never commit `.env` or backup passphrases.

## Screenshots

Screenshots can be added here after deployment.

## License

MIT. See [LICENSE](LICENSE).
