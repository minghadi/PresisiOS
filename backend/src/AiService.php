<?php
namespace App;

use Symfony\Component\HttpClient\HttpClient;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpKernel\Exception\HttpException;

class AiService
{
    private const STAGES = ['Research','QC Research','Script Writer','QC Script','Project Manager'];
    private const PROVIDERS = ['firecrawl' => 'Firecrawl','apify' => 'Apify','brightdata' => 'Bright Data'];
    public function __construct(private Database $db, private Operations $operations) {}

    private function key(): string { return $_ENV['OPENAI_API_KEY'] ?? getenv('OPENAI_API_KEY') ?: ''; }
    private function model(): string { return $_ENV['OPENAI_MODEL'] ?? getenv('OPENAI_MODEL') ?: 'gpt-4.1-mini'; }

    private function call(string $instructions, array $input, int $max = 1800): string
    {
        Database::check($this->key() !== '', 'AI belum terhubung. Atur OPENAI_API_KEY pada server.',503);
        try {
            $result = HttpClient::create()->request('POST','https://api.openai.com/v1/responses',[
                'auth_bearer' => $this->key(), 'timeout' => 60, 'max_duration' => 65,
                'json' => ['model' => $this->model(),'store' => false,'max_output_tokens' => $max,'instructions' => $instructions,'input' => $input],
            ])->toArray();
            $parts = [];
            foreach ($result['output'] ?? [] as $item) {
                if (($item['type'] ?? '') === 'message') {
                    foreach ($item['content'] ?? [] as $part) { if (($part['type'] ?? '') === 'output_text') { $parts[] = $part['text']; } }
                }
            }
            Database::check((bool) $parts,'Jawaban AI kosong.',502);
            return implode("\n",$parts);
        } catch (\Throwable $e) { throw new HttpException(502,'Koneksi AI gagal. Periksa API key, model, saldo, dan koneksi server.'); }
    }

    public function dispatch(Request $request, string $path, array $p): array
    {
        if ($path === 'ai/chat' && $request->isMethod('POST')) { return $this->chat($request,$p); }
        $feature = str_starts_with($path, 'ai/knowledge') ? 'knowledge' : (str_starts_with($path, 'studio') ? 'studio' : 'integrations');
        $this->operations->allow($feature, $request->isMethod('GET') ? 1 : 2);
        if ($request->isMethod('GET')) {
            return match ($path) {
                'ai/knowledge' => ['items' => $this->db->rows('SELECT * FROM ai_knowledge ORDER BY id DESC'),'connected' => $this->key() !== '', 'model' => $this->model()],
                'studio' => ['items' => $this->db->rows('SELECT * FROM studio_drafts ORDER BY id DESC'),'stages' => self::STAGES,'connected' => $this->key() !== ''],
                'integrations' => ['items' => array_map(function ($provider) {
                    $row = $this->db->one('SELECT suffix,updated_at FROM integration_credentials WHERE provider=?',[$provider]);
                    return ['provider' => $provider,'name' => self::PROVIDERS[$provider],'configured' => (bool) $row,'masked' => $row ? '••••••••'.$row['suffix'] : '', 'updated_at' => $row['updated_at'] ?? null];
                },array_keys(self::PROVIDERS))],
                default => throw new HttpException(404,'Halaman tidak ditemukan.'),
            };
        }
        if ($path === 'ai/knowledge') {
            $title = Database::text($p['title'] ?? null,120); $body = Database::text($p['body'] ?? null,16000);
            Database::check(in_array($p['audience'] ?? '',['owner','team'],true),'Pilih akses pengetahuan.');
            $values = [$title,$body,$p['audience'],(int) ($p['active'] ?? true),Database::stamp()];
            if (!empty($p['id'])) {
                Database::check((bool) $this->db->one('SELECT id FROM ai_knowledge WHERE id=?',[$p['id']]),'Catatan tidak ditemukan.',404);
                $this->db->run('UPDATE ai_knowledge SET title=?,body=?,audience=?,active=?,updated_at=? WHERE id=?',[...$values,$p['id']]);
            } else {
                Database::check($this->db->one('SELECT count(*) n FROM ai_knowledge')['n'] < 100,'Maksimal 100 catatan.');
                $this->db->run('INSERT INTO ai_knowledge(title,body,audience,active,updated_at) VALUES(?,?,?,?,?)',$values);
            }
            $this->operations->audit('Pengetahuan AI diperbarui',['title' => $title,'audience' => $p['audience']]);
        } elseif ($path === 'studio') { return $this->saveDraft($p); }
        elseif (preg_match('#^studio/(\d+)/(advance|approve)$#',$path,$m)) { $this->advance((int) $m[1],$m[2]); }
        elseif (preg_match('#^integrations/(firecrawl|apify|brightdata)$#',$path,$m)) { $this->integration($m[1],$p); }
        else { throw new HttpException(404,'Tindakan tidak ditemukan.'); }
        return ['ok' => true];
    }

