# FameGrowHub — UPI Payment Button Functional Fix Report

## 1. Root Cause Analysis

1. **Asynchronous `fetch()` Before Deep-Link Navigation (`addfunds.php`)**:
   - The previous `initiatePayment(appKey)` handler awaited `fetch('/addfunds', ...)` before assigning `window.location.href = res.uri`. On mobile browsers (iOS Safari and strict Android WebViews/Chrome), custom-scheme navigation inside an asynchronous callback is blocked or ignored because the user-gesture activation token expires.
2. **Non-Link `<button>` Elements & `isMobile` Gate**:
   - All 5 payment options were `<button type="button">` elements gated behind `if (isMobile && res.uri)`, so clicking them on desktop browsers or responsive desktop devtools did not attempt any `upi://` / app-scheme navigation at all.

---

## 2. Files Modified

- `addfunds.php`:
  - Converted all 5 payment buttons (`#fgh-upi-pay-btn`, `#fgh-upi-btn-gpay`, `#fgh-upi-btn-phonepe`, `#fgh-upi-btn-paytm`, `#fgh-upi-btn-other`) to real `<a href="...">` anchor elements whose `href` is synchronously maintained via `syncUiState()` and `buildUpiUri()`.
  - Updated `POST action=initiate_upi` to accept a validated `tx_ref` (`^FGH[A-Z0-9]{10,32}$`) with `INSERT OR IGNORE` into `upi_payment_intents`, allowing the exact `tr` embedded in the synchronous `<a href>` to be recorded server-side via `navigator.sendBeacon()` (with `fetch(..., { keepalive: true })` fallback) without delaying or blocking the user-initiated navigation.
  - Added a `1200ms` non-blocking fallback notice: *"Unable to open this payment app? Try Pay by any UPI app or scan the QR code."*
- `assets/css/famegrowhub.css`:
  - Updated `.fgh-upi-app-btn` for `<a>` anchor elements (`text-decoration: none !important`, `.is-disabled` state).

---

## 3. Event-Handler & URI Implementation

- **URI Structure**:
  - **Pay by any UPI app / Other UPI apps**: `upi://pay?pa=mmirza2457%40okaxis&pn=Mirza%20Mirza&tr=<tx_ref>&tn=FameGrowHub&am=<2-decimal>&cu=INR`
  - **Google Pay**: `tez://upi/pay?...` (Android/desktop) or `gpay://upi/pay?...` (iOS)
  - **PhonePe**: `phonepe://pay?...`
  - **Paytm**: `paytmmp://pay?...`
- **Synchronous Click Flow**:
  1. Validates `#fgh-upi-amount` (`₹1`–`₹100,000`); if invalid, calls `ev.preventDefault()` and displays inline error.
  2. Sets `href` synchronously with `currentTxRef`, fires `recordIntentBeacon(appKey, val, usedRef)`, and lets the browser perform native `<a>` navigation immediately on the click event.
  3. Keeps `upi_payment_intents.status = 'pending'` and `users.balance` untouched (`0` fake wallet credits).

---

## 4. Individual Button Test Results (Chrome CDP, Amount = `₹100`)

Executed real mouse clicks (`Input.dispatchMouseEvent`) on `http://localhost:8080/addfunds` with Android Chrome UA (`390x844`):

| Button ID | Label | Captured Protocol Request (`Network.requestWillBeSent`) | Server Intent (`upi_payment_intents`) |
|---|---|---|---|
| `#fgh-upi-pay-btn` | Pay by any UPI app | `upi://pay?pa=mmirza2457%40okaxis&pn=Mirza%20Mirza&tr=FGH202612061819505Y1M5NB&tn=FameGrowHub&am=100.00&cu=INR` | `generic`, `₹100`, `pending` |
| `#fgh-upi-btn-gpay` | Google Pay | `tez://upi/pay?pa=mmirza2457%40okaxis&pn=Mirza%20Mirza&tr=FGH20261206181952DYPA3TN&tn=FameGrowHub&am=100.00&cu=INR` | `gpay`, `₹100`, `pending` |
| `#fgh-upi-btn-phonepe` | PhonePe | `phonepe://pay?pa=mmirza2457%40okaxis&pn=Mirza%20Mirza&tr=FGH20261206181952BXIL2H2&tn=FameGrowHub&am=100.00&cu=INR` | `phonepe`, `₹100`, `pending` |
| `#fgh-upi-btn-paytm` | Paytm | `paytmmp://pay?pa=mmirza2457%40okaxis&pn=Mirza%20Mirza&tr=FGH202612061819527DGF35P&tn=FameGrowHub&am=100.00&cu=INR` | `paytm`, `₹100`, `pending` |
| `#fgh-upi-btn-other` | Other UPI apps | `upi://pay?pa=mmirza2457%40okaxis&pn=Mirza%20Mirza&tr=FGH202612061819534JZR5BR&tn=FameGrowHub&am=100.00&cu=INR` | `other`, `₹100`, `pending` |

- **Fallback Banner**: Displayed after `1200ms` (`display: block`) when no native UPI app handled the scheme.
- **Wallet Balance**: Remained `0` across all 5 clicks.
- **Console Errors**: `0` (`consoleErrors = []`).

---

## 5. Platform & Regression Test Results

- **Android (Emulated Chrome CDP)**: Real protocol navigation attempts (`upi://`, `tez://`, `phonepe://`, `paytmmp://`) verified on real user mouse clicks.
- **Desktop**: Verified `Mirza Mirza` (`mmirza2457@okaxis`) QR (`assets/images/famegrowhub-upi-qr.jpg`) and Copy UPI ID fallback remain visible and functional; desktop browsers without UPI protocol handlers display the fallback prompt.
- **PHP Syntax Lint**: `70` files checked, `0` errors.
- **Customer Functional QA (`qa.php`)**: `34 / 34` passed (`lint_errors=0`, `http_failures=0`).
- **Admin QA (`admin_qa.php`)**: `51 / 51` passed (`failed=0`).

---

## 6. Remaining Limitations

1. **Physical Device App Handoff (`NOT TESTED` on physical hardware)**: Headless Chrome on Windows verifies the browser initiates the exact `upi://`, `tez://`, `phonepe://`, and `paytmmp://` navigation requests on click, but cannot launch actual Android/iOS UPI apps (`GPay`, `PhonePe`, `Paytm`) without a physical phone or Android emulator with UPI apps installed.
2. **Payment Verification**: No payment gateway is configured; wallet crediting remains strictly gated on server-side verification (`verify_and_credit_upi_intent()`).
