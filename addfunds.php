<?php
require_once __DIR__ . '/includes/functions.php';

$authUser = require_local_auth();
$pdo = get_db();
$activeCurrency = get_selected_currency();
$currencies = get_supported_currencies();
$inrRate = (float) ($currencies['INR']['rate'] ?? 84.0);

/**
 * Validate INR amount and build an RFC-compliant UPI URI.
 */
function fgh_build_upi_uri(float $amountInr, string $txRef = '', string $scheme = 'upi'): ?string
{
    if (!is_finite($amountInr) || $amountInr < UPI_MIN_AMOUNT || $amountInr > UPI_MAX_AMOUNT) {
        return null;
    }
    $formatted = number_format($amountInr, 2, '.', '');
    $params = 'pa=' . rawurlencode(UPI_ID)
        . '&pn=' . rawurlencode(UPI_PAYEE_NAME)
        . ($txRef !== '' ? '&tr=' . rawurlencode($txRef) : '')
        . '&tn=' . rawurlencode(UPI_NOTE)
        . '&am=' . rawurlencode($formatted)
        . '&cu=INR';

    switch ($scheme) {
        case 'gpay':
            return 'tez://upi/pay?' . $params;
        case 'phonepe':
            return 'phonepe://pay?' . $params;
        case 'paytm':
            return 'paytmmp://pay?' . $params;
        default:
            return 'upi://pay?' . $params;
    }
}

// Handle AJAX UPI payment initiation (server-side intent creation only; NEVER credits wallet)
if ($_SERVER['REQUEST_METHOD'] === 'POST' && ($_POST['action'] ?? '') === 'initiate_upi') {
    header('Content-Type: application/json; charset=utf-8');
    header('Cache-Control: no-store, no-cache, must-revalidate, max-age=0');

    if (!verify_csrf_token($_POST['_csrf'] ?? '')) {
        http_response_code(400);
        echo json_encode(['ok' => false, 'error' => 'Invalid security token. Please refresh the page.']);
        exit;
    }

    $amountInr = round((float) ($_POST['amount_inr'] ?? 0), 2);
    if (!is_finite($amountInr) || $amountInr < UPI_MIN_AMOUNT || $amountInr > UPI_MAX_AMOUNT) {
        http_response_code(400);
        echo json_encode([
            'ok' => false,
            'error' => 'Please enter a valid amount between ₹' . number_format((float) UPI_MIN_AMOUNT, 0) . ' and ₹' . number_format((float) UPI_MAX_AMOUNT, 0) . '.',
        ]);
        exit;
    }

    $allowedApps = ['generic', 'gpay', 'phonepe', 'paytm', 'other'];
    $upiApp = strtolower(trim((string) ($_POST['upi_app'] ?? 'generic')));
    if (!in_array($upiApp, $allowedApps, true)) {
        $upiApp = 'generic';
    }

    $pendingRef = trim((string) ($_POST['pending_order_ref'] ?? ''));
    if ($pendingRef !== '') {
        $poChk = $pdo->prepare('SELECT pending_ref FROM pending_orders WHERE pending_ref = :pref AND user_id = :uid LIMIT 1');
        $poChk->execute([':pref' => $pendingRef, ':uid' => (int) $authUser['id']]);
        if (!$poChk->fetch()) {
            $pendingRef = '';
        }
    }

    $reqTxRef = strtoupper(trim((string) ($_POST['tx_ref'] ?? '')));
    if ($reqTxRef !== '' && preg_match('/^FGH[A-Z0-9]{10,32}$/', $reqTxRef)) {
        $txRef = $reqTxRef;
    } else {
        $txRef = 'FGH' . gmdate('YmdHis') . strtoupper(bin2hex(random_bytes(4)));
    }
    $amountUsd = round($amountInr / $inrRate, 4);

    try {
        // Idempotent deduplication: reuse recent pending intent for same user, amount, and pending order
        if ($pendingRef !== '') {
            $dupStmt = $pdo->prepare(
                "SELECT tx_ref FROM upi_payment_intents
                 WHERE user_id = :uid AND status = 'pending' AND ABS(amount_inr - :inr) < 0.01
                   AND pending_order_ref = :poref AND created_at >= datetime('now', '-10 minutes')
                 ORDER BY id DESC LIMIT 1"
            );
            $dupStmt->execute([':uid' => (int) $authUser['id'], ':inr' => $amountInr, ':poref' => $pendingRef]);
        } else {
            $dupStmt = $pdo->prepare(
                "SELECT tx_ref FROM upi_payment_intents
                 WHERE user_id = :uid AND status = 'pending' AND ABS(amount_inr - :inr) < 0.01
                   AND pending_order_ref IS NULL AND created_at >= datetime('now', '-10 minutes')
                 ORDER BY id DESC LIMIT 1"
            );
            $dupStmt->execute([':uid' => (int) $authUser['id'], ':inr' => $amountInr]);
        }
        $existingRef = $dupStmt->fetchColumn();
        if (is_string($existingRef) && $existingRef !== '') {
            $txRef = $existingRef;
            $pdo->prepare('UPDATE upi_payment_intents SET upi_app = :app WHERE tx_ref = :ref AND user_id = :uid')
                ->execute([':app' => $upiApp, ':ref' => $txRef, ':uid' => (int) $authUser['id']]);
        } else {
            $ins = $pdo->prepare(
                "INSERT OR IGNORE INTO upi_payment_intents (tx_ref, user_id, amount_inr, amount_usd, currency, upi_app, upi_id, payee_name, pending_order_ref, status)
                 VALUES (:ref, :uid, :inr, :usd, 'INR', :app, :upi, :pn, :poref, 'pending')"
            );
            $ins->execute([
                ':ref' => $txRef,
                ':uid' => (int) $authUser['id'],
                ':inr' => $amountInr,
                ':usd' => $amountUsd,
                ':app' => $upiApp,
                ':upi' => UPI_ID,
                ':pn' => UPI_PAYEE_NAME,
                ':poref' => $pendingRef !== '' ? $pendingRef : null,
            ]);
        }
    } catch (Throwable $e) {
        error_log('UPI intent creation error: ' . $e->getMessage());
        http_response_code(500);
        echo json_encode(['ok' => false, 'error' => 'Unable to initiate payment right now. Please try again.']);
        exit;
    }

    $genericUri = fgh_build_upi_uri($amountInr, $txRef, 'generic');
    $appUri = fgh_build_upi_uri($amountInr, $txRef, $upiApp);

    echo json_encode([
        'ok' => true,
        'tx_ref' => $txRef,
        'amount_inr' => number_format($amountInr, 2, '.', ''),
        'amount_usd' => number_format($amountUsd, 4, '.', ''),
        'app' => $upiApp,
        'uri' => $appUri,
        'generic_uri' => $genericUri,
        'message' => 'Your payment has been initiated (Ref: ' . $txRef . '). Wallet credit will be updated after payment verification.',
    ]);
    exit;
}

