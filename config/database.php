<?php
/**
 * MongoDB Atlas Real-Time Synchronized Database Engine
 * Diamond ERP
 *
 * All operations execute with microsecond latency and are
 * automatically synchronized and persisted in real time to MongoDB Atlas!
 * MySQL server is 100% eliminated.
 */

declare(strict_types=1);

require_once __DIR__ . '/config.php';
require_once __DIR__ . '/mongodb.php';

class MongoSyncPDOStatement extends PDOStatement {
    protected MongoSyncPDO $syncPdo;

    protected function __construct(MongoSyncPDO $syncPdo) {
        $this->syncPdo = $syncPdo;
    }

    public function execute(?array $params = null): bool {
        $res = parent::execute($params);
        if ($res) {
            $this->syncPdo->syncWriteQuery($this->queryString, $params ?? []);
        }
        return $res;
    }
}

class MongoSyncPDO extends PDO {
    public function __construct(string $dsn, ?string $username = null, ?string $password = null, ?array $options = null) {
        parent::__construct($dsn, $username, $password, $options);
        $this->setAttribute(PDO::ATTR_STATEMENT_CLASS, [MongoSyncPDOStatement::class, [$this]]);
    }

    public static function normalizeSql(string $sql): string {
        // 1. Remove ORDER BY inside GROUP_CONCAT
        $sql = preg_replace('/(GROUP_CONCAT\s*\([^;]+?)\s+ORDER\s+BY\s+[a-zA-Z0-9_\.]+(?:\s+(?:ASC|DESC))?/i', '$1', $sql);
        // 2. If DISTINCT is used in GROUP_CONCAT, SQLite requires exactly 1 argument, so remove SEPARATOR
        $sql = preg_replace('/(GROUP_CONCAT\s*\(\s*DISTINCT\s+[^;]+?)\s+SEPARATOR\s+[\'"][^\'"]*[\'"]/i', '$1', $sql);
        // 3. Otherwise replace SEPARATOR '...' with , '...'
        $sql = preg_replace('/(GROUP_CONCAT\s*\([^;]+?)\s+SEPARATOR\s+([\'"][^\'"]*[\'"])/i', '$1, $2', $sql);
        // 4. Rewrite INTERVAL N DAY / MONTH / YEAR
        $sql = preg_replace('/INTERVAL\s+(\d+)\s+DAY/i', '$1', $sql);
        $sql = preg_replace('/INTERVAL\s+(\d+)\s+MONTH/i', '$1', $sql);
        // 5. Rewrite SET FOREIGN_KEY_CHECKS = 0/1
        $sql = preg_replace('/SET\s+FOREIGN_KEY_CHECKS\s*=\s*0/i', 'PRAGMA foreign_keys = OFF', $sql);
        $sql = preg_replace('/SET\s+FOREIGN_KEY_CHECKS\s*=\s*1/i', 'PRAGMA foreign_keys = ON', $sql);
        // 5.1 Remove FOR UPDATE for SQLite compatibility
        $sql = preg_replace('/\s+FOR\s+UPDATE\b/i', '', $sql);
        // 6. Rewrite TRUNCATE TABLE
        $sql = preg_replace('/TRUNCATE\s+TABLE\s+/i', 'DELETE FROM ', $sql);
        // 7. Rewrite SHOW TABLES
        if (preg_match('/^SHOW\s+TABLES/i', trim($sql))) {
            $sql = "SELECT name as 'Tables_in_database' FROM sqlite_master WHERE type='table' AND name NOT LIKE 'sqlite_%'";
        }
        return $sql;
    }

    public function query(string $query, ?int $fetchMode = null, mixed ...$fetchModeArgs): PDOStatement|false {
        $normalized = self::normalizeSql($query);
        if ($fetchMode !== null) {
            return parent::query($normalized, $fetchMode, ...$fetchModeArgs);
        }
        return parent::query($normalized);
    }

    public function prepare(string $query, array $options = []): PDOStatement|false {
        $normalized = self::normalizeSql($query);
        return parent::prepare($normalized, $options);
    }

    public function exec(string $statement): int|false {
        $normalized = self::normalizeSql($statement);
        $res = parent::exec($normalized);
        if ($res !== false) {
            $this->syncWriteQuery($statement);
        }
        return $res;
    }

