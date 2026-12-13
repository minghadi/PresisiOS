<?php
namespace App;

/** Import only treatment/duration/price cells; document prose is never executed. */
final class PriceListImport
{
    private const EQUIVALENTS = [
        'refleksi'=>'Foot Reflexology',
        'pijat tradisional'=>'Balinese Traditional Massage',
        'pijat aromaterapi'=>'Aromatherapy Massage',
        'pijat shiatsu'=>'Shiatsu Massage',
    ];

    public static function parse(string $markdown, ?int $ratusDuration = null): array
    {
        $headers = []; $items = [];
        foreach (preg_split('/\R/u',$markdown) as $line) {
            $line = trim($line);
            if (!str_starts_with($line,'|')) { $headers = []; continue; }
            $cells = array_map('trim',explode('|',trim($line,'|')));
            if (($cells[0] ?? '') === 'Treatment') { $headers = $cells; continue; }
            if (!$headers || preg_match('/^:?-+:?$/D',$cells[0] ?? '')) continue;
            if (count($cells) !== count($headers)) throw new \RuntimeException('Jumlah kolom tabel price list tidak sesuai.');
            $name = Database::text($cells[0],120);
            if (($headers[1] ?? '') === 'Durasi' && ($headers[2] ?? '') === 'Harga') {
                if (preg_match('/^(30|60|90|120) menit$/D',$cells[1],$match)) $duration = (int)$match[1];
                elseif ($name === 'Ratus' && $cells[1] === 'Tidak tercantum' && in_array($ratusDuration,[30,60,90,120],true)) $duration = $ratusDuration;
                else throw new \RuntimeException('Durasi '.$name.' belum ditentukan secara eksplisit.');
                self::add($items,$name,$duration,$cells[2]);
            } else {
                for ($i=1;$i<count($headers);$i++) {
                    if (!preg_match('/^(30|60|90|120) menit$/D',$headers[$i],$match)) throw new \RuntimeException('Header durasi tidak dikenali.');
                    if (in_array($cells[$i],['—','–','-'],true)) continue;
                    self::add($items,$name,(int)$match[1],$cells[$i]);
                }
            }
        }
        if (!$items) throw new \RuntimeException('Tidak ada tabel jasa yang dapat diimpor.');
        return array_values($items);
    }

    private static function add(array &$items, string $name, int $duration, string $price): void
    {
        if (!preg_match('/^Rp\s+([1-9]\d{0,2}(?:\.\d{3})*|[1-9]\d*)$/D',$price,$match)) throw new \RuntimeException('Harga tidak valid untuk '.$name.'.');
        $amount = Database::integer((int)str_replace('.','',$match[1]),1);
        $key = self::key($name,$duration);
        if (isset($items[$key])) throw new \RuntimeException('Jasa dan durasi duplikat: '.$name.'.');
        $items[$key] = ['name'=>$name,'duration'=>$duration,'price'=>$amount];
    }

    private static function key(string $name, int $duration): string
    {
        return mb_strtolower($name).'|'.$duration;
    }

    private static function fingerprint(array $rows): string
    {
        $values = array_map('serialize',$rows); sort($values,SORT_STRING);
        return hash('sha256',serialize($values));
    }

