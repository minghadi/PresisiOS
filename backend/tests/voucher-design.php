<?php
require dirname(__DIR__).'/vendor/autoload.php';
use App\GiftVoucher;

$checks = 0;
function check(bool $ok, string $label): void { global $checks; if (!$ok) throw new RuntimeException($label); $checks++; }
foreach ([
    '2026-12-13'=>'2027-06-30','2026-12-31'=>'2027-06-30',
    '2026-08-31'=>'2027-02-28','2027-08-31'=>'2028-02-29',
    '2026-01-31'=>'2026-07-31','2026-02-28'=>'2026-08-31',
    '2026-11-26T11:00:00'=>'2027-05-31',
] as $issued=>$expected) check(GiftVoucher::defaultExpiry($issued)===$expected,'Calendar month expiry: '.$issued);
$voucher = ['id'=>1,'created_at'=>'2026-12-13T11:00:00','expires_on'=>null,'amount'=>1000000000,'customer'=>'<script>alert("x")</script> & Sari 日本','code'=>'KGV-DEMO'];
check(GiftVoucher::present($voucher)['expires_on']==='2027-06-30','Legacy default');
$voucher['expires_on'] = '2028-01-31';
check(GiftVoucher::present($voucher)['expires_on']==='2028-01-31','Explicit validity retained');
$svg = GiftVoucher::svg($voucher,'Cabang <uji> & 日本');
$dom = new DOMDocument();
check($dom->loadXML($svg),'Valid SVG XML');
check(!str_contains($svg,'<script>') && !str_contains($svg,'Sari 日本') && !str_contains($svg,'DIBELI OLEH'),'Buyer identity omitted from artwork');
$otherBuyer=$voucher; $otherBuyer['customer']='Nama pembeli lain';
check(GiftVoucher::svg($otherBuyer,'Cabang <uji> & 日本')===$svg,'Buyer changes do not affect gift artwork');
check(str_contains($svg,'Cabang &lt;uji&gt; &amp; 日本'),'Branch markup escaped');
check(str_contains($svg,'31 Januari 2028'),'Persisted date in artwork');
check(str_contains($svg,'Rp 1.000.000.000'),'Full amount in artwork');
check($dom->getElementsByTagName('image')->length===2 && str_contains($svg,'data:image/png;base64,') && str_contains($svg,'data:image/jpeg;base64,'),'Spa background and original gold logo embedded');
check(str_contains($svg,'Syarat &amp; Ketentuan') && str_contains($svg,'Tidak dapat digabung dengan promo lainnya.'),'Reference terms included');
check(!str_contains($svg,'http://127.') && !str_contains($svg,'https://'),'Artwork self contained');
echo "Passed {$checks} voucher calendar and design checks.",PHP_EOL;