$fundsNotice = '';
$fundsNoticeType = 'danger';
$priceChangeConfirm = false;
$updatedChargeUsd = null;

$pendingRefParam = trim((string) ($_GET['pending_order'] ?? $_POST['pending_order_ref'] ?? ''));
$pendingOrder = null;
$pendingService = null;

if ($pendingRefParam !== '') {
    $poStmt = $pdo->prepare('SELECT * FROM pending_orders WHERE pending_ref = :pref AND user_id = :uid LIMIT 1');
    $poStmt->execute([':pref' => $pendingRefParam, ':uid' => (int) $authUser['id']]);
    $pendingOrder = $poStmt->fetch() ?: null;
    if ($pendingOrder) {
        $svcStmt = $pdo->prepare('SELECT * FROM services WHERE id = :id LIMIT 1');
        $svcStmt->execute([':id' => (int) $pendingOrder['service_id']]);
        $pendingService = $svcStmt->fetch() ?: null;
    }
}

// Handle resuming a pending order once balance is verified & sufficient
if ($_SERVER['REQUEST_METHOD'] === 'POST' && ($_POST['action'] ?? '') === 'resume_pending_order') {
    if (!verify_csrf_token($_POST['_csrf'] ?? '')) {
        $fundsNotice = 'Invalid security token. Please refresh and try again.';
    } elseif (!$pendingOrder || $pendingOrder['status'] !== 'pending') {
        $fundsNotice = 'Pending order not found or already completed.';
    } elseif (!$pendingService) {
        $fundsNotice = 'The selected service is no longer available.';
    } else {
        $runs = $pendingOrder['runs'] !== null ? (int) $pendingOrder['runs'] : null;
        $totalRuns = ($runs !== null && $runs > 1) ? $runs : 1;
        $recalcCharge = calculate_service_charge($pendingService, (int) $pendingOrder['quantity'], $totalRuns);
        $priceChanged = abs($recalcCharge - (float) $pendingOrder['expected_charge_usd']) > 0.0001;

        if ($priceChanged && ($_POST['confirm_price_change'] ?? '') !== '1') {
            $priceChangeConfirm = true;
            $updatedChargeUsd = $recalcCharge;
            $fundsNoticeType = 'warning';
            $fundsNotice = 'Service price has updated to ' . format_currency_amount($recalcCharge, $activeCurrency) . '. Please confirm to place the order.';
        } else {
            $pdo->exec('BEGIN IMMEDIATE');
            try {
                $poLock = $pdo->prepare('SELECT status FROM pending_orders WHERE id = :id AND user_id = :uid LIMIT 1');
                $poLock->execute([':id' => (int) $pendingOrder['id'], ':uid' => (int) $authUser['id']]);
                if ($poLock->fetchColumn() !== 'pending') {
                    $pdo->exec('ROLLBACK');
                    $fundsNotice = 'This pending order has already been processed.';
                } else {
                    $updBal = $pdo->prepare('UPDATE users SET balance = ROUND(balance - :c, 4) WHERE id = :uid AND balance >= :c');
                    $updBal->execute([':c' => $recalcCharge, ':uid' => (int) $authUser['id']]);
                    if ($updBal->rowCount() !== 1) {
                        $pdo->exec('ROLLBACK');
                        $fundsNotice = 'Wallet balance is still insufficient for this order. Please complete payment verification first.';
                    } else {
                        $pdo->prepare(
                            'INSERT INTO orders (user_id, service_id, link, quantity, runs, interval_minutes, comments, usernames, answer_number, charge, start_count, remains, status)
                             VALUES (:uid, :sid, :lnk, :qty, :runs, :ivl, :cmt, :usr, :ans, :chg, 0, :rem, :st)'
                        )->execute([
                            ':uid' => (int) $authUser['id'],
                            ':sid' => (int) $pendingOrder['service_id'],
                            ':lnk' => $pendingOrder['link'],
                            ':qty' => (int) $pendingOrder['quantity'],
                            ':runs' => $runs,
                            ':ivl' => $pendingOrder['interval_minutes'] !== null ? (int) $pendingOrder['interval_minutes'] : null,
                            ':cmt' => $pendingOrder['comments'],
                            ':usr' => $pendingOrder['usernames'],
                            ':ans' => $pendingOrder['answer_number'] !== null ? (int) $pendingOrder['answer_number'] : null,
                            ':chg' => $recalcCharge,
                            ':rem' => (int) $pendingOrder['quantity'],
                            ':st' => 'Pending',
                        ]);
                        $newOrderId = (int) $pdo->lastInsertId();
                        $pdo->prepare(
                            'INSERT INTO transactions (user_id, type, method, reference_id, amount, description, status)
                             VALUES (:uid, :tp, :m, :ref, :amt, :dsc, :st)'
                        )->execute([
                            ':uid' => (int) $authUser['id'],
                            ':tp' => 'order',
                            ':m' => 'Balance',
                            ':ref' => 'ORD-' . $newOrderId,
                            ':amt' => -$recalcCharge,
                            ':dsc' => 'Order #' . $newOrderId . ' (' . $pendingService['name'] . ')',
                            ':st' => 'Completed',
                        ]);
                        $pdo->prepare("UPDATE pending_orders SET status = 'completed', order_id = :oid, completed_at = datetime('now') WHERE id = :id")
                            ->execute([':oid' => $newOrderId, ':id' => (int) $pendingOrder['id']]);
                        $pdo->exec('COMMIT');

                        $_SESSION['order_flash'] = ['success', 'Order #' . $newOrderId . ' placed from pending order! Charge: ' . format_currency_amount($recalcCharge, $activeCurrency) . '.'];
                        header('Location: /new-order');
                        exit;
                    }
                }
            } catch (Throwable $e) {
                try { $pdo->exec('ROLLBACK'); } catch (Throwable $_) {}
                error_log('resume_pending_order error: ' . $e->getMessage());
                $fundsNotice = 'Unable to place pending order right now. Please try again.';
            }
        }
    }
}

