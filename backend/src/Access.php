<?php
namespace App;

class Access
{
    public const ROLES = ['owner' => 'Owner', 'manager' => 'Manager', 'kasir' => 'Kasir', 'terapis' => 'Terapis', 'ob' => 'OB'];
    // Defaults preserve existing responsibilities. A saved override is evaluated on every request.
    public const FEATURES = [
        'dashboard' => ['Ringkasan', ['kasir' => 1]],
        'operations' => ['Operasional', ['kasir' => 1]],
        'queue_order' => ['Urutan giliran terapis', ['kasir' => 2]],
        'reservations' => ['Reservasi & alokasi terapis', ['kasir' => 2]],
        'customers' => ['Customer & catatan kunjungan', ['manager' => 2, 'kasir' => 2]],
        'whatsapp' => ['WhatsApp · pesan masuk & keluar', ['manager'=>1,'kasir'=>1]],
        'whatsapp_connect' => ['WhatsApp · koneksi dan QR', ['manager'=>2]],
        'pos' => ['POS kasir & pembayaran reservasi', ['kasir' => 2]],
        'vouchers' => ['Penjualan Gift Voucher', ['kasir' => 2]],
        'team' => ['Jadwal & tim', ['kasir' => 1]],
        'therapist_services' => ['Assignment jasa terapis', ['manager' => 2, 'kasir' => 2]],
        'attendance' => ['Catat kehadiran terapis', ['kasir' => 2]],
        'cash' => ['Kas & pembayaran', ['kasir' => 2]],
        'cash_movements' => ['Penyesuaian kas', []],
        'reports' => ['Laporan & ekspor transaksi', ['kasir' => 1]],
        'hrd' => ['StaffComm · perhitungan komisi & uang harian', ['manager' => 1]],
        'hrd_commissions' => ['StaffComm · pengaturan komisi terapis', ['manager' => 2]],
        'hrd_violations' => ['StaffComm · pelanggaran & denda', ['manager' => 2]],
        'catalog' => ['Produk / Jasa', []],
        'inventory' => ['Inventory · supplies cabang', ['manager'=>2,'kasir'=>2]],
        'reservation_times' => ['Edit jam transaksi reservasi', ['kasir'=>2]],
        'users' => ['Settings · pengguna', []],
        'branches' => ['Settings · cabang', []],
        'audit' => ['Settings · riwayat aktivitas', ['kasir' => 1]],
        'hrd-settings' => ['Settings · uang harian', ['manager' => 2]],
        'access' => ['Settings · alokasi akses role', []],
        'backup' => ['Unduh backup database', []],
        'studio' => ['Content Studio', []],
        'knowledge' => ['Pengetahuan AI', []],
        'integrations' => ['Integrasi API', []],
        'chat' => ['Asisten AI', ['manager' => 2, 'kasir' => 2, 'terapis' => 2, 'ob' => 2]],
    ];

    public function __construct(private Database $db) {}

    public function permissions(string $role): array
    {
        $result = [];
        foreach (self::FEATURES as $key => [$label, $defaults]) $result[$key] = $role === 'owner' ? 2 : ($defaults[$role] ?? 0);
        foreach ($this->db->rows('SELECT feature,level FROM role_permissions WHERE role=?', [$role]) as $row) {
            if (isset(self::FEATURES[$row['feature']]) && $role !== 'owner' && !in_array($row['feature'], ['access','backup'], true)) $result[$row['feature']] = $row['level'];
        }
        return $result;
    }

    public function matrix(): array
    {
        $values = [];
        foreach (self::ROLES as $role => $label) $values[$role] = $this->permissions($role);
        return ['roles' => self::ROLES, 'features' => array_map(fn($key, $v) => ['id' => $key, 'label' => $v[0]], array_keys(self::FEATURES), array_values(self::FEATURES)), 'values' => $values, 'revision' => $this->db->one('SELECT revision FROM access_revision WHERE id=1')['revision']];
    }

    public function save(array $p, Operations $operations): array
    {
        Database::check($operations->user['role'] === 'owner', 'Hanya Owner dapat mengubah alokasi akses.', 403);
        $before = $this->matrix();
        Database::check(($p['revision'] ?? null) === $before['revision'], 'Alokasi akses sudah diubah. Muat ulang tabel sebelum menyimpan.', 409);
        $values = $p['values'] ?? null;
        Database::check(is_array($values) && count($values) === count(self::ROLES), 'Tabel akses tidak lengkap.');
        foreach (self::ROLES as $role => $label) {
            Database::check(isset($values[$role]) && is_array($values[$role]) && count($values[$role]) === count(self::FEATURES), 'Tabel akses tidak lengkap.');
            foreach (self::FEATURES as $feature => $_) {
                $level = Database::integer($values[$role][$feature] ?? null, 0, 2);
                Database::check(($role !== 'owner' || $level === 2) && (!in_array($feature, ['access','backup'], true) || $role === 'owner' || $level === 0), 'Akses administrasi Owner dan backup seluruh database tidak dapat dialihkan atau dinonaktifkan.');
                $this->db->run('INSERT INTO role_permissions(role,feature,level) VALUES(?,?,?) ON CONFLICT(role,feature) DO UPDATE SET level=excluded.level', [$role, $feature, $level]);
            }
        }
        $this->db->run('UPDATE access_revision SET revision=revision+1 WHERE id=1');
        $operations->audit('Alokasi akses role diperbarui', ['sebelum' => $before['values'], 'sesudah' => $values]);
        return $this->matrix();
    }
}
