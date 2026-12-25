<?php
namespace App;

use Symfony\Component\HttpKernel\Exception\HttpException;

/** Google CSV is data only. Both preview and import resolve duplicates within the selected branch. */
final class GoogleContactsImport
{
    public const MAX_BYTES = 2097152;
    public const MAX_ROWS = 5000;

    public function __construct(private Database $db, private Operations $operations) {}

    public function run(array $p): array
    {
        $this->operations->allow('customers');
        $branch = $this->operations->branch($p['branch_id'] ?? null);
        $action = $p['action'] ?? '';
        Database::check(in_array($action, ['preview','import'], true), 'Aksi impor tidak valid.');
        $filename = Database::text($p['filename'] ?? null, 180);
        Database::check(!preg_match('#[\\\\/\x00-\x1f]#', $filename) && preg_match('/\.csv$/iD', $filename), 'Pilih file Google CSV dengan ekstensi .csv.');
        $encoded = $p['content'] ?? null;
        Database::check(is_string($encoded) && strlen($encoded) <= 4 * (int)ceil(self::MAX_BYTES / 3), 'Ukuran file maksimal 2 MB.');
        $bytes = base64_decode($encoded, true);
        Database::check($bytes !== false && strlen($bytes) > 0 && strlen($bytes) <= self::MAX_BYTES, 'File CSV kosong, tidak valid, atau melebihi 2 MB.');
        $hash = hash('sha256', $branch."\0".$bytes);
        if ($action === 'import') {
            Database::check($this->db->writing, 'Impor memerlukan transaksi database.', 500);
            Database::check(($p['confirmed'] ?? false) === true && ($p['preview_hash'] ?? null) === $hash, 'Lakukan pratinjau dan konfirmasikan file pada cabang yang dipilih sebelum impor.', 409);
        }
        $items = self::parse($bytes);
        $existing = [];
        foreach ($this->db->rows("SELECT id,name_key,phone_key FROM customers WHERE branch_id=? AND phone_key!='' ORDER BY id", [$branch]) as $customer) {
            $existing[$customer['name_key']."\0".$customer['phone_key']] = $customer['id'];
        }
        $seen = [];
        $summary = ['total'=>count($items), 'ready'=>0, 'imported'=>0, 'duplicates'=>0, 'invalid'=>0];
        foreach ($items as &$item) {
            if ($item['status'] === 'invalid') { $summary['invalid']++; continue; }
            $key = CustomerService::nameKey($item['name'])."\0".CustomerService::phoneKey($item['phone']);
            if (isset($existing[$key]) || isset($seen[$key])) {
                $item['status'] = 'duplicate';
                $item['reason'] = isset($existing[$key]) ? 'Nama dan nomor sudah tersimpan di cabang ini.' : 'Nama dan nomor berulang dalam file.';
                $summary['duplicates']++;
                continue;
            }
            $seen[$key] = true;
            if ($action === 'preview') { $summary['ready']++; continue; }
            $id = CustomerService::resolve($this->db, $branch, $item['name'], $item['phone']);
            if ($item['notes'] !== '') {
                $actor = $this->operations->user;
                $this->db->run("INSERT INTO customer_note_changes(customer_id,booking_id,revision,before_text,after_text,user_id,actor_name,created_at) VALUES(?,NULL,1,'',?,?,?,?)", [$id,$item['notes'],$actor['id'],$actor['name'],Database::stamp()]);
            }
            $item['status'] = 'imported'; $item['customer_id'] = $id;
            $summary['imported']++;
        }
        unset($item);
        if ($action === 'import') {
            $this->operations->audit('Customer diimpor dari Google CSV', ['filename'=>$filename,'file_hash'=>$hash,'summary'=>$summary], $branch);
        }
        return ['filename'=>$filename,'branch_id'=>$branch,'preview_hash'=>$hash,'summary'=>$summary,'items'=>$items];
    }

    private static function header(string $value): string
    {
        return mb_strtolower(trim(preg_replace('/\s+/u', ' ', str_replace(['–','—'], '-', $value))));
    }

