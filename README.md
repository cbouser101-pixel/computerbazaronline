# LeadOps Enterprise v4.0

Production-hardened multi-department CRM, lead ingestion hub, AI outbound calling orchestrator (Vozon AI), and interview pipeline.

## Architecture Highlights
- **Isolated Web Root (`public/`)**: All application code, `.env`, database migrations, logs, and CLI workers reside outside the web root.
- **Unified PDO Layer**: MySQL 8 / MariaDB 10.6+ in production (`UTC` timestamps, parameterized prepared statements, foreign keys, composite indexes), with SQLite 3 for local dev/testing.
- **Security by Design**:
  - RBAC (`super_admin`, `admin`, `manager`, `operator`, `viewer`) with optional department scoping.
  - DB-backed login brute-force lockout (`login_attempts`) and strict session hygiene (`__Host-` on HTTPS, idle + absolute timeouts).
  - Global CSRF protection (`_csrf` / `X-CSRF-Token`), Fetch Metadata (`Sec-Fetch-*`) checks, strict nonce-based CSP, and zero inline JS/CSS.
  - Scoped SHA-256 API Keys (`POST /api/v1/leads`) + HMAC-SHA256 verified Vozon webhooks (`POST /api/v1/webhooks/vozon`) + encrypted credentials (`AES-256-GCM`) in `system_settings`.
  - Authenticated audio proxy (`/calls/{id}/audio`) with host allowlist and CSV formula-injection neutralization.
- **Asynchronous Worker (`bin/worker.php`)**: Lease-safe background dispatching respecting IST (`Asia/Kolkata`) calling windows, campaign `daily_limit` / `concurrency`, retries, and incremental Vozon sync.

## Local Development (Windows)
Run `open_dashboard.bat`, or manually:
```powershell
$env:APP_ENV = "development"
$env:DB_DRIVER = "sqlite"
php bin/migrate.php
php bin/seed.php
php -S localhost:8000 -t public
```

## Client CRM Integration
See [docs/crm-integration.md](docs/crm-integration.md) for the lead payload, per-department/source API keys, custom fields, and signed call-result callback contract.
For handoff-ready payloads, field lists, examples, and stage names for every built-in department, see [docs/crm-departments/README.md](docs/crm-departments/README.md).

## Plesk Production Deployment
1. Upload the project directory outside/above `httpdocs` (or point Plesk **Document Root** to `httpdocs/public`).
2. Configure `.env` with `APP_ENV=production`, `APP_KEY=base64:...`, MySQL credentials, `VOZON_API_KEY` (single master key in backend accesses all agents such as HR-CBO and Parcel), and `VOZON_WEBHOOK_SECRET`.
3. Optionally run once via SSH/Plesk CLI (or let the first web request auto-create schema, departments, admin user, and initial Vozon sync):
   ```bash
   php bin/migrate.php
   php bin/seed.php
   ```
4. Add a Plesk **Scheduled Task** (every 1 minute):
   ```bash
   php /path/to/leadops/bin/worker.php --once
   ```
5. Point Vozon webhook URL to `https://your-domain/api/v1/webhooks/vozon`.

## Automated Verification
```bash
php tests/run.php
```
