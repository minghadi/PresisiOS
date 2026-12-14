<?php
namespace App;

use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpKernel\Exception\HttpException;

final class InventoryService
{
    public function __construct(private Database $db, private Operations $operations) {}

    private static function day(mixed $value): string
    {
        Database::check(is_string($value) && preg_match('/^\d{4}-\d{2}-\d{2}$/D',$value), 'Tanggal wajib memakai format YYYY-MM-DD.');
        return Operations::date($value.'T00:00')->format('Y-m-d');
    }

    private static function quantity(mixed $value): int
    {
        Database::check((is_string($value) || is_int($value) || is_float($value)) && preg_match('/^(?:0|[1-9]\d{0,6})(?:\.\d{1,3})?$/D',(string)$value), 'Quantity harus angka positif dengan maksimal tiga angka desimal.');
        $parts = explode('.',(string)$value);
        $milli = (int)$parts[0]*1000+(int)str_pad($parts[1] ?? '',3,'0');
        return Database::integer($milli,1,1000000000);
    }

    public function dispatch(Request $request, string $path, array $p): array
    {
        $this->operations->allow('inventory',$request->isMethod('GET') ? 1 : 2);
        if ($request->isMethod('GET') && $path === 'inventory') return $this->listing($request);
        if ($request->isMethod('GET') && preg_match('#^inventory/items/(\d+)/trend$#',$path,$match)) return $this->trend($request,(int)$match[1]);
        if ($request->isMethod('POST') && $path === 'inventory/items') return $this->item($p);
        if ($request->isMethod('POST') && $path === 'inventory/movements') return $this->movement($p);
        throw new HttpException(404,'Halaman inventory tidak ditemukan.');
    }

