<?php
namespace App;

use PDO;

/** Lossless transfer of the application's known schema; never overwrites existing data. */
final class PostgresTransfer
{
    public const TABLES = ['role_permissions','access_revision','application_migrations','products','branches','branch_logo_chunks','users','services','branch_service_prices','branch_product_prices','skills','therapist_services','therapist_queue','therapist_queue_order','rooms','attendance','exceptions','cash','customers','gift_vouchers','bookings','payments','discounts','movements','audit','login_attempts','ai_knowledge','studio_drafts','integration_credentials','hrd_rates','hrd_violations','hrd_therapist_commissions','customer_note_changes','inventory_items','inventory_movements','whatsapp_accounts','whatsapp_auth','whatsapp_contacts','whatsapp_messages','whatsapp_message_parts'];

    public const OPTIONAL_TABLES = ['inventory_items','inventory_movements','branch_service_prices','branch_product_prices','branch_logo_chunks','whatsapp_accounts','whatsapp_auth','whatsapp_contacts','whatsapp_messages','whatsapp_message_parts'];

    public static function sqlite(string $path): PDO
    {
        if (!is_file($path)) throw new \RuntimeException('Database sumber SQLite tidak ditemukan.');
        return new PDO('sqlite:'.$path, null, null, [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION, PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC, PDO::SQLITE_ATTR_OPEN_FLAGS => PDO::SQLITE_OPEN_READONLY]);
    }

    public static function assertEmpty(Database $target): void
    {
        if (!$target->isPostgres()) throw new \RuntimeException('Tujuan migrasi harus PostgreSQL.');
        $tables = $target->rows("SELECT tablename AS name FROM pg_tables WHERE schemaname='public'");
        $initialized = (bool)$target->one("SELECT to_regclass('public.application_migrations') AS name")['name'];
        $initialized = $initialized && (bool)$target->one("SELECT name FROM application_migrations WHERE name='postgresql-schema-v1'");
        foreach ($tables as $table) {
            $name = $table['name'];
            if (!in_array($name, self::TABLES, true)) throw new \RuntimeException('Database tujuan berisi tabel lain; gunakan database khusus yang kosong.');
            $where = $initialized && $name === 'application_migrations' ? " WHERE name<>'postgresql-schema-v1'" : '';
            if ($initialized && $name === 'access_revision') {
                if ($target->one('SELECT count(*) AS n FROM access_revision WHERE id<>1 OR revision<>1')['n'] !== 0) throw new \RuntimeException('Database tujuan sudah dipakai.');
                continue;
            }
            if ($target->one('SELECT count(*) AS n FROM "'.$name.'"'.$where)['n'] !== 0) throw new \RuntimeException('Database tujuan sudah berisi data. Migrasi dibatalkan tanpa menimpa data.');
        }
    }

    public static function snapshot(string $source, string $destination): void
    {
        if (file_exists($destination)) throw new \RuntimeException('File snapshot sudah ada.');
        $db = self::sqlite($source);
        $db->exec('PRAGMA busy_timeout=15000');
        $db->exec('VACUUM INTO '.$db->quote($destination));
        $snapshot = self::sqlite($destination);
        if ($snapshot->query('PRAGMA integrity_check')->fetchColumn() !== 'ok' || $snapshot->query('PRAGMA foreign_key_check')->fetchAll()) {
            throw new \RuntimeException('Snapshot sumber gagal pemeriksaan integritas atau relasi.');
        }
    }

