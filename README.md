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

## Voice Campaigns
Create a campaign from existing contacts or choose **Upload a CSV file** in the campaign wizard. CSV files require `Name` and `Phone`; `Email`, `City`, `Source`, and `Do Not Call` are optional. Every CSV row is assigned to the department selected for that campaign. After import, the launch dialog lists usable agents from the connected Vozon account; choosing an agent routes every call through that agent and its Vozon-configured caller number. The campaign card shows its department and chosen agent, and call records show the caller and recipient numbers.
Calls are queued, then sent by the background worker inside the campaign's IST calling hours. Configure the Plesk scheduled task below for campaigns to start dialing.

Parcel On the Way / Hold notifications, Sales / Failed Payment and completed-order Feedback follow the [CRM order automation contract](docs/order-automation.md). Feedback is due exactly three hours after confirmed completion. Run migration 012 before deploying this workflow, and use `php bin/check-automation.php` to check database connectivity, worker heartbeat and waiting reasons.

## Plesk Production Deployment
1. Upload the project directory outside/above `httpdocs` (or point Plesk **Document Root** to `httpdocs/public`).
2. Create `.env` in the application root, beside `bin/`, `config/`, and `public/`—not inside `public/`. The file is excluded from Git, so upload it separately or create it on the server without overwriting an existing file:
   ```bash
   if [ ! -f .env ]; then cp .env.example .env; fi
   ```
   Fill in the real Plesk MySQL database name, username, and password; generate `APP_KEY`; set the public HTTPS `LEADOPS_BASE_URL`; and fill in Vozon credentials if using Vozon. For transcript analysis, add `OPENAI_API_KEY` and optionally `OPENAI_MODEL=gpt-4.1-mini` to this server-side `.env`. The worker analyzes completed calls with transcripts in small batches; no key means analysis is disabled. Review the other settings in that same file. Do not commit `.env`.
3. Run migrations from the application root after every release so numbered schema updates are applied. On a new installation, seed the starter departments and admin user once:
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
