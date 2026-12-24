<?php
namespace App;

use Symfony\Component\HttpFoundation\Request;

class CatalogService
{
    public function __construct(private Database $db, private Operations $operations) {}

    public static function items(Database $db, int $branch, string $kind): array
    {
        $service = $kind === 'service'; $table = $service ? 'services' : 'products';
        $prices = $service ? 'branch_service_prices' : 'branch_product_prices'; $key = $service ? 'service_id' : 'product_id';
        return $db->rows("SELECT i.id,'$kind' AS kind,i.name,".($service ? 'i.duration' : 'NULL AS duration').",
            coalesce(p.price,i.price) AS price,coalesce(p.active,i.active) AS active,i.version,
            coalesce(p.version,0) AS price_version FROM $table i LEFT JOIN $prices p ON p.$key=i.id AND p.branch_id=?
            WHERE i.deleted_at IS NULL AND p.deleted_at IS NULL ORDER BY i.name".($service ? ',i.duration' : '').',i.id',[$branch]);
    }

    public static function offer(Database $db, int $branch, int $id, string $kind = 'service'): ?array
    {
        foreach (self::items($db,$branch,$kind) as $item) if ($item['id'] === $id) return $item;
        return null;
    }

    public static function storePrice(Database $db, int $branch, string $kind, int $id, ?int $price, int $active, ?string $deleted = null): void
    {
        $table = $kind === 'service' ? 'branch_service_prices' : 'branch_product_prices';
        $key = $kind === 'service' ? 'service_id' : 'product_id';
        $db->run("INSERT INTO $table(branch_id,$key,price,active,version,deleted_at) VALUES(?,?,?,?,1,?)
            ON CONFLICT(branch_id,$key) DO UPDATE SET price=excluded.price,active=excluded.active,version=$table.version+1,deleted_at=excluded.deleted_at",[$branch,$id,$price,$active,$deleted]);
    }

    public function dispatch(Request $request, array $p): array
    {
        $this->operations->allow('catalog', $request->isMethod('GET') ? 1 : 2);
        $branch = $this->operations->branch($request->isMethod('GET')
            ? (int)$request->query->get('branch',$this->operations->defaultBranch())
            : ($p['branch_id'] ?? $this->operations->defaultBranch()));
        if ($request->isMethod('GET')) {
            $items = [...self::items($this->db,$branch,'service'),...self::items($this->db,$branch,'product')];
            usort($items,fn($a,$b)=>[$a['name'],$a['duration'],$a['id']]<=>[$b['name'],$b['duration'],$b['id']]);
            return ['items'=>$items,'branch_id'=>$branch];
        }
        $kind = $p['kind'] ?? '';
        Database::check(in_array($kind,['product','service'],true),'Pilih jenis Produk atau Jasa.');
        $table = $kind === 'service' ? 'services' : 'products';
        $priceTable = $kind === 'service' ? 'branch_service_prices' : 'branch_product_prices';
        $key = $kind === 'service' ? 'service_id' : 'product_id';
        $action = $p['action'] ?? '';
        Database::check(in_array($action,['create','edit','delete'],true),'Tindakan katalog tidak valid.');
        $old = null; $base = null;
        if ($action !== 'create') {
            $id = Database::integer($p['id'] ?? null,1);
            $base = $this->db->one("SELECT * FROM $table WHERE id=? AND deleted_at IS NULL",[$id]);
            $old = self::offer($this->db,$branch,$id,$kind);
            Database::check($base && $old,'Item tidak ditemukan di cabang ini.',404);
            Database::check(($p['version'] ?? null) === $base['version'] && ($p['price_version'] ?? null) === $old['price_version'],'Item atau harga cabang sudah berubah. Muat ulang katalog sebelum menyimpan.',409);
        }
        if ($action === 'delete') {
            self::storePrice($this->db,$branch,$kind,$id,$old['price'],0,Database::stamp());
        } else {
            $name = Database::text($p['name'] ?? null,120);
            $price = Database::integer($p['price'] ?? null,1);
            Database::check(is_bool($p['active'] ?? null),'Status item tidak valid.');
            $active = (int)$p['active'];
            $duration = $kind === 'service' ? Database::integer($p['duration'] ?? null,0,120) : null;
            Database::check($kind !== 'service' || in_array($duration,[0,30,60,90,120],true),'Pilih Add On atau durasi jasa 30, 60, 90, atau 120 menit.');
            Database::check($kind !== 'product' || empty($p['therapist_id']) && empty($p['service_ids']),'Produk tidak dapat diassign ke terapis.');
            $duplicate = $this->db->one("SELECT * FROM $table WHERE lower(name)=lower(?) AND id!=?".($kind === 'service' ? ' AND duration=?' : ''),[$name,$base['id'] ?? 0,...($kind === 'service' ? [$duration] : [])]);
            if ($action === 'create') {
                if ($duplicate) {
                    $id = $duplicate['id'];
                    $configured = $this->db->one("SELECT * FROM $priceTable WHERE branch_id=? AND $key=?",[$branch,$id]);
                    Database::check($duplicate['deleted_at'] === null && ($configured ? $configured['deleted_at'] !== null : !$duplicate['active']),'Nama dan durasi item sudah terdaftar. Edit harga item yang tersedia.',409);
                } else {
                    $id = $kind === 'service'
                        ? $this->db->run('INSERT INTO services(name,duration,price,active) VALUES(?,?,?,0)',[$name,$duration,$price])
                        : $this->db->run('INSERT INTO products(name,price,active) VALUES(?,?,0)',[$name,$price]);
                }
            } else {
                Database::check(!$duplicate,'Nama dan durasi item sudah terdaftar, termasuk pada arsip.',409);
                $metadataChanged = $name !== $base['name'] || ($kind === 'service' && $duration !== $base['duration']);
                if ($metadataChanged) {
                    $this->operations->roles('owner');
                    if($kind==='service' && (($duration===0)!==($base['duration']===0))){
                        Database::check(!$this->db->one("SELECT id FROM bookings WHERE service_id=? AND status IN ('menunggu','berlangsung') LIMIT 1",[$id]),'Selesaikan reservasi aktif sebelum mengubah jenis treatment menjadi Add On.',409);
                        if($duration===0){
                            $this->db->run('UPDATE users SET skills_version=skills_version+1 WHERE id IN (SELECT user_id FROM therapist_services WHERE service_id=?)',[$id]);
                            $this->db->run('DELETE FROM therapist_services WHERE service_id=?',[$id]);
                        }
                    }
                    if ($kind === 'service') $this->db->run('UPDATE services SET name=?,duration=?,version=version+1 WHERE id=?',[$name,$duration,$id]);
                    else $this->db->run('UPDATE products SET name=?,version=version+1 WHERE id=?',[$name,$id]);
                }
            }
            self::storePrice($this->db,$branch,$kind,$id,$price,$active);
        }
        $after = self::offer($this->db,$branch,$id,$kind);
        $this->operations->audit('Katalog cabang: '.$action,['jenis'=>$kind,'id'=>$id,'sebelum'=>$old,'sesudah'=>$after],$branch);
        return ['id'=>$id,'kind'=>$kind,'branch_id'=>$branch];
    }
}
