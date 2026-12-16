<?php
namespace App;

use Symfony\Component\HttpFoundation\{Request,Response};
use Symfony\Component\HttpKernel\Exception\HttpException;

final class BranchService
{
    public const MAX_LOGO_BYTES = 2097152;
    public function __construct(private Database $db, private Operations $operations) {}

    public static function listing(Database $db, ?int $branch = null): array
    {
        return array_map(function($item){
            $item['has_logo'] = (bool)$item['has_logo'];
            $item['logo_url'] = $item['has_logo'] ? '/api/branches/'.$item['id'].'/logo?v='.$item['version'] : '/logo.png';
            return $item;
        },$db->rows('SELECT id,name,timezone,version,CASE WHEN logo_data IS NULL THEN 0 ELSE 1 END AS has_logo FROM branches WHERE deleted_at IS NULL'.($branch ? ' AND id=?' : '').' ORDER BY id',$branch ? [$branch] : []));
    }

    private function uniqueName(string $name, int $except = 0): void
    {
        Database::check(!$this->db->one('SELECT id FROM branches WHERE lower(name)=lower(?) AND id<>?',[$name,$except]),'Nama cabang sudah digunakan.',409);
    }

    public function create(array $p): array
    {
        $this->operations->allow('branches');
        // New branches are outside the assignment scope of every existing non-Owner account.
        $this->operations->roles('owner');
        $name = Database::text($p['name'] ?? null,160); $this->uniqueName($name);
        $logo = array_key_exists('logo_data',$p) ? self::validateLogo($p['logo_data']) : null;
        // A new generation also rejects stale forms if SQLite reuses a deleted ID.
        $version = random_int(100000000,2000000000);
        $id = $this->db->run('INSERT INTO branches(name,version) VALUES(?,?)',[$name,$version]);
        $result = $this->save($id,['name'=>$name,'version'=>$version,'logo_data'=>$logo]);
        $this->operations->audit('Cabang ditambahkan',['id'=>$id,'name'=>$name],$id);
        return $result;
    }

