# FameGrowHub — Final Pre-Deployment Security, Database, Authentication & Payment Review

**Review Date:** 2026-12-06  
**Scope:** Independent pre-deployment verification of the `/check-auth` automatic reload fix, login/signup consistency, SQLite WAL & Render persistence, Simple UPI payment button & QR integration, Add Funds regression, Admin Panel regression, and full security/functional QA.  
**Environment Tested:** Local Docker (`adytasia-php-1` PHP 8.2-FPM Alpine + `adytasia-nginx-1` on `http://localhost:8080`) and headless Chrome CDP. Live Render was **not** modified or tested directly.

---

## 1. Executive Summary

The codebase changes for the `/check-auth` heartbeat fix, SQLite WAL/transaction hardening, signup/login normalization, and gateway-free UPI payment button are **locally verified and functioning cleanly**:
- **PHP Syntax Lint:** `69` PHP files, `0` errors.
- **Customer Functional QA (`qa.php`):** `34 / 34` passed (`0` failures).
- **Customer Security QA (`security_qa.php`):** `43 / 43` passed (`0` failures).
- **Admin Panel QA (`admin_qa.php` + `admin_sec_extra.php`):** `51 / 51` and `7 / 7` passed (`0` failures); `admin_users = 0` rows.
- **Chrome CDP Heartbeat & UPI Mobile/Desktop Tests:** `3/3` simulated `/check-auth` calls returned `HTTP 200` with zero unexpected reloads; UPI deep links, bounds validation, and QR loading (`assets/images/famegrowhub-upi-qr.jpg`) passed on `390x844` and `1440x900` with zero horizontal overflow.

However, **two production blockers remain outside the codebase**:
1. **Render Free Ephemeral Storage:** No persistent disk or external database is configured for Render (`render.yaml` is absent; `Dockerfile` + `docker-entrypoint.sh` store SQLite and PHP sessions inside the ephemeral container filesystem unless `SQLITE_DB_PATH` points to a mounted persistent disk).
2. **UPI Account Live Authorization:** While `Mirza Mirza` (`mmirza2457@okaxis`) matches the user-supplied QR image bit-for-bit, explicit authorization for live production payment collection is **BLOCKED PENDING USER CONFIRMATION**.

---

## 2. Automatic Reload Fix Verification

- **Status:** **VERIFIED** (Local Docker + Chrome CDP); **NOT TESTED** (Live Render)
- **Root Cause Confirmed:** `assets/js/1wch7enqkklzt9md.js` checks `window.modules.layouts.auth` (`1` on authenticated pages) and schedules `checkAuth()` every `60000ms` (`6e4`), issuing `GET /check-auth`. Previously `/check-auth` returned `HTTP 404`, triggering the `error` callback: `localStorage.removeItem("lastCheckAuth"); window.location.href = window.location.pathname;`.
- **Fix Inspected:**
  - `check-auth.php` (`L1-L31`) validates `current_local_user()` and `get_user_record()`.
  - `nginx.conf` (`L75-L77`) and `docker/nginx.render.conf.template` (`L75-L77`) both define `location = /check-auth { rewrite ^ /check-auth.php last; }`.
- **Chrome CDP Simulation (3 consecutive heartbeats without waiting 60s):**
  - `window.modules.layouts.auth === 1` confirmed on `/new-order`.
  - All 3 `GET /check-auth` requests returned `HTTP 200` `{"authenticated":true}` with `Cache-Control: no-store, no-cache, must-revalidate, max-age=0`.
  - **Zero** unexpected `Page.frameNavigated` reload events occurred.
  - Legitimate session expiration (`401` -> redirect to `/`) and login/signup/logout `302` redirects remain intact.

---

## 3. `/check-auth` Endpoint Verification

- **Status:** **VERIFIED** (Local Docker)