    public static function copy(Database $target, string $snapshot): array
    {
        $source = self::sqlite($snapshot);
        if ($source->query('PRAGMA integrity_check')->fetchColumn() !== 'ok' || $source->query('PRAGMA foreign_key_check')->fetchAll()) throw new \RuntimeException('Sumber tidak lolos pemeriksaan integritas dan relasi.');
        $tables = $source->query("SELECT name FROM sqlite_master WHERE type='table' AND name NOT LIKE 'sqlite_%'")->fetchAll(PDO::FETCH_COLUMN);
        if (array_diff($tables, self::TABLES) || array_diff(self::TABLES, $tables, self::OPTIONAL_TABLES)) throw new \RuntimeException('Skema sumber tidak sesuai versi aplikasi terbaru.');
        $target->begin();
        try {
            self::assertEmpty($target);
            $target->initializePostgres();
            $target->ensureInventory();
            $target->ensureServiceTimes();
            $target->ensureVoucherExpiry();
            $target->ensureBranchCatalog();
            $target->ensureWhatsApp();
            $target->ensureAddOns();
            $target->pdo->exec('DELETE FROM access_revision');
            foreach (self::TABLES as $table) {
                if (!in_array($table,$tables,true)) continue;
                $columns = $source->query('PRAGMA table_info("'.$table.'")')->fetchAll();
                $names = array_column($columns, 'name');
                $targetNames = array_column($target->rows("SELECT column_name FROM information_schema.columns WHERE table_schema='public' AND table_name=?", [$table]), 'column_name');
                $optional = match ($table) { 'bookings'=>['wash_at','base_price','addons','addons_version'], 'gift_vouchers'=>['expires_on'], 'branches'=>['logo_data','version','deleted_at'], 'whatsapp_messages'=>['direction','deleted_at'], 'whatsapp_accounts'=>['messages_cleared_at'], default=>[] };
                if (array_diff($names, $targetNames) || array_diff($targetNames, $names, $optional)) throw new \RuntimeException('Kolom sumber/tujuan berbeda pada tabel '.$table.'.');
                $list = implode(',', array_map(fn($name) => '"'.$name.'"', $names));
                $insert = $target->pdo->prepare('INSERT INTO "'.$table.'"('.$list.') VALUES('.implode(',', array_fill(0, count($names), '?')).')');
                $rows = $source->query('SELECT '.$list.' FROM "'.$table.'"');
                while ($row = $rows->fetch()) {
                    foreach ($columns as $index => $column) {
                        $value = $row[$column['name']];
                        $type = $value === null ? PDO::PARAM_NULL : (strtoupper($column['type']) === 'BLOB' ? PDO::PARAM_LOB : (is_int($value) ? PDO::PARAM_INT : PDO::PARAM_STR));
                        $insert->bindValue($index + 1, $value, $type);
                    }
                    $insert->execute();
                }
            }
            foreach (Database::IDENTITY_TABLES as $table) $target->pdo->exec(self::sequenceSql($table));
            $report = self::compare($source, $target->pdo);
            $target->finish(true);
            return $report;
        } catch (\Throwable $error) { $target->finish(false); throw $error; }
    }

    private static function sequenceSql(string $table): string
    {
        return "SELECT setval(pg_get_serial_sequence('$table','id'), coalesce((SELECT max(id) FROM \"$table\"),1), EXISTS(SELECT 1 FROM \"$table\"));";
    }

    public static function compare(PDO $source, PDO $target): array
    {
        $report = [];
        foreach (self::TABLES as $table) {
            $columns = $source->query('PRAGMA table_info("'.$table.'")')->fetchAll(PDO::FETCH_ASSOC);
            if (!$columns) {
                if (!in_array($table,self::OPTIONAL_TABLES,true) || (int)$target->query('SELECT count(*) FROM "'.$table.'"')->fetchColumn() !== 0) throw new \RuntimeException('Sumber tidak memiliki data tambahan yang sesuai.');
                $report[$table] = ['rows'=>0,'sha256'=>hash('sha256','')];
                continue;
            }
            if ($table === 'bookings' && !in_array('wash_at',array_column($columns,'name'),true)
                && (int)$target->query('SELECT count(*) FROM bookings WHERE wash_at IS NOT NULL')->fetchColumn() !== 0) throw new \RuntimeException('Sumber lama tidak memiliki data Cuci yang ada di tujuan.');
            if ($table === 'bookings' && ((!in_array('addons',array_column($columns,'name'),true) && (int)$target->query("SELECT count(*) FROM bookings WHERE addons<>'[]'")->fetchColumn()!==0)
                || (!in_array('base_price',array_column($columns,'name'),true) && (int)$target->query('SELECT count(*) FROM bookings WHERE base_price IS NOT NULL')->fetchColumn()!==0)
                || (!in_array('addons_version',array_column($columns,'name'),true) && (int)$target->query('SELECT count(*) FROM bookings WHERE addons_version<>1')->fetchColumn()!==0))) throw new \RuntimeException('Sumber lama tidak memiliki rincian Add On yang ada di tujuan.');
            if ($table === 'gift_vouchers' && !in_array('expires_on',array_column($columns,'name'),true)
                && (int)$target->query('SELECT count(*) FROM gift_vouchers WHERE expires_on IS NOT NULL')->fetchColumn() !== 0) throw new \RuntimeException('Sumber lama tidak memiliki masa berlaku voucher yang ada di tujuan.');
            if ($table === 'whatsapp_messages' && !in_array('direction',array_column($columns,'name'),true)
                && (int)$target->query("SELECT count(*) FROM whatsapp_messages WHERE direction<>'incoming'")->fetchColumn() !== 0) throw new \RuntimeException('Sumber lama tidak memiliki pesan keluar yang ada di tujuan.');
            if ($table === 'whatsapp_accounts' && !in_array('messages_cleared_at',array_column($columns,'name'),true)
                && (int)$target->query('SELECT count(*) FROM whatsapp_accounts WHERE messages_cleared_at IS NOT NULL')->fetchColumn() !== 0) throw new \RuntimeException('Sumber lama tidak memiliki batas arsip WhatsApp yang ada di tujuan.');
            if ($table === 'whatsapp_messages' && !in_array('deleted_at',array_column($columns,'name'),true)
                && (int)$target->query('SELECT count(*) FROM whatsapp_messages WHERE deleted_at IS NOT NULL')->fetchColumn() !== 0) throw new \RuntimeException('Sumber lama tidak memiliki penanda pesan WhatsApp yang sudah dihapus di tujuan.');
            if ($table === 'branches') {
                if (!in_array('deleted_at',array_column($columns,'name'),true) && (int)$target->query('SELECT count(*) FROM branches WHERE deleted_at IS NOT NULL')->fetchColumn() !== 0) throw new \RuntimeException('Status hapus cabang tujuan tidak ada di sumber lama.');
                if (!in_array('logo_data',array_column($columns,'name'),true) && (int)$target->query('SELECT count(*) FROM branches WHERE logo_data IS NOT NULL')->fetchColumn() !== 0) throw new \RuntimeException('Logo cabang tujuan tidak ada di sumber lama.');
                if (!in_array('version',array_column($columns,'name'),true) && (int)$target->query('SELECT count(*) FROM branches WHERE version<>1')->fetchColumn() !== 0) throw new \RuntimeException('Versi cabang tujuan tidak sesuai sumber lama.');
            }
            $keys = array_filter($columns, fn($column) => $column['pk'] > 0);
            usort($keys, fn($a, $b) => $a['pk'] <=> $b['pk']);
            $names = implode(',', array_map(fn($c) => '"'.$c['name'].'"', $columns));
            $order = implode(',', array_map(fn($c) => '"'.$c['name'].'"', $keys ?: $columns));
            $where = $table === 'application_migrations' ? " WHERE name<>'postgresql-schema-v1'" : '';
            $sql = 'SELECT '.$names.' FROM "'.$table.'"'.$where.' ORDER BY '.$order;
            $fingerprints = [];
            foreach ([$source, $target] as $pdo) {
                $hash = hash_init('sha256');
                $count = 0;
                $query = $pdo->query($sql);
                while ($row = $query->fetch(PDO::FETCH_ASSOC)) {
                    $values = [];
                    foreach ($columns as $column) {
                        $value = $row[$column['name']];
                        if (is_resource($value)) $value = stream_get_contents($value);
                        $values[] = $value === null ? null : (strtoupper($column['type']) === 'BLOB' ? base64_encode($value) : (strtoupper($column['type']) === 'REAL' ? (string)(float)$value : (string)$value));
                    }
                    hash_update($hash, json_encode($values, JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE)."\n");
                    $count++;
                }
                $fingerprints[] = ['rows' => $count, 'sha256' => hash_final($hash)];
            }
            if ($fingerprints[0] !== $fingerprints[1]) throw new \RuntimeException('Verifikasi isi tabel '.$table.' gagal. Seluruh impor dibatalkan.');
            $report[$table] = $fingerprints[0];
        }
        return $report;
    }

