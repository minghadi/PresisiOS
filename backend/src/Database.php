<?php
namespace App;

use PDO;
use Symfony\Component\HttpKernel\Exception\HttpException;

class Database
{
    public PDO $pdo;
    public bool $writing = false;
    public readonly array $connection;
    public const IDENTITY_TABLES = ['products','branches','users','services','rooms','cash','customers','gift_vouchers','bookings','payments','discounts','movements','audit','ai_knowledge','studio_drafts','hrd_violations','customer_note_changes','inventory_items','inventory_movements','whatsapp_accounts','whatsapp_messages'];

    public function __construct(bool $initialize = true)
    {
        $this->connection = DatabaseConnection::settings();
        $this->pdo = DatabaseConnection::connect($this->connection);
        if (!$initialize) return;
        if ($this->isMySql()) {
            $this->initializeMySql();
            $this->ensureInventory();
            $this->ensureServiceTimes();
            $this->ensureVoucherExpiry();
            $this->ensureBranchCatalog();
            $this->ensureBranchDeletion();
            $this->ensureWhatsApp();
            $this->ensureAddOns();
            return;
        }
        if ($this->isPostgres()) {
            $this->initializePostgres();
            $this->ensureInventory();
            $this->ensureServiceTimes();
            $this->ensureVoucherExpiry();
            $this->ensureBranchCatalog();
            $this->ensureBranchDeletion();
            $this->ensureWhatsApp();
            $this->ensureAddOns();
            return;
        }
        $this->pdo->exec(file_get_contents(dirname(__DIR__).'/schema.sql'));
        // The scoped note trigger references branches.deleted_at. Add that column
        // before legacy SQLite migrations rebuild any table and reparse triggers.
        $this->ensureBranchCatalog();
        $this->migrateManagerRole();
        $this->migrateCustomers();
        $this->migrateArrivalAndCommission();
        $this->migrateOptionalRooms();
        $this->migrateCatalogAndQueue();
        $this->ensureServiceTimes();
        $this->ensureVoucherExpiry();
        $this->ensureBranchDeletion();
        $this->ensureWhatsApp();
        $this->ensureAddOns();
    }

    public function ensureAddOns(): void { AddOnMigration::ensure($this); }

    public function isPostgres(): bool
    {
        return $this->connection['driver'] === 'pgsql';
    }

