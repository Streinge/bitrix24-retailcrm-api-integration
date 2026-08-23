<?php
/**
 * Доступ к БД интеграции (SQLite через PDO).
 *
 * Почему SQLite: на хостинге нет shell и нет отдельного сервиса очередей.
 * Файл БД лежит в var/ (закрыт .htaccess). Включаем WAL — тогда воркер,
 * приёмник вебхука и служебные скрипты не блокируют друг друга на чтении.
 */

class Db
{
    /** @var Db|null */
    private static $instance;
    /** @var PDO */
    private $pdo;
    /** @var string */
    private $path;

    private function __construct(string $path)
    {
        if (!extension_loaded('pdo_sqlite')) {
            throw new RuntimeException('На сервере не включено расширение pdo_sqlite — SQLite недоступен.');
        }

        $dir = dirname($path);
        if (!is_dir($dir)) {
            @mkdir($dir, 0750, true);
        }

        $this->path = $path;
        $this->pdo = new PDO('sqlite:' . $path, null, null, [
            PDO::ATTR_ERRMODE            => PDO::ERRMODE_EXCEPTION,
            PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC,
            PDO::ATTR_EMULATE_PREPARES   => false,
        ]);

        // WAL переживает параллельные чтения; busy_timeout — от «database is locked».
        $this->pdo->exec('PRAGMA journal_mode = WAL');
        $this->pdo->exec('PRAGMA busy_timeout = 10000');
        $this->pdo->exec('PRAGMA foreign_keys = ON');
        $this->pdo->exec('PRAGMA synchronous = NORMAL');
    }

    public static function instance(?string $path = null): Db
    {
        if (self::$instance === null) {
            $path = $path ?: self::resolvePath();
            self::$instance = new self($path);
        }
        return self::$instance;
    }

    public static function resolvePath(): string
    {
        $configured = (string)Env::get('DB_PATH', 'var/integration.sqlite');
        if (preg_match('~^([A-Za-z]:[\\\\/]|/)~', $configured)) {
            return $configured;
        }
        return dirname(__DIR__) . '/' . ltrim($configured, '/');
    }

    public function pdo(): PDO
    {
        return $this->pdo;
    }

    public function path(): string
    {
        return $this->path;
    }

    public static function now(): string
    {
        return date('Y-m-d H:i:s');
    }

    /** @return array<int,array<string,mixed>> */
    public function all(string $sql, array $params = []): array
    {
        $stmt = $this->pdo->prepare($sql);
        $stmt->execute($params);
        return $stmt->fetchAll();
    }

    /** @return array<string,mixed>|null */
    public function one(string $sql, array $params = []): ?array
    {
        $rows = $this->all($sql, $params);
        return $rows[0] ?? null;
    }

    public function exec(string $sql, array $params = []): int
    {
        $stmt = $this->pdo->prepare($sql);
        $stmt->execute($params);
        return $stmt->rowCount();
    }

    public function insert(string $table, array $data): int
    {
        $cols = array_keys($data);
        $sql = 'INSERT INTO ' . $table . ' (' . implode(', ', $cols) . ') VALUES (:' . implode(', :', $cols) . ')';
        $this->exec($sql, $data);
        return (int)$this->pdo->lastInsertId();
    }

    /** Применяет db/schema.sql. Безопасно повторно. */
    public function migrate(): void
    {
        $file = dirname(__DIR__) . '/db/schema.sql';
        if (!is_readable($file)) {
            throw new RuntimeException("Не найден файл схемы: {$file}");
        }
        $this->pdo->exec((string)file_get_contents($file));
    }

    public function tables(): array
    {
        $rows = $this->all("SELECT name FROM sqlite_master WHERE type='table' AND name NOT LIKE 'sqlite_%' ORDER BY name");
        return array_column($rows, 'name');
    }

    // ------------------------------------------------------------------ клиенты

    public function clientByCode(string $code): ?array
    {
        return $this->one('SELECT * FROM clients WHERE code = ?', [$code]);
    }