| Scenario | Expected | Observed |
|---|---|---|
| Unauthenticated `GET /check-auth` | `401` `{"authenticated":false}` | `HTTP 401`, body `{"authenticated":false}` |
| Authenticated `GET /check-auth` | `200` `{"authenticated":true}` | `HTTP 200`, body `{"authenticated":true}` |
| Suspended user `GET /check-auth` | `401` `{"authenticated":false}` + session cleared | `HTTP 401`, body `{"authenticated":false}` |
| Post-logout `GET /check-auth` | `401` `{"authenticated":false}` | `HTTP 401`, body `{"authenticated":false}` |
| Response caching headers | `no-store` | `Cache-Control: no-store, no-cache, must-revalidate, max-age=0`, `Pragma: no-cache` |
| Sensitive data exposure | None | Only `{"authenticated":true\|false}` returned |

---

## 4. Login & Signup Correctness

- **Status:** **VERIFIED** (Local Docker); **PARTIALLY VERIFIED** for Render Free (persistence across container restarts does not hold on ephemeral storage)
- **Signup Inspection (`includes/functions.php` `L103-L146`, `database/schema.sql` `L5-L18`):**
  - `username` is trimmed (`trim($username)`); `email` is normalized (`strtolower(trim($email))`).
  - `users.username` and `users.email` both have `UNIQUE COLLATE NOCASE` constraints in `schema.sql`.
  - `register_local_user()` wraps duplicate check + insert inside `BEGIN IMMEDIATE` / `COMMIT` with `ROLLBACK` on failure or exception.
- **Concurrency Tests (`curl_multi` against `http://nginx/signup`):**
  - 4 concurrent requests with identical username & email: **1** row inserted, **3** rejected (`"An account with this username or email already exists."`).
  - 3 concurrent requests with different usernames & same mixed-case email: **1** row inserted, **2** rejected.
