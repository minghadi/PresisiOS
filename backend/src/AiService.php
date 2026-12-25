<?php
namespace App;

use Symfony\Component\HttpClient\HttpClient;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpKernel\Exception\HttpException;

class AiService
{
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
        $feature = str_starts_with($path, 'ai/knowledge') ? 'knowledge' : 'integrations';
        $this->operations->allow($feature, $request->isMethod('GET') ? 1 : 2);
        if ($request->isMethod('GET')) {
            return match ($path) {
                'ai/knowledge' => ['items' => $this->db->rows('SELECT * FROM ai_knowledge ORDER BY id DESC'),'connected' => $this->key() !== '', 'model' => $this->model()],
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
        } elseif (preg_match('#^integrations/(firecrawl|apify|brightdata)$#',$path,$m)) { $this->integration($m[1],$p); }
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

    private function integration(string $provider, #[\SensitiveParameter] array $p): void
    {
        $action = $p['action'] ?? 'save'; Database::check(in_array($action,['save','delete'],true),'Aksi tidak valid.');
        if ($action === 'delete') { $this->db->run('DELETE FROM integration_credentials WHERE provider=?',[$provider]); }
        else {
            $key = Database::text($p['key'] ?? null,4096); Database::check(strlen($key) >= 8 && !preg_match('/\s/',$key),'API key tidak valid.');
            $encrypted = (new IntegrationVault())->encrypt($provider,$key);
            $query = $this->db->prepare('INSERT INTO integration_credentials(provider,encrypted,suffix,updated_at) VALUES(?,?,?,?) ON CONFLICT(provider) DO UPDATE SET encrypted=excluded.encrypted,suffix=excluded.suffix,updated_at=excluded.updated_at');
            $query->bindValue(1,$provider); $query->bindValue(2,$encrypted,\PDO::PARAM_LOB); $query->bindValue(3,substr($key,-4)); $query->bindValue(4,Database::stamp()); $query->execute();
        }
        $this->operations->audit('Integrasi: '.$action,['provider' => $provider]);
    }
}