    public static function parse(string $bytes): array
    {
        Database::check(strlen($bytes) <= self::MAX_BYTES && mb_check_encoding($bytes, 'UTF-8') && !str_contains($bytes, "\0"), 'Gunakan Google CSV dengan encoding UTF-8, maksimal 2 MB.');
        if (str_starts_with($bytes, "\xEF\xBB\xBF")) $bytes = substr($bytes, 3);
        $stream = fopen('php://temp', 'w+');
        try {
            fwrite($stream, $bytes); rewind($stream);
            $headers = fgetcsv($stream, null, ',', '"', '');
            Database::check(is_array($headers) && count($headers) <= 200, 'Header Google CSV tidak ditemukan atau terlalu banyak kolom.');
            $headers = array_map(fn($header) => self::header((string)$header), $headers);
            $named = array_filter($headers, fn($header) => $header !== '');
            Database::check(count($named) === count(array_unique($named)), 'Header CSV duplikat. Ekspor ulang menggunakan format Google CSV.');
            $phones = [];
            foreach ($headers as $index => $header) if (preg_match('/^phone (\d+) - value$/D', $header, $match)) $phones[(int)$match[1]] = $index;
            ksort($phones);
            $nameHeaders = ['name','first name','given name','middle name','additional name','last name','family name'];
            Database::check(count(array_intersect($headers, $nameHeaders)) > 0 && $phones, 'Format tidak dikenali. Gunakan Google CSV dengan kolom nama dan Phone 1 - Value.');
            $items = []; $record = 1; $scanned = 0;
            while (!feof($stream)) {
                $start = ftell($stream);
                $row = fgetcsv($stream, null, ',', '"', '');
                if ($row === false) break;
                $record++; $scanned++;
                Database::check($scanned <= 20000, 'Terlalu banyak baris CSV kosong atau data. Pecah file menjadi beberapa bagian.');
                $raw = substr($bytes, $start, ftell($stream) - $start);
                Database::check(substr_count($raw, '"') % 2 === 0, 'Tanda kutip CSV tidak lengkap pada baris '.$record.'. Ekspor ulang file Google CSV.');
                if (!array_filter($row, fn($value) => trim((string)$value) !== '')) continue;
                Database::check(count($items) < self::MAX_ROWS, 'Maksimal 5.000 kontak per file. Pecah file menjadi beberapa bagian.');
                if (count($row) !== count($headers)) {
                    $items[] = ['row'=>$record,'name'=>'','phone'=>'','notes'=>'','status'=>'invalid','reason'=>'Jumlah kolom berbeda dari header.','warnings'=>[]];
                    continue;
                }
                $data = array_combine($headers, $row);
                $pick = static function(array $keys) use ($data): string {
                    foreach ($keys as $key) if (trim((string)($data[$key] ?? '')) !== '') return trim($data[$key]);
                    return '';
                };
                $name = $pick(['name']);
                if ($name === '') $name = trim(implode(' ', array_filter([
                    $pick(['name prefix']), $pick(['first name','given name']), $pick(['middle name','additional name']), $pick(['last name','family name']), $pick(['name suffix']),
                ], fn($value) => $value !== '')));
                $name = trim(preg_replace('/\s+/u', ' ', $name));
                $item = ['row'=>$record,'name'=>mb_substr($name,0,160),'phone'=>'','notes'=>'','status'=>'ready','reason'=>'','warnings'=>[]];
                if ($name === '' || mb_strlen($name) > 160) {
                    $item['status']='invalid'; $item['reason']='Nama wajib diisi dan maksimal 160 karakter.'; $items[]=$item; continue;
                }
                $validPhones = []; $invalidPhone = false;
                foreach ($phones as $column) {
                    foreach (preg_split('/\s*:::\s*/u', (string)$row[$column]) as $phone) {
                        $phone = trim($phone); if ($phone === '') continue;
                        $phone = preg_replace("/^'/", '', $phone);
                        if (str_starts_with($phone, '00')) $phone = '+'.substr($phone,2);
                        try {
                            $phone = CustomerService::phone($phone);
                            if ($phone !== '') $validPhones[CustomerService::phoneKey($phone)] = $phone;
                        } catch (HttpException $error) { $invalidPhone = true; }
                    }
                }
                if (!$validPhones) {
                    $item['status']='invalid'; $item['reason']='Nomor telepon wajib valid: Indonesia 08 / +628, atau +kode negara untuk nomor luar Indonesia.'; $items[]=$item; continue;
                }
                $validPhones = array_values($validPhones); $item['phone'] = array_shift($validPhones);
                if ($invalidPhone) $item['warnings'][]='Nomor yang tidak valid diabaikan; nomor valid pertama digunakan.';
                $notes = trim((string)($data['notes'] ?? ''));
                if ($validPhones) {
                    $item['warnings'][]='Nomor tambahan disimpan dalam catatan customer.';
                    $notes = ($notes !== '' ? $notes."\n\n" : '').'Nomor telepon lain (Google Contacts): '.implode(', ', $validPhones);
                }
                if (mb_strlen($notes) > 4000) {
                    $item['status']='invalid'; $item['reason']='Catatan dan nomor tambahan melebihi 4.000 karakter. Ringkas catatan pada CSV.';
                } else $item['notes'] = $notes;
                $items[] = $item;
            }
            Database::check($items !== [], 'File CSV tidak berisi kontak.');
            return $items;
        } finally { fclose($stream); }
    }
}