    public function delete(int $id, array $p): array
    {
        if (!$this->db->writing) throw new \LogicException('Penghapusan cabang memerlukan transaksi database.');
        $this->operations->allow('branches');
        Database::check($this->operations->user['role']==='owner' || $this->operations->user['branch_id']===$id,'Cabang di luar akses Anda.',403);
        $before = $this->db->one('SELECT * FROM branches WHERE id=?',[$id]);
        Database::check((bool)$before,'Cabang tidak ditemukan.',404);
        Database::check(($p['version'] ?? null)===$before['version'],'Cabang sudah diperbarui. Muat ulang sebelum menyimpan.',409);
        Database::check(($p['confirmation'] ?? null)==='HAPUS','Ketik HAPUS dengan huruf kapital untuk menghapus cabang.');
        Database::check(($p['permanent'] ?? null)===true,'Muat ulang dashboard dan baca konfirmasi penghapusan permanen sebelum melanjutkan.',409);
        Database::check($this->db->one('SELECT count(*) n FROM branches WHERE deleted_at IS NULL AND id<>?',[$id])['n']>0,'Cabang aktif terakhir tidak dapat dihapus.',409);
        Database::check(!$this->db->one("SELECT id FROM users WHERE branch_id=? AND active=1 AND role<>'owner' LIMIT 1",[$id]),'Pindahkan atau nonaktifkan staf aktif cabang sebelum menghapus.',409);
        Database::check(!$this->db->one("SELECT id FROM bookings WHERE branch_id=? AND status IN ('menunggu','berlangsung') LIMIT 1",[$id]),'Selesaikan atau batalkan reservasi cabang sebelum menghapus.',409);
        Database::check(!$this->db->one('SELECT id FROM cash WHERE branch_id=? AND closed_at IS NULL LIMIT 1',[$id]),'Tutup sesi kas cabang sebelum menghapus.',409);
        $users="SELECT id FROM users WHERE branch_id=? AND role<>'owner'";
        Database::check(!$this->db->one("SELECT id FROM studio_drafts WHERE created_by IN ($users) LIMIT 1",[$id]),'Staf cabang masih memiliki konten bersama. Pindahkan staf tersebut ke cabang lain sebelum menghapus.',409);
        // This marker exists only inside the transaction. It permits deleting this
        // branch's note history without disabling protections on other branches.
        $this->db->run('UPDATE branches SET deleted_at=? WHERE id=?',['purging:'.Database::stamp(),$id]);
        foreach($this->db->rows("SELECT email FROM users WHERE branch_id=? AND role<>'owner'",[$id]) as $staff) {
            $suffix=':'.strtolower($staff['email']);
            $this->db->run('DELETE FROM login_attempts WHERE substr("key",-length(?))=?',[$suffix,$suffix]);
        }
        foreach ([
            'DELETE FROM whatsapp_message_parts WHERE message_id IN (SELECT id FROM whatsapp_messages WHERE branch_id=?)',
            'DELETE FROM whatsapp_messages WHERE branch_id=?',
            'DELETE FROM whatsapp_contacts WHERE account_id IN (SELECT id FROM whatsapp_accounts WHERE branch_id=?)',
            'DELETE FROM whatsapp_auth WHERE account_id IN (SELECT id FROM whatsapp_accounts WHERE branch_id=?)',
            'DELETE FROM whatsapp_accounts WHERE branch_id=?',
            'DELETE FROM customer_note_changes WHERE customer_id IN (SELECT id FROM customers WHERE branch_id=?)',
            'DELETE FROM payments WHERE booking_id IN (SELECT id FROM bookings WHERE branch_id=?)',
            'DELETE FROM discounts WHERE booking_id IN (SELECT id FROM bookings WHERE branch_id=?)',
            'DELETE FROM movements WHERE cash_id IN (SELECT id FROM cash WHERE branch_id=?)',
            'DELETE FROM gift_vouchers WHERE branch_id=?',
            'DELETE FROM inventory_movements WHERE branch_id=?',
            'DELETE FROM inventory_items WHERE branch_id=?',
            'DELETE FROM hrd_violations WHERE branch_id=?',
            'DELETE FROM hrd_rates WHERE branch_id=?',
            'DELETE FROM therapist_queue_order WHERE branch_id=?',
            'DELETE FROM therapist_queue WHERE branch_id=?',
            'DELETE FROM bookings WHERE branch_id=?',
            'DELETE FROM customers WHERE branch_id=?',
            'DELETE FROM rooms WHERE branch_id=?',
            'DELETE FROM cash WHERE branch_id=?',
            'DELETE FROM audit WHERE branch_id=?',
            'DELETE FROM branch_logo_chunks WHERE branch_id=?',
            'DELETE FROM branch_service_prices WHERE branch_id=?',
            'DELETE FROM branch_product_prices WHERE branch_id=?',
            "DELETE FROM hrd_therapist_commissions WHERE user_id IN ($users)",
            "DELETE FROM attendance WHERE user_id IN ($users)",
            "DELETE FROM exceptions WHERE user_id IN ($users)",
            "DELETE FROM therapist_services WHERE user_id IN ($users)",
            "DELETE FROM skills WHERE user_id IN ($users)",
        ] as $sql) $this->db->run($sql,[$id]);
        try { $this->db->run("DELETE FROM users WHERE branch_id=? AND role<>'owner'",[$id]); }
        catch (\PDOException $error) {
            if (str_starts_with((string)$error->getCode(),'23')) throw new HttpException(409,'Staf cabang masih terhubung dengan data cabang lain. Pindahkan staf tersebut ke cabang lain sebelum menghapus.',$error);
            throw $error;
        }
        // Owner accounts and the canonical catalogue belong to the whole company.
        $this->db->run("UPDATE users SET branch_id=NULL WHERE branch_id=? AND role='owner'",[$id]);
        $this->db->run('DELETE FROM branches WHERE id=?',[$id]);
        $this->operations->audit('Cabang dihapus permanen',['id'=>$id]);
        return ['ok'=>true,'id'=>$id];
    }

    public static function validateLogo(mixed $value): ?string
    {
        if ($value === null) return null;
        Database::check(is_string($value) && strlen($value) <= 2800000 && preg_match('#^data:image/(png|jpeg|webp);base64,([A-Za-z0-9+/]+={0,2})$#D',$value,$parts),'Logo harus berupa gambar PNG, JPG, atau WebP.');
        $bytes = base64_decode($parts[2],true);
        Database::check($bytes !== false && strlen($bytes) <= self::MAX_LOGO_BYTES,'Ukuran logo maksimal 2 MB.');
        $image = @getimagesizefromstring($bytes);
        Database::check($image && ($image['mime'] ?? '') === 'image/'.$parts[1],'Isi file logo tidak sesuai format gambar.');
        Database::check($image[0]>0 && $image[1]>0 && $image[0]<=4096 && $image[1]<=4096 && $image[0]*$image[1]<=8388608,'Dimensi logo maksimal 4096 piksel per sisi dan 8 megapiksel.');
        return 'data:'.$image['mime'].';base64,'.base64_encode($bytes);
    }