    /** Портал Битрикс24 опознаётся по member_id из тела вебхука. */
    public function clientByMemberId(string $memberId): ?array
    {
        if ($memberId === '') {
            return null;
        }
        return $this->one(
            "SELECT * FROM clients WHERE json_extract(settings, '$.b24_member_id') = ?",
            [$memberId]
        );
    }

    public function activeClients(): array
    {
        return $this->all('SELECT * FROM clients WHERE active = 1 ORDER BY id');
    }

    // ------------------------------------------------------------------- очередь

    /**
     * Забирает пачку записей очереди и помечает их processing.
     * Зависшие (processing дольше $lockTtl секунд) возвращаются в работу.
     *
     * @return array<int,array<string,mixed>>
     */
    public function claim(string $table, ?int $clientId, int $limit, int $lockTtl, int $maxAttempts): array
    {
        $now = self::now();
        $stale = date('Y-m-d H:i:s', time() - $lockTtl);

        $where = "(status = 'new' OR (status = 'processing' AND locked_at < :stale)) AND attempts < :maxAttempts";
        $params = ['stale' => $stale, 'maxAttempts' => $maxAttempts];

        if ($clientId !== null) {
            $where .= ' AND client_id = :clientId';
            $params['clientId'] = $clientId;
        }

        $this->pdo->beginTransaction();
        try {
            $ids = array_column(
                $this->all("SELECT id FROM {$table} WHERE {$where} ORDER BY id LIMIT {$limit}", $params),
                'id'
            );

            if (!$ids) {
                $this->pdo->commit();
                return [];
            }

            $in = implode(',', array_map('intval', $ids));
            $this->exec(
                "UPDATE {$table}
                    SET status = 'processing', locked_at = :now, attempts = attempts + 1, updated_at = :now
                  WHERE id IN ({$in})",
                ['now' => $now]
            );

            $rows = $this->all("SELECT * FROM {$table} WHERE id IN ({$in}) ORDER BY id");
            $this->pdo->commit();
            return $rows;
        } catch (Throwable $e) {
            $this->pdo->rollBack();
            throw $e;
        }
    }

    public function markDone(string $table, int $id, ?string $note = null): void
    {
        $this->exec(
            "UPDATE {$table} SET status = 'done', locked_at = NULL, last_error = :note, updated_at = :now WHERE id = :id",
            ['id' => $id, 'now' => self::now(), 'note' => $note]
        );
    }

    public function markSkipped(string $table, int $id, string $reason): void
    {
        $this->exec(
            "UPDATE {$table} SET status = 'skipped', locked_at = NULL, last_error = :reason, updated_at = :now WHERE id = :id",
            ['id' => $id, 'now' => self::now(), 'reason' => $reason]
        );
    }

    /**
     * Возврат в очередь или окончательная ошибка — решает счётчик попыток.
     */
    public function markFailed(string $table, int $id, string $error, int $maxAttempts): void
    {
        $row = $this->one("SELECT attempts FROM {$table} WHERE id = ?", [$id]);
        $attempts = (int)($row['attempts'] ?? 0);
        $status = $attempts >= $maxAttempts ? 'error' : 'new';

        $this->exec(
            "UPDATE {$table} SET status = :status, locked_at = NULL, last_error = :error, updated_at = :now WHERE id = :id",
            ['id' => $id, 'status' => $status, 'error' => mb_substr($error, 0, 2000), 'now' => self::now()]
        );
    }

    // --------------------------------------------------------------- соответствия

    public function mapFind(int $clientId, string $kind, array $criteria): ?array
    {
        $where = ['client_id = :client_id', 'kind = :kind'];
        $params = ['client_id' => $clientId, 'kind' => $kind];

        foreach (['b24_id', 'crm_id', 'crm_external_id', 'match_key'] as $field) {
            if (array_key_exists($field, $criteria) && $criteria[$field] !== null) {
                $where[] = "{$field} = :{$field}";
                $params[$field] = $criteria[$field];
            }
        }

        return $this->one('SELECT * FROM entity_map WHERE ' . implode(' AND ', $where) . ' LIMIT 1', $params);
    }

