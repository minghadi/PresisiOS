<?php
namespace App;

use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpKernel\Exception\HttpException;

class CustomerService
{
    public function __construct(private Database $db, private Operations $operations) {}

    public static function nameKey(string $name): string
    {
        return mb_strtolower(trim(preg_replace('/\s+/u', ' ', $name)));
    }

    public static function phoneKey(string $phone): string
    {
        $digits = preg_replace('/\D/', '', $phone);
        if (str_starts_with($digits, '00')) $digits = substr($digits, 2);
        return str_starts_with($digits, '0') ? '62'.substr($digits, 1) : $digits;
    }

    public static function phone(mixed $phone): string
    {
        Database::check(is_string($phone) && mb_strlen($phone) <= 40, 'Nomor telepon maksimal 40 karakter.');
        $phone = trim($phone);
        if ($phone === '') return '';
        $phone = preg_replace('/[\s().-]/u', '', $phone);
        $phone = preg_replace('/^\+?628/', '08', $phone);
        Database::check(preg_match('/^(?:08[0-9]+|\+(?!62)[1-9][0-9]+)$/D', $phone) && strlen(self::phoneKey($phone)) >= 5 && strlen(self::phoneKey($phone)) <= 15, 'Nomor Indonesia harus diawali 08. Nomor luar Indonesia harus diawali + dan kode negara, contoh +6581234567.');
        return $phone;
    }

    public static function resolve(Database $db, int $branch, string $name, string $phone, ?string $created = null): int
    {
        $nameKey = self::nameKey($name);
        $phoneKey = self::phoneKey($phone);
        // Without a phone, matching names alone could merge two different people.
        $existing = $phoneKey !== '' ? $db->one('SELECT id FROM customers WHERE branch_id=? AND name_key=? AND phone_key=? ORDER BY id LIMIT 1', [$branch, $nameKey, $phoneKey]) : null;
        return $existing['id'] ?? $db->run('INSERT INTO customers(branch_id,name,name_key,phone,phone_key,created_at) VALUES(?,?,?,?,?,?)', [$branch, $name, $nameKey, $phone, $phoneKey, $created ?? Database::stamp()]);
    }

    private function customer(int $id): array
    {
        $customer = $this->db->one('SELECT * FROM customers WHERE id=?', [$id]);
        Database::check((bool) $customer, 'Customer tidak ditemukan.', 404);
        $this->operations->branch($customer['branch_id']);
        unset($customer['name_key'], $customer['phone_key']);
        return $customer;
    }

    private function note(int $customer, ?int $booking): array
    {
        return $this->db->one('SELECT revision,after_text AS body,actor_name,created_at FROM customer_note_changes WHERE customer_id=? AND booking_id IS NOT DISTINCT FROM ? ORDER BY revision DESC LIMIT 1', [$customer, $booking]) ?? ['revision' => 0, 'body' => '', 'actor_name' => null, 'created_at' => null];
    }