    public function ensureWhatsApp(): void
    {
        $count=$this->isMySql() ? $this->one("SELECT count(*) n FROM information_schema.tables WHERE table_schema=DATABASE() AND table_name IN ('whatsapp_accounts','whatsapp_auth','whatsapp_contacts','whatsapp_messages','whatsapp_message_parts')")['n']
            : ($this->isPostgres() ? $this->one("SELECT count(*) n FROM information_schema.tables WHERE table_schema='public' AND table_name IN ('whatsapp_accounts','whatsapp_auth','whatsapp_contacts','whatsapp_messages','whatsapp_message_parts')")['n']
            : $this->one("SELECT count(*) n FROM sqlite_master WHERE type='table' AND name IN ('whatsapp_accounts','whatsapp_auth','whatsapp_contacts','whatsapp_messages','whatsapp_message_parts')")['n']);
        if($count!==5)$this->pdo->exec(file_get_contents(dirname(__DIR__).'/migrations/whatsapp.'.$this->connection['driver'].'.sql'));
        $direction=$this->isMySql()
            ? $this->one("SELECT column_name FROM information_schema.columns WHERE table_schema=DATABASE() AND table_name='whatsapp_messages' AND column_name='direction'")
            : ($this->isPostgres() ? $this->one("SELECT column_name FROM information_schema.columns WHERE table_schema='public' AND table_name='whatsapp_messages' AND column_name='direction'")
            : in_array('direction',array_column($this->rows('PRAGMA table_info(whatsapp_messages)'),'name'),true));
        if(!$direction){
            try{$this->pdo->exec("ALTER TABLE whatsapp_messages ADD COLUMN direction VARCHAR(16) NOT NULL DEFAULT 'incoming'");}
            catch(\PDOException $error){if(!in_array((string)$error->getCode(),['42S21','42701'],true) && !str_contains($error->getMessage(),'duplicate column'))throw $error;}
        }
        $cleared=$this->isMySql()
            ? $this->one("SELECT column_name FROM information_schema.columns WHERE table_schema=DATABASE() AND table_name='whatsapp_accounts' AND column_name='messages_cleared_at'")
            : ($this->isPostgres() ? $this->one("SELECT column_name FROM information_schema.columns WHERE table_schema='public' AND table_name='whatsapp_accounts' AND column_name='messages_cleared_at'")
            : in_array('messages_cleared_at',array_column($this->rows('PRAGMA table_info(whatsapp_accounts)'),'name'),true));
        if(!$cleared){
            try{$this->pdo->exec('ALTER TABLE whatsapp_accounts ADD COLUMN messages_cleared_at VARCHAR(32)');}
            catch(\PDOException $error){if(!in_array((string)$error->getCode(),['42S21','42701'],true) && !str_contains($error->getMessage(),'duplicate column'))throw $error;}
        }
        $deleted=$this->isMySql()
            ? $this->one("SELECT column_name FROM information_schema.columns WHERE table_schema=DATABASE() AND table_name='whatsapp_messages' AND column_name='deleted_at'")
            : ($this->isPostgres() ? $this->one("SELECT column_name FROM information_schema.columns WHERE table_schema='public' AND table_name='whatsapp_messages' AND column_name='deleted_at'")
            : in_array('deleted_at',array_column($this->rows('PRAGMA table_info(whatsapp_messages)'),'name'),true));
        if(!$deleted){
            try{$this->pdo->exec('ALTER TABLE whatsapp_messages ADD COLUMN deleted_at VARCHAR(32)');}
            catch(\PDOException $error){if(!in_array((string)$error->getCode(),['42S21','42701'],true) && !str_contains($error->getMessage(),'duplicate column'))throw $error;}
        }
    }

    public function isMySql(): bool
    {
        return $this->connection['driver'] === 'mysql';
    }

    public function ensureInventory(): void
    {
        $exists = $this->isMySql()
            ? $this->one("SELECT table_name FROM information_schema.tables WHERE table_schema=DATABASE() AND table_name='inventory_movements'")
            : ($this->isPostgres() ? ($this->one("SELECT to_regclass('public.inventory_movements') AS name")['name'] ?? null)
            : $this->one("SELECT name FROM sqlite_master WHERE type='table' AND name='inventory_movements'"));
        if (!$exists) $this->pdo->exec(file_get_contents(dirname(__DIR__).'/migrations/inventory.'.$this->connection['driver'].'.sql'));
    }

    public function ensureServiceTimes(): void
    {
        $exists = $this->isMySql()
            ? $this->one("SELECT column_name FROM information_schema.columns WHERE table_schema=DATABASE() AND table_name='bookings' AND column_name='wash_at'")
            : ($this->isPostgres() ? $this->one("SELECT column_name FROM information_schema.columns WHERE table_schema='public' AND table_name='bookings' AND column_name='wash_at'")
            : in_array('wash_at',array_column($this->rows('PRAGMA table_info(bookings)'),'name'),true));
        if (!$exists) {
            try { $this->pdo->exec('ALTER TABLE bookings ADD COLUMN wash_at '.($this->isMySql() ? 'VARCHAR(32)' : 'TEXT')); }
            catch (\PDOException $error) {
                // Another worker may have completed the same additive migration.
                if (!in_array((string)$error->getCode(),['42S21','42701'],true) && !str_contains($error->getMessage(),'duplicate column')) throw $error;
            }
        }
    }

    public function ensureVoucherExpiry(): void
    {
        $exists = $this->isMySql()
            ? $this->one("SELECT column_name FROM information_schema.columns WHERE table_schema=DATABASE() AND table_name='gift_vouchers' AND column_name='expires_on'")
            : ($this->isPostgres() ? $this->one("SELECT column_name FROM information_schema.columns WHERE table_schema='public' AND table_name='gift_vouchers' AND column_name='expires_on'")
            : in_array('expires_on',array_column($this->rows('PRAGMA table_info(gift_vouchers)'),'name'),true));
        if (!$exists) {
            try { $this->pdo->exec('ALTER TABLE gift_vouchers ADD COLUMN expires_on '.($this->isMySql() ? 'VARCHAR(10)' : 'TEXT')); }
            catch (\PDOException $error) {
                if (!in_array((string)$error->getCode(),['42S21','42701'],true) && !str_contains($error->getMessage(),'duplicate column')) throw $error;
            }
        }
    }