    public function mapSave(int $clientId, string $kind, array $data): int
    {
        $existing = null;
        if (!empty($data['b24_id'])) {
            $existing = $this->mapFind($clientId, $kind, ['b24_id' => $data['b24_id']]);
        }
        if ($existing === null && !empty($data['crm_id'])) {
            $existing = $this->mapFind($clientId, $kind, ['crm_id' => $data['crm_id']]);
        }
        if ($existing === null && !empty($data['match_key'])) {
            $existing = $this->mapFind($clientId, $kind, ['match_key' => $data['match_key']]);
        }

        $now = self::now();

        if ($existing !== null) {
            $fields = [];
            $params = ['id' => $existing['id'], 'updated_at' => $now];
            foreach (['b24_id', 'crm_id', 'crm_external_id', 'match_key', 'extra'] as $field) {
                if (array_key_exists($field, $data) && $data[$field] !== null) {
                    $fields[] = "{$field} = :{$field}";
                    $params[$field] = $data[$field];
                }
            }
            $fields[] = 'updated_at = :updated_at';
            $this->exec('UPDATE entity_map SET ' . implode(', ', $fields) . ' WHERE id = :id', $params);
            return (int)$existing['id'];
        }

        return $this->insert('entity_map', [
            'client_id'       => $clientId,
            'kind'            => $kind,
            'b24_id'          => $data['b24_id'] ?? null,
            'crm_id'          => $data['crm_id'] ?? null,
            'crm_external_id' => $data['crm_external_id'] ?? null,
            'match_key'       => $data['match_key'] ?? null,
            'extra'           => $data['extra'] ?? '{}',
            'created_at'      => $now,
            'updated_at'      => $now,
        ]);
    }

    // ------------------------------------------------------------------ kv-хранилище

    public function kvGet(int $clientId, string $key, ?string $default = null): ?string
    {
        $row = $this->one('SELECT v FROM kv WHERE client_id = ? AND k = ?', [$clientId, $key]);
        return $row === null ? $default : (string)$row['v'];
    }

    public function kvSet(int $clientId, string $key, string $value): void
    {
        $this->exec(
            'INSERT INTO kv (client_id, k, v, updated_at) VALUES (:c, :k, :v, :now)
             ON CONFLICT(client_id, k) DO UPDATE SET v = :v, updated_at = :now',
            ['c' => $clientId, 'k' => $key, 'v' => $value, 'now' => self::now()]
        );
    }

    // -------------------------------------------------------------- журнал запусков

    public function runStart(string $worker, ?int $clientId): int
    {
        return $this->insert('runs', [
            'worker'     => $worker,
            'client_id'  => $clientId,
            'started_at' => self::now(),
        ]);
    }

    public function runFinish(int $runId, int $processed, int $failed, ?string $note = null): void
    {
        $this->exec(
            'UPDATE runs SET finished_at = :now, processed = :p, failed = :f, note = :note WHERE id = :id',
            ['id' => $runId, 'now' => self::now(), 'p' => $processed, 'f' => $failed, 'note' => $note]
        );
    }
}

/**
 * Файловая блокировка: крон может запустить второй экземпляр воркера,
 * пока первый ещё работает. Без shell это единственный доступный способ.
 */
class RunLock
{
    /** @var resource|null */
    private $handle;
    /** @var string */
    private $file;

    public function __construct(string $name)
    {
        $dir = dirname(__DIR__) . '/var/locks';
        if (!is_dir($dir)) {
            @mkdir($dir, 0750, true);
        }
        $this->file = $dir . '/' . preg_replace('/[^a-z0-9_\-]/i', '_', $name) . '.lock';
    }

    public function acquire(): bool
    {
        $handle = @fopen($this->file, 'c');
        if ($handle === false) {
            return false;
        }
        if (!flock($handle, LOCK_EX | LOCK_NB)) {
            fclose($handle);
            return false;
        }
        ftruncate($handle, 0);
        fwrite($handle, (string)getmypid() . ' ' . Db::now() . "\n");
        fflush($handle);
        $this->handle = $handle;
        return true;
    }

    public function release(): void
    {
        if ($this->handle !== null) {
            flock($this->handle, LOCK_UN);
            fclose($this->handle);
            $this->handle = null;
        }
    }

    public function __destruct()
    {
        $this->release();
    }
}
