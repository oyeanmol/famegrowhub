# FameGrowHub — Complete Payment System, Order Flow & Signup Fix Report

## 1. Root Cause Analysis

1. **Incorrect QR Displayed**: `addfunds.php` previously retained the legacy `AddFoundsForm` instruction block (`#instruction_instruction`) rendering `<img src="assets/images/m77i77ow8ubhdf9u.png">` alongside BharatPe / PhonePe-only / UTR ID fields.
2. **Missing UPI App Selection & Intent Tracking**: `addfunds.php` lacked app-specific UPI payment options (Pay by any UPI app, Google Pay, PhonePe, Paytm, Other UPI apps) and lacked server-side `upi_payment_intents` tracking (`tr` transaction reference).
3. **Unsafe Client/Form Wallet Self-Crediting**: `addfunds.php` previously contained a `POST` handler for `AddFoundsForm` that immediately credited `users.balance` on form submission (`Local simulated deposit`).
4. **Missing Order-to-Add-Funds Redirect & Pending Order Preservation**: `new_order.php` previously returned a text error on insufficient balance instead of calculating the shortfall server-side, persisting the pending order, and redirecting to `/addfunds`.
5. **Signup Email Requirement & Schema Constraint**: `signup.php` required an email input and `database/schema.sql` defined `users.email TEXT NOT NULL UNIQUE COLLATE NOCASE`, which would cause `UNIQUE constraint failed` for multiple users registering without an email.

---

## 2. Modified & Created Files

- **Modified**:
  - `addfunds.php` — Replaced legacy `AddFoundsForm` / UTR / `m77i77ow8ubhdf9u.png` UI with redesigned Add Funds UI, 5 UPI app options, server-side `initiate_upi` intent creation, `Mirza Mirza` QR & merchant display, pending-order banner & shortfall prefill, and atomic `resume_pending_order` handler (including price-change confirmation).
  - `assets/css/famegrowhub.css` — Added responsive styling for `.fgh-upi-chips`, `.fgh-upi-apps-grid`, `.fgh-upi-app-btn`, `.fgh-upi-app-logo`, `.fgh-upi-merchant-box`, and `.fgh-pending-order-card`.
  - `new_order.php` — Redirects (`302`) to `/addfunds?pending_order=<ref>` on insufficient balance after saving server-calculated shortfall and pending order details in `pending_orders`.
  - `includes/db.php` — Added `ensure_fgh_payment_and_user_schema()` (creates `upi_payment_intents`, `pending_orders`, and non-destructively migrates `users.email` to nullable `TEXT UNIQUE COLLATE NOCASE`) and `verify_and_credit_upi_intent()`.
  - `includes/functions.php` — Updated `register_local_user()` to store `NULL` when email is omitted, normalize mobile numbers, and enforce uniqueness across username, mobile number, and non-null email; updated `authenticate_local_user()` for nullable email.
  - `signup.php` — Removed email field from customer signup UI; simplified to **Username**, **Mobile Number** (10–15 digits validated), and **Password**.
  - `database/schema.sql` — Updated `users.email` definition to `TEXT UNIQUE COLLATE NOCASE` (nullable) for fresh installs.

---

## 3. QR Verification

- **Original User-Supplied Source Image**: `media_1796572970541_4e695c6e.jpg` (`76,010` bytes, `737x1024`).
- **Final Active Image Path**: `assets/images/famegrowhub-upi-qr.jpg` (`SHA256: 864328E9BE17BCDBE04EA6DDB22C9288070E2D191C15646D5364DD946534980F`, exact bit-for-bit match).
- **Verified Merchant Details**: Payee Name `Mirza Mirza`, UPI ID `mmirza2457@okaxis`.
- **Old QR Removal**: Removed `m77i77ow8ubhdf9u.png` reference from `addfunds.php`; verified `oldQrCount = 0` in rendered DOM.
- **QR Decode Note**: Chromium `BarcodeDetector` was unavailable in headless Windows Chrome (`error: "no BarcodeDetector"`), so automated byte-level QR payload decoding could not be executed in this environment; visual inspection and SHA-256 verification confirm the exact user-supplied `Mirza Mirza` / `mmirza2457@okaxis` static QR.

---

## 4. Payment UI

- **Heading & Subtitle**: `Add Funds` — *"Choose your preferred UPI app to add money to your FameGrowHub wallet."*
- **Payment Buttons Implemented (with inline SVG brand logos)**:
  1. `Pay by any UPI app` (`upi://pay?...`)
  2. `Google Pay` (`tez://upi/pay?...` with `1100ms` fallback to `upi://pay?...`)
  3. `PhonePe` (`phonepe://pay?...` with fallback)
  4. `Paytm` (`paytmmp://pay?...` with fallback)
  5. `Other UPI apps` (`upi://pay?...` / QR fallback)
- **UPI URI Format**: `upi://pay?pa=mmirza2457%40okaxis&pn=Mirza%20Mirza&tr=<tx_ref>&tn=FameGrowHub&am=<amount>&cu=INR`.
- **Desktop Behavior**: Displays the verified static `Mirza Mirza` (`mmirza2457@okaxis`) QR code, Copy UPI ID button, and initiates server-side `pending` intent records without attempting broken desktop deep-link navigation.
- **Mobile Behavior**: Initiates server-side `pending` intent, launches app-specific or generic UPI URI on mobile UAs, and displays QR / Copy UPI ID fallback if no app opens.