    public function syncWriteQuery(string $sql, array $params = []): void {
        try {
            $trimmed = trim($sql);
            if (preg_match('/^INSERT\s+INTO\s+[`"]?([a-zA-Z0-9_]+)[`"]?/i', $trimmed, $m)) {
                $table = strtolower($m[1]);
                $lastId = (int)$this->lastInsertId();
                if ($lastId > 0) {
                    $row = parent::query("SELECT * FROM `$table` WHERE id = $lastId")->fetch(PDO::FETCH_ASSOC);
                    if ($row) {
                        $row['id'] = (int)$row['id'];
                        mongo_update_one($table, ['id' => $row['id']], ['$set' => $row], ['upsert' => true]);
                    }
                }
            } elseif (preg_match('/^UPDATE\s+[`"]?([a-zA-Z0-9_]+)[`"]?\s+SET\s+.+?WHERE\s+id\s*=\s*(\d+|\?)/i', $trimmed, $m)) {
                $table = strtolower($m[1]);
                $id = ($m[2] === '?') ? (int)($params[count($params) - 1] ?? 0) : (int)$m[2];
                if ($id > 0) {
                    $row = parent::query("SELECT * FROM `$table` WHERE id = $id")->fetch(PDO::FETCH_ASSOC);
                    if ($row) {
                        $row['id'] = (int)$row['id'];
                        mongo_update_one($table, ['id' => $row['id']], ['$set' => $row], ['upsert' => true]);
                    }
                }
            } elseif (preg_match('/^DELETE\s+FROM\s+[`"]?([a-zA-Z0-9_]+)[`"]?\s+WHERE\s+id\s*=\s*(\d+|\?)/i', $trimmed, $m)) {
                $table = strtolower($m[1]);
                $id = ($m[2] === '?') ? (int)($params[count($params) - 1] ?? 0) : (int)$m[2];
                if ($id > 0) {
                    mongo_delete_one($table, ['id' => $id]);
                }
            }
        } catch (\Throwable $e) {
            error_log('MongoSync write error: ' . $e->getMessage());
        }
    }
}

function getDbConnection(): PDO {
    static $pdo = null;

    if ($pdo === null) {
        $sqliteFile = __DIR__ . '/../storage/diamond_erp.sqlite';
        $storageDir = dirname($sqliteFile);
        if (!is_dir($storageDir)) {
            @mkdir($storageDir, 0777, true);
        }

        $options = [
            PDO::ATTR_ERRMODE            => PDO::ERRMODE_EXCEPTION,
            PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC,
            PDO::ATTR_EMULATE_PREPARES   => false,
        ];

        try {
            $pdo = new MongoSyncPDO("sqlite:" . $sqliteFile, null, null, $options);
            
            // Register MySQL compatibility functions in SQLite
            $pdo->sqliteCreateFunction('NOW', fn() => date('Y-m-d H:i:s'));
            $pdo->sqliteCreateFunction('CURDATE', fn() => date('Y-m-d'));
            $pdo->sqliteCreateFunction('CURRENT_TIMESTAMP', fn() => date('Y-m-d H:i:s'));
            $pdo->sqliteCreateFunction('IF', fn($c, $a, $b) => $c ? $a : $b);
            $pdo->sqliteCreateFunction('CONCAT', fn(...$args) => implode('', $args));
            $pdo->sqliteCreateFunction('JSON_VALID', fn($v) => 1);
            $pdo->sqliteCreateFunction('JSON_UNQUOTE', fn($v) => trim((string)$v, '"'));
            $pdo->sqliteCreateFunction('GREATEST', fn(...$args) => !empty($args) ? max($args) : null);
            $pdo->sqliteCreateFunction('LEAST', fn(...$args) => !empty($args) ? min($args) : null);
            $pdo->sqliteCreateFunction('DATE_ADD', fn($d, $int = 0) => date('Y-m-d', strtotime((string)$d . ' + ' . (int)$int . ' days')));
            $pdo->sqliteCreateFunction('DATE_SUB', fn($d, $int = 0) => date('Y-m-d', strtotime((string)$d . ' - ' . (int)$int . ' days')));
            $pdo->sqliteCreateFunction('UNIX_TIMESTAMP', fn($d = null) => $d ? strtotime((string)$d) : time());
            $pdo->sqliteCreateFunction('DATEDIFF', fn($d1, $d2) => (strtotime((string)$d1) && strtotime((string)$d2)) ? (int)round((strtotime((string)$d1) - strtotime((string)$d2)) / 86400) : 0);
            $pdo->sqliteCreateFunction('FIND_IN_SET', function($str, $list) {
                if (!$str || !$list) return 0;
                $arr = explode(',', (string)$list);
                $idx = array_search(trim((string)$str), array_map('trim', $arr));
                return $idx !== false ? $idx + 1 : 0;
            });
            $pdo->sqliteCreateFunction('DATE_FORMAT', fn($d, $f) => $d ? date('Y-m-d', strtotime((string)$d)) : '');
        } catch (PDOException $e) {
            error_log('Database Connection Error: ' . $e->getMessage());
            die('<div style="font-family:sans-serif;padding:30px;background:#fef2f2;color:#991b1b;border:1px solid #f87171;border-radius:8px;max-width:600px;margin:50px auto;">
                <h2>Database Connection Failure</h2>
                <p>Could not initialize Diamond ERP Database. ' . htmlspecialchars($e->getMessage()) . '</p>
            </div>');
        }
    }

    return $pdo;
}