- **Login Inspection (`includes/functions.php` `L217-L254`):**
  - Uses `password_verify()` against `password_hash(..., PASSWORD_DEFAULT)`.
  - `COLLATE NOCASE` allows intentional case-insensitive username/email lookup; verified lowercase login (`302` -> `/`) for a mixed-case registered username.
  - Calls `session_regenerate_id(true)` on login, sets `session.gc_maxlifetime = 7200` (`2` hours), and derives `secure` cookie flag from `HTTPS` or `X-Forwarded-Proto: https` (compatible with Render's TLS reverse proxy).
- **Important Distinction:** Local Docker uses a bind mount (`C:\Downloads\adytasia`), so accounts persist across local container restarts; this **does not** prove persistence on Render Free.

---

## 5. SQLite Database Path & WAL Assessment

- **Status:** **VERIFIED** (Local Docker configuration); **PARTIALLY VERIFIED** (Render filesystem suitability)
- **Path & Initialization (`includes/db.php` `L76-L126`):**
  - Resolves canonical `realpath()` for `database/` and `SQLITE_DB_PATH` (defaulting to `/var/www/html/database/adytasia.sqlite`).
  - Verified via `PRAGMA database_list`: `[{"seq":0,"name":"main","file":"/var/www/html/database/adytasia.sqlite"}]`. Only one SQLite file is used across all requests.
  - Sets `PRAGMA foreign_keys = ON;`, `PRAGMA busy_timeout = 10000;`, `PRAGMA journal_mode = WAL;`.
  - `seed_catalogue_if_empty()` checks `SELECT COUNT(*) FROM categories` and uses `INSERT OR IGNORE`, preventing overwrites of existing customer data when tables are populated.
  - `PRAGMA integrity_check` returned `ok`.
- **WAL Limitations:**
  - `adytasia.sqlite-wal` and `adytasia.sqlite-shm` require POSIX shared-memory/locking on a single local filesystem.
  - WAL improves concurrent PHP-FPM reads/writes inside a single container, **but does not** solve ephemeral storage loss on Render Free or support multi-instance horizontal scaling across separate containers.
  - Note: Nginx blocks `/database/` (`location ~* ^/(database|...)/ { return 404; }`), protecting `.sqlite`, `.sqlite-wal`, and `.sqlite-shm` inside `database/`. If `SQLITE_DB_PATH` is set outside `/database/`, it should be placed outside `/var/www/html` (e.g., `/var/data/adytasia.sqlite`).

---

## 6. Render Free Persistence Limitations

- **Status:** **VERIFIED** (Code & Dockerfile inspection)
- **Storage Type Comparison:**
  - **Local Docker (`docker-compose.yml`):** Bind-mounts `.:/var/www/html` from Windows host — data survives container restarts locally.
  - **Docker Container Filesystem (`Dockerfile`):** Copies repo into `/var/www/html` inside the image.
  - **Render Free Ephemeral Filesystem:** No persistent disk is attached (`render.yaml` is not present). On every idle spin-down, restart, or redeploy, `docker-entrypoint.sh` starts from a fresh container filesystem, creating a new empty SQLite DB (`schema.sql` + `seed_catalogue.json`) and wiping PHP `/tmp` session files. **Customer accounts, orders, transactions, and rate-limit records will NOT survive Render Free restarts/redeploys.**
  - **Render Persistent Disk (Paid):** Survives restarts/redeploys if mounted (e.g., `/var/data`) with `SQLITE_DB_PATH=/var/data/adytasia.sqlite` and PHP `session.save_path` pointed to persistent storage.

---

## 7. Database Backup & Migration Recommendation

### Deployment Options Comparison

| Option | Data Persistence | Restart / Redeploy Behavior | Cost | Operational Complexity | Migration Risks |
|---|---|---|---|---|---|
| **A. SQLite on Render Free Ephemeral** | None across spin-down/redeploy | Resets DB to fresh seed; logs out all users | \$0 | Very Low | High data loss risk on every deploy/restart |
| **B. SQLite on Render Persistent Disk** | Persistent on single instance | Survives restarts & redeploys (`SQLITE_DB_PATH=/var/data/adytasia.sqlite`) | Paid Render plan + disk fee | Low | Single-instance only; zero-downtime deploys require care with disk locks |
| **C. External Managed DB (e.g., PostgreSQL)** | Persistent & multi-instance safe | Fully decoupled from app container lifecycle | Free tier (often expiring/limited) or Paid | Medium–High (PDO SQL dialect & schema rewrite required) | Requires SQLite-to-Postgres schema/query migration (`PRAGMA`, `COLLATE NOCASE`, `AUTOINCREMENT`) |

### Safe Backup & Migration Procedure
1. **WAL-Safe Backup:** Before any migration or deployment, run a consistent online backup (`sqlite3 /var/www/html/database/adytasia.sqlite ".backup '/path/to/backup.sqlite'"` or `VACUUM INTO` after `PRAGMA wal_checkpoint(TRUNCATE);`) rather than copying raw files while `php-fpm` is writing.
2. **Preserve Records:** Export `users`, `orders`, `transactions`, `tickets`, `ticket_messages`, `affiliates`, `child_panels`, and `app_settings` before cutover.
3. **Prevent Overwrite:** Keep `seed_catalogue_if_empty()` guarded by `categories` count and never ship a pre-populated customer `adytasia.sqlite` in Git overwrites if a persistent disk is mounted at `SQLITE_DB_PATH`.

---

## 8. UPI QR Integrity

- **Status:** **VERIFIED**
- **File:** `assets/images/famegrowhub-upi-qr.jpg` (`76,010` bytes).
- **Bit-for-Bit Integrity:** `SHA256` hash (`864328E9BE17BCDBE04EA6DDB22C9288070E2D191C15646D5364DD946534980F`) matches the user-supplied QR image (`media_1796572970541_4e695c6e.jpg`) identically—not redrawn, cropped, or distorted.
- **QR Type & Content:** Static UPI QR displaying `Mirza Mirza` and `UPI ID: mmirza2457@okaxis` (`Scan to pay with any UPI app`). It does **not** encode a dynamic amount; the UI explicitly informs users: *"Static QR: please enter the exact amount manually in your UPI app after scanning."*

---

## 9. UPI Account Configuration & Authorization Status

- **Status:** **BLOCKED PENDING USER CONFIRMATION**
- **Configured Values (`config/app.php` `L31-L36`):**
  - `UPI_PAYEE_NAME`: `Mirza Mirza`
  - `UPI_ID`: `mmirza2457@okaxis`
  - `UPI_NOTE`: `FameGrowHub`
  - `UPI_MIN_AMOUNT`: `1.00`, `UPI_MAX_AMOUNT`: `100000.00`
- **Authorization Note:** Configured details match the supplied QR image, but explicit confirmation from the business owner authorizing `mmirza2457@okaxis` for live production collection is pending user confirmation.

---

## 10. UPI Deep-Link Verification

- **Status:** **VERIFIED** (Chrome CDP `390x844` & `addfunds.php`)
- **Format:** `upi://pay?pa=<rawurlencode(UPI_ID)>&pn=<rawurlencode(UPI_PAYEE_NAME)>&am=<2-decimal>&cu=INR&tn=<rawurlencode(UPI_NOTE)>`
- **Tested Cases in Live DOM:**
  - `₹1` -> `upi://pay?pa=mmirza2457%40okaxis&pn=Mirza%20Mirza&am=1.00&cu=INR&tn=FameGrowHub` (`Pay ₹1 using UPI`)
  - `₹500` -> `upi://pay?pa=mmirza2457%40okaxis&pn=Mirza%20Mirza&am=500.00&cu=INR&tn=FameGrowHub` (`Pay ₹500 using UPI`)
  - `₹1250` -> `upi://pay?pa=mmirza2457%40okaxis&pn=Mirza%20Mirza&am=1250.00&cu=INR&tn=FameGrowHub` (`Pay ₹1250 using UPI`)
  - Invalid (`0`, `-50`, `200000`, `abc`) -> button disabled (`is-disabled`), `href="#"`, inline validation error shown.
- **Confirmation Limitations:** Clicking the UPI button does **not** credit wallet balance, create fake transactions, or mark orders paid. The UI displays: *"Complete your payment in your UPI application. Payment confirmation is not automatically available on this website."*

---

## 11. Add Funds Regression Results

- **Status:** **VERIFIED** (with 1 minor non-HTTPS clipboard fallback note)
- Existing Add Funds controls (`#method`, `#field-transaction_id`, `#amount`, CSRF token `_csrf`, and transaction history table) remain intact.
- Mobile (`390x844`) and Desktop (`1440x900`) both rendered with `horizOverflow: false`, QR visible (`240x333` on desktop, `qrLoaded: true`), no accidental form submission, and `oyeanmol` wallet balance untouched (`0.00`).
- **Minor Observation:** In `addfunds.php` (`L340-L344`), clicking **Copy UPI ID** on non-HTTPS `http://localhost:8080` triggered `Uncaught (in promise)` because `navigator.clipboard.writeText(upiId).then(...)` lacks a `.catch(...)` fallback to `execCommand('copy')` when clipboard permission is rejected in non-secure contexts. (Works on HTTPS origins where Clipboard API is permitted.)

---

## 12. Admin Panel Regression Results

- **Status:** **VERIFIED** (Local Docker)
- `admin_qa.php`: **51 / 51 passed** (`0` failures).
- `admin_sec_extra.php`: **7 / 7 passed** (`0` failures).
- Verified separate `FGH_ADMIN_SESSID` cookie scoped to `/admin`, mutual isolation between customer and admin sessions, all admin modules (`/admin/dashboard.php`, `users`, `orders`, `services`, `transactions`, `adjustment`, `tickets`, `affiliates`, `child-panels`, `api`, `analytics`, `activity-logs`, `settings`), no UPI/gateway auto-approval workflow introduced, and `admin_users = 0` rows.

---

## 13. Security Findings

- **Blocked Sensitive Paths (`security_qa.php`):** `/database/*`, `/config/*`, `/includes/*`, `/research/*`, `/docker/*`, `/admin/includes/*`, `/scripts/create_super_admin.php` all return `HTTP 404`.
- **Security Headers:** `X-Content-Type-Options: nosniff`, `X-Frame-Options: SAMEORIGIN`, `Content-Security-Policy: frame-ancestors 'self';`, `Referrer-Policy`, and `Permissions-Policy` verified.
- **No Hardcoded Admin Credentials / Exposed Secrets:** `admin_users = 0`; `config/app.php` contains no private API/gateway secrets.
- **Workspace Cleanliness:** `git status --short` shows only legitimate modified/added project files and `research/` reports; temporary QA scripts reside in the external brain `scratch/` directory, not in `/var/www/html`.
- **Minor Hardening Note:** `nginx.conf` / `docker/nginx.render.conf.template` extension block (`\.(sqlite|sqlite3|db|...)$`) relies on the `/database/` directory block to protect `-wal` and `-shm` files; adding `sqlite-wal|sqlite-shm` to the extension regex or keeping `SQLITE_DB_PATH` outside `/var/www/html` adds defense-in-depth.

---

## 14. Test Results Summary

| Suite / Check | Scope | Result |
|---|---|---|
| `php -l` across workspace | `69` PHP files | **PASSED** (`0` errors) |
| `qa.php` | Customer public + auth routes & assets | **PASSED** (`34 / 34`) |
| `security_qa.php` | Customer auth, CSRF, IDOR, XSS, SQLi, upload, headers | **PASSED** (`43 / 43`) |
| `admin_qa.php` | Admin auth, session isolation, all modules, atomic wallet | **PASSED** (`51 / 51`) |
| `admin_sec_extra.php` | Order refund atomicity, duplicate prevention, CLI script block | **PASSED** (`7 / 7`) |
| `verify_part1_3.php` | `/check-auth` (401/200/suspended), concurrent signups (`curl_multi`), WAL | **PASSED** (1 row per concurrent batch; `oyeanmol` intact) |
| `verify_chrome_all.mjs` | Chrome CDP heartbeat (`3x` `/check-auth`) + UPI mobile (`390x844`) & desktop (`1440x900`) | **PASSED** (`1` minor non-HTTPS clipboard promise rejection on `Copy UPI ID`) |
| `PRAGMA integrity_check` | SQLite database integrity & row counts | **PASSED** (`ok`; `users=1`, `admin_users=0`, `categories=82`, `services=709`) |

---

## 15. Untested Areas

- **Live Render Runtime:** **NOT TESTED** — No push or deployment was performed; `docker/nginx.render.conf.template` and `docker-entrypoint.sh` were verified by code inspection and local Docker parity, not on Render's live proxy.
- **Native Mobile UPI App Handoff:** **NOT TESTED** — Headless Chrome cannot invoke Android/iOS UPI apps (`GPay`/`PhonePe`/`Paytm`) for `upi://pay?...` handoff.
- **HTTPS Clipboard API:** **NOT TESTED** — `navigator.clipboard.writeText()` was only exercised on `http://localhost:8080`.

---

## 16. Production Risks

1. **Data Loss on Render Free (High Risk):** Ephemeral storage resets SQLite and PHP sessions on spin-down, restart, or redeploy.
2. **Unconfirmed Live UPI Account Authorization (Medium/Operational Risk):** `mmirza2457@okaxis` requires explicit owner confirmation before live traffic.
3. **Manual UPI Verification Overhead (Operational):** Because no gateway/auto-crediting is used (per requirements), users/admins must handle manual fund verification outside automated UPI callbacks.
4. **Non-HTTPS Clipboard Fallback (`addfunds.php:341`, Low Risk):** Missing `.catch()` on `navigator.clipboard.writeText()`.

---

## 17. Final Deployment Recommendation

### **2. READY FOR GITHUB PUSH, BUT RENDER DEPLOYMENT BLOCKED.**

- **Why Ready for GitHub Push:** All application code changes (`/check-auth`, SQLite WAL/transactions, auth normalization, Simple UPI button + QR, Admin Panel, and security controls) are clean, linted (`69` files, `0` errors), and verified across all local automated and Chrome CDP checks with `admin_users = 0` and `oyeanmol` intact.
- **Why Render Deployment Is Blocked:**
  1. **Database Persistence:** Render Free ephemeral storage will wipe customer accounts and transactions on spin-down/redeploy; the deployment target/storage choice (ephemeral acceptance vs. persistent disk vs. external DB) must be confirmed first.
  2. **UPI Account Authorization:** Explicit user confirmation authorizing `Mirza Mirza` (`mmirza2457@okaxis`) for live production use is still required.