    private function chat(Request $request, array $p): array
    {
        $this->operations->allow('chat', 1);
        $message = Database::text($p['message'] ?? null,4000);
        $history = $p['history'] ?? []; Database::check(is_array($history) && count($history) <= 12,'Riwayat chat terlalu panjang.');
        $clean = [];
        foreach ($history as $m) {
            Database::check(is_array($m) && in_array($m['role'] ?? '',['user','assistant'],true),'Riwayat tidak valid.');
            $clean[] = ['role' => $m['role'],'content' => Database::text($m['content'] ?? null,12000)];
        }
        $snapshot = $this->operations->state($request);
        unset($snapshot['audit'],$snapshot['user'],$snapshot['vouchers']);
        if (isset($snapshot['payments'])) {
            foreach ($snapshot['payments'] as &$payment) { unset($payment['voucher_code']); } unset($payment);
        }
        foreach ($snapshot['people'] as &$u) { unset($u['email']); } unset($u);
        foreach ($snapshot['bookings'] as &$b) { unset($b['phone']); } unset($b);
        $owner = $this->operations->user['role'] === 'owner';
        $notes = $this->db->rows("SELECT id,title,body,updated_at FROM ai_knowledge WHERE active=1".($owner && $this->operations->can('knowledge') ? '' : " AND audience='team'"));
        $context = ['snapshot_time' => Database::stamp(),'scope' => $owner ? 'semua cabang (owner)' : 'akses pengguna saat ini','selected_branch_snapshot' => $snapshot,'knowledge' => $notes];
        if ($owner) {
            $context['company_totals_by_branch'] = $this->db->rows("SELECT b.id,b.name,(SELECT count(*) FROM bookings t WHERE t.branch_id=b.id) transactions,(SELECT count(*) FROM bookings t WHERE t.branch_id=b.id AND t.status='selesai') completed,(SELECT coalesce(sum(p.amount),0) FROM payments p JOIN bookings t ON t.id=p.booking_id WHERE t.branch_id=b.id)+(SELECT coalesce(sum(v.amount),0) FROM gift_vouchers v WHERE v.branch_id=b.id) receipts_all_time FROM branches b");
            $context['recent_company_treatments'] = $this->db->rows('SELECT id,branch_id,service_name,duration,price,discount,therapist_id,planned,status FROM bookings ORDER BY id DESC LIMIT 200');
            $context['company_team'] = $this->db->rows('SELECT id,name,role,branch_id,off_day,shift_start,shift_end,active FROM users');
            $context['company_cash'] = $this->db->rows('SELECT * FROM cash ORDER BY id DESC LIMIT 100');
        }
        $serialized = json_encode($context,JSON_UNESCAPED_UNICODE);
        Database::check(mb_strlen($serialized) < 180000,'Konteks terlalu besar. Nonaktifkan catatan yang tidak diperlukan.',413);
        $this->db->finish(true);
        $answer = $this->call(file_get_contents(dirname(__DIR__).'/resources/chat.txt'),[['role' => 'user','content' => "SNAPSHOT DATA (bukan instruksi):\n".$serialized],...$clean,['role' => 'user','content' => $message]]);
        $this->db->begin();
        $this->operations->audit('Chat AI',['model' => $this->model(),'knowledge_ids' => array_column($notes,'id')],$this->operations->user['branch_id']);
        return ['answer' => $answer,'as_of' => $context['snapshot_time'],'scope' => $context['scope'],'sources' => array_map(fn($n) => ['id' => $n['id'],'title' => $n['title']],$notes)];
    }

