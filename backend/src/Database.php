<?php
namespace App;

use PDO;
use Symfony\Component\HttpKernel\Exception\HttpException;

class Database
{
    public PDO $pdo;
    public bool $writing = false;

    public function __construct()
    {
        $path = $_ENV['DATABASE_PATH'] ?? getenv('DATABASE_PATH') ?: dirname(__DIR__).'/var/kamalaya.sqlite3';
        if (!is_dir(dirname($path))) {
            mkdir(dirname($path), 0700, true);
        }
        $this->pdo = new PDO('sqlite:'.$path, null, null, [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION, PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC]);
        $this->pdo->exec('PRAGMA foreign_keys=ON; PRAGMA busy_timeout=15000; PRAGMA journal_mode=WAL;');
        $this->pdo->exec(file_get_contents(dirname(__DIR__).'/schema.sql'));
        $this->migrateManagerRole();
        $this->migrateCustomers();
        $this->migrateArrivalAndCommission();
        $this->migrateOptionalRooms();
        $this->migrateCatalogAndQueue();
    }

    private function migrateCatalogAndQueue(): void
    {
        if ($this->one("SELECT name FROM application_migrations WHERE name='catalog-queue-v1'")) return;
        $file = $this->pdo->query('PRAGMA database_list')->fetch()['file'];
        if ($file && $this->one('SELECT id FROM users LIMIT 1')) {
            $this->pdo->exec('VACUUM INTO '.$this->pdo->quote(dirname($file).'/pre-catalog-queue-'.date('Ymd-His').'-'.bin2hex(random_bytes(3)).'.sqlite3'));
        }
        $this->begin();
        try {
            if (!$this->one("SELECT name FROM application_migrations WHERE name='catalog-queue-v1'")) {
                $columns = array_column($this->rows('PRAGMA table_info(services)'), 'name');
                if (!in_array('version',$columns,true)) $this->pdo->exec('ALTER TABLE services ADD COLUMN version INTEGER NOT NULL DEFAULT 1');
                if (!in_array('deleted_at',$columns,true)) $this->pdo->exec('ALTER TABLE services ADD COLUMN deleted_at TEXT');
                if (!in_array('skills_version',array_column($this->rows('PRAGMA table_info(users)'),'name'),true)) $this->pdo->exec('ALTER TABLE users ADD COLUMN skills_version INTEGER NOT NULL DEFAULT 1');
                $this->pdo->exec('INSERT OR IGNORE INTO therapist_services(user_id,service_id) SELECT k.user_id,s.id FROM skills k JOIN services s ON s.name=k.service_name');
                $this->pdo->exec("DELETE FROM role_permissions WHERE feature='my'; UPDATE access_revision SET revision=revision+1 WHERE id=1");
                $this->run('INSERT INTO application_migrations VALUES(?,?)',['catalog-queue-v1',self::stamp()]);
            }
            $this->finish(true);
        } catch (\Throwable $e) { $this->finish(false); throw $e; }
    }

    private function migrateOptionalRooms(): void
    {
        $column = array_values(array_filter($this->rows('PRAGMA table_info(bookings)'), fn($c) => $c['name'] === 'room_id'))[0];
        if (!$column['notnull']) return;
        $file = $this->pdo->query('PRAGMA database_list')->fetch()['file'];
        if ($file && $this->one('SELECT id FROM bookings LIMIT 1')) {
            $backup = dirname($file).'/pre-no-room-'.date('Ymd-His').'-'.bin2hex(random_bytes(3)).'.sqlite3';
            $this->pdo->exec('VACUUM INTO '.$this->pdo->quote($backup));
        }
        $this->pdo->exec('PRAGMA foreign_keys=OFF');
        $this->begin();
        try {
            $sql = $this->one("SELECT sql FROM sqlite_master WHERE type='table' AND name='bookings'")['sql'];
            $sql = preg_replace('/\broom_id\s+INTEGER\s+NOT\s+NULL\b/i', 'room_id INTEGER', $sql, 1, $count);
            if ($count) {
                $sql = preg_replace('/^CREATE TABLE\s+(?:IF NOT EXISTS\s+)?["`]?bookings["`]?/i', 'CREATE TABLE bookings_no_room_migration', $sql);
                $extras = $this->rows("SELECT sql FROM sqlite_master WHERE tbl_name='bookings' AND type IN ('index','trigger') AND sql IS NOT NULL");
                $columns = array_column($this->rows('PRAGMA table_info(bookings)'), 'name');
                $list = implode(',', array_map(fn($name) => '"'.str_replace('"','""',$name).'"', $columns));
                $this->pdo->exec($sql);
                $this->pdo->exec('INSERT INTO bookings_no_room_migration('.$list.') SELECT '.$list.' FROM bookings');
                $this->pdo->exec('DROP TABLE bookings; ALTER TABLE bookings_no_room_migration RENAME TO bookings');
                foreach ($extras as $extra) $this->pdo->exec($extra['sql']);
                self::check(!$this->rows('PRAGMA foreign_key_check'), 'Relasi database gagal diverifikasi.', 500);
            }
            $this->finish(true);
        } catch (\Throwable $e) {
            $this->finish(false);
            throw $e;
        } finally { $this->pdo->exec('PRAGMA foreign_keys=ON'); }
    }