$defaultUpiAmount = 500.00;
if ($pendingOrder && $pendingOrder['status'] === 'pending') {
    $defaultUpiAmount = max((float) UPI_MIN_AMOUNT, min((float) UPI_MAX_AMOUNT, (float) $pendingOrder['shortfall_inr']));
}
$defaultUpiAmountStr = ($defaultUpiAmount == floor($defaultUpiAmount))
    ? (string) (int) $defaultUpiAmount
    : number_format($defaultUpiAmount, 2, '.', '');
$defaultGenericUri = fgh_build_upi_uri($defaultUpiAmount, '', 'generic') ?? '#';

$txStmt = $pdo->prepare("SELECT * FROM transactions WHERE user_id = :uid AND type = 'deposit' ORDER BY id DESC LIMIT 30");
$txStmt->execute([':uid' => (int) $authUser['id']]);
$deposits = $txStmt->fetchAll();

$intStmt = $pdo->prepare('SELECT tx_ref, amount_inr, upi_app, status, created_at FROM upi_payment_intents WHERE user_id = :uid ORDER BY id DESC LIMIT 20');
$intStmt->execute([':uid' => (int) $authUser['id']]);
$recentIntents = $intStmt->fetchAll();

$pageTitle = 'Add funds';
$canonicalUrl = SITE_URL . '/addfunds';
$activeNav = 'addfunds';