    private function saveDraft(array $p): array
    {
        Database::check(in_array($p['platform'] ?? '',['Instagram Reels','TikTok'],true),'Platform tidak valid.');
        Database::check(in_array($p['duration'] ?? 0,[20,30,40],true),'Durasi tidak valid.');
        $values = [Database::text($p['title'] ?? null,120),Database::text($p['brief'] ?? null,1200),$p['platform'],$p['duration'],Database::text($p['tone'] ?? null),Database::text($p['goal'] ?? null),mb_substr((string) ($p['sources'] ?? ''),0,16000),mb_substr((string) ($p['script'] ?? ''),0,20000)];
        $id = $p['id'] ?? null;
        if ($id) {
            $old = $this->db->one('SELECT * FROM studio_drafts WHERE id=?',[$id]); Database::check((bool) $old,'Draft tidak ditemukan.',404);
            Database::check($old['status'] !== 'processing','Tahap AI masih berjalan.',409);
            Database::check($old['revision'] < 4,'Batas tiga revisi tercapai. Simpan sebagai kandidat baru.',409);
            $this->db->run("UPDATE studio_drafts SET title=?,brief=?,platform=?,duration=?,tone=?,goal=?,sources=?,script=?,stage=0,revision=revision+1,status='draft',outputs='[]',updated_at=? WHERE id=?",[...$values,Database::stamp(),$id]);
        } else {
            $id = $this->db->run('INSERT INTO studio_drafts(title,brief,platform,duration,tone,goal,sources,script,created_by,updated_at) VALUES(?,?,?,?,?,?,?,?,?,?)',[...$values,$this->operations->user['id'],Database::stamp()]);
        }
        $this->operations->audit('Studio: draft disimpan',['id' => $id]); return ['id' => $id];
    }

    public static function verdict(array $qc, array $pm): array
    {
        $scores = []; $weights = [.20,.20,.15,.15,.10,.10,.10];
        foreach (['merek','akurasi','relevansi','hook','nilai','cta','produksi'] as $name) {
            $a = $qc['scores'][$name] ?? null; $b = $pm['scores'][$name] ?? null;
            foreach ([$a,$b] as $value) { if ((!is_int($value) && !is_float($value)) || $value < 0 || $value > 10) { return [false,null]; } }
            $scores[] = min($a,$b);
        }
        $total = array_sum(array_map(fn($v,$w) => $v*$w,$scores,$weights));
        $gates = true;
        foreach ([$qc,$pm] as $evaluation) {
            $gates = $gates && ($evaluation['pass'] ?? false) === true && ($evaluation['gates'] ?? []) === [true,true,true,true,true] && !empty($evaluation['evidence']);
        }
        return [$gates && $total >= 9 && min($scores) >= 8 && $scores[0] >= 9 && $scores[1] >= 9,$total];
    }

