# FameGrowHub — Render Automatic Reload & Authentication Consistency Fix Report

## 1. Automatic Reload Root Cause

- **Root Cause**: `assets/js/1wch7enqkklzt9md.js` (loaded on authenticated pages where `window.modules.layouts.auth === 1`) executes a 60-second session heartbeat (`setTimeout(checkAuth, 6e4)`) that requests `GET /check-auth`.
- Because `/check-auth` was not implemented in the application, Nginx returned `HTTP 404`, triggering the AJAX `error` callback (`localStorage.removeItem("lastCheckAuth"); window.location.href = window.location.pathname;`) and causing repeated automatic page reloads every ~60 seconds.
- **Fix Implemented**: Created [check-auth.php](file:///c:/Downloads/adytasia/check-auth.php) and added `location = /check-auth { rewrite ^ /check-auth.php last; }` to both [nginx.conf](file:///c:/Downloads/adytasia/nginx.conf) and [nginx.render.conf.template](file:///c:/Downloads/adytasia/docker/nginx.render.conf.template). It returns `HTTP 200` `{"authenticated":true}` for active sessions and `HTTP 401` `{"authenticated":false}` only when a session is genuinely expired or suspended.

## 2. Authentication Inconsistency Root Causes & Render Storage Assessment

1. **Render Free Ephemeral Storage (Primary Cause Across Spin-Downs/Deploys)**:
   - On Render Free, no persistent disk is attached; `database/adytasia.sqlite` and PHP session files live on the container's ephemeral filesystem.
   - Whenever Render spins down the idle Free instance, restarts the container, or deploys a new build, `docker-entrypoint.sh` initializes a fresh SQLite database from `schema.sql` and `seed_catalogue.json`. Accounts created prior to spin-down/redeploy disappear (`"Invalid username or password"`), and existing session cookies lose their server-side session files.
2. **In-Container Consistency & Concurrency Fixes**:
   - **Canonical DB Path & WAL Mode (`includes/db.php`)**: Resolved `realpath()` canonical paths for `database/` and `SQLITE_DB_PATH`, set `PRAGMA busy_timeout = 10000;` and `PRAGMA journal_mode = WAL;`, and added safe `error_log()` diagnostics.
   - **Atomic Signup & Normalization (`includes/functions.php`)**: Normalized `username` (`trim`) and `email` (`strtolower(trim())`), wrapped `register_local_user()` in `BEGIN IMMEDIATE` with `try/catch` + `ROLLBACK` to prevent concurrent signup race exceptions, and added safe diagnostic `error_log()` calls (never logging passwords, hashes, session IDs, or tokens).
   - **Session Lifetime (`includes/functions.php`)**: Set `session.gc_maxlifetime = 7200` to match the 2-hour idle session timeout.

## 3. Files Modified & Created

- Created: `check-auth.php`
- Modified: `nginx.conf`, `docker/nginx.render.conf.template`, `includes/db.php`, `includes/functions.php`

## 4. Test Results

- **PHP Syntax Lint**: `69` files checked, `0` errors.
- **`/check-auth`**: Unauthenticated returned `HTTP 401` (`{"authenticated":false}`); authenticated returned `HTTP 200` (`{"authenticated":true}`).
- **Signup & Login Consistency**: `SQLite journal_mode = wal`, case-insensitive duplicate username/email rejection, case-variation login (`302`), existing `oyeanmol` account preserved.
- **Customer & Admin Regression**: `34 / 34` customer routes (`qa.php`) and `51 / 51` admin checks (`admin_qa.php`) passed (`0` failures).

## 5. Remaining Limitations

- **Render Free Ephemeral Storage**: Without a persistent database or Render persistent disk (paid tier), user accounts, orders, and rate-limit counters created at runtime still reset whenever Render replaces or spins down the Free container.
