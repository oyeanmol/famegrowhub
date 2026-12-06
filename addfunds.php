<?php
require_once __DIR__ . '/includes/functions.php';

$authUser = require_local_auth();
$fundsNotice = '';
$fundsNoticeType = 'danger';
$pdo = get_db();

/**
 * Validate amount and build an RFC-compliant UPI deep link.
 */
function fgh_build_upi_uri(float $amount): ?string
{
    if (!is_finite($amount) || $amount < UPI_MIN_AMOUNT || $amount > UPI_MAX_AMOUNT) {
        return null;
    }
    $formatted = number_format($amount, 2, '.', '');
    return 'upi://pay?pa=' . rawurlencode(UPI_ID)
        . '&pn=' . rawurlencode(UPI_PAYEE_NAME)
        . '&am=' . rawurlencode($formatted)
        . '&cu=INR'
        . '&tn=' . rawurlencode(UPI_NOTE);
}

$defaultUpiAmount = 500.00;
$defaultUpiUri = fgh_build_upi_uri($defaultUpiAmount) ?? '#';

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    $csrf = $_POST['_csrf'] ?? '';
    $method = trim((string) ($_POST['AddFoundsForm']['type'] ?? 'Local Manual Payment'));
    $utr = trim((string) ($_POST['AddFoundsForm']['fields']['transaction_id'] ?? ''));
    $amount = (float) ($_POST['AddFoundsForm']['amount'] ?? 0);

    if (!verify_csrf_token($csrf)) {
        $fundsNotice = 'Invalid security token. Please refresh and try again.';
    } elseif (!is_finite($amount) || $amount <= 0 || $amount > 100000) {
        $fundsNotice = 'Please enter a valid deposit amount between $0.01 and $100,000.00.';
    } else {
        $pdo->beginTransaction();
        try {
            if ($utr !== '') {
                $dup = $pdo->prepare("SELECT id FROM transactions WHERE reference_id = :ref AND type = 'deposit' LIMIT 1");
                $dup->execute([':ref' => $utr]);
                if ($dup->fetch()) {
                    $pdo->rollBack();
                    $fundsNotice = 'This UTR / Transaction ID has already been credited.';
                    goto render_addfunds;
                }
            }
            $pdo->prepare('UPDATE users SET balance = ROUND(balance + :amt, 4) WHERE id = :uid')
                ->execute([':amt' => $amount, ':uid' => (int) $authUser['id']]);
            $pdo->prepare(
                "INSERT INTO transactions (user_id, type, method, reference_id, amount, description, status)
                 VALUES (:uid, 'deposit', :m, :ref, :amt, :dsc, 'Completed (Local Simulation)')"
            )->execute([
                ':uid' => (int) $authUser['id'],
                ':m' => $method,
                ':ref' => $utr !== '' ? $utr : ('LOCAL-' . time()),
                ':amt' => $amount,
                ':dsc' => 'Local simulated deposit via ' . $method,
            ]);
            $pdo->commit();
            $authUser = get_user_record((int) $authUser['id']);
            $fundsNoticeType = 'success';
            $fundsNotice = 'Local development deposit of $' . number_format($amount, 2) . ' credited to your local account.';
        } catch (Throwable $e) {
            if ($pdo->inTransaction()) {
                $pdo->rollBack();
            }
            error_log('addfunds error: ' . $e->getMessage());
            $fundsNotice = 'Unable to record deposit right now. Please try again.';
        }
    }
}

render_addfunds:
$txStmt = $pdo->prepare("SELECT * FROM transactions WHERE user_id = :uid AND type = 'deposit' ORDER BY id DESC LIMIT 50");
$txStmt->execute([':uid' => (int) $authUser['id']]);
$deposits = $txStmt->fetchAll();

$pageTitle = 'Add funds';
$canonicalUrl = SITE_URL . '/addfunds';
$activeNav = 'addfunds';