    public function ensureBranchCatalog(): void
    {
        $columns = $this->isMySql()
            ? array_column($this->rows("SELECT column_name FROM information_schema.columns WHERE table_schema=DATABASE() AND table_name='branches'"),'column_name')
            : ($this->isPostgres() ? array_column($this->rows("SELECT column_name FROM information_schema.columns WHERE table_schema='public' AND table_name='branches'"),'column_name')
            : array_column($this->rows('PRAGMA table_info(branches)'),'name'));
        foreach (['logo_data'=>$this->isMySql() ? 'MEDIUMTEXT' : 'TEXT','version'=>'INTEGER NOT NULL DEFAULT 1','deleted_at'=>$this->isMySql() ? 'VARCHAR(32)' : 'TEXT'] as $name=>$type) {
            if (in_array($name,$columns,true)) continue;
            try { $this->pdo->exec('ALTER TABLE branches ADD COLUMN '.$name.' '.$type); }
            catch (\PDOException $error) {
                if (!in_array((string)$error->getCode(),['42S21','42701'],true) && !str_contains($error->getMessage(),'duplicate column')) throw $error;
            }
        }
        $count = $this->isMySql() ? $this->one("SELECT count(*) n FROM information_schema.tables WHERE table_schema=DATABASE() AND table_name IN ('branch_service_prices','branch_product_prices','branch_logo_chunks')")['n']
            : ($this->isPostgres() ? $this->one("SELECT count(*) n FROM information_schema.tables WHERE table_schema='public' AND table_name IN ('branch_service_prices','branch_product_prices','branch_logo_chunks')")['n']
            : $this->one("SELECT count(*) n FROM sqlite_master WHERE type='table' AND name IN ('branch_service_prices','branch_product_prices','branch_logo_chunks')")['n']);
        if ($count !== 3) $this->pdo->exec(file_get_contents(dirname(__DIR__).'/migrations/branch-catalog.'.$this->connection['driver'].'.sql'));
    }

    public function initializeMySql(): void
    {
        if ($this->one("SELECT table_name FROM information_schema.tables WHERE table_schema=DATABASE() AND table_name='application_migrations'")
            && $this->one("SELECT name FROM application_migrations WHERE name='mysql-schema-v1'")) return;
        if ($this->writing) throw new \LogicException('Skema MySQL harus diinisialisasi sebelum transaksi data.');
        $this->pdo->exec(file_get_contents(dirname(__DIR__).'/schema.mysql.sql'));
        $this->run('INSERT INTO application_migrations(name,applied_at) VALUES(?,?)', ['mysql-schema-v1', self::stamp()]);
    }

    public function ensureBranchDeletion(): void
    {
        $definition=$this->isMySql()
            ? ($this->one("SELECT action_statement AS definition FROM information_schema.triggers WHERE trigger_schema=DATABASE() AND trigger_name='customer_notes_no_delete'")['definition'] ?? '')
            : ($this->isPostgres()
                ? ($this->one("SELECT pg_get_functiondef(p.oid) AS definition FROM pg_proc p JOIN pg_namespace n ON n.oid=p.pronamespace WHERE n.nspname='public' AND p.proname='reject_customer_note_change'")['definition'] ?? '')
                : ($this->one("SELECT sql AS definition FROM sqlite_master WHERE type='trigger' AND name='customer_notes_no_delete'")['definition'] ?? ''));
        if (str_contains($definition,'purging:%')) return;
        $sql=file_get_contents(dirname(__DIR__).'/migrations/branch-delete-notes.'.$this->connection['driver'].'.sql');
        if ($this->isMySql()) {
            // MySQL trigger DDL must complete before any application write transaction.
            try { $this->pdo->exec($sql); }
            catch (\PDOException $error) { if (($error->errorInfo[1] ?? 0)!==1359) throw $error; }
        } else {
            $this->begin();
            try { $this->pdo->exec($sql);$this->finish(true); }
            catch (\Throwable $error) { $this->finish(false);throw $error; }
        }
    }