    private function migrateArrivalAndCommission(): void
    {
        if (in_array('customer_arrived_at', array_column($this->rows('PRAGMA table_info(bookings)'), 'name'), true)) return;
        $file = $this->pdo->query('PRAGMA database_list')->fetch()['file'];
        if ($file && $this->one('SELECT id FROM users LIMIT 1')) {
            $backup = dirname($file).'/pre-arrival-commission-'.date('Ymd-His').'-'.bin2hex(random_bytes(3)).'.sqlite3';
            $this->pdo->exec('VACUUM INTO '.$this->pdo->quote($backup));
        }
        $this->begin();
        try {
            if (!in_array('customer_arrived_at', array_column($this->rows('PRAGMA table_info(bookings)'), 'name'), true)) {
                $this->pdo->exec('ALTER TABLE bookings ADD COLUMN customer_arrived_at TEXT');
                // Preserve each existing therapist's historical branch rates when moving to personal rates.
                $this->pdo->exec("INSERT OR IGNORE INTO hrd_therapist_commissions(user_id,effective_from,commission_basis_points,updated_by,updated_at) SELECT u.id,r.effective_from,r.commission_basis_points,r.updated_by,r.updated_at FROM users u JOIN hrd_rates r ON r.branch_id=u.branch_id WHERE u.role='terapis'");
            }
            $this->finish(true);
        } catch (\Throwable $e) {
            $this->finish(false);
            throw $e;
        }
    }

    private function migrateCustomers(): void
    {
        if (in_array('customer_id', array_column($this->rows('PRAGMA table_info(bookings)'), 'name'), true)) return;
        $file = $this->pdo->query('PRAGMA database_list')->fetch()['file'];
        if ($file && $this->one('SELECT id FROM bookings LIMIT 1')) {
            $backup = dirname($file).'/pre-customer-'.date('Ymd-His').'-'.bin2hex(random_bytes(3)).'.sqlite3';
            $this->pdo->exec('VACUUM INTO '.$this->pdo->quote($backup));
        }
        $this->begin();
        try {
            if (!in_array('customer_id', array_column($this->rows('PRAGMA table_info(bookings)'), 'name'), true)) {
                $this->pdo->exec('ALTER TABLE bookings ADD COLUMN customer_id INTEGER REFERENCES customers');
                foreach ($this->rows('SELECT id,branch_id,customer,phone,created_at FROM bookings ORDER BY id') as $booking) {
                    $id = CustomerService::resolve($this, $booking['branch_id'], $booking['customer'], $booking['phone'], $booking['created_at']);
                    $this->run('UPDATE bookings SET customer_id=? WHERE id=?', [$id, $booking['id']]);
                }
                $this->pdo->exec('CREATE INDEX bookings_customer ON bookings(customer_id,planned)');
            }
            $this->finish(true);
        } catch (\Throwable $e) {
            $this->finish(false);
            throw $e;
        }
    }