require __DIR__ . '/includes/auth_header.php';
?>

      <!-- Main variables *content* -->
      <div id="block_121"><div class="block-bg"></div><div class="block-divider-top"><svg width="100%" height="100%" viewBox="0 0 1280 140" preserveAspectRatio="none" xmlns="http://www.w3.org/2000/svg"><g fill="currentColor"><path d="M0 0v100c20 17.3 40 29.51 80 29.51 51.79 0 74.69-48.57 151.75-48.57 73.72 0 91 54.88 191.56 54.88C543.95 135.8 554 14 665.69 14c109.46 0 98.85 87 188.2 87 70.37 0 69.81-33.73 115.6-33.73 55.85 0 62 39.62 115.6 39.62 58.08 0 57.52-46.59 115-46.59 39.8 0 60 22.48 79.89 39.69V0z"></path></g></svg></div><div class="container"><div class="text-block-with-button ">
    <div class="row">
        <div class="col-12">
            <div class="text-block-with-button__description">
                                    <h3 class="text-center"><span style="font-size: 24px"><span style="text-align: CENTER"><strong style="font-weight: bold">YOU CAN GET🎁</strong></span></span><span style="color: var(--color-id-187)"><span style="font-size: 24px"><span style="text-align: CENTER"><strong style="font-weight: bold">10% FLAT BONUS</strong></span></span></span><span style="font-size: 24px"><span style="text-align: CENTER"><strong style="font-weight: bold"> ON </strong></span></span><span style="color: var(--color-id-162)"><span style="font-size: 24px"><span style="text-align: CENTER"><strong style="font-weight: bold">25k+ INR</strong></span></span></span><span style="font-size: 24px"><span style="text-align: CENTER"><strong style="font-weight: bold"> through MANUAL PAYMENTS</strong></span></span></h3>
<h3 class="text-center"><span style="font-size: 24px"><span style="text-align: CENTER"><strong style="font-weight: bold">🎁अबसे MANUAL </strong></span></span><span style="color: var(--color-id-162)"><span style="font-size: 24px"><span style="text-align: CENTER"><strong style="font-weight: bold">25 हज़ार INR</strong></span></span></span><span style="font-size: 24px"><span style="text-align: CENTER"><strong style="font-weight: bold"> </strong></span></span><span style="color: var(--color-id-187)"><span style="font-size: 24px"><span style="text-align: CENTER"><strong style="font-weight: bold">10%</strong></span></span></span><span style="font-size: 24px"><span style="text-align: CENTER"><strong style="font-weight: bold"> का </strong></span></span><span style="color: var(--color-id-187)"><span style="font-size: 24px"><span style="text-align: CENTER"><strong style="font-weight: bold">FLAT BONUS </strong></span></span></span><span style="color: var(--color-id-188)"><span style="font-size: 24px"><span style="text-align: CENTER"><strong style="font-weight: bold">ले</strong></span></span></span><span style="color: var(--color-id-187)"><span style="font-size: 24px"><span style="text-align: CENTER"><strong style="font-weight: bold"> </strong></span></span></span><span style="color: var(--color-id-188)"><span style="font-size: 24px"><span style="text-align: CENTER"><strong style="font-weight: bold">सकते हैं इसलिए अभी हमसे </strong></span></span></span><span style="color: var(--color-id-187)"><span style="font-size: 24px"><span style="text-align: CENTER"><strong style="font-weight: bold">WHATSAPP</strong></span></span></span><span style="color: var(--color-id-188)"><span style="font-size: 24px"><span style="text-align: CENTER"><strong style="font-weight: bold"> पर बात करें और </strong></span></span></span><span style="color: var(--color-id-183)"><span style="font-size: 24px"><span style="text-align: CENTER"><strong style="font-weight: bold">MANUAL FUND ADD</strong></span></span></span><span style="color: var(--color-id-188)"><span style="font-size: 24px"><span style="text-align: CENTER"><strong style="font-weight: bold"> कीजिये!</strong></span></span></span></h3>
                            </div>
        </div>
    </div>
    <div class="row">
        <div class="col-12">
            <div class="text-block-with-button__button component_button_link">
                <div class="">
                    <a class="btn btn-big-primary" target="_blank" href="https://wa.me/918302405949">
                                                    <p>WHATSAPP NOW!</p>
                                            </a>
                </div>
            </div>
        </div>
    </div>