    public function dispatch(Request $request, string $path, array $p): array
    {
        $this->operations->allow('customers', $request->isMethod('GET') ? 1 : 2);
        if ($path === 'customers/import') {
            Database::check($request->isMethod('POST'), 'Gunakan upload Google CSV.', 405);
            return (new GoogleContactsImport($this->db, $this->operations))->run($p);
        }
        if ($path === 'customers') {
            if ($request->isMethod('GET')) {
                $branch = $this->operations->branch((int) $request->query->get('branch', $this->operations->defaultBranch()));
                $q = trim($request->query->get('q', ''));
                Database::check(mb_strlen($q) <= 160, 'Pencarian maksimal 160 karakter.');
                $name = self::nameKey($q);
                $phone = self::phoneKey($q);
                $rows = $this->db->rows("SELECT c.id,c.name,c.phone,
                    (SELECT count(*) FROM bookings b WHERE b.customer_id=c.id AND b.status='selesai') AS visit_count,
                    (SELECT max(coalesce(b.actual_start,b.planned)) FROM bookings b WHERE b.customer_id=c.id AND b.status='selesai') AS last_visit
                    FROM customers c WHERE c.branch_id=? AND (?='' OR instr(c.name_key,?)>0 OR (?!='' AND instr(c.phone_key,?)>0)) ORDER BY c.name_key,c.id LIMIT 101", [$branch, $q, $name, $phone, $phone]);
                return ['items' => array_slice($rows, 0, 100), 'has_more' => count($rows) > 100];
            }
            $branch = $this->operations->branch($p['branch_id'] ?? null);
            $id = self::resolve($this->db, $branch, Database::text($p['name'] ?? null), self::phone($p['phone'] ?? ''));
            $this->operations->audit('Customer disimpan', ['customer_id' => $id], $branch);
            return ['id' => $id];
        }
        if (!preg_match('#^customers/(\d+)(/notes)?$#', $path, $match)) throw new HttpException(404, 'Halaman tidak ditemukan.');
        $id = (int) $match[1];
        $customer = $this->customer($id);
        if (!isset($match[2])) {
            Database::check($request->isMethod('GET'), 'Metode tidak diizinkan.', 405);
            $visits = $this->db->rows('SELECT b.id,b.customer,b.phone,b.planned,b.customer_arrived_at,b.wash_at,b.actual_start,b.actual_end,b.service_name,b.duration,b.price,b.base_price,b.addons,b.addons_version,b.discount,b.price-b.discount AS total,b.status,u.name AS therapist,p.amount AS paid,p.method,
                coalesce(n.after_text,\'\') AS note_body,coalesce(n.revision,0) AS note_revision,n.actor_name AS note_actor,n.created_at AS note_updated_at
                FROM bookings b LEFT JOIN users u ON u.id=b.therapist_id LEFT JOIN payments p ON p.booking_id=b.id
                LEFT JOIN customer_note_changes n ON n.id=(SELECT id FROM customer_note_changes WHERE customer_id=b.customer_id AND booking_id=b.id ORDER BY revision DESC LIMIT 1)
                WHERE b.customer_id=? AND b.branch_id=? ORDER BY coalesce(b.actual_start,b.planned) DESC,b.id DESC', [$id, $customer['branch_id']]);
            $visits=array_map([AddOnService::class,'present'],$visits);
            $vouchers = array_map([GiftVoucher::class,'present'],$this->db->rows('SELECT id,code,amount,method,created_at,expires_on FROM gift_vouchers WHERE customer_id=? AND branch_id=? ORDER BY id DESC',[$id,$customer['branch_id']]));
            return ['customer' => $customer, 'note' => $this->note($id, null), 'visits' => $visits, 'vouchers' => $vouchers,
                'summary' => ['visits' => count(array_filter($visits, fn($b) => $b['status'] === 'selesai')), 'paid' => array_sum(array_column(array_filter($visits, fn($b) => $b['status'] !== 'dibatalkan'), 'paid')) + array_sum(array_column($vouchers,'amount'))]];
        }
        $booking = $request->isMethod('GET') ? $request->query->get('booking') : ($p['booking_id'] ?? null);
        if ($request->isMethod('GET') && $booking !== null) {
            Database::check(ctype_digit((string) $booking), 'Kunjungan tidak valid.');
            $booking = (int) $booking;
        }
        if ($booking !== null) {
            Database::integer($booking, 1);
            Database::check((bool) $this->db->one('SELECT id FROM bookings WHERE id=? AND customer_id=? AND branch_id=?', [$booking, $id, $customer['branch_id']]), 'Kunjungan tidak ditemukan.', 404);
        }
        if ($request->isMethod('GET')) {
            return ['items' => $this->db->rows('SELECT id,revision,before_text,after_text,user_id,actor_name,created_at FROM customer_note_changes WHERE customer_id=? AND booking_id IS NOT DISTINCT FROM ? ORDER BY revision DESC', [$id, $booking])];
        }
        $body = $p['body'] ?? null;
        Database::check(is_string($body) && mb_strlen($body) <= 4000, 'Catatan maksimal 4.000 karakter.');
        $body = trim($body);
        $revision = Database::integer($p['revision'] ?? null);
        $current = $this->note($id, $booking);
        Database::check($current['revision'] === $revision, 'Catatan sudah diubah oleh staff lain. Muat ulang catatan sebelum menyimpan kembali.', 409);
        if ($body !== $current['body']) {
            $user = $this->operations->user;
            $this->db->run('INSERT INTO customer_note_changes(customer_id,booking_id,revision,before_text,after_text,user_id,actor_name,created_at) VALUES(?,?,?,?,?,?,?,?)', [$id, $booking, $revision + 1, $current['body'], $body, $user['id'], $user['name'], Database::stamp()]);
            $this->operations->audit('Catatan customer diubah', ['customer_id' => $id, 'booking_id' => $booking, 'revision' => $revision + 1], $customer['branch_id']);
        }
        return ['note' => $this->note($id, $booking)];
    }
}