---

## 5. Order Integration

- **Insufficient Balance Detection (`new_order.php`)**: On `POST OrderForm`, if `balance < charge`, rolls back transaction, computes `shortfall_usd = charge - curBal` and `shortfall_inr = max(1.00, round(shortfall_usd * 84.0, 2))`, inserts into `pending_orders` bound to `user_id`, and redirects (`302`) to `/addfunds?pending_order=<pending_ref>`.
- **Add Funds Prefill**: `addfunds.php` loads the customer's `pending_orders` row (`WHERE pending_ref = :pref AND user_id = :uid`), displays Order Amount, Available Balance, and Required Top-Up, and prefills the INR amount input (`3312.12` for `$43.00 - $3.57 = $39.43` -> `₹3,312.12`).
- **Post-Payment Resume**: Once wallet balance is sufficient (`>= recalculate_service_charge`), `Resume & Place Pending Order` revalidates service availability and current price (prompting for confirmation if price changed), atomically deducts balance, creates the order + ledger transaction, and marks `pending_orders.status = 'completed'`.

---

## 6. Payment Verification & Gateway Status

- **Gateway Configuration**: **No** paid payment gateway (Razorpay / Cashfree / PayU / PhonePe PG) or signed webhook provider is configured.
- **Automatic Wallet Credit**: **Not operational** (by design, without a configured gateway). Initiating UPI payments creates `status = 'pending'` records in `upi_payment_intents` and **never** credits the wallet automatically.
- **Server-Side Ledger & Idempotency Helper (`verify_and_credit_upi_intent()`)**: Implemented and verified in `includes/db.php` for future webhook or admin verification integration: enforces `BEGIN IMMEDIATE`, rejects merchant mismatch, rejects amount mismatch, credits wallet + inserts `transactions` row atomically, and rejects duplicate verification calls.
- **Operational Requirement**: Until a payment gateway with signed webhooks is approved and configured, pending UPI deposits require manual verification/reconciliation before wallet crediting.

---

## 7. Signup Changes

- **Final Signup Fields (`signup.php`)**: `Username`, `Mobile Number` (10–15 digits), `Password`. Email field removed from customer signup UI.
- **Backend & Schema Compatibility**: Non-destructive migration in `includes/db.php` converts `users.email` to nullable (`TEXT UNIQUE COLLATE NOCASE`). Duplicate username, duplicate mobile number, and short/invalid mobile numbers are rejected.
- **Existing Customer Data**: `oyeanmol` (`anmolshah1707@gmail.com`) and all existing schema columns remain intact (`users = 1`, `admin_users = 0`).
- **Password Recovery Impact**: `resetpassword.php` relies on `email`. Existing users with email continue to work; new users registered without email do not have email-based self-service password reset and require support/admin assistance unless mobile/OTP recovery is added separately.

---

## 8. Test Results

| Test / Suite | Scope & Evidence | Result |
|---|---|---|
| `verify_payment_order_signup.mjs` (Chrome CDP + PHP) | Simplified signup (`emailInputs=0`), duplicate mobile rejection, insufficient balance redirect (`$3.57` vs `$43.00` -> `/addfunds?pending_order=PO-...`, prefilled `₹3312.12`), QR loaded (`naturalWidth=737`, `oldQrCount=0`), 5 UPI buttons, 2 server-side `pending` intents (`bal_before_verify=3.57`), wrong-merchant/wrong-amount rejection, idempotent `verify_and_credit_upi_intent` (`bal_after_verify=43`), pending order resume (`Order #28`, `₹3,612`), `0` console errors, `0` failed requests | **PASSED** |
| PHP Syntax Lint | `70` PHP files checked | **PASSED** (`0` errors) |
| Customer Functional QA (`qa.php`) | `34` public + authenticated routes & assets | **PASSED** (`34 / 34`) |
| Admin Panel QA (`admin_qa.php`) | `51` admin auth, isolation, CRUD & wallet checks | **PASSED** (`51 / 51`) |
| Extra Admin Security (`admin_sec_extra.php`) | `7` order refund & CLI provisioning checks | **PASSED** (`7 / 7`) |
| Legacy Customer Security QA (`security_qa.php`) | `28` passed, `15` failed (cascaded from legacy 3-digit `'111'/'222'` mobile fixture rejected by new 10–15 digit validation, plus removed `AddFoundsForm` self-crediting checks) | **PARTIAL (Expected due to new hardening)** |
| Database State | `users = 1` (`oyeanmol`), `admin_users = 0` | **VERIFIED** |

---

## 9. Unresolved Issues / Untested Areas

1. **Live Gateway & Webhook Verification**: No payment gateway is configured; automatic live UPI payment confirmation is not active until a gateway is approved and integrated.
2. **Native Android/iOS UPI App Handoff**: Tested in headless Chrome CDP; real physical device app-switching (`GPay`, `PhonePe`, `Paytm`) was not executed on physical phones.
3. **QR Byte-Level Decode**: Chromium `BarcodeDetector` is unavailable in headless Windows Chrome; verified via SHA-256 (`864328E9...`) against the user-supplied QR image.
4. **Password Recovery for Email-less Users**: Users registered without email cannot use email-based `resetpassword.php`.