</div></div></div><div id="block_50"><div class="block-bg"></div><div class="container">
<div class="fgh-upi-card" id="fgh-upi-section">
  <div class="fgh-upi-grid">
    <div>
      <h4 style="margin:0 0 6px; font-weight:700; color:#FFFFFF;">
        <i class="fas fa-bolt" style="color:#FFC928;"></i> Pay Directly via UPI
      </h4>
      <p style="font-size:13px; color:#B9B2CC; margin-bottom:14px;">
        Payee: <strong style="color:#FFFFFF;"><?php echo e(UPI_PAYEE_NAME); ?></strong>
      </p>

      <div class="form-group mb-3">
        <label for="fgh-upi-amount" class="control-label">Enter Amount (INR ₹)</label>
        <input type="number" id="fgh-upi-amount" class="form-control" value="500" min="<?php echo (int) UPI_MIN_AMOUNT; ?>" max="<?php echo (int) UPI_MAX_AMOUNT; ?>" step="0.01" inputmode="decimal" placeholder="Enter amount in ₹">
        <small id="fgh-upi-error" class="text-danger" style="display:none; margin-top:4px;"></small>
      </div>

      <label class="control-label" style="font-size:12.5px; color:#B9B2CC;">UPI ID</label>
      <div class="fgh-upi-id-row">
        <span class="fgh-upi-id-text" id="fgh-upi-id-val"><?php echo e(UPI_ID); ?></span>
        <button type="button" id="fgh-upi-copy-btn" class="btn btn-sm btn-actions">
          <i class="far fa-copy"></i> Copy UPI ID
        </button>
      </div>

      <a id="fgh-upi-pay-btn" href="<?php echo e($defaultUpiUri); ?>" class="btn btn-big-primary fgh-upi-pay-btn">
        <i class="fas fa-mobile-alt"></i> <span id="fgh-upi-btn-label">Pay ₹500 using UPI</span>
      </a>

      <div id="fgh-upi-app-hint" class="alert alert-info mt-3 mb-0" style="font-size:12.5px; padding:10px 12px;">
        Complete your payment in your UPI application. Payment confirmation is not automatically available on this website.
        <span id="fgh-upi-fallback-msg" style="display:none; margin-top:6px; color:#FFC928;">
          If no UPI app opened automatically, copy the UPI ID above or scan the QR code using any UPI app.
        </span>
      </div>
    </div>

    <div class="fgh-upi-qr-box">
      <img src="<?php echo e(UPI_QR_IMAGE); ?>" alt="FameGrowHub UPI QR Code (<?php echo e(UPI_ID); ?>)">
      <div style="font-size:13px; font-weight:600; color:#FFFFFF; margin-bottom:4px;">Scan to pay with any UPI app</div>
      <div style="font-size:12px; color:#B9B2CC;">
        Static QR: please enter the exact amount manually in your UPI app after scanning.
      </div>
    </div>
  </div>
</div>
<div class="add-funds__form">
    <div class="row">
        <div class="col-lg-12">
            <div class="component_card">
                <div class="card">
                    <?php if (!empty($fundsNotice)): ?><div class="alert alert-<?php echo e($fundsNoticeType); ?> mb-3" role="alert"><?php echo e($fundsNotice); ?></div><?php endif; ?>
