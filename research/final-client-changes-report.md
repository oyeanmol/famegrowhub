# FameGrowHub / Adytasia — Final Client Changes Report

## 1. Browser Pages Inspected (Chrome CDP Port 9222)

Connected to existing Chrome CDP session (`http://127.0.0.1:9222`, `Chrome/158.0.8127.108`) without modifying cookies, localStorage, session state, or logging out:
- `https://adytasia.net/api` (active tab `16070ED3389D0BE9FEC69EC3CC0A983F`)
- `https://adytasia.net/` (verified authenticated session via `/logout` link)
- `https://adytasia.net/account` (inspected settings, email, 2FA, and API key section)
- `https://adytasia.net/child-panel` (inspected child panel options & nameservers)
- `https://adytasia.net/tickets` (inspected ticket subjects and instructions)

---

## 2. Actual SMS Panel ID & Configuration Found

- **SMS Panel ID Found**: **NONE**
- **SMS Provider Identity Found**: **NONE**
- **Exact Missing Fields**:
  1. SMS provider name / identity
  2. Exact SMS panel ID
  3. SMS API base URL
  4. SMS API key / credentials
- **Status**: **BLOCKED (Not Implemented)** — Per instructions, no credentials or panel IDs were invented.

---

## 3. SMM Provider Identity, API Details & Missing Credentials

- **SMM Provider Identity**: `Adytasia` (`https://adytasia.net`)
- **API Base URL**: `https://adytasia.net/api/v2` (from `https://adytasia.net/api`)
- **HTTP Method & Auth**: `POST` (`application/x-www-form-urlencoded`) with `key` (API key) and `action` (`services`, `add`, `status`, `refill`, `refill_status`, `cancel`, `balance`)
- **Missing Credential**:
  - `SMM_PROVIDER_API_KEY` — On `https://adytasia.net/account`, `window.modules.siteSettings` reports `{"title":"The key is hidden for security reasons"}`. Clicking `Generate new` (`/account/newkey`) was avoided to prevent rotating or invalidating any live key without explicit authorization.
- **Implementation Status**:
  - Created `includes/smm_provider.php` (`fgh_calculate_selling_price()`, `fgh_smm_provider_request()`, `fgh_sync_provider_services()`, `fgh_forward_order_to_provider()`, `fgh_sync_order_status_from_provider()`).
  - Configured `SMM_PROVIDER_API_URL` (`https://adytasia.net/api/v2`) and `SMM_PROVIDER_API_KEY` (via `getenv('SMM_PROVIDER_API_KEY')` only) in `config/app.php`.
  - Added non-destructive schema columns in `includes/db.php` (`services.provider_service_id`, `services.provider_rate`, `services.margin_applied`; `orders.provider_order_id`, `orders.provider_sync_status`).
  - Hooked idempotent provider order forwarding into `new_order.php` when `provider_service_id` and `SMM_PROVIDER_API_KEY` are configured.

---

## 4. Pricing Calculation & 40% Gross Profit Margin

- **Formula Implemented (`includes/smm_provider.php` `fgh_calculate_selling_price()`)**:
  - `Selling price = Provider cost / 0.60` (`round($providerCost / 0.60, 4)`).
  - Example: `100.00 / 0.60 = 166.6667` (`₹166.67`).
- **Double-Margin Prevention**:
  - `fgh_sync_provider_services()` stores the raw cost in `services.provider_rate`, computes `services.rate` from `provider_rate / 0.60` **once** (`margin_applied = 1`), and leaves all existing local services untouched.

---

## 5. Registration Changes Implemented

- **`signup.php`**: Removed the username input field; customer registration now collects **Mobile Number** (`10`–`15` digits validated) and **Password** (minimum `6` characters).
- **`includes/functions.php`**:
  - `register_local_user()` auto-generates an internal `u<mobile>` identifier when username is omitted, enforces uniqueness across mobile number and username, and preserves existing accounts/emails/balances.
  - `authenticate_local_user()` now matches `username`, non-null `email`, or `whatsapp` (raw or normalized mobile digits), allowing both new mobile-registered users and existing username/email users (`oyeanmol`) to sign in.
- **`index.php`**: Updated login input label/placeholder to `"Mobile Number or Username"`.

---

## 6. Modified & Created Files

- **Created**: `includes/smm_provider.php`, `research/final-client-changes-report.md`
- **Modified**: `config/app.php`, `includes/db.php`, `includes/functions.php`, `signup.php`, `index.php`, `new_order.php`

---

## 7. Test Results & Runtime Environment Status

- **Chrome CDP 9222 Inspection (`https://adytasia.net`)**: **PASSED** (`api`, `account`, `child-panel`, `tickets` inspected; session preserved).
- **Local Runtime Tests (`localhost:8080`, PHP lint, Registration/Login, 40% Margin, Wallet, Admin QA)**: **NOT TESTED IN THIS SESSION** — After the system restart, Docker Desktop (`dockerDesktopLinuxEngine`) did not finish starting (`DOCKER_NOT_READY`) and no host `php` binary is installed (`Get-Command php` returned empty). Test script `verify_phase2_4.php` is prepared in brain `scratch/` for immediate execution once Docker Desktop is running.

---

## 8. Unresolved Blockers

1. **Missing SMS Panel Details**: SMS provider identity, exact SMS panel ID, API URL, and API credentials are missing.
2. **Missing Live `adytasia.net` API Key**: Hidden on `https://adytasia.net/account` (`"The key is hidden for security reasons"`); live service sync and live order forwarding require `SMM_PROVIDER_API_KEY` in the environment.
3. **Local Docker Daemon Stopped**: Docker Desktop (`dockerDesktopLinuxEngine`) did not start within the wait window after system restart, blocking local PHP/HTTP/CDP UI execution against `http://localhost:8080`.