require __DIR__ . '/includes/auth_header.php';
?>

<div id="block_50"><div class="container">
  <?php if (!empty($fundsNotice)): ?>
    <div class="alert alert-<?php echo e($fundsNoticeType); ?> mb-3" role="alert"><?php echo e($fundsNotice); ?></div>
  <?php endif; ?>

  <?php if ($pendingOrder && $pendingOrder['status'] === 'pending' && $pendingService):
    $currentNeedUsd = calculate_service_charge($pendingService, (int) $pendingOrder['quantity'], ($pendingOrder['runs'] !== null && (int) $pendingOrder['runs'] > 1) ? (int) $pendingOrder['runs'] : 1);
    $userBalUsd = (float) ($authUser['balance'] ?? 0);
    $canResume = $userBalUsd >= $currentNeedUsd;
    $orderTotalInr = round($currentNeedUsd * $inrRate, 2);
    $balInr = round($userBalUsd * $inrRate, 2);
    $shortfallInrNow = max(0.0, round(($currentNeedUsd - $userBalUsd) * $inrRate, 2));
  ?>
    <div class="fgh-pending-order-card" id="fgh-pending-order-banner">
      <div class="d-flex flex-wrap justify-content-between align-items-center" style="gap:12px;">
        <div>
          <div style="font-size:12px; text-transform:uppercase; letter-spacing:0.6px; color:#FFC928; font-weight:700;">
            Pending Order (<?php echo e($pendingOrder['pending_ref']); ?>)
          </div>
          <div style="font-size:15px; font-weight:700; color:#FFFFFF; margin:4px 0;">
            <?php echo e($pendingService['name']); ?> &times; <?php echo (int) $pendingOrder['quantity']; ?>
          </div>
          <div style="font-size:13px; color:#D9D2EE;">
            Order Amount: <strong>₹<?php echo number_format($orderTotalInr, 2); ?></strong> &middot;
            Available Balance: <strong>₹<?php echo number_format($balInr, 2); ?></strong> &middot;
            Required Top-Up: <strong style="color:#FFC928;">₹<?php echo number_format($shortfallInrNow, 2); ?></strong>
          </div>
        </div>
        <?php if ($canResume): ?>
          <form method="post" action="/addfunds">
            <input type="hidden" name="_csrf" value="<?php echo e(get_csrf_token()); ?>">
            <input type="hidden" name="action" value="resume_pending_order">
            <input type="hidden" name="pending_order_ref" value="<?php echo e($pendingOrder['pending_ref']); ?>">
            <?php if ($priceChangeConfirm): ?>
              <input type="hidden" name="confirm_price_change" value="1">
            <?php endif; ?>
            <button type="submit" class="btn btn-big-primary" id="fgh-resume-order-btn">
              <?php echo $priceChangeConfirm ? 'Confirm New Price & Place Order' : 'Resume & Place Pending Order'; ?>
            </button>
          </form>
        <?php endif; ?>
      </div>
    </div>
  <?php endif; ?>

  <div class="fgh-upi-card" id="fgh-upi-section">
    <div class="mb-3">
      <h2 style="margin:0 0 6px; font-weight:800; color:#FFFFFF; font-size:24px;">Add Funds</h2>
      <p style="margin:0; font-size:14px; color:#C4BBE0;">
        Choose your preferred UPI app to add money to your FameGrowHub wallet.
      </p>
    </div>

    <div class="fgh-upi-grid">
      <div>
        <div class="fgh-upi-merchant-box">
          <div>Paying to: <strong style="color:#FFFFFF;"><?php echo e(UPI_PAYEE_NAME); ?></strong></div>
          <div class="mt-1">UPI ID: <strong style="color:#FFC928; font-family:monospace;"><?php echo e(UPI_ID); ?></strong></div>
          <div class="mt-1">Amount: <strong style="color:#FFFFFF;" id="fgh-upi-display-amount">₹<?php echo number_format($defaultUpiAmount, 2); ?></strong></div>
        </div>

        <div class="form-group mb-3">
          <label for="fgh-upi-amount" class="control-label">Enter Amount (INR ₹)</label>
          <input type="number" id="fgh-upi-amount" class="form-control" value="<?php echo e($defaultUpiAmountStr); ?>" min="<?php echo (int) UPI_MIN_AMOUNT; ?>" max="<?php echo (int) UPI_MAX_AMOUNT; ?>" step="0.01" inputmode="decimal" placeholder="Enter amount in ₹">
          <small id="fgh-upi-error" class="text-danger" style="display:none; margin-top:4px;"></small>
          <div class="fgh-upi-chips" aria-label="Quick amount options">
            <button type="button" class="fgh-upi-chip" data-amt="100">₹100</button>
            <button type="button" class="fgh-upi-chip" data-amt="500">₹500</button>
            <button type="button" class="fgh-upi-chip" data-amt="1000">₹1,000</button>
            <button type="button" class="fgh-upi-chip" data-amt="2000">₹2,000</button>
          </div>
        </div>

        <label class="control-label" style="font-size:12.5px; color:#B9B2CC;">Merchant UPI ID</label>
        <div class="fgh-upi-id-row">
          <span class="fgh-upi-id-text" id="fgh-upi-id-val"><?php echo e(UPI_ID); ?></span>
          <button type="button" id="fgh-upi-copy-btn" class="btn btn-sm btn-actions">
            <i class="far fa-copy"></i> Copy UPI ID
          </button>
        </div>

        <a href="<?php echo e($defaultGenericUri); ?>" id="fgh-upi-pay-btn" data-upi-app="generic" class="btn btn-big-primary fgh-upi-pay-btn">
          <span class="fgh-upi-app-logo" style="width:24px;height:24px;" aria-hidden="true">
            <svg viewBox="0 0 48 48" xmlns="http://www.w3.org/2000/svg"><path fill="#097939" d="M27.4 8L18 40h6.6l9.4-32z"/><path fill="#ED752E" d="M19.8 8L10.4 40H17l9.4-32z"/><path fill="#747474" d="M35.5 24l-5.8-8h-3.4l5.8 8-8.2 8h3.4z"/></svg>
          </span>
          <span id="fgh-upi-btn-label">Pay by any UPI app (₹<?php echo e($defaultUpiAmountStr); ?>)</span>
        </a>

        <div class="fgh-upi-apps-grid" role="group" aria-label="Choose a UPI app">
          <a href="<?php echo e(fgh_build_upi_uri($defaultUpiAmount, '', 'gpay') ?? '#'); ?>" class="fgh-upi-app-btn" data-upi-app="gpay" id="fgh-upi-btn-gpay">
            <span class="fgh-upi-app-logo" aria-hidden="true">
              <svg viewBox="0 0 48 48" xmlns="http://www.w3.org/2000/svg"><path fill="#4285F4" d="M45.12 24.5c0-1.56-.14-3.06-.4-4.5H24v8.51h11.84c-.51 2.75-2.06 5.08-4.39 6.64v5.52h7.11c4.16-3.83 6.56-9.47 6.56-16.17z"/><path fill="#34A853" d="M24 46c5.94 0 10.92-1.97 14.56-5.33l-7.11-5.52c-1.97 1.32-4.49 2.1-7.45 2.1-5.73 0-10.58-3.87-12.31-9.07H4.34v5.7C7.96 41.07 15.4 46 24 46z"/><path fill="#FBBC05" d="M11.69 28.18C11.25 26.86 11 25.45 11 24s.25-2.86.69-4.18v-5.7H4.34C2.85 17.09 2 20.45 2 24c0 3.55.85 6.91 2.34 9.88l7.35-5.7z"/><path fill="#EA4335" d="M24 10.75c3.23 0 6.13 1.11 8.41 3.29l6.31-6.31C34.91 4.18 29.93 2 24 2 15.4 2 7.96 6.93 4.34 14.12l7.35 5.7c1.73-5.2 6.58-9.07 12.31-9.07z"/></svg>
            </span>
            <span>Google Pay</span>
          </a>

          <a href="<?php echo e(fgh_build_upi_uri($defaultUpiAmount, '', 'phonepe') ?? '#'); ?>" class="fgh-upi-app-btn" data-upi-app="phonepe" id="fgh-upi-btn-phonepe">
            <span class="fgh-upi-app-logo" style="background:#5F259F;" aria-hidden="true">
              <svg viewBox="0 0 48 48" xmlns="http://www.w3.org/2000/svg"><circle cx="24" cy="24" r="22" fill="#5F259F"/><text x="24" y="31" text-anchor="middle" fill="#FFFFFF" font-family="Arial,sans-serif" font-weight="bold" font-size="22">Pe</text></svg>
            </span>
            <span>PhonePe</span>
          </a>

          <a href="<?php echo e(fgh_build_upi_uri($defaultUpiAmount, '', 'paytm') ?? '#'); ?>" class="fgh-upi-app-btn" data-upi-app="paytm" id="fgh-upi-btn-paytm">
            <span class="fgh-upi-app-logo" aria-hidden="true">
              <svg viewBox="0 0 48 48" xmlns="http://www.w3.org/2000/svg"><text x="24" y="29" text-anchor="middle" fill="#002970" font-family="Arial,sans-serif" font-weight="900" font-size="13">Pay</text><text x="24" y="40" text-anchor="middle" fill="#00BAF2" font-family="Arial,sans-serif" font-weight="900" font-size="12">tm</text></svg>
            </span>
            <span>Paytm</span>
          </a>

          <a href="<?php echo e($defaultGenericUri); ?>" class="fgh-upi-app-btn" data-upi-app="other" id="fgh-upi-btn-other">
            <span class="fgh-upi-app-logo" style="background:#2A1E4D;" aria-hidden="true">
              <svg viewBox="0 0 24 24" fill="none" stroke="#FFC928" stroke-width="2" xmlns="http://www.w3.org/2000/svg"><rect x="3" y="3" width="7" height="7" rx="1"/><rect x="14" y="3" width="7" height="7" rx="1"/><rect x="3" y="14" width="7" height="7" rx="1"/><path d="M14 14h3v3h-3zM18 18h3v3h-3zM14 20h2"/></svg>
            </span>
            <span>Other UPI apps</span>
          </a>
        </div>

        <div id="fgh-upi-status-box" class="alert alert-info mt-3 mb-0" style="font-size:13px; padding:11px 14px;">
          <strong>Status: Ready to pay.</strong> Choose a UPI app or scan the QR code. Your wallet will be updated after payment verification.
          <div id="fgh-upi-fallback-msg" style="display:none; margin-top:6px; color:#FFC928;">
            Unable to open this payment app? Try Pay by any UPI app or scan the QR code.
          </div>
        </div>
      </div>

      <div class="fgh-upi-qr-box">
        <img src="<?php echo e(UPI_QR_IMAGE); ?>" alt="Mirza Mirza UPI QR Code (<?php echo e(UPI_ID); ?>)">
        <div style="font-size:13.5px; font-weight:700; color:#FFFFFF; margin-bottom:4px;">Scan to pay with any UPI app</div>
        <div style="font-size:12.5px; color:#D9D2EE; margin-bottom:6px;">
          <?php echo e(UPI_PAYEE_NAME); ?> &middot; <span style="color:#FFC928; font-family:monospace;"><?php echo e(UPI_ID); ?></span>
        </div>
        <div style="font-size:12px; color:#B9B2CC;">
          Static QR: please enter the exact amount manually in your UPI app after scanning.
        </div>
      </div>
    </div>
  </div>