    private function migrateManagerRole(): void
    {
        $sql = $this->one("SELECT sql FROM sqlite_master WHERE type='table' AND name='users'")['sql'];
        if (str_contains($sql, "'manager'")) return;
        $file = $this->pdo->query('PRAGMA database_list')->fetch()['file'];
        if ($file) {
            $backup = dirname($file).'/pre-hrd-'.date('Ymd-His').'-'.bin2hex(random_bytes(3)).'.sqlite3';
            $this->pdo->exec('VACUUM INTO '.$this->pdo->quote($backup));
        }
        // SQLite CHECK constraints require rebuilding the table. Preserve IDs and FK targets.
        $this->pdo->exec('PRAGMA foreign_keys=OFF');
        $this->begin();
        try {
            $sql = $this->one("SELECT sql FROM sqlite_master WHERE type='table' AND name='users'")['sql'];
            if (!str_contains($sql, "'manager'")) {
                $sql = preg_replace("/'owner'\\s*,\\s*'kasir'/", "'owner','manager','kasir'", $sql, 1, $count);
                self::check($count === 1, 'Struktur role pengguna tidak dikenali.', 500);
                $sql = preg_replace('/^CREATE TABLE\s+(?:IF NOT EXISTS\s+)?["`]?users["`]?/i', 'CREATE TABLE users_hrd_migration', $sql);
                $extras = $this->rows("SELECT sql FROM sqlite_master WHERE tbl_name='users' AND type IN ('index','trigger') AND sql IS NOT NULL");
                $columns = array_column($this->rows('PRAGMA table_info(users)'), 'name');
                $list = implode(',', array_map(fn($name) => '"'.str_replace('"','""',$name).'"', $columns));
                $this->pdo->exec($sql);
                $this->pdo->exec('INSERT INTO users_hrd_migration('.$list.') SELECT '.$list.' FROM users');
                $this->pdo->exec('DROP TABLE users; ALTER TABLE users_hrd_migration RENAME TO users');
                foreach ($extras as $extra) $this->pdo->exec($extra['sql']);
                self::check(!$this->rows('PRAGMA foreign_key_check'), 'Relasi database gagal diverifikasi.', 500);
            }
            $this->finish(true);
        } catch (\Throwable $e) {
            $this->finish(false);
            throw $e;
        } finally {
            $this->pdo->exec('PRAGMA foreign_keys=ON');
        }
    }

    public function rows(string $sql, array $args = []): array
    {
        $query = $this->pdo->prepare($sql);
        $query->execute($args);
        return $query->fetchAll();
    }

    public function one(string $sql, array $args = []): ?array
    {
        return $this->rows($sql, $args)[0] ?? null;
    }

    public function run(string $sql, array $args = []): int
    {
        $query = $this->pdo->prepare($sql);
        $query->execute($args);
        return (int) $this->pdo->lastInsertId();
    }

    public function begin(): void
    {
        $this->pdo->exec('BEGIN IMMEDIATE');
        $this->writing = true;
    }

    public function finish(bool $commit): void
    {
        if ($this->writing) {
            $this->pdo->exec($commit ? 'COMMIT' : 'ROLLBACK');
            $this->writing = false;
        }
    }

    public static function check(bool $condition, string $message, int $status = 400): void
    {
        if (!$condition) {
            throw new HttpException($status, $message);
        }
    }

    public static function text(mixed $value, int $limit = 160): string
    {
        self::check(is_string($value) && mb_strlen(trim($value)) > 0 && mb_strlen(trim($value)) <= $limit, 'Teks wajib diisi dan tidak boleh terlalu panjang.');
        return trim($value);
    }

    public static function integer(mixed $value, int $low = 0, int $high = 1000000000): int
    {
        self::check(is_int($value) && $value >= $low && $value <= $high, 'Nilai angka tidak valid.');
        return $value;
    }

    public static function now(): \DateTimeImmutable
    {
        // Test clocks are enabled only in the explicit test environment.
        $clock = ($_ENV['APP_ENV'] ?? getenv('APP_ENV')) === 'test' ? getenv('KAMALAYA_TEST_CLOCK') : false;
        return new \DateTimeImmutable($clock ?: 'now', new \DateTimeZone('Asia/Jakarta'));
    }

    public static function stamp(): string
    {
        return self::now()->format('Y-m-d\TH:i:s');
    }
}