    public static function replace(Database $db, array $items, array $provenance): array
    {
        if ($db->writing) throw new \LogicException('Import memerlukan transaksi tersendiri.');
        $keys = [];
        foreach ($items as $item) {
            $name = Database::text($item['name'] ?? null,120);
            Database::check(in_array($item['duration'] ?? null,[30,60,90,120],true),'Durasi import tidak valid.');
            Database::integer($item['price'] ?? null,1);
            $key = self::key($name,$item['duration']);
            Database::check(!isset($keys[$key]),'Jasa import duplikat.');
            $keys[$key] = $item;
        }
        Database::check((bool)$keys,'Price list kosong.');
        $db->begin();
        try {
            // Verify all operational tables except the three intentionally changed tables.
            $protected = array_diff(PostgresTransfer::TABLES,['services','therapist_services','audit']);
            $before = [];
            foreach ($protected as $table) {
                $rows = $db->rows('SELECT * FROM "'.$table.'"');
                if ($table === 'users') foreach ($rows as &$row) unset($row['skills_version']);
                unset($row);
                $before[$table] = self::fingerprint($rows);
            }
            $old = $db->rows('SELECT * FROM services ORDER BY id');
            $assignments = $db->rows("SELECT t.user_id,t.service_id,s.name,s.duration FROM therapist_services t JOIN services s ON s.id=t.service_id JOIN users u ON u.id=t.user_id WHERE u.role='terapis'");
            $stamp = Database::stamp();
            $db->run('UPDATE services SET active=0,deleted_at=?,version=version+1 WHERE deleted_at IS NULL',[$stamp]);
            $ids = [];
            foreach ($keys as $key=>$item) {
                $found = $db->rows('SELECT id FROM services WHERE lower(name)=lower(?) AND duration=?',[$item['name'],$item['duration']]);
                Database::check(count($found) <= 1,'Arsip memuat nama jasa ambigu. Import dibatalkan.',409);
                if ($found) {
                    $id = $found[0]['id'];
                    $db->run('UPDATE services SET name=?,price=?,active=1,deleted_at=NULL,version=version+1 WHERE id=?',[$item['name'],$item['price'],$id]);
                } else $id = $db->run('INSERT INTO services(name,duration,price,active) VALUES(?,?,?,1)',[$item['name'],$item['duration'],$item['price']]);
                $ids[$key] = $id;
            }
            $copied = 0; $users = [];
            foreach ($assignments as $assignment) {
                $name = self::EQUIVALENTS[mb_strtolower($assignment['name'])] ?? $assignment['name'];
                $id = $ids[self::key($name,$assignment['duration'])] ?? null;
                if (!$id || $db->one('SELECT user_id FROM therapist_services WHERE user_id=? AND service_id=?',[$assignment['user_id'],$id])) continue;
                $db->run('INSERT INTO therapist_services(user_id,service_id) VALUES(?,?)',[$assignment['user_id'],$id]);
                $users[$assignment['user_id']] = true; $copied++;
            }
            foreach (array_keys($users) as $user) $db->run('UPDATE users SET skills_version=skills_version+1 WHERE id=?',[$user]);
            $active = $db->rows('SELECT id,name,duration,price,active FROM services WHERE deleted_at IS NULL ORDER BY id');
            Database::check(count($active) === count($keys),'Jumlah katalog baru tidak sesuai.',500);
            foreach ($active as $item) {
                $expected = $keys[self::key($item['name'],$item['duration'])] ?? null;
                Database::check($expected && $item['price'] === $expected['price'] && $item['active'] === 1,'Nama/durasi/harga katalog tidak sesuai sumber.',500);
            }
            foreach ($protected as $table) {
                $rows = $db->rows('SELECT * FROM "'.$table.'"');
                if ($table === 'users') foreach ($rows as &$row) unset($row['skills_version']);
                unset($row);
                Database::check(self::fingerprint($rows) === $before[$table],'Data operasional berubah pada '.$table.'. Import dibatalkan.',500);
            }
            $withoutAssignment = $db->rows('SELECT s.name,s.duration FROM services s WHERE s.deleted_at IS NULL AND NOT EXISTS(SELECT 1 FROM therapist_services t JOIN users u ON u.id=t.user_id WHERE t.service_id=s.id AND u.role=\'terapis\' AND u.active=1) ORDER BY s.name,s.duration');
            $result = ['active_variants'=>count($active),'treatment_names'=>count(array_unique(array_column($active,'name'))),
                'previous_variants_removed'=>count(array_filter($old,fn($row)=>$row['deleted_at'] === null)),
                'equivalent_assignments_copied'=>$copied,'protected_tables_verified'=>count($protected),'unassigned_variants'=>count($withoutAssignment)];
            $details = ['source'=>$provenance,'result'=>$result,'previous_services'=>$old,'services'=>$active,'operator'=>'Import lokal atas instruksi pengguna'];
            $db->run('INSERT INTO audit(branch_id,user_id,action,details,created_at) VALUES(NULL,NULL,?,?,?)',['Katalog: ganti price list',json_encode($details,JSON_THROW_ON_ERROR|JSON_UNESCAPED_UNICODE),$stamp]);
            $db->finish(true);
            return $result+['unassigned_services'=>$withoutAssignment];
        } catch (\Throwable $error) { $db->finish(false); throw $error; }
    }
}