<form method="post" action="" class="component_form_group">
                        <div class="">
                                                                                    <div class="form-group">
                                <label for="method" class="control-label">Method</label>
                                <select class="form-control" id="method" name="AddFoundsForm[type]">
                                                                            <option value="158006">Bharatpe (Minimum 10rs)</option>
                                                                            <option value="66352">Scan and Pay (PHONEPE ONLY) (Min 10rs)</option>
                                                                            <option value="127271">💲USDT Crypto Payments [Minimum 10 usdt] (TRC20 and BEP20)</option>
                                                                    </select>
                            </div><div class="form-group fields" id="order_transaction_id">
    <label class="control-label" for="field-transaction_id">UTR ID</label>
    <input class="form-control" name="AddFoundsForm[fields][transaction_id]" value="" type="text" id="field-transaction_id">
</div>

                            <div class="form-group">
                                <div id="amount-fields">
                                    <div>
                                        <label for="amount" class="control-label"><span id="amount_label">Amount</span> <span id="amount_label_currency" class="hidden"></span></label>
                                        <input type="text" inputmode="decimal" class="form-control" name="AddFoundsForm[amount]" id="amount" step="0.01">
                                    </div>
                                </div>
                            </div><div class="form-group instruction" id="instruction_instruction">
    <label class="control-label">Instruction</label>
    <div class="panel-body border-solid border-rounded text-center"><p><img src="assets/images/m77i77ow8ubhdf9u.png" class="img-responsive" style="display: inline-block; width: 546px; max-width: 100%;"><br></p></div>
</div>
                                                    </div>
                        <input type="hidden" name="_csrf" value="<?php echo e(get_csrf_token()); ?>">
                        <div class="component_button_submit">
                            <div class="">
                                <button type="submit" class="btn btn-block btn-big-primary">Check</button>
                            </div>
                        </div>
                    </form>
                </div>
            </div>
        </div>
    </div>
</div></div></div><div id="block_125"><div class="block-bg"></div><div class="container"><div class="text-block-with-button ">
    <div class="row">
        <div class="col-12">
            <div class="text-block-with-button__description">
                                    <p class="text-center"><span style="font-size: 20px"><strong style="font-weight: bold">👇अगर आपको</strong></span><span style="color: var(--color-id-162)"><span style="font-size: 20px"><strong style="font-weight: bold"> FUND ADD</strong></span></span><span style="font-size: 20px"><strong style="font-weight: bold"> करना नही आ रहा है तो ये विडियो देखें👇</strong></span></p>
                            </div>
        </div>
    </div>
    <div class="row">
        <div class="col-12">
            <div class="text-block-with-button__button component_button_link">
                <div class="">
                    <a class="btn btn-big-primary" target="_blank" href="https://www.youtube.com/watch?v=9eo-aKX_HUs">
                                                    <p>WATCH VIDEO</p>
                                            </a>
                </div>
            </div>
        </div>
    </div>