    public function save(int $id, array $p): array
    {
        $this->operations->allow('branches'); $this->operations->branch($id);
        $before = $this->db->one('SELECT * FROM branches WHERE id=?',[$id]);
        Database::check(($p['version'] ?? null) === $before['version'],'Cabang sudah diperbarui. Muat ulang sebelum menyimpan.',409);
        $name = Database::text($p['name'] ?? null,160);
        $this->uniqueName($name,$id);
        $logo = $before['logo_data'];
        $beforeHash = self::fingerprint($logo); $afterHash = $beforeHash;
        $changedLogo = false;
        if (array_key_exists('logo_data',$p)) {
            $upload = self::validateLogo($p['logo_data']);
            $afterHash = self::fingerprint($upload);
            $changedLogo = $afterHash !== $beforeHash;
            if ($changedLogo) {
                $this->db->run('DELETE FROM branch_logo_chunks WHERE branch_id=?',[$id]);
                $logo = null;
                if ($upload !== null) {
                    [$header,$data] = explode(',',$upload,2); $bytes = base64_decode($data,true);
                    $mime = substr($header,5,-7);
                    // Small BLOB rows stay below MySQL packet limits; the API still accepts a single image.
                    foreach (str_split($bytes,49152) as $part=>$chunk) {
                        $query = $this->db->prepare('INSERT INTO branch_logo_chunks(branch_id,part,chunk_data) VALUES(?,?,?)');
                        $query->bindValue(1,$id,\PDO::PARAM_INT);$query->bindValue(2,$part,\PDO::PARAM_INT);$query->bindValue(3,$chunk,\PDO::PARAM_LOB);$query->execute();
                    }
                    $logo = 'chunked:'.$mime.':'.$afterHash;
                }
            }
        }
        if ($name !== $before['name'] || $changedLogo) {
            $this->db->run('UPDATE branches SET name=?,logo_data=?,version=version+1 WHERE id=?',[$name,$logo,$id]);
            $this->operations->audit('Cabang diperbarui',['id'=>$id,
                'sebelum'=>['name'=>$before['name'],'logo_sha256'=>$beforeHash],
                'sesudah'=>['name'=>$name,'logo_sha256'=>$afterHash]],$id);
        }
        return ['branch'=>self::listing($this->db,$id)[0]];
    }

    private static function fingerprint(?string $logo): ?string
    {
        if ($logo === null) return null;
        if (str_starts_with($logo,'chunked:')) return explode(':',$logo,3)[2];
        return hash('sha256',base64_decode(explode(',',$logo,2)[1],true));
    }

    public function dispatch(Request $request, string $path, array $p): array|Response
    {
        if ($request->isMethod('POST')) {
            if ($path==='branches') return $this->create($p);
            if (preg_match('#^branches/(\d+)/delete$#',$path,$match)) return $this->delete((int)$match[1],$p);
            if (preg_match('#^branches/\d+/restore$#',$path)) throw new HttpException(410,'Penghapusan cabang bersifat permanen dan tidak dapat dipulihkan.');
        }
        if (preg_match('#^branches/(\d+)/logo$#',$path,$match) && $request->isMethod('GET')) {
            $id = $this->operations->branch((int)$match[1]);
            // Metadata and bytes come from one read snapshot during concurrent replacement.
            $rows = $this->db->rows('SELECT b.logo_data,c.chunk_data FROM branches b LEFT JOIN branch_logo_chunks c ON c.branch_id=b.id WHERE b.id=? ORDER BY c.part',[$id]);
            $logo = $rows[0]['logo_data'];
            if ($logo === null) {$bytes=file_get_contents(dirname(__DIR__,2).'/frontend/public/logo.png');$mime='image/png';}
            elseif (str_starts_with($logo,'chunked:')) {
                [, $mime,$hash] = explode(':',$logo,3);$bytes='';
                foreach($rows as $row){$chunk=$row['chunk_data'];$bytes.=is_resource($chunk)?stream_get_contents($chunk):($chunk ?? '');}
                Database::check(hash_equals($hash,hash('sha256',$bytes)),'Logo tersimpan tidak lengkap.',500);
            }
            else {[$header,$data]=explode(',',$logo,2);$bytes=base64_decode($data,true);$mime=substr($header,5,-7);}
            return new Response($bytes,200,['Content-Type'=>$mime,'Content-Security-Policy'=>"default-src 'none'; sandbox"]);
        }
        if (preg_match('#^branches/(\d+)$#',$path,$match) && $request->isMethod('POST')) return $this->save((int)$match[1],$p);
        if ($path === 'branches' && $request->isMethod('GET')) {
            $this->operations->allow('branches',1);
            $scope=$this->operations->user['role']==='owner' ? null : $this->operations->user['branch_id'];
            return ['branches'=>self::listing($this->db,$scope)];
        }
        throw new HttpException(404,'Halaman cabang tidak ditemukan.');
    }
}
