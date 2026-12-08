<?php
/**
 * Adytasia SMM Provider API v2 client, service sync (40% gross margin), and order forwarding.
 */

require_once __DIR__ . '/../config/app.php';
require_once __DIR__ . '/db.php';

/**
 * Compute selling price with a 40% gross profit margin:
 * Selling price = Provider cost / 0.60 (never applied twice).
 */
function fgh_calculate_selling_price(float $providerCost): float
{
    if (!is_finite($providerCost) || $providerCost <= 0) {
        return 0.0;
    }
    $divisor = defined('SMM_GROSS_MARGIN_DIVISOR') && (float) SMM_GROSS_MARGIN_DIVISOR > 0
        ? (float) SMM_GROSS_MARGIN_DIVISOR
        : 0.60;
    return round($providerCost / $divisor, 4);
}

/**
 * Execute an authenticated POST request to Adytasia API v2.
 */
function fgh_smm_provider_request(string $action, array $params = []): array
{
    $apiKey = defined('SMM_PROVIDER_API_KEY') ? trim((string) SMM_PROVIDER_API_KEY) : '';
    $apiUrl = defined('SMM_PROVIDER_API_URL') ? trim((string) SMM_PROVIDER_API_URL) : '';

    if ($apiKey === '') {
        return [false, 'SMM provider API key is not configured.', null];
    }
    if ($apiUrl === '') {
        return [false, 'SMM provider API URL is not configured.', null];
    }
    if (!function_exists('curl_init')) {
        return [false, 'PHP cURL extension is required for provider API requests.', null];
    }

    $payload = array_merge($params, [
        'key' => $apiKey,
        'action' => $action,
    ]);

    $ch = curl_init($apiUrl);
    curl_setopt($ch, CURLOPT_RETURNTRANSFER, true);
    curl_setopt($ch, CURLOPT_POST, true);
    curl_setopt($ch, CURLOPT_POSTFIELDS, http_build_query($payload));
    curl_setopt($ch, CURLOPT_TIMEOUT, 20);
    curl_setopt($ch, CURLOPT_CONNECTTIMEOUT, 8);
    curl_setopt($ch, CURLOPT_SSL_VERIFYPEER, true);

    $raw = curl_exec($ch);
    $httpCode = (int) curl_getinfo($ch, CURLINFO_HTTP_CODE);
    $curlErr = curl_error($ch);
    curl_close($ch);

    if ($raw === false || $curlErr !== '') {
        error_log('FGH SMM provider cURL error: ' . $curlErr);
        return [false, 'Provider connection failed.', null];
    }

    $decoded = json_decode((string) $raw, true);
    if (!is_array($decoded)) {
        return [false, 'Invalid JSON response from provider (HTTP ' . $httpCode . ').', null];
    }
    if (isset($decoded['error'])) {
        return [false, (string) $decoded['error'], $decoded];
    }

    return [true, 'OK', $decoded];
}

/**
 * Synchronize provider services and apply 40% gross margin once from raw provider cost.
 * Never modifies unrelated local services or applies the margin twice.
 */