</div></div>

<div id="block_46"><div class="container"><div class="add-funds__list">
  <?php if (!empty($recentIntents)): ?>
    <div class="row mb-4">
      <div class="col-lg-12">
        <div class="table-bg component_table">
          <div class="table-wr table-responsive">
            <table class="table">
              <thead>
                <tr>
                  <th>Payment Ref</th>
                  <th>Date</th>
                  <th>App</th>
                  <th>Amount (INR)</th>
                  <th>Status</th>
                </tr>
              </thead>
              <tbody>
                <?php foreach ($recentIntents as $pi): ?>
                  <tr>
                    <td><code><?php echo e($pi['tx_ref']); ?></code></td>
                    <td><?php echo e($pi['created_at']); ?></td>
                    <td><?php echo e(strtoupper($pi['upi_app'])); ?></td>
                    <td>₹<?php echo number_format((float) $pi['amount_inr'], 2); ?></td>
                    <td><?php echo e(ucfirst($pi['status'])); ?></td>
                  </tr>
                <?php endforeach; ?>
              </tbody>
            </table>
          </div>
        </div>
      </div>
    </div>
  <?php endif; ?>

  <div class="row mb-3">
    <div class="col-lg-12">
      <div class="table-bg component_table">
        <div class="table-wr table-responsive">
          <table class="table">
            <thead>
              <tr>
                <th>ID</th>
                <th>Date</th>
                <th>Method</th>
                <th>Reference</th>
                <th>Amount</th>
                <th>Status</th>
              </tr>
            </thead>
            <tbody>
              <?php if (empty($deposits)): ?>
                <tr><td colspan="6" class="text-center">No verified deposits yet.</td></tr>
              <?php else: ?>
                <?php foreach ($deposits as $tx): ?>
                  <tr>
                    <td><?php echo (int) $tx['id']; ?></td>
                    <td><?php echo e($tx['created_at']); ?></td>
                    <td><?php echo e($tx['method']); ?></td>
                    <td><code><?php echo e((string) ($tx['reference_id'] ?? '')); ?></code></td>
                    <td><?php echo e(format_currency_amount((float) $tx['amount'], $activeCurrency)); ?></td>
                    <td><?php echo e($tx['status']); ?></td>
                  </tr>
                <?php endforeach; ?>
              <?php endif; ?>
            </tbody>
          </table>
        </div>
      </div>
    </div>
  </div>