    private function listing(Request $request): array
    {
        $branch = $this->operations->branch((int)$request->query->get('branch',$this->operations->user['branch_id'] ?: 1));
        $today = Database::now()->format('Y-m-d');
        $from = self::day($request->query->get('from',substr($today,0,8).'01'));
        $to = self::day($request->query->get('to',Database::now()->format('Y-m-t')));
        Database::check($from <= $to,'Tanggal awal tidak boleh melebihi tanggal akhir.');
        $page = filter_var($request->query->get('page','1'),FILTER_VALIDATE_INT);
        Database::check($page !== false && $page >= 1 && $page <= 100000,'Halaman tidak valid.');
        $items = $this->db->rows("SELECT i.*,coalesce((SELECT sum(CASE WHEN m.direction='in' THEN m.quantity_milli ELSE -m.quantity_milli END) FROM inventory_movements m WHERE m.item_id=i.id AND m.branch_id=i.branch_id),0) AS balance_milli,
            coalesce((SELECT sum(m.quantity_milli) FROM inventory_movements m WHERE m.item_id=i.id AND m.branch_id=i.branch_id AND m.direction='in' AND m.day>=? AND m.day<=?),0) AS in_milli,
            coalesce((SELECT sum(m.quantity_milli) FROM inventory_movements m WHERE m.item_id=i.id AND m.branch_id=i.branch_id AND m.direction='out' AND m.day>=? AND m.day<=?),0) AS out_milli
            FROM inventory_items i WHERE i.branch_id=? ORDER BY i.active DESC,i.name,i.id",[$from,$to,$from,$to,$branch]);
        $offset = ($page-1)*100;
        $movements = $this->db->rows('SELECT * FROM inventory_movements WHERE branch_id=? AND day>=? AND day<=? ORDER BY day DESC,id DESC LIMIT 101 OFFSET '.$offset,[$branch,$from,$to]);
        return ['items'=>$items,'movements'=>array_slice($movements,0,100),'has_more'=>count($movements)>100,'page'=>$page,'from'=>$from,'to'=>$to,'today'=>$today,
            'cashiers'=>$this->db->rows("SELECT id,name FROM users WHERE branch_id=? AND role='kasir' AND active=1 ORDER BY name,id",[$branch])];
    }

    private function trend(Request $request, int $id): array
    {
        $branch = $this->operations->branch((int)$request->query->get('branch',$this->operations->user['branch_id'] ?: 1));
        $item = $this->db->one('SELECT id,branch_id,name,unit,active FROM inventory_items WHERE id=? AND branch_id=?',[$id,$branch]);
        Database::check((bool)$item,'Supply tidak ditemukan di cabang ini.',404);
        $end = Database::now()->setTime(0,0);
        $start = $end->modify('-29 days');
        $from = $start->format('Y-m-d'); $to = $end->format('Y-m-d');
        // One aggregate statement keeps opening stock and daily movements in the same snapshot.
        // Older history becomes the opening balance; this does not use the paginated ledger.
        $rows = $this->db->rows("SELECT CASE WHEN day<? THEN '' ELSE day END AS day,
            sum(CASE WHEN direction='in' THEN quantity_milli ELSE 0 END) AS in_milli,
            sum(CASE WHEN direction='out' THEN quantity_milli ELSE 0 END) AS out_milli
            FROM inventory_movements WHERE item_id=? AND branch_id=? AND day<=?
            GROUP BY CASE WHEN day<? THEN '' ELSE day END ORDER BY 1",[$from,$id,$branch,$to,$from]);
        $opening = 0; $daily = [];
        foreach ($rows as $row) {
            if ($row['day'] === '') $opening = (int)$row['in_milli']-(int)$row['out_milli'];
            else $daily[$row['day']] = ['in_milli'=>(int)$row['in_milli'],'out_milli'=>(int)$row['out_milli']];
        }
        $balance = $opening; $incoming = 0; $outgoing = 0; $days = [];
        for ($date=$start;$date<=$end;$date=$date->modify('+1 day')) {
            $day = $date->format('Y-m-d');
            $movement = $daily[$day] ?? ['in_milli'=>0,'out_milli'=>0];
            $incoming += $movement['in_milli']; $outgoing += $movement['out_milli'];
            $balance += $movement['in_milli']-$movement['out_milli'];
            $days[] = ['day'=>$day,...$movement,'balance_milli'=>$balance];
        }
        return ['item'=>$item,'from'=>$from,'to'=>$to,'today'=>$to,'opening_milli'=>$opening,
            'in_milli'=>$incoming,'out_milli'=>$outgoing,'balance_milli'=>$balance,'days'=>$days];
    }

    private function item(array $p): array
    {
        $branch = $this->operations->branch($p['branch_id'] ?? null);
        $name = Database::text($p['name'] ?? null,160);
        $unit = Database::text($p['unit'] ?? null,32);
        $before = null;
        if (!empty($p['id'])) {
            $id = Database::integer($p['id'],1);
            $before = $this->db->one('SELECT * FROM inventory_items WHERE id=? AND branch_id=?',[$id,$branch]);
            Database::check((bool)$before,'Supply tidak ditemukan di cabang ini.',404);
            Database::check(($p['version'] ?? null) === $before['version'],'Supply sudah berubah. Muat ulang sebelum menyimpan.',409);
            Database::check($unit === $before['unit'] || !$this->db->one('SELECT id FROM inventory_movements WHERE item_id=? LIMIT 1',[$id]),'Satuan tidak dapat diubah setelah ada riwayat stok.',409);
            $this->db->run('UPDATE inventory_items SET name=?,unit=?,version=version+1 WHERE id=?',[$name,$unit,$id]);
        } else {
            $id = $this->db->run('INSERT INTO inventory_items(branch_id,name,unit) VALUES(?,?,?)',[$branch,$name,$unit]);
        }
        $after = $this->db->one('SELECT * FROM inventory_items WHERE id=?',[$id]);
        $this->operations->audit('Inventory: supply disimpan',['sebelum'=>$before,'sesudah'=>$after],$branch);
        return ['item'=>$after];
    }

    private function movement(array $p): array
    {
        $branch = $this->operations->branch($p['branch_id'] ?? null);
        $key = Database::text($p['request_key'] ?? null,80);
        $itemId = Database::integer($p['item_id'] ?? null,1);
        $quantity = self::quantity($p['quantity'] ?? null);
        $day = self::day($p['day'] ?? null);
        Database::check($day <= Database::now()->format('Y-m-d'),'Tanggal stok tidak boleh di masa depan.');
        $direction = $p['direction'] ?? '';
        Database::check(in_array($direction,['in','out'],true),'Pilih stok masuk atau keluar.');
        $pic = Database::integer($p['pic_id'] ?? null,1);
        $note = $p['note'] ?? '';
        Database::check(is_string($note) && mb_strlen($note) <= 1000,'Catatan maksimal 1.000 karakter.');
        $note = trim($note);
        $hash = hash('sha256',json_encode([$branch,$itemId,$direction,$quantity,$day,$pic,$note],JSON_THROW_ON_ERROR));
        $existing = $this->db->one('SELECT * FROM inventory_movements WHERE request_key=?',[$key]);
        if ($existing) {
            $this->operations->branch($existing['branch_id']);
            Database::check(hash_equals($existing['payload_hash'],$hash),'Permintaan ini sudah tersimpan dengan data berbeda.',409);
            return ['movement'=>$existing];
        }
        $item = $this->db->one('SELECT * FROM inventory_items WHERE id=? AND branch_id=? AND active=1',[$itemId,$branch]);
        Database::check((bool)$item,'Supply aktif tidak ditemukan di cabang ini.',404);
        $cashier = $this->db->one("SELECT id,name FROM users WHERE id=? AND branch_id=? AND role='kasir' AND active=1",[$pic,$branch]);
        Database::check((bool)$cashier,'PIC harus kasir aktif dari cabang yang dipilih.');
        if ($direction === 'out') {
            $balance = $this->db->one("SELECT coalesce(sum(CASE WHEN direction='in' THEN quantity_milli ELSE -quantity_milli END),0) n FROM inventory_movements WHERE item_id=? AND day<=?",[$itemId,$day])['n']-$quantity;
            Database::check($balance >= 0,'Stok tidak mencukupi pada tanggal tersebut.',409);
            foreach ($this->db->rows("SELECT day,sum(CASE WHEN direction='in' THEN quantity_milli ELSE -quantity_milli END) delta FROM inventory_movements WHERE item_id=? AND day>? GROUP BY day ORDER BY day",[$itemId,$day]) as $later) {
                $balance += $later['delta'];
                Database::check($balance >= 0,'Pengeluaran bertanggal mundur akan membuat saldo stok berikutnya negatif.',409);
            }
        }
        $id = $this->db->run('INSERT INTO inventory_movements(request_key,payload_hash,branch_id,item_id,direction,quantity_milli,day,pic_id,pic_name,item_name,unit,note,created_by,created_at) VALUES(?,?,?,?,?,?,?,?,?,?,?,?,?,?)',[$key,$hash,$branch,$itemId,$direction,$quantity,$day,$pic,$cashier['name'],$item['name'],$item['unit'],$note,$this->operations->user['id'],Database::stamp()]);
        $this->operations->audit('Inventory: stok '.($direction === 'in' ? 'masuk' : 'keluar'),['movement_id'=>$id,'supply'=>$item['name'],'quantity_milli'=>$quantity,'unit'=>$item['unit'],'tanggal'=>$day,'pic_id'=>$pic,'pic'=>$cashier['name']],$branch);
        return ['movement'=>$this->db->one('SELECT * FROM inventory_movements WHERE id=?',[$id])];
    }
}