    public function prepare(string $sql): \PDOStatement
    {
        if ($this->isMySql()) {
            // The application uses one canonical upsert/null-safe comparison syntax.
            $sql = preg_replace('/\bIS NOT DISTINCT FROM\b/i', '<=>', $sql);
            $sql = preg_replace('/\bON CONFLICT\s*\([^)]*\)\s*DO UPDATE SET\s*/i', 'ON DUPLICATE KEY UPDATE ', $sql);
            $sql = preg_replace('/\bexcluded\.([a-z_]+)\b/i', 'VALUES($1)', $sql);
        }
        return $this->pdo->prepare($sql);
    }

    public function initializePostgres(): void
    {
        if ($this->one("SELECT to_regclass('public.application_migrations') AS name")['name'] !== null
            && $this->one("SELECT name FROM application_migrations WHERE name='postgresql-schema-v1'")) return;
        $ownTransaction = !$this->writing;
        if ($ownTransaction) $this->begin();
        try {
            $this->pdo->exec(file_get_contents(dirname(__DIR__).'/schema.postgresql.sql'));
            $this->run('INSERT INTO application_migrations(name,applied_at) VALUES(?,?) ON CONFLICT(name) DO NOTHING', ['postgresql-schema-v1', self::stamp()]);
            if ($ownTransaction) $this->finish(true);
        } catch (\Throwable $error) { if ($ownTransaction) $this->finish(false); throw $error; }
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
        $query = $this->prepare($sql);
        $query->execute($args);
        $rows = $query->fetchAll();
        if ($this->isMySql() && $rows) {
            // MySQL returns integer SUM expressions as DECIMAL strings; retain JSON number semantics.
            for ($i = 0; $i < $query->columnCount(); $i++) {
                $meta = $query->getColumnMeta($i);
                if (!in_array($meta['native_type'] ?? '', ['DECIMAL','NEWDECIMAL'], true)) continue;
                foreach ($rows as &$row) {
                    $value = $row[$meta['name']];
                    if (is_string($value) && preg_match('/^-?\d+$/D', $value) && filter_var($value, FILTER_VALIDATE_INT) !== false) $row[$meta['name']] = (int)$value;
                }
                unset($row);
            }
        }
        return $rows;
    }

    public function one(string $sql, array $args = []): ?array
    {
        return $this->rows($sql, $args)[0] ?? null;
    }

    public function run(string $sql, array $args = []): int
    {
        $returning = $this->isPostgres() && preg_match('/^\s*INSERT\s+INTO\s+([a-z_]+)\b/i', $sql, $match) && in_array(strtolower($match[1]), self::IDENTITY_TABLES, true);
        if ($returning) $sql = rtrim($sql, "; \t\r\n").' RETURNING id';
        $query = $this->prepare($sql);
        $query->execute($args);
        return $returning ? (int) $query->fetchColumn() : ($this->isPostgres() ? 0 : (int) $this->pdo->lastInsertId());
    }

    public function begin(): void
    {
        if ($this->writing) throw new \LogicException('Transaksi database sudah aktif.');
        $this->pdo->exec($this->connection['driver'] === 'sqlite' ? 'BEGIN IMMEDIATE' : 'BEGIN');
        $this->writing = true;
        if ($this->isMySql()) {
            // InnoDB releases this application-wide write lock at COMMIT/ROLLBACK.
            try { if (!$this->one('SELECT id FROM access_revision WHERE id=1 FOR UPDATE')) throw new \RuntimeException('Pengunci transaksi database tidak tersedia.'); }
            catch (\Throwable $error) { $this->finish(false); throw $error; }
        }
        if ($this->isPostgres()) {
            // Preserve the serialized validation/write semantics used by SQLite.
            // This transaction lock also protects capacity checks and optimistic revisions.
            try { $this->pdo->exec('SELECT pg_advisory_xact_lock(1347572559, 1)'); }
            catch (\Throwable $error) { $this->finish(false); throw $error; }
        }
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
