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

    return $pdo;
}
