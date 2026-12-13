<?php
namespace App;

use Symfony\Component\HttpFoundation\Request;

class CatalogService
{
    public function __construct(private Database $db, private Operations $operations) {}

    public function dispatch(Request $request, array $p): array
    {
        $this->operations->allow('catalog', $request->isMethod('GET') ? 1 : 2);
        if ($request->isMethod('GET')) {
            return ['items' => $this->db->rows("SELECT id,'service' AS kind,name,duration,price,active,version FROM services WHERE deleted_at IS NULL UNION ALL SELECT id,'product',name,NULL,price,active,version FROM products WHERE deleted_at IS NULL ORDER BY name,duration,id")];
        }
        $kind = $p['kind'] ?? '';
        Database::check(in_array($kind,['product','service'],true),'Pilih jenis Produk atau Jasa.');
        $table = $kind === 'service' ? 'services' : 'products';
        $action = $p['action'] ?? '';
        Database::check(in_array($action,['create','edit','delete'],true),'Tindakan katalog tidak valid.');
        $old = null;
        if ($action !== 'create') {
            $id = Database::integer($p['id'] ?? null,1);
            $old = $this->db->one("SELECT * FROM $table WHERE id=? AND deleted_at IS NULL",[$id]);
            Database::check((bool)$old,'Item tidak ditemukan.',404);
            Database::check(($p['version'] ?? null) === $old['version'],'Item sudah berubah. Muat ulang katalog sebelum menyimpan.',409);
        }
        if ($action === 'delete') {
            $this->db->run("UPDATE $table SET active=0,deleted_at=?,version=version+1 WHERE id=?",[Database::stamp(),$id]);
        } else {
            $name = Database::text($p['name'] ?? null,120);
            $price = Database::integer($p['price'] ?? null,1);
            Database::check(is_bool($p['active'] ?? null),'Status item tidak valid.');
            $active = (int)$p['active'];
            $duration = $kind === 'service' ? Database::integer($p['duration'] ?? null,30,120) : null;
            Database::check($kind !== 'service' || in_array($duration,[30,60,90,120],true),'Durasi jasa harus 30, 60, 90, atau 120 menit.');
            Database::check($kind !== 'product' || empty($p['therapist_id']) && empty($p['service_ids']), 'Produk tidak dapat diassign ke terapis.');
            $duplicate = $this->db->one("SELECT id FROM $table WHERE lower(name)=lower(?) AND id!=?".($kind === 'service' ? ' AND duration=?' : ''), [$name,$old['id'] ?? 0,...($kind === 'service' ? [$duration] : [])]);
            Database::check(!$duplicate,'Nama dan durasi item sudah terdaftar, termasuk pada arsip.',409);
            if ($action === 'create') {
                $id = $kind === 'service'
                    ? $this->db->run('INSERT INTO services(name,duration,price,active) VALUES(?,?,?,?)',[$name,$duration,$price,$active])
                    : $this->db->run('INSERT INTO products(name,price,active) VALUES(?,?,?)',[$name,$price,$active]);
            } else {
                if ($kind === 'service') $this->db->run('UPDATE services SET name=?,duration=?,price=?,active=?,version=version+1 WHERE id=?',[$name,$duration,$price,$active,$id]);
                else $this->db->run('UPDATE products SET name=?,price=?,active=?,version=version+1 WHERE id=?',[$name,$price,$active,$id]);
            }
        }
        $this->operations->audit('Katalog: '.$action,['jenis'=>$kind,'id'=>$id,'sebelum'=>$old,'sesudah'=>$this->db->one("SELECT * FROM $table WHERE id=?",[$id])]);
        return ['id'=>$id,'kind'=>$kind];
    }
}
