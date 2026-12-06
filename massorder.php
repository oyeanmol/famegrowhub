<?php
require_once __DIR__ . '/includes/functions.php';

$authUser = require_local_auth();
$massNotice = '';
$massNoticeType = 'danger';

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    $csrf = $_POST['_csrf'] ?? '';
    $rawLines = trim((string) ($_POST['MassOrderForm']['orders'] ?? ''));

    if (!verify_csrf_token($csrf)) {
        $massNotice = 'Invalid security token. Please refresh and try again.';
    } elseif ($rawLines === '') {
        $massNotice = 'Please enter at least one order line in format: service_id | link | quantity';
    } else {
        $pdo = get_db();
        $lines = array_slice(array_filter(preg_split('/\r\n|\r|\n/', $rawLines), fn($l) => trim($l) !== ''), 0, 100);
        $parsed = [];
        $totalCharge = 0.0;
        $errors = [];

        foreach ($lines as $idx => $line) {
            $parts = array_map('trim', explode('|', $line));
            if (count($parts) < 3) {
                $errors[] = 'Line ' . ($idx + 1) . ': expected service_id | link | quantity';
                continue;
            }
            $sid = (int) $parts[0];
            $lnk = $parts[1];
            $qty = (int) $parts[2];
            $svcStmt = $pdo->prepare('SELECT * FROM services WHERE id = :id LIMIT 1');
            $svcStmt->execute([':id' => $sid]);
            $svc = $svcStmt->fetch();
            if (!$svc) {
                $errors[] = 'Line ' . ($idx + 1) . ': unknown service ID ' . $sid;
                continue;
            }
            if ($qty < (int) $svc['min_order'] || $qty > (int) $svc['max_order']) {
                $errors[] = 'Line ' . ($idx + 1) . ': quantity ' . $qty . ' out of range (' . $svc['min_order'] . '-' . $svc['max_order'] . ')';
                continue;
            }
            $chg = calculate_service_charge($svc, $qty, 1);
            $totalCharge += $chg;
            $parsed[] = ['sid' => $sid, 'name' => $svc['name'], 'link' => $lnk, 'qty' => $qty, 'charge' => $chg];
        }

        if (!empty($errors)) {
            $massNotice = implode(' | ', array_slice($errors, 0, 5));
        } else {
            $pdo->exec('BEGIN IMMEDIATE');
            try {
                $updBal = $pdo->prepare('UPDATE users SET balance = ROUND(balance - :c, 4) WHERE id = :uid AND balance >= :c');
                $updBal->execute([':c' => $totalCharge, ':uid' => (int) $authUser['id']]);
                if ($updBal->rowCount() !== 1) {
                    $pdo->exec('ROLLBACK');
                    $massNotice = 'Insufficient balance for mass order ($' . number_format($totalCharge, 4) . ' required).';
                } else {
                    foreach ($parsed as $item) {
                        $pdo->prepare(
                            "INSERT INTO orders (user_id, service_id, link, quantity, charge, start_count, remains, status)
                             VALUES (:uid, :sid, :lnk, :qty, :chg, 0, :rem, 'Pending')"
                        )->execute([
                            ':uid' => (int) $authUser['id'],
                            ':sid' => $item['sid'],
                            ':lnk' => $item['link'],
                            ':qty' => $item['qty'],
                            ':chg' => $item['charge'],
                            ':rem' => $item['qty'],
                        ]);
                    }
                    $pdo->prepare(
                        "INSERT INTO transactions (user_id, type, method, reference_id, amount, description, status)
                         VALUES (:uid, 'order', 'Balance', 'MASS', :amt, :dsc, 'Completed')"
                    )->execute([
                        ':uid' => (int) $authUser['id'],
                        ':amt' => -$totalCharge,
                        ':dsc' => 'Mass order (' . count($parsed) . ' orders)',
                    ]);
                    $pdo->exec('COMMIT');
                    $authUser = get_user_record((int) $authUser['id']);
                    $massNoticeType = 'success';
                    $massNotice = count($parsed) . ' orders placed locally! Total charge: $' . number_format($totalCharge, 4) . '.';
                }
            } catch (Throwable $e) {
                try { $pdo->exec('ROLLBACK'); } catch (Throwable $_) {}
                error_log('massorder error: ' . $e->getMessage());
                $massNotice = 'Error processing mass order.';
            }
        }
    }
}

$pageTitle = 'Mass order';
$canonicalUrl = SITE_URL . '/massorder';
$activeNav = 'massorder';

require __DIR__ . '/includes/auth_header.php';
?>

      <!-- Main variables *content* -->
      <div id="block_49"><div class="block-bg"></div><div class="container"><div class="new_order-block">
    <div class="row mass-order__alignment">
        <div class="col-lg-12">
            <div class="component_card">
                <div class="card">
                    <?php if (!empty($massNotice)): ?><div class="alert alert-<?php echo e($massNoticeType); ?> mb-3" role="alert"><?php echo e($massNotice); ?></div><?php endif; ?>
<form method="post" action="/massorder">
                        <div class="component_form_group">
                            <div class="">
                                                                                                <div class="form-group">
                                    <label for="links" class="control-label">One order per line in format</label>
                                    <textarea class="form-control" name="MassOrderForm[orders]" rows="15" id="links" placeholder="service_id | link | quantity"></textarea>
                                </div>
                            </div>
                        </div>
                        <input type="hidden" name="_csrf" value="<?php echo e(get_csrf_token()); ?>">
                        <div class="component_button_submit">
                            <div class="">
                                <button type="submit" class="btn btn-block btn-big-primary">Submit</button>
                            </div>
                        </div>
                    </form>
                </div>
            </div>
        </div>
    </div>
</div></div></div>
    
<?php
require __DIR__ . '/includes/auth_footer.php';