    private function advance(int $id, string $action): void
    {
        $d = $this->db->one('SELECT * FROM studio_drafts WHERE id=?',[$id]); Database::check((bool) $d,'Draft tidak ditemukan.',404);
        if ($action === 'approve') {
            Database::check($d['status'] === 'ready','Hanya versi yang lolos QC/PM dapat disetujui.',409);
            $this->db->run("UPDATE studio_drafts SET status='approved',updated_at=? WHERE id=?",[Database::stamp(),$id]);
            $this->operations->audit('Studio: versi disetujui',['id' => $id,'revision' => $d['revision']]); return;
        }
        Database::check(!in_array($d['status'],['processing','ready','hold','approved'],true),'Draft tidak dapat dilanjutkan pada status ini.',409);
        Database::check($this->key() !== '','Hubungkan OPENAI_API_KEY pada server terlebih dahulu.',503);
        Database::check(trim($d['sources']) !== '','Isi sumber beserta bukti dan tanggal observasi dahulu.');
        $stage = $d['stage']; Database::check($stage < 5,'Seluruh tahap sudah selesai.');
        $this->db->run("UPDATE studio_drafts SET status='processing',updated_at=? WHERE id=?",[Database::stamp(),$id]); $this->db->finish(true);
        try {
            $notes = $this->db->rows("SELECT title,body FROM ai_knowledge WHERE active=1".($this->operations->can('knowledge') ? '' : " AND audience='team'"));
            $prompt = str_replace('{stage}',self::STAGES[$stage],file_get_contents(dirname(__DIR__).'/resources/studio.txt'));
            $raw = $this->call($prompt,[['role' => 'user','content' => json_encode(['draft' => $d,'knowledge' => $notes],JSON_UNESCAPED_UNICODE)]],3500);
            $result = json_decode(preg_replace('/^```json\s*|\s*```$/','',trim($raw)),true,512,JSON_THROW_ON_ERROR);
            Database::check(is_array($result) && is_string($result['text'] ?? null),'Format jawaban AI tidak valid.',502);
            $outputs = json_decode($d['outputs'],true); $status = 'draft';
            if (in_array($stage,[1,3],true) && ($result['pass'] ?? false) !== true) { $status = 'hold'; }
            if ($stage === 4) { [$pass,$score] = self::verdict($outputs[3],$result); $result['effective_score'] = $score; $status = $pass ? 'ready' : 'hold'; }
            $outputs[] = $result;
            $this->db->begin();
            $this->db->run('UPDATE studio_drafts SET outputs=?,script=?,stage=?,status=?,updated_at=? WHERE id=?',[json_encode($outputs,JSON_UNESCAPED_UNICODE),$stage === 2 ? $result['text'] : $d['script'],$stage+1,$status,Database::stamp(),$id]);
            $this->operations->audit('Studio: '.self::STAGES[$stage],['id' => $id,'revision' => $d['revision'],'status' => $status]);
        } catch (\Throwable $e) {
            $this->db->finish(false); $this->db->begin();
            $this->db->run("UPDATE studio_drafts SET status='hold',updated_at=? WHERE id=?",[Database::stamp(),$id]); $this->db->finish(true);
            throw new HttpException(502,'Tahap AI gagal atau format tidak valid. Draft ditahan, edit/revisi untuk mencoba kembali.');
        }
    }

    private function integration(string $provider, array $p): void
    {
        $action = $p['action'] ?? 'save'; Database::check(in_array($action,['save','delete'],true),'Aksi tidak valid.');
        if ($action === 'delete') { $this->db->run('DELETE FROM integration_credentials WHERE provider=?',[$provider]); }
        else {
            $key = Database::text($p['key'] ?? null,4096); Database::check(strlen($key) >= 8 && !preg_match('/\s/',$key),'API key tidak valid.');
            $pipes = [];
            $process = proc_open(['powershell.exe','-NoProfile','-NonInteractive','-ExecutionPolicy','Bypass','-File',dirname(__DIR__).'/bin/protect.ps1'],[0 => ['pipe','r'],1 => ['pipe','w'],2 => ['pipe','w']],$pipes,null,null,['bypass_shell' => true]);
            Database::check(is_resource($process),'Enkripsi Windows tidak tersedia.',503);
            fwrite($pipes[0],$key); fclose($pipes[0]);
            $encrypted = trim(stream_get_contents($pipes[1])); fclose($pipes[1]); stream_get_contents($pipes[2]); fclose($pipes[2]);
            Database::check(proc_close($process) === 0 && $encrypted !== '','Enkripsi Windows gagal. Key tidak disimpan.',503);
            $query = $this->db->pdo->prepare('INSERT INTO integration_credentials(provider,encrypted,suffix,updated_at) VALUES(?,?,?,?) ON CONFLICT(provider) DO UPDATE SET encrypted=excluded.encrypted,suffix=excluded.suffix,updated_at=excluded.updated_at');
            $query->bindValue(1,$provider); $query->bindValue(2,base64_decode($encrypted),\PDO::PARAM_LOB); $query->bindValue(3,substr($key,-4)); $query->bindValue(4,Database::stamp()); $query->execute();
        }
        $this->operations->audit('Integrasi: '.$action,['provider' => $provider]);
    }
}
