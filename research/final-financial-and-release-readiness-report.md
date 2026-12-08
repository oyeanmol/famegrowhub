# FameGrowHub — Final Financial & Release-Readiness Audit Report

**Audit Date:** 2026-12-09  
**Scope:** Independent financial, currency, margin, provider-balance, mocked order-lifecycle, Git integrity, and SMS readiness audit.

---

## 1. Currency & Pricing Audit

- **Customer Currencies (`includes/functions.php` `get_supported_currencies()`)**:
  - `USD` (`$`, `1.0`), `BDT` (`৳`, `120.0`), `EUR` (`€`, `0.92`), `GBP` (`£`, `0.79`), `INR` (`₹`, `84.0`), `PKR` (`Rs`, `278.0`).
  - Session-backed via `get_selected_currency()` (`$_SESSION['currency']`).
- **Provider Currency & Rate Units (`https://adytasia.net/api/v2`)**:
  - Live `action=balance` returned `{"balance":"0.0000000","currency":"USD"}` — all Adytasia provider rates are denominated in **USD**.
  - Verified live `action=services` (`707` services) across all 6 provider types:
    - **Per-1 unit** (`min=1, max=1`): `Package` (`18` services, e.g., `3893` at `$75.00`) and `Custom Comments Package` (`26` services, e.g., `3301` at `$3.528`).
    - **Per-1,000 units**: `Default` (`642`, e.g., `3823` at `$2.016`), `Custom Comments` (`16`, e.g., `3793` at `$4.9616`), `Mentions` (`4`, e.g., `3210` at `$2.52`), `Poll` (`1`, e.g., `1641` at `$0.6238`).
  - `calculate_service_charge()` (`includes/db.php`) handles both per-1 (`min_order=1 && max_order=1 || stripos($type, 'package') !== false`) and per-1,000 services accurately.
- **40% Gross Margin & USD-to-INR Conversion (`Selling Price = Provider Cost / 0.60`)**:
  - Verified directly from SQLite after live sync (`audit_financial_readiness.php`):
    - Service `3893` (`Package`, qty `1`): Provider `$75.00` -> Selling `$125.00` (`₹10,500.00` at `84.0`) -> Gross Margin `40%`.
    - Service `208` (`Default`, qty `1,000`): Provider `$8.775` -> Selling `$14.625` (`₹1,228.50`) -> Gross Margin `40%`.
    - Service `208` (`Default`, qty `2,500`): Provider `$21.9375` -> Selling `$36.5625` (`₹3,071.25`) -> Gross Margin `40%`.
    - Service `3301` (`Custom Comments Package`, qty `1`): Provider `$3.528` -> Selling `$5.88` (`₹493.92`) -> Gross Margin `40%`.
  - **UI vs. DB Price Sync Defect Caught & Fixed (`new_order.php`)**:
    - Audit detected `window.modules.siteOrder` still held stale pre-margin `orig_price` values (`64.24` vs SQLite `125` for `3893`).
    - Fixed `new_order.php` by injecting `$fghDbRates` from SQLite `services.rate` into `window.modules.siteOrder.services[id].orig_price` once at render time before single-pass currency conversion (`orig_price * fghCur.rate`), ensuring client UI and server billing match across `USD` and all converted currencies without double conversion or double margin.

---

## 2. Provider Balance & Insufficient Provider Funds Handling

- **Live Provider Balance**: `{"balance":"0.0000000","currency":"USD"}`.
- **Safe Failure Handling (`includes/smm_provider.php`)**:
  - Simulated provider returning `{"error":"Not enough funds on balance"}`:
    - `fgh_forward_order_to_provider()` returns `[false, 'Not enough funds on balance']` and marks `orders.provider_sync_status = 'failed'` with `provider_order_id = NULL`.
    - Local customer wallet balance (`185.375` after `$14.625` order deduction) remained unchanged (`bal_after_prov_fail = 185.375`), preventing double deduction or negative balances.

---

## 3. Order Lifecycle Verification (Mocked Responses Only)

- **Local Deduction -> Provider Failure -> Safe Retry -> Idempotency -> Status Sync**:
  - Initial customer balance `$200.00` -> Order `208` x `1,000` (`$14.625`) -> Balance `$185.375`, Order `Pending`.
  - Mocked provider failure -> `provider_sync_status = 'failed'`, `provider_order_id = null`, balance `$185.375`.
  - Mocked retry success -> `provider_order_id = '770011'`, `provider_sync_status = 'submitted'`.
  - Duplicate retry call -> returned immediately without calling transport (`retry_calls = 1`).
  - Mocked status sync -> updated `start_count = 55`, `remains = 250`, `status = 'In progress'`.
  - Zero real paid orders were submitted.

---

## 4. Git Integrity

- **`git status --short`**:
  - Modified (`M`): `config/app.php`, `docker-compose.yml`, `includes/db.php`, `includes/functions.php`, `index.php`, `new_order.php`, `signup.php`.
  - Untracked (`??`): `includes/smm_provider.php`, `research/` reports, and `research/famegrowhub-ui-recovery/*.png` screenshots.
- **Why Earlier Reports Showed a Clean Working Tree**:
  - Earlier reports (`final-github-push-report.md` and the previous push turn) ran `git status` immediately after committing and pushing (`a35b490`) all prior changes to `origin/main`. Subsequent edits for mobile+password registration and Adytasia SMM integration are currently uncommitted in the working tree as expected.
- **`git check-ignore -v`**:
  - `.gitignore:2:.env` ignores `.env` (containing `SMM_PROVIDER_API_KEY`).
  - `.gitignore:9:database/*.sqlite` ignores `database/adytasia.sqlite`.
- **`git ls-files`**: Confirmed all modified core source files (`addfunds.php`, `api/v2.php`, `config/app.php`, `docker-compose.yml`, `includes/db.php`, `includes/functions.php`, `index.php`, `massorder.php`, `new_order.php`, `signup.php`) are tracked in Git. Zero secrets committed.

---

## 5. SMS Integration Status

- **Status**: **BLOCKED** — Exact SMS provider name, SMS panel ID, API URL, and API credentials are unavailable. No placeholder or invented credentials were added.

---

## 6. QA & Remaining Blockers

- **PHP Lint**: `71` files checked, `0` errors (`new_order.php` re-linted after fix).
- **Customer Functional QA (`qa.php`)**: `34 / 34` passed (`lint_errors=0`, `http_failures=0`).
- **Database State**: `users = 1` (`oyeanmol`), `admin_users = 0`.
- **Remaining Release Blockers**:
  1. **Provider Balance (`$0.00 USD`)**: Live Adytasia provider orders cannot be fulfilled until the `adytasia.net` provider account is funded.
  2. **SMS Panel Integration**: Blocked pending exact SMS provider details and credentials.
  3. **Render Free Ephemeral Storage & Live UPI Authorization**: Render persistent storage strategy and owner authorization for `mmirza2457@okaxis` remain external deployment prerequisites.