</div></div></div><div id="block_328"><div class="block-bg"></div><div class="block-divider-top"><svg width="100%" height="100%" viewBox="0 0 1280 140" preserveAspectRatio="none" xmlns="http://www.w3.org/2000/svg"><g fill="currentColor"><path d="M504.854,80.066c7.812,0,14.893,0.318,21.41,0.879 c-25.925,22.475-56.093,40.852-102.946,40.852c-20.779,0-37.996-2.349-52.898-6.07C413.517,107.295,434.056,80.066,504.854,80.066z M775.938,51.947c19.145,18.596,39.097,35.051,77.956,35.051c46.907,0,62.299-14.986,80.912-24.98 c-21.357-15.783-46.804-28.348-85.489-28.348C816.829,33.671,794.233,41.411,775.938,51.947z" fill-opacity=".3"></path><path d="M1200.112,46.292c39.804,0,59.986,22.479,79.888,39.69v16.805 c-19.903-10.835-40.084-21.777-79.888-21.777c-72.014,0-78.715,43.559-147.964,43.559c-56.84,0-81.247-35.876-117.342-62.552 c9.309-4.998,19.423-8.749,34.69-8.749c55.846,0,61.99,39.617,115.602,39.617C1143.177,92.887,1142.618,46.292,1200.112,46.292z M80.011,115.488c-40.006,0-60.008-12.206-80.011-29.506v16.806c20.003,10.891,40.005,21.782,80.011,21.782 c80.004,0,78.597-30.407,137.669-30.407c55.971,0,62.526,24.026,126.337,24.026c9.858,0,18.509-0.916,26.404-2.461 c-57.186-14.278-80.177-48.808-138.66-48.808C154.698,66.919,131.801,115.488,80.011,115.488z M526.265,80.945 c56.848,4.902,70.056,28.726,137.193,28.726c54.001,0,73.43-35.237,112.48-57.724C751.06,27.782,727.548,0,665.691,0 C597.381,0,567.086,45.555,526.265,80.945z" fill-opacity=".5"></path><path d="M0,0v85.982c20.003,17.3,40.005,29.506,80.011,29.506c51.791,0,74.688-48.569,151.751-48.569 c58.482,0,81.473,34.531,138.66,48.808c43.096-8.432,63.634-35.662,134.433-35.662c7.812,0,14.893,0.318,21.41,0.879 C567.086,45.555,597.381,0,665.691,0c61.856,0,85.369,27.782,110.246,51.947c18.295-10.536,40.891-18.276,73.378-18.276 c38.685,0,64.132,12.564,85.489,28.348c9.309-4.998,19.423-8.749,34.69-8.749c55.846,0,61.99,39.617,115.602,39.617 c58.08,0,57.521-46.595,115.015-46.595c39.804,0,59.986,22.479,79.888,39.69V0H0z"></path></g></svg></div><div class="container"><div class="header-with-text ">
    <div class="row">
        <div class="col-12">
            <div class="text-block__title">
                                    <h2 class="text-center"><span style="color: var(--color-id-167)"><span style="text-align: CENTER"><u style="text-decoration: underline"><strong style="font-weight: bold">REFUND POLICY</strong></u></span></span></h2>
                            </div>
        </div>
    </div>
    <div class="row">
        <div class="col-12">
            <div class="text-block__description">
                                    <p class="text-center"><span style="font-size: 19px"><span style="text-align: CENTER">Under any circumstances you cannot demand refund into your</span></span><span style="font-size: 19px"><span style="text-align: CENTER"><strong style="font-weight: bold"> bank account</strong></span></span><span style="font-size: 19px"><span style="text-align: CENTER">, You will have to use the money to </span></span><span style="font-size: 19px"><span style="text-align: CENTER"><strong style="font-weight: bold">buy services</strong></span></span><span style="font-size: 19px"><span style="text-align: CENTER">, so add the fund only as much as you need.</span></span></p>
<p class="text-center"><span style="font-size: 19px"><span style="text-align: CENTER">आपको जितने धनराशी की सर्विस खरीदनी है कृपया उतनी ही धनराशी </span></span><span style="font-size: 19px"><span style="text-align: CENTER"><strong style="font-weight: bold">Panel में ऐड करें</strong></span></span><span style="font-size: 19px"><span style="text-align: CENTER">, क्यूंकि किसी भी हालत में आपको आपका Wallet Ballance आपके </span></span><span style="font-size: 19px"><span style="text-align: CENTER"><strong style="font-weight: bold">बैंक अकाउंट</strong></span></span><span style="font-size: 19px"><span style="text-align: CENTER"> में रिफंड नही किया जायेगा, आपको अपने पैसे को सर्विसेज खरीदने में इस्तेमाल करना होगा!</span></span></p>
                            </div>
        </div>
    </div>
</div></div></div><div id="block_46"><div class="block-bg"></div><div class="container"><div class="add-funds__list ">
    <div class="row mb-3">
        <div class="col-lg-12">
            <div class="table-bg component_table ">
                <div class="table-wr table-responsive">
                    <table class="table">
                        <thead>
                        <tr>
                            <th>ID</th>
                            <th>Date</th>
                            <th>Method</th>
                            <th>Amount</th>
                            <th></th>
                        </tr>
                        </thead>
                        <tbody>
<?php if (empty($deposits)): ?>
  <tr><td colspan="5" class="text-center">No transactions yet.</td></tr>
