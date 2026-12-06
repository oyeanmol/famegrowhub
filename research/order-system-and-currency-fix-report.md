# FameGrowHub — Order System & Currency Persistence Fix Report

## 1. Root Cause of the Order System Issues

1. **Form Action & Login POST Collision (`new_order.php`, `index.php`)**:
   - `#order-form` in `new_order.php` previously posted to `action="/"` instead of `/new-order`.
   - `index.php` ran the `LoginForm` POST handler on every `POST` request to `/` without checking `isset($_POST['LoginForm'])`, causing login validation/CSRF/reCAPTCHA logic to execute on order submissions and shifting the URL from `/new-order` to `/`.
2. **Package / Fixed-Price Service Charge Underbilling (`new_order.php`, `api/v2.php`, `massorder.php`)**:
   - Package/fixed-price services (`min_order = 1` and `max_order = 1`, e.g., service `3894` `$43.00 per 1`, `3893` `$64.24 per 1`) were divided by `1000.0` (`($rate / 1000.0) * $quantity`), charging `$0.043` instead of `$43.00`.
3. **Lack of Post/Redirect/Get (PRG) & Double-Click Guard (`new_order.php`)**:
   - Submitting `#order-form` returned HTML directly on `POST`, allowing browser refresh (`F5`) to re-submit the order POST.

## 2. Root Cause of the Currency Reset Issue

1. **Hardcoded USD Configuration in `window.modules.siteOrder` (`new_order.php`)**:
   - `window.modules.siteOrder.currency` was hardcoded to `{"template":"${{value}}","original_template":"${{value}}","converted":false}` and all service `price` / `rate_formatted` fields were hardcoded in USD (`$`).
   - Whenever a user selected a non-USD currency (e.g., `INR`) and changed a service, category, or quantity, `assets/js/1wch7enqkklzt9md.js` (`updateCharge()` / `updateServices()`) recalculated `#charge` and dropdown labels using the hardcoded USD template (`${{value}}`), making prices and currency formatting snap back to USD.
2. **Missing `GBP` Currency & Legacy `/change-currency` 404 (`includes/functions.php`, `includes/auth_footer.php`)**:
   - `GBP` was absent from `get_supported_currencies()`.
   - Clicking `[data-rate-key]` triggered both `auth_footer.php`'s `?currency=` reload and `1wch7enqkklzt9md.js`'s `POST /change-currency` (which returned `HTTP 404`).

## 3. Files Modified & Created

- **Modified**:
  - `includes/db.php` — Added shared `calculate_service_charge(array $svc, int $quantity, int $runs = 1): float`.
  - `includes/functions.php` — Added `GBP` (`£`, rate `0.79`) to `get_supported_currencies()`.
  - `includes/auth_footer.php` — Added `ev.stopImmediatePropagation()` in capture phase on `a[data-rate-key]` click handler.
  - `index.php` — Gated login POST handler on `isset($_POST['LoginForm'])`.
  - `new_order.php` — Fixed `<form action="/new-order">`, added PRG flash (`$_SESSION['order_flash']`), used `calculate_service_charge()`, formatted notices in `$activeCurrency`, added double-click submit guard, and applied `$activeCurrency` (`currency.template`, `converted`, and single-pass `orig_price * rate` conversion) to `window.modules.siteOrder` and initial `#orderform-service` options.
  - `api/v2.php` & `massorder.php` — Updated to use `calculate_service_charge()`.
  - `nginx.conf` & `docker/nginx.render.conf.template` — Added `location = /change-currency { rewrite ^ /change-currency.php last; }`.
- **Created**:
  - `change-currency.php` — CSRF-protected `POST` endpoint returning JSON for supported currency updates.

## 4. Order Placement Test Results

- **Valid Package Order (`3894`, `$43.00 per 1`, INR selected)**: Placed Order `#21` (`url: /new-order`, `alert: "Order #21 placed! Charge: ₹3,612."`, DB balance `$100.00 -> $57.00`, `orders = 1`, `sum_chg = 43`).
- **Valid Per-1000 Order (`3440`, `$2.016 per 1000`, qty `1000`, EUR selected)**: Placed Order `#27` (`alert: "Order #27 placed! Charge: €1.85."`, DB balance `$10.00 -> $7.984`).
- **Insufficient Balance (`3893`, `$64.24` vs `$57.00` balance)**: Rejected (`"Insufficient balance (₹4,788 available, ₹5,396.16 required). Please add funds first."`), balance remained `$57.00`.
- **Missing Link**: Rejected (`"Please select a service and enter a valid link."`), balance unchanged.
- **Out-of-Range Quantity (`99999999`)**: Rejected (`"Quantity must be between 1 and 1000."`), balance unchanged.
- **Duplicate Submission (< 5s)**: Rejected (`"Duplicate order submission detected. Please wait a few seconds before placing the same order again."`), no duplicate order or deduction.
- **Order History (`/orders`)**: Displayed Order `#21` (`₹3,612`) with zero horizontal overflow (`390x844`).

## 5. Currency Persistence Test Results (Chrome CDP)

Tested switching Service A -> Service B -> Service A (verifying zero double conversion), changing category, and updating quantity:

| Currency | Header Retained | `siteOrder.currency.template` | Service A (`3893`) -> Service B (`3894`) -> Service A | Category 2 (`3440` x1000) |
|---|---|---|---|---|
| `INR` (`₹`) | `true` | `₹{{value}}` | `₹5396.16` -> `₹3612.00` -> `₹5396.16` | `₹169.344` |
| `EUR` (`€`) | `true` | `€{{value}}` | `€59.1008` -> `€39.56` -> `€59.1008` | `€1.8547` |
| `GBP` (`£`) | `true` | `£{{value}}` | `£50.7496` -> `£33.97` -> `£50.7496` | `£1.5926` |
| `BDT` (`৳`) | `true` | `৳{{value}}` | `৳7708.80` -> `৳5160.00` -> `৳7708.80` | `৳241.92` |
| `PKR` (`Rs`) | `true` | `Rs{{value}}` | `Rs17858.72` -> `Rs11954.00` -> `Rs17858.72` | `Rs560.448` |

## 6. Wallet & Database Integrity Results

- All SQLite wallet deductions remain authoritative in USD using `BEGIN IMMEDIATE` + `WHERE id = :uid AND balance >= :c`.
- Failed, invalid, missing-field, insufficient-balance, and duplicate orders caused zero wallet deductions.
- Temporary test accounts cleaned up; `users = 1` (`oyeanmol` preserved), `admin_users = 0`.

## 7. Browser Console, Network & QA Results

- **Chrome CDP (`1440x900` & `390x844`)**: `consoleErrors = []`, `failedRequests = []`.
- **PHP Syntax Lint**: `70` files checked, `0` errors.
- **Customer Functional QA (`qa.php`)**: `34 / 34` passed (`lint_errors=0`, `http_failures=0`).
- **Customer Security QA (`security_qa.php`)**: `43 / 43` passed (`failed=0`).
- **Admin QA (`admin_qa.php`)**: `51 / 51` passed (`failed=0`).

## 8. Unresolved Issues

- None for order placement or currency persistence. Changes remain uncommitted/unpushed locally per instructions.
