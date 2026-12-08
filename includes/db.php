<?php
/**
 * SQLite PDO connection, schema bootstrap, and public catalogue seeding.
 */

function seed_catalogue_if_empty(PDO $pdo, string $dbDir): void
{
    $count = (int) $pdo->query('SELECT COUNT(*) FROM categories')->fetchColumn();
    if ($count > 0) {
        return;
    }

    $seedFile = $dbDir . '/seed_catalogue.json';
    if (!file_exists($seedFile)) {
        return;
    }

    $seed = json_decode((string) file_get_contents($seedFile), true);
    if (!is_array($seed)) {
        return;
    }

    $pdo->beginTransaction();
    try {
        $catStmt = $pdo->prepare('INSERT OR IGNORE INTO categories (id, name, icon_path, sort_order) VALUES (:id, :name, :icon, :ord)');
        foreach ($seed['categories'] ?? [] as $c) {
            $catStmt->execute([
                ':id' => (int) $c['id'],
                ':name' => (string) $c['name'],
                ':icon' => (string) ($c['icon_path'] ?? ''),
                ':ord' => (int) ($c['sort_order'] ?? 0),
            ]);
        }

        $svcStmt = $pdo->prepare(
            'INSERT OR IGNORE INTO services (id, category_id, name, type, rate, min_order, max_order, average_time, description, refill, cancel)
             VALUES (:id, :cid, :name, :type, :rate, :min_o, :max_o, :avg, :desc, :refill, :cancel)'
        );
        foreach ($seed['services'] ?? [] as $s) {
            $svcStmt->execute([
                ':id' => (int) $s['id'],
                ':cid' => (int) $s['category_id'],
                ':name' => (string) $s['name'],
                ':type' => (string) ($s['type'] ?? 'Default'),
                ':rate' => (float) $s['rate'],
                ':min_o' => (int) $s['min_order'],
                ':max_o' => (int) $s['max_order'],
                ':avg' => (string) ($s['average_time'] ?? ''),
                ':desc' => (string) ($s['description'] ?? ''),
                ':refill' => (int) ($s['refill'] ?? 0),
                ':cancel' => (int) ($s['cancel'] ?? 0),
            ]);
        }

        $updCount = (int) $pdo->query('SELECT COUNT(*) FROM service_updates')->fetchColumn();
        if ($updCount === 0) {
            $updStmt = $pdo->prepare('INSERT INTO service_updates (service_name, update_date, update_text) VALUES (:sn, :ud, :ut)');
            foreach ($seed['service_updates'] ?? [] as $u) {
                $updStmt->execute([
                    ':sn' => (string) $u['service_name'],
                    ':ud' => (string) $u['update_date'],
                    ':ut' => (string) $u['update_text'],
                ]);
            }
        }

        $pdo->commit();
    } catch (Throwable $e) {
        if ($pdo->inTransaction()) {
            $pdo->rollBack();
        }
        throw $e;
    }
}

function get_db(): PDO
{
    static $pdo = null;
    if ($pdo instanceof PDO) {
        return $pdo;
    }

    $rawDbDir = __DIR__ . '/../database';
    if (!is_dir($rawDbDir)) {
        mkdir($rawDbDir, 0755, true);
    }
    $dbDir = realpath($rawDbDir) ?: $rawDbDir;

    $customPath = getenv('SQLITE_DB_PATH');
    $dbPath = ($customPath !== false && $customPath !== '') ? $customPath : ($dbDir . '/adytasia.sqlite');
    $parentDir = dirname($dbPath);
    if (!is_dir($parentDir)) {
        mkdir($parentDir, 0755, true);
    }
    $resolvedParent = realpath($parentDir);
    if ($resolvedParent !== false) {
        $dbPath = $resolvedParent . DIRECTORY_SEPARATOR . basename($dbPath);
    }

    $isNew = !file_exists($dbPath) || filesize($dbPath) === 0;

    try {
        $pdo = new PDO('sqlite:' . $dbPath, null, null, [
            PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION,
            PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC,
            PDO::ATTR_EMULATE_PREPARES => false,
        ]);
        $pdo->exec('PRAGMA foreign_keys = ON;');
        $pdo->exec('PRAGMA busy_timeout = 10000;');
        $pdo->exec('PRAGMA journal_mode = WAL;');
    } catch (Throwable $e) {
        error_log('FGH DB connection/init error: ' . $e->getMessage());
        throw $e;
    }

    if ($isNew) {
        $schemaPath = $dbDir . '/schema.sql';
        if (file_exists($schemaPath)) {
            $pdo->exec((string) file_get_contents($schemaPath));
        }
    }

    seed_catalogue_if_empty($pdo, $dbDir);
    ensure_fgh_payment_and_user_schema($pdo);

    return $pdo;
}

/**
 * Ensure payment intent, pending order, and nullable-email user schema exist non-destructively.
 */