function fgh_sync_provider_services(PDO $pdo, ?array $providerServices = null): array
{
    if ($providerServices === null) {
        [$ok, $msg, $data] = fgh_smm_provider_request('services');
        if (!$ok || !is_array($data)) {
            return [false, $msg, 0];
        }
        $providerServices = $data;
    }

    $synced = 0;
    $pdo->exec('BEGIN IMMEDIATE');
    try {
        $catFind = $pdo->prepare('SELECT id FROM categories WHERE name = :n LIMIT 1');
        $catMax = (int) $pdo->query('SELECT COALESCE(MAX(id), 0) FROM categories')->fetchColumn();
        $catIns = $pdo->prepare('INSERT INTO categories (id, name, icon_path, sort_order) VALUES (:id, :n, \'\', :ord)');

        $svcFind = $pdo->prepare('SELECT id FROM services WHERE provider_service_id = :psid OR id = :id_chk LIMIT 1');
        $svcMax = (int) $pdo->query('SELECT COALESCE(MAX(id), 10000) FROM services')->fetchColumn();

        $svcUpd = $pdo->prepare(
            'UPDATE services
             SET category_id = :cid, name = :nm, type = :tp, provider_rate = :prate, rate = :srate,
                 min_order = :mino, max_order = :maxo, refill = :ref, cancel = :can, margin_applied = 1
             WHERE id = :id'
        );
        $svcIns = $pdo->prepare(
            'INSERT INTO services (id, category_id, name, type, rate, min_order, max_order, average_time, description, refill, cancel, provider_service_id, provider_rate, margin_applied)
             VALUES (:id, :cid, :nm, :tp, :srate, :mino, :maxo, \'\', \'\', :ref, :can, :psid, :prate, 1)'
        );

        foreach ($providerServices as $ps) {
            $psid = (int) ($ps['service'] ?? 0);
            $pRate = (float) ($ps['rate'] ?? 0);
            if ($psid <= 0 || $pRate <= 0) {
                continue;
            }
            $catName = trim((string) ($ps['category'] ?? 'Provider Services'));
            if ($catName === '') {
                $catName = 'Provider Services';
            }
            $catFind->execute([':n' => $catName]);
            $cid = (int) ($catFind->fetchColumn() ?: 0);
            if ($cid === 0) {
                $catMax++;
                $cid = $catMax;
                $catIns->execute([':id' => $cid, ':n' => $catName, ':ord' => $cid]);
            }

            $sellingRate = fgh_calculate_selling_price($pRate);
            $svcFind->execute([':psid' => $psid, ':id_chk' => $psid]);
            $existingId = (int) ($svcFind->fetchColumn() ?: 0);
            $params = [
                ':cid' => $cid,
                ':nm' => trim((string) ($ps['name'] ?? ('Service #' . $psid))),
                ':tp' => trim((string) ($ps['type'] ?? 'Default')),
                ':prate' => $pRate,
                ':srate' => $sellingRate,
                ':mino' => max(1, (int) ($ps['min'] ?? 1)),
                ':maxo' => max(1, (int) ($ps['max'] ?? 1000)),
                ':ref' => !empty($ps['refill']) ? 1 : 0,
                ':can' => !empty($ps['cancel']) ? 1 : 0,
                ':psid' => $psid,
            ];

            if ($existingId > 0) {
                $svcUpd = $pdo->prepare(
                    'UPDATE services
                     SET category_id = :cid, name = :nm, type = :tp, provider_service_id = :psid,
                         provider_rate = :prate, rate = :srate, min_order = :mino, max_order = :maxo,
                         refill = :ref, cancel = :can, margin_applied = 1
                     WHERE id = :id'
                );
                $svcUpd->execute($params + [':id' => $existingId]);
            } else {
                $svcMax++;
                $svcIns->execute($params + [':id' => $svcMax]);
            }
            $synced++;
        }
        $pdo->exec('COMMIT');
        return [true, 'Synced ' . $synced . ' provider services.', $synced];
    } catch (Throwable $e) {
        try { $pdo->exec('ROLLBACK'); } catch (Throwable $_) {}
        error_log('FGH sync provider services error: ' . $e->getMessage());
        return [false, 'Failed to synchronize provider services.', 0];
    }
}

/**
 * Idempotently forward a locally paid order to the SMM provider when mapped.
 */
function fgh_forward_order_to_provider(PDO $pdo, int $orderId, ?callable $transport = null): array
{
    $stmt = $pdo->prepare(
        'SELECT o.*, s.provider_service_id
         FROM orders o
         JOIN services s ON s.id = o.service_id
         WHERE o.id = :oid LIMIT 1'
    );
    $stmt->execute([':oid' => $orderId]);
    $ord = $stmt->fetch();
    if (!$ord) {
        return [false, 'Order not found.'];
    }
    if (!empty($ord['provider_order_id'])) {
        return [true, 'Order already forwarded (Provider ID: ' . $ord['provider_order_id'] . ').'];
    }
    $psid = (int) ($ord['provider_service_id'] ?? 0);
    if ($psid <= 0) {
        return [false, 'Local service is not mapped to a provider service ID.'];
    }

    $params = [
        'service' => $psid,
        'link' => (string) $ord['link'],
        'quantity' => (int) $ord['quantity'],
    ];
    if (!empty($ord['runs'])) {
        $params['runs'] = (int) $ord['runs'];
    }
    if (!empty($ord['interval_minutes'])) {
        $params['interval'] = (int) $ord['interval_minutes'];
    }

    [$ok, $msg, $resp] = $transport !== null
        ? $transport('add', $params)
        : fgh_smm_provider_request('add', $params);
    if (!$ok || empty($resp['order'])) {
        $pdo->prepare("UPDATE orders SET provider_sync_status = 'failed' WHERE id = :oid")
            ->execute([':oid' => $orderId]);
        return [false, $msg];
    }

    $pOrderId = (string) $resp['order'];
    $pdo->prepare("UPDATE orders SET provider_order_id = :poid, provider_sync_status = 'submitted' WHERE id = :oid")
        ->execute([':poid' => $pOrderId, ':oid' => $orderId]);
    return [true, 'Forwarded to provider (Order #' . $pOrderId . ').'];
}

/**
 * Synchronize order status from the SMM provider.
 */
function fgh_sync_order_status_from_provider(PDO $pdo, int $orderId, ?callable $transport = null): array
{
    $stmt = $pdo->prepare('SELECT id, provider_order_id FROM orders WHERE id = :oid LIMIT 1');
    $stmt->execute([':oid' => $orderId]);
    $ord = $stmt->fetch();
    if (!$ord || empty($ord['provider_order_id'])) {
        return [false, 'Order has no provider order ID.'];
    }

    [$ok, $msg, $resp] = $transport !== null
        ? $transport('status', ['order' => (string) $ord['provider_order_id']])
        : fgh_smm_provider_request('status', ['order' => (string) $ord['provider_order_id']]);
    if (!$ok || !is_array($resp)) {
        return [false, $msg];
    }

    $pdo->prepare(
        'UPDATE orders
         SET start_count = COALESCE(:sc, start_count),
             remains = COALESCE(:rem, remains),
             status = COALESCE(:st, status)
         WHERE id = :oid'
    )->execute([
        ':sc' => isset($resp['start_count']) ? (int) $resp['start_count'] : null,
        ':rem' => isset($resp['remains']) ? (int) $resp['remains'] : null,
        ':st' => isset($resp['status']) ? trim((string) $resp['status']) : null,
        ':oid' => $orderId,
    ]);
    return [true, 'Status synchronized.'];
}
