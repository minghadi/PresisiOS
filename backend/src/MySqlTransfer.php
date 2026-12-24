<?php
namespace App;

use PDO;

/** Verified transfer into a dedicated empty MySQL database; the SQLite source is read-only. */
final class MySqlTransfer
{
    public const TABLES = PostgresTransfer::TABLES;
    public const OPTIONAL_TABLES = PostgresTransfer::OPTIONAL_TABLES;

    public static function columns(PDO $pdo, string $table): array
    {
        $query = $pdo->prepare("SELECT column_name FROM information_schema.columns WHERE table_schema=DATABASE() AND table_name=? AND extra NOT LIKE '%GENERATED%' ORDER BY ordinal_position");
        $query->execute([$table]);
        return $query->fetchAll(PDO::FETCH_COLUMN);
    }

    public static function assertEmpty(Database $target): void
    {
        if (!$target->isMySql()) throw new \RuntimeException('Tujuan migrasi harus MySQL.');
        $tables = array_column($target->rows('SELECT table_name FROM information_schema.tables WHERE table_schema=DATABASE()'), 'table_name');
        foreach ($tables as $table) {
            if (!in_array($table, self::TABLES, true)) throw new \RuntimeException('Database tujuan berisi tabel lain; gunakan database khusus yang kosong.');
            $where = $table === 'application_migrations' ? " WHERE name<>'mysql-schema-v1'" : ($table === 'access_revision' ? ' WHERE id<>1 OR revision<>1' : '');
            if ($target->one('SELECT count(*) AS n FROM "'.$table.'"'.$where)['n'] !== 0) throw new \RuntimeException('Database tujuan sudah berisi data. Migrasi dibatalkan tanpa menimpa data.');
        }
    }

    public static function copy(Database $target, string $snapshot): array
    {
        $source = PostgresTransfer::sqlite($snapshot);
        if ($source->query('PRAGMA integrity_check')->fetchColumn() !== 'ok' || $source->query('PRAGMA foreign_key_check')->fetchAll()) throw new \RuntimeException('Sumber tidak lolos pemeriksaan integritas dan relasi.');
        $tables = $source->query("SELECT name FROM sqlite_master WHERE type='table' AND name NOT LIKE 'sqlite_%'")->fetchAll(PDO::FETCH_COLUMN);
        if (array_diff($tables, self::TABLES) || array_diff(self::TABLES, $tables, self::OPTIONAL_TABLES)) throw new \RuntimeException('Skema sumber tidak sesuai versi aplikasi terbaru.');
        self::assertEmpty($target);
        // MySQL DDL commits implicitly. Initialize before the atomic data transaction.
        $target->initializeMySql();
        $target->ensureInventory();
        $target->ensureServiceTimes();
        $target->ensureVoucherExpiry();
        $target->ensureBranchCatalog();
        $target->ensureWhatsApp();
        $target->ensureAddOns();
        $target->begin();
        try {
            self::assertEmpty($target);
            $target->pdo->exec('DELETE FROM access_revision');
            foreach (self::TABLES as $table) {
                if (!in_array($table,$tables,true)) continue;
                $columns = $source->query('PRAGMA table_info("'.$table.'")')->fetchAll();
                $names = array_column($columns, 'name');
                $targetNames = self::columns($target->pdo, $table);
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
            $report = self::compare($source, $target->pdo);
            $target->finish(true);
            return $report;
        } catch (\Throwable $error) { $target->finish(false); throw $error; }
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
            $where = $table === 'application_migrations' ? " WHERE name NOT IN ('mysql-schema-v1','postgresql-schema-v1')" : '';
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

    /** Consistent InnoDB snapshot; generated columns are recreated by the schema, never inserted. */
    public static function backup(Database $db, string $path): void
    {
        if (!$db->isMySql() || $db->writing) throw new \LogicException('Backup memerlukan koneksi MySQL di luar transaksi tulis.');
        $file = fopen($path, 'xb');
        if (!$file) throw new \RuntimeException('File backup tidak dapat dibuat.');
        try {
            $db->pdo->exec('SET TRANSACTION ISOLATION LEVEL REPEATABLE READ; START TRANSACTION WITH CONSISTENT SNAPSHOT, READ ONLY');
            $schema = str_replace('INSERT INTO access_revision(id) VALUES(1) ON DUPLICATE KEY UPDATE id=id;', '', file_get_contents(dirname(__DIR__).'/schema.mysql.sql'));
            fwrite($file, "-- Kamalaya MySQL backup. Restore into an EMPTY database.\nSET NAMES utf8mb4 COLLATE utf8mb4_bin;\nSET SESSION sql_mode='ANSI_QUOTES,STRICT_ALL_TABLES,NO_ENGINE_SUBSTITUTION';\nSET time_zone='+07:00';\n".$schema."\nSTART TRANSACTION;\n");
            foreach (self::TABLES as $table) {
                $names = implode(',', array_map(fn($name) => '"'.$name.'"', self::columns($db->pdo, $table)));
                $query = $db->pdo->query('SELECT '.$names.' FROM "'.$table.'"');
                while ($row = $query->fetch(PDO::FETCH_ASSOC)) {
                    $values = []; $largeBinary = false;
                    foreach ($row as $column => $value) {
                        if (is_resource($value)) $value = stream_get_contents($value);
                        $binary = ($table === 'integration_credentials' && $column === 'encrypted') || ($table === 'branch_logo_chunks' && $column === 'chunk_data') || ($table === 'whatsapp_auth' && $column === 'value_data') || ($table === 'whatsapp_message_parts' && $column === 'chunk_data');
                        if ($binary && $value !== null && strlen($value) > 262144) {
                            // Hex SQL doubles the size of encrypted auth records. Build the
                            // binary value using small statements for low max_allowed_packet.
                            fwrite($file, "SET @kamalaya_backup_blob=X'';\n");
                            foreach (str_split($value,49152) as $chunk) fwrite($file,"SET @kamalaya_backup_blob=CONCAT(@kamalaya_backup_blob,X'".bin2hex($chunk)."');\n");
                            $values[]='@kamalaya_backup_blob'; $largeBinary=true;
                        } else $values[] = $value === null ? 'NULL' : ($binary ? "X'".bin2hex($value)."'" : $db->pdo->quote((string)$value));
                    }
                    fwrite($file, 'INSERT INTO "'.$table.'"('.$names.') VALUES('.implode(',', $values).");\n");
                    if ($largeBinary) fwrite($file,"SET @kamalaya_backup_blob=NULL;\n");
                }
            }
            fwrite($file, "COMMIT;\n");
            $db->pdo->exec('COMMIT');
        } catch (\Throwable $error) {
            if ($db->pdo->inTransaction()) $db->pdo->rollBack();
            throw $error;
        } finally { fclose($file); }
    }
}