    /** Portable SQL backup, including bytea credentials, identities and immutable log triggers. */
    public static function backup(Database $db, string $path): void
    {
        if (!$db->isPostgres() || $db->writing) throw new \LogicException('Backup memerlukan koneksi PostgreSQL di luar transaksi tulis.');
        $file = fopen($path, 'xb');
        if (!$file) throw new \RuntimeException('File backup tidak dapat dibuat.');
        $db->pdo->exec('BEGIN ISOLATION LEVEL REPEATABLE READ READ ONLY');
        try {
            $schema = file_get_contents(dirname(__DIR__).'/schema.postgresql.sql');
            $schema = str_replace('INSERT INTO access_revision(id) VALUES(1) ON CONFLICT(id) DO NOTHING;', '', $schema);
            fwrite($file, "-- Kamalaya PostgreSQL backup. Restore into an EMPTY database.\nBEGIN;\nSET standard_conforming_strings=on;\n".$schema."\n");
            foreach (self::TABLES as $table) {
                $query = $db->pdo->query('SELECT * FROM "'.$table.'"');
                while ($row = $query->fetch(PDO::FETCH_ASSOC)) {
                    $names = implode(',', array_map(fn($name) => '"'.$name.'"', array_keys($row)));
                    $values = [];
                    foreach ($row as $column => $value) {
                        if (is_resource($value)) $value = stream_get_contents($value);
                        $binary = ($table === 'integration_credentials' && $column === 'encrypted') || ($table === 'branch_logo_chunks' && $column === 'chunk_data') || ($table === 'whatsapp_auth' && $column === 'value_data') || ($table === 'whatsapp_message_parts' && $column === 'chunk_data');
                        $values[] = $value === null ? 'NULL' : ($binary ? "decode('".bin2hex($value)."','hex')" : $db->pdo->quote((string)$value));
                    }
                    fwrite($file, 'INSERT INTO "'.$table.'"('.$names.') VALUES('.implode(',', $values).");\n");
                }
            }
            foreach (Database::IDENTITY_TABLES as $table) fwrite($file, self::sequenceSql($table)."\n");
            fwrite($file, "COMMIT;\n");
            $db->pdo->exec('COMMIT');
        } catch (\Throwable $error) { $db->pdo->exec('ROLLBACK'); throw $error; }
        finally { fclose($file); }
    }
}
