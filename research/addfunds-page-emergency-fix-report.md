# FameGrowHub — Add Funds Page Emergency Fix Report

## 1. Exact Rendering Root Cause (Why Buttons & QR Were Blank)

- **Root Cause**: `addfunds.php` previously wrapped `#fgh-upi-section` inside `<div id="block_50"><div class="block-bg"></div><div class="container">...` (and `#block_46` similarly had `<div class="block-bg"></div>`).
- In `assets/css/niu2apj536dtr3s2.css` + `assets/css/famegrowhub.css`, `.block-bg` is `position: absolute; inset: 0; width: 100%; height: 100%;` with `background-color: var(--fgh-bg) !important;` (`#090612`). Because `#block_50 .container` and `.fgh-upi-card` had `z-index: auto`, `.block-bg` painted a solid dark overlay **on top of** the entire Add Funds card, hiding the amount input, all 5 UPI buttons, and the `Mirza Mirza` QR code in the rendered page.
- **Fix**:
  1. Removed `<div class="block-bg"></div>` from `#block_50` and `#block_46` in `addfunds.php`.
  2. Added `.block-bg { z-index: 0 !important; pointer-events: none !important; }` and `#block_50 .container, #block_46 .container, .fgh-upi-card, .fgh-pending-order-card { position: relative; z-index: 2; }` in `assets/css/famegrowhub.css`.

---

## 2. Duplicate Pending Transactions Root Cause & Fix

- **Root Cause**: Clicking multiple UPI app buttons (e.g., trying Google Pay, then PhonePe, then Pay by any UPI app on desktop/mobile) sent `initiate_upi` with a newly rotated `tx_ref` on every click, creating repeated `₹500` `pending` rows in `upi_payment_intents`.
- **Fix (`addfunds.php`)**:
  - `POST action=initiate_upi` now checks for an existing `pending` intent for the same `user_id`, same `amount_inr` (within `₹0.01`), and same `pending_order_ref` created within the last 10 minutes. If found, it reuses that `tx_ref` and updates `upi_app` instead of inserting a duplicate `pending` row.
  - Page load and page refresh (`GET /addfunds`) never create any `upi_payment_intents` row.

---

## 3. Payment Status Lifecycle Fix

- Replaced the misleading `"Your payment has been initiated"` message with accurate states:
  - Initial: **`Status: Ready to pay.`** *"Choose a UPI app or scan the QR code. Your wallet will be updated after payment verification."*
  - On click: **`Status: Opening UPI app...`** while attempting synchronous `<a href>` navigation.
  - After `1200ms` if still on page: **`Status: Payment pending verification.`** *"Unable to open this payment app? Try Pay by any UPI app or scan the QR code."*
- Wallet crediting remains strictly gated on server-side verification (`verify_and_credit_upi_intent()`).

---

## 4. Files Modified

- `addfunds.php` — Removed `.block-bg` overlay elements, added 10-minute idempotent deduplication in `initiate_upi`, and updated status lifecycle wording.
- `assets/css/famegrowhub.css` — Added `z-index: 0; pointer-events: none;` on `.block-bg` and `position: relative; z-index: 2;` on `#block_50 .container`, `#block_46 .container`, `.fgh-upi-card`, and `.fgh-pending-order-card`.

---

## 5. Responsive UI & Screenshot Verification

Verified in headless Chrome CDP across all 4 required viewports with `consoleErrors = []` and `failedRequests = []`:

| Viewport | Horizontal Overflow | Amount Input | All 5 UPI Buttons Visible | QR Visible (`737x1024`) | Screenshot |
|---|---|---|---|---|---|
| `390 x 844` (Mobile) | `false` | `298x40` | Yes (`298x48` / `298x50`) | `240x333` (`complete: true`) | `research/famegrowhub-ui-recovery/addfunds_390x844.png` |
| `430 x 932` (Mobile) | `false` | `338x40` | Yes (`338x48` / `338x50`) | `240x333` (`complete: true`) | `research/famegrowhub-ui-recovery/addfunds_430x932.png` |
| `1366 x 768` (Desktop) | `false` | `566x40` | Yes (`566x48` / `278x50`) | `240x333` (`complete: true`) | `research/famegrowhub-ui-recovery/addfunds_1366x768.png` |
| `1440 x 900` (Desktop) | `false` | `610x40` | Yes (`610x48` / `300x50`) | `240x333` (`complete: true`) | `research/famegrowhub-ui-recovery/addfunds_1440x900.png` |

---

## 6. Payment URI, Button & Deduplication Test Results

- Tested all 5 buttons individually at `₹100` in Chrome CDP (`390x844` Android UA) using real mouse clicks (`Input.dispatchMouseEvent`):
  - `#fgh-upi-pay-btn` -> `upi://pay?pa=mmirza2457%40okaxis&pn=Mirza%20Mirza&tr=...&tn=FameGrowHub&am=100.00&cu=INR`
  - `#fgh-upi-btn-gpay` -> `tez://upi/pay?pa=mmirza2457%40okaxis&pn=Mirza%20Mirza&tr=...&tn=FameGrowHub&am=100.00&cu=INR`
  - `#fgh-upi-btn-phonepe` -> `phonepe://pay?pa=mmirza2457%40okaxis&pn=Mirza%20Mirza&tr=...&tn=FameGrowHub&am=100.00&cu=INR`
  - `#fgh-upi-btn-paytm` -> `paytmmp://pay?pa=mmirza2457%40okaxis&pn=Mirza%20Mirza&tr=...&tn=FameGrowHub&am=100.00&cu=INR`
  - `#fgh-upi-btn-other` -> `upi://pay?pa=mmirza2457%40okaxis&pn=Mirza%20Mirza&tr=...&tn=FameGrowHub&am=100.00&cu=INR`
- **Deduplication Verified**: Clicking all 5 buttons in sequence for `₹100` created **1** `pending` row in `upi_payment_intents` (reused `tx_ref`), with `balance = 0`.
- **PHP Lint & Regression**: `70` PHP files (`0` errors), Customer Functional QA (`34 / 34` passed), Admin QA (`51 / 51` passed); `users = 1` (`oyeanmol`), `admin_users = 0`.

---

## 7. Remaining Limitations

- **Physical Android/iOS Device App Launch (`NOT TESTED` on physical hardware)**: Headless Chrome on Windows verifies real protocol navigation attempts (`upi://`, `tez://`, `phonepe://`, `paytmmp://`), while physical device app-switching requires a real Android/iOS device with UPI apps installed.
- **Automated Payment Verification**: No paid payment gateway is configured; pending UPI deposits remain in `pending` state until verified server-side.