</div></div></div>

<?php
$upiConfigJson = json_encode([
    'csrf' => get_csrf_token(),
    'pa' => UPI_ID,
    'pn' => UPI_PAYEE_NAME,
    'tn' => UPI_NOTE,
    'min' => UPI_MIN_AMOUNT,
    'max' => UPI_MAX_AMOUNT,
    'pendingOrderRef' => ($pendingOrder && $pendingOrder['status'] === 'pending') ? $pendingOrder['pending_ref'] : '',
], JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE);

$extraFooterScripts = <<<UPI_SCRIPT
<script>
(function () {
  var cfg = {$upiConfigJson};
  var amtInput = document.getElementById('fgh-upi-amount');
  var dispAmt = document.getElementById('fgh-upi-display-amount');
  var primaryBtn = document.getElementById('fgh-upi-pay-btn');
  var btnLabel = document.getElementById('fgh-upi-btn-label');
  var errEl = document.getElementById('fgh-upi-error');
  var copyBtn = document.getElementById('fgh-upi-copy-btn');
  var statusBox = document.getElementById('fgh-upi-status-box');
  var fallbackMsg = document.getElementById('fgh-upi-fallback-msg');
  var appBtns = document.querySelectorAll('[data-upi-app]');
  var chips = document.querySelectorAll('.fgh-upi-chip');
  var isIos = /iPhone|iPad|iPod/i.test(navigator.userAgent || '');

  function generateTxRef() {
    var d = new Date();
    var pad = function (n) { return (n < 10 ? '0' : '') + n; };
    var stamp = d.getUTCFullYear() + pad(d.getUTCMonth() + 1) + pad(d.getUTCDate()) + pad(d.getUTCHours()) + pad(d.getUTCMinutes()) + pad(d.getUTCSeconds());
    var rand = Math.floor(100000 + Math.random() * 900000).toString(36).toUpperCase() + Math.floor(1000 + Math.random() * 9000).toString(36).toUpperCase();
    return ('FGH' + stamp + rand).slice(0, 26);
  }

  var currentTxRef = generateTxRef();

  function buildUpiUri(appKey, amountVal, txRef) {
    var formatted = amountVal.toFixed(2);
    var query = 'pa=' + encodeURIComponent(cfg.pa) +
                '&pn=' + encodeURIComponent(cfg.pn) +
                '&tr=' + encodeURIComponent(txRef) +
                '&tn=' + encodeURIComponent(cfg.tn) +
                '&am=' + encodeURIComponent(formatted) +
                '&cu=INR';
    if (appKey === 'gpay') return (isIos ? 'gpay://upi/pay?' : 'tez://upi/pay?') + query;
    if (appKey === 'phonepe') return 'phonepe://pay?' + query;
    if (appKey === 'paytm') return 'paytmmp://pay?' + query;
    return 'upi://pay?' + query;
  }

  function getValidatedAmount() {
    var raw = (amtInput.value || '').trim();
    var num = Number(raw);
    if (!raw || !Number.isFinite(num) || num < cfg.min || num > cfg.max) {
      return null;
    }
    return Math.round(num * 100) / 100;
  }

  function syncUiState() {
    var val = getValidatedAmount();
    if (val === null) {
      errEl.textContent = 'Please enter a valid amount between ₹' + cfg.min + ' and ₹' + cfg.max + '.';
      errEl.style.display = 'block';
      dispAmt.textContent = '₹0.00';
      btnLabel.textContent = 'Enter a valid amount (₹' + cfg.min + ' - ₹' + cfg.max + ')';
      appBtns.forEach(function (b) {
        b.setAttribute('href', '#');
        b.setAttribute('aria-disabled', 'true');
        b.classList.add('is-disabled');
      });
      return;
    }
    errEl.style.display = 'none';
    var formatted = val.toFixed(2);
    var labelAmt = Number.isInteger(val) ? String(val) : formatted;
    dispAmt.textContent = '₹' + formatted;
    btnLabel.textContent = 'Pay by any UPI app (₹' + labelAmt + ')';
    appBtns.forEach(function (b) {
      var appKey = b.getAttribute('data-upi-app') || 'generic';
      b.setAttribute('href', buildUpiUri(appKey, val, currentTxRef));
      b.removeAttribute('aria-disabled');
      b.classList.remove('is-disabled');
    });
    chips.forEach(function (c) {
      c.classList.toggle('is-active', Number(c.getAttribute('data-amt')) === val);
    });
  }

  function recordIntentBeacon(appKey, val, txRef) {
    var params = new URLSearchParams();
    params.set('_csrf', cfg.csrf);
    params.set('action', 'initiate_upi');
    params.set('amount_inr', val.toFixed(2));
    params.set('upi_app', appKey);
    params.set('tx_ref', txRef);
    if (cfg.pendingOrderRef) {
      params.set('pending_order_ref', cfg.pendingOrderRef);
    }
    if (navigator.sendBeacon) {
      var blob = new Blob([params.toString()], { type: 'application/x-www-form-urlencoded;charset=UTF-8' });
      navigator.sendBeacon('/addfunds', blob);
    } else {
      fetch('/addfunds', {
        method: 'POST',
        headers: { 'Content-Type': 'application/x-www-form-urlencoded; charset=UTF-8' },
        body: params.toString(),
        keepalive: true
      }).catch(function () {});
    }
  }

  if (amtInput) {
    amtInput.addEventListener('input', syncUiState);
    syncUiState();
  }

  chips.forEach(function (chip) {
    chip.addEventListener('click', function () {
      amtInput.value = chip.getAttribute('data-amt');
      syncUiState();
    });
  });

  appBtns.forEach(function (btn) {
    btn.addEventListener('click', function (ev) {
      var val = getValidatedAmount();
      if (val === null || btn.classList.contains('is-disabled')) {
        ev.preventDefault();
        syncUiState();
        return;
      }
      var appKey = btn.getAttribute('data-upi-app') || 'generic';
      var usedRef = currentTxRef;
      btn.setAttribute('href', buildUpiUri(appKey, val, usedRef));
      recordIntentBeacon(appKey, val, usedRef);

      if (statusBox) {
        statusBox.className = 'alert alert-info mt-3 mb-0';
        statusBox.innerHTML = '';
        var stTitle = document.createElement('strong');
        stTitle.textContent = 'Status: Opening UPI app... ';
        statusBox.appendChild(stTitle);
        statusBox.appendChild(document.createTextNode('Ref: ' + usedRef + '. Complete the payment in your UPI app.'));
        var fb = document.createElement('div');
        fb.id = 'fgh-upi-fallback-msg';
        fb.style.marginTop = '6px';
        fb.style.color = '#FFC928';
        fb.style.display = 'none';
        fb.textContent = 'Payment pending verification (Ref: ' + usedRef + '). Unable to open this payment app? Try Pay by any UPI app or scan the QR code.';
        statusBox.appendChild(fb);
        setTimeout(function () {
          if (!document.hidden && fb) {
            statusBox.className = 'alert alert-warning mt-3 mb-0';
            stTitle.textContent = 'Status: Payment pending verification. ';
            fb.style.display = 'block';
          }
        }, 1200);
      }

      setTimeout(function () {
        currentTxRef = generateTxRef();
        syncUiState();
      }, 50);
    });
  });

  if (copyBtn) {
    copyBtn.addEventListener('click', function () {
      var upiId = cfg.pa;
      var markCopied = function () {
        copyBtn.innerHTML = '<i class="fas fa-check"></i> Copied!';
        setTimeout(function () { copyBtn.innerHTML = '<i class="far fa-copy"></i> Copy UPI ID'; }, 1800);
      };
      var fallbackCopy = function () {
        var ta = document.createElement('textarea');
        ta.value = upiId;
        ta.style.position = 'fixed';
        ta.style.opacity = '0';
        document.body.appendChild(ta);
        ta.select();
        try { document.execCommand('copy'); } catch (e) {}
        document.body.removeChild(ta);
        markCopied();
      };
      if (navigator.clipboard && navigator.clipboard.writeText) {
        navigator.clipboard.writeText(upiId).then(markCopied).catch(fallbackCopy);
      } else {
        fallbackCopy();
      }
    });
  }
})();
</script>
UPI_SCRIPT;

require __DIR__ . '/includes/auth_footer.php';