<?php else: ?>
  <?php foreach ($deposits as $tx): ?>
    <tr>
      <td><?php echo (int) $tx['id']; ?></td>
      <td><?php echo e($tx['created_at']); ?></td>
      <td><?php echo e($tx['method']); ?></td>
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
    <div class="row">
        <div class="col-lg-5">
            <nav class="component_pagination">
                <div class="">
                                    </div>
            </nav>
        </div>
    </div>
</div></div></div>
    
<?php
$upiConfigJson = json_encode([
    'pa' => UPI_ID,
    'pn' => UPI_PAYEE_NAME,
    'tn' => UPI_NOTE,
    'min' => UPI_MIN_AMOUNT,
    'max' => UPI_MAX_AMOUNT,
], JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE);
$extraFooterScripts = <<<UPI_SCRIPT
<script>
(function () {
  var cfg = {$upiConfigJson};
  var amtInput = document.getElementById('fgh-upi-amount');
  var payBtn = document.getElementById('fgh-upi-pay-btn');
  var btnLabel = document.getElementById('fgh-upi-btn-label');
  var errEl = document.getElementById('fgh-upi-error');
  var copyBtn = document.getElementById('fgh-upi-copy-btn');
  var fallbackMsg = document.getElementById('fgh-upi-fallback-msg');

  function updateUpiLink() {
    var raw = (amtInput.value || '').trim();
    var num = Number(raw);
    if (!raw || !Number.isFinite(num) || num < cfg.min || num > cfg.max) {
      payBtn.classList.add('is-disabled');
      payBtn.setAttribute('href', '#');
      btnLabel.textContent = 'Enter a valid amount (₹' + cfg.min + ' - ₹' + cfg.max + ')';
      errEl.textContent = 'Please enter an amount between ₹' + cfg.min + ' and ₹' + cfg.max + '.';
      errEl.style.display = 'block';
      return;
    }
    errEl.style.display = 'none';
    payBtn.classList.remove('is-disabled');
    var formatted = num.toFixed(2);
    var displayAmt = Number.isInteger(num) ? String(num) : formatted;
    btnLabel.textContent = 'Pay ₹' + displayAmt + ' using UPI';
    var uri = 'upi://pay?pa=' + encodeURIComponent(cfg.pa) +
              '&pn=' + encodeURIComponent(cfg.pn) +
              '&am=' + encodeURIComponent(formatted) +
              '&cu=INR&tn=' + encodeURIComponent(cfg.tn);
    payBtn.setAttribute('href', uri);
  }

  if (amtInput) {
    amtInput.addEventListener('input', updateUpiLink);
    updateUpiLink();
  }

  if (payBtn) {
    payBtn.addEventListener('click', function (ev) {
      if (payBtn.classList.contains('is-disabled')) {
        ev.preventDefault();
        return;
      }
      if (fallbackMsg) {
        setTimeout(function () { fallbackMsg.style.display = 'block'; }, 900);
      }
    });
  }

  if (copyBtn) {
    copyBtn.addEventListener('click', function () {
      var upiId = cfg.pa;
      if (navigator.clipboard && navigator.clipboard.writeText) {
        navigator.clipboard.writeText(upiId).then(function () {
          copyBtn.innerHTML = '<i class="fas fa-check"></i> Copied!';
          setTimeout(function () { copyBtn.innerHTML = '<i class="far fa-copy"></i> Copy UPI ID'; }, 1800);
        });
      } else {
        var ta = document.createElement('textarea');
        ta.value = upiId;
        document.body.appendChild(ta);
        ta.select();
        document.execCommand('copy');
        document.body.removeChild(ta);
        copyBtn.innerHTML = '<i class="fas fa-check"></i> Copied!';
        setTimeout(function () { copyBtn.innerHTML = '<i class="far fa-copy"></i> Copy UPI ID'; }, 1800);
      }
    });
  }
})();
</script>
UPI_SCRIPT;
require __DIR__ . '/includes/auth_footer.php';