function ensure_fgh_payment_and_user_schema(PDO $pdo): void
{
    static $done = false;
    if ($done) {
        return;
    }
    $done = true;

    $pdo->exec(
        'CREATE TABLE IF NOT EXISTS upi_payment_intents (
            id INTEGER PRIMARY KEY AUTOINCREMENT,
            tx_ref TEXT NOT NULL UNIQUE,
            user_id INTEGER NOT NULL,
            amount_inr REAL NOT NULL,
            amount_usd REAL NOT NULL,
            currency TEXT NOT NULL DEFAULT \'INR\',
            upi_app TEXT NOT NULL DEFAULT \'generic\',
            upi_id TEXT NOT NULL,
            payee_name TEXT NOT NULL,
            pending_order_ref TEXT DEFAULT NULL,
            provider_ref TEXT DEFAULT NULL,
            status TEXT NOT NULL DEFAULT \'pending\',
            created_at TEXT NOT NULL DEFAULT (datetime(\'now\')),
            verified_at TEXT DEFAULT NULL,
            wallet_tx_id INTEGER DEFAULT NULL,
            FOREIGN KEY (user_id) REFERENCES users(id) ON DELETE CASCADE
        )'
    );

    $pdo->exec(
        'CREATE TABLE IF NOT EXISTS pending_orders (
            id INTEGER PRIMARY KEY AUTOINCREMENT,
            pending_ref TEXT NOT NULL UNIQUE,
            user_id INTEGER NOT NULL,
            service_id INTEGER NOT NULL,
            link TEXT NOT NULL,
            quantity INTEGER NOT NULL,
            runs INTEGER DEFAULT NULL,
            interval_minutes INTEGER DEFAULT NULL,
            comments TEXT DEFAULT NULL,
            usernames TEXT DEFAULT NULL,
            answer_number INTEGER DEFAULT NULL,
            expected_charge_usd REAL NOT NULL,
            shortfall_usd REAL NOT NULL,
            shortfall_inr REAL NOT NULL,
            status TEXT NOT NULL DEFAULT \'pending\',
            order_id INTEGER DEFAULT NULL,
            created_at TEXT NOT NULL DEFAULT (datetime(\'now\')),
            completed_at TEXT DEFAULT NULL,
            FOREIGN KEY (user_id) REFERENCES users(id) ON DELETE CASCADE,
            FOREIGN KEY (service_id) REFERENCES services(id)
        )'
    );

    $cols = $pdo->query('PRAGMA table_info(users)')->fetchAll();
    $emailNotNull = false;
    foreach ($cols as $col) {
        if (($col['name'] ?? '') === 'email' && (int) ($col['notnull'] ?? 0) === 1) {
            $emailNotNull = true;
            break;
        }
    }
    if ($emailNotNull) {
        $pdo->exec('PRAGMA foreign_keys = OFF');
        $pdo->exec('BEGIN IMMEDIATE');
        try {
            $pdo->exec(
                'CREATE TABLE users_new (
                    id INTEGER PRIMARY KEY AUTOINCREMENT,
                    username TEXT NOT NULL UNIQUE COLLATE NOCASE,
                    email TEXT UNIQUE COLLATE NOCASE,
                    whatsapp TEXT NOT NULL DEFAULT \'\',
                    password_hash TEXT NOT NULL,
                    balance REAL NOT NULL DEFAULT 0.00,
                    api_key TEXT NOT NULL UNIQUE,
                    created_at TEXT NOT NULL DEFAULT (datetime(\'now\')),
                    language TEXT NOT NULL DEFAULT \'en\',
                    timezone TEXT NOT NULL DEFAULT \'UTC\',
                    twofa_secret TEXT DEFAULT NULL,
                    twofa_enabled INTEGER NOT NULL DEFAULT 0,
                    status TEXT NOT NULL DEFAULT \'active\',
                    api_enabled INTEGER NOT NULL DEFAULT 1,
                    affiliate_enabled INTEGER NOT NULL DEFAULT 1,
                    last_activity_at TEXT DEFAULT NULL
                )'
            );
            $pdo->exec(
                'INSERT INTO users_new (id, username, email, whatsapp, password_hash, balance, api_key, created_at, language, timezone, twofa_secret, twofa_enabled, status, api_enabled, affiliate_enabled, last_activity_at)
                 SELECT id, username, NULLIF(TRIM(email), \'\'), whatsapp, password_hash, balance, api_key, created_at, language, timezone, twofa_secret, twofa_enabled, status, api_enabled, affiliate_enabled, last_activity_at FROM users'
            );
            $pdo->exec('DROP TABLE users');
            $pdo->exec('ALTER TABLE users_new RENAME TO users');
            $pdo->exec('COMMIT');
        } catch (Throwable $e) {
            try { $pdo->exec('ROLLBACK'); } catch (Throwable $_) {}
            $pdo->exec('PRAGMA foreign_keys = ON');
            error_log('FGH users nullable-email migration error: ' . $e->getMessage());
            throw $e;
        }
        $pdo->exec('PRAGMA foreign_keys = ON');
    }

    $svcCols = array_column($pdo->query('PRAGMA table_info(services)')->fetchAll(), 'name');
    if (!in_array('provider_service_id', $svcCols, true)) {
        $pdo->exec('ALTER TABLE services ADD COLUMN provider_service_id INTEGER DEFAULT NULL');
    }
    if (!in_array('provider_rate', $svcCols, true)) {
        $pdo->exec('ALTER TABLE services ADD COLUMN provider_rate REAL DEFAULT NULL');
    }
    if (!in_array('margin_applied', $svcCols, true)) {
        $pdo->exec('ALTER TABLE services ADD COLUMN margin_applied INTEGER NOT NULL DEFAULT 0');
    }

    $ordCols = array_column($pdo->query('PRAGMA table_info(orders)')->fetchAll(), 'name');
    if (!in_array('provider_order_id', $ordCols, true)) {
        $pdo->exec('ALTER TABLE orders ADD COLUMN provider_order_id TEXT DEFAULT NULL');
    }
    if (!in_array('provider_sync_status', $ordCols, true)) {
        $pdo->exec('ALTER TABLE orders ADD COLUMN provider_sync_status TEXT DEFAULT NULL');
    }
}

/**
 * Atomically and idempotently verify a UPI payment intent and credit the user wallet.
 * Only intended for verified server-side webhook / admin reconciliation, never browser callbacks.
 */
function verify_and_credit_upi_intent(PDO $pdo, string $txRef, string $providerRef, float $verifiedAmountInr, string $merchantUpiId): array
{
    $txRef = trim($txRef);
    $providerRef = trim($providerRef);
    if ($txRef === '' || $providerRef === '') {
        return [false, 'Missing transaction or provider reference.'];
    }

    $pdo->exec('BEGIN IMMEDIATE');
    try {
        $stmt = $pdo->prepare('SELECT * FROM upi_payment_intents WHERE tx_ref = :ref LIMIT 1');
        $stmt->execute([':ref' => $txRef]);
        $intent = $stmt->fetch();
        if (!$intent) {
            $pdo->exec('ROLLBACK');
            return [false, 'Transaction reference not found.'];
        }
        if ($intent['status'] === 'verified' || $intent['wallet_tx_id'] !== null) {
            $pdo->exec('ROLLBACK');
            return [false, 'Payment already verified and credited.'];
        }
        if ($intent['status'] === 'failed') {
            $pdo->exec('ROLLBACK');
            return [false, 'Failed payment cannot be credited.'];
        }
        if (strcasecmp((string) $intent['upi_id'], trim($merchantUpiId)) !== 0) {
            $pdo->exec('ROLLBACK');
            return [false, 'Merchant UPI ID mismatch.'];
        }
        if (abs((float) $intent['amount_inr'] - $verifiedAmountInr) > 0.01) {
            $pdo->exec('ROLLBACK');
            return [false, 'Verified amount does not match requested amount.'];
        }

        $creditUsd = round((float) $intent['amount_usd'], 4);
        $pdo->prepare('UPDATE users SET balance = ROUND(balance + :amt, 4) WHERE id = :uid')
            ->execute([':amt' => $creditUsd, ':uid' => (int) $intent['user_id']]);

        $pdo->prepare(
            "INSERT INTO transactions (user_id, type, method, reference_id, amount, description, status)
             VALUES (:uid, 'deposit', 'UPI', :ref, :amt, :dsc, 'Completed')"
        )->execute([
            ':uid' => (int) $intent['user_id'],
            ':ref' => $txRef,
            ':amt' => $creditUsd,
            ':dsc' => 'Verified UPI deposit ₹' . number_format((float) $intent['amount_inr'], 2, '.', '') . ' (Ref: ' . $providerRef . ')',
        ]);
        $walletTxId = (int) $pdo->lastInsertId();

        $pdo->prepare(
            "UPDATE upi_payment_intents
             SET status = 'verified', provider_ref = :pref, verified_at = datetime('now'), wallet_tx_id = :wtx
             WHERE id = :id"
        )->execute([
            ':pref' => $providerRef,
            ':wtx' => $walletTxId,
            ':id' => (int) $intent['id'],
        ]);

        $pdo->exec('COMMIT');
        return [true, 'Wallet credited successfully.'];
    } catch (Throwable $e) {
        try { $pdo->exec('ROLLBACK'); } catch (Throwable $_) {}
        error_log('verify_and_credit_upi_intent error: ' . $e->getMessage());
        return [false, 'Unable to verify payment right now.'];
    }
}

/**
 * Calculate authoritative USD order charge from a service record.
 * Package/fixed-price services (min_order=1 & max_order=1 or type=Package) are priced per 1 unit;
 * standard services are priced per 1000 units.
 */
function calculate_service_charge(array $svc, int $quantity, int $runs = 1): float
{
    $totalRuns = max(1, $runs);
    $isPackage = ((int) ($svc['min_order'] ?? 0) === 1 && (int) ($svc['max_order'] ?? 0) === 1)
        || stripos((string) ($svc['type'] ?? ''), 'package') !== false;
    if ($isPackage) {
        return round((float) $svc['rate'] * $totalRuns, 4);
    }
    return round(((float) $svc['rate'] / 1000.0) * $quantity * $totalRuns, 4);
}
