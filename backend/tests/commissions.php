<?php
/** Commission uses saved gross transaction prices even when the guest receives a discount. */
require dirname(__DIR__).'/vendor/autoload.php';
use App\{Access,Database,HrService,Operations};
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpKernel\Exception\HttpException;

$url=getenv('KAMALAYA_TEST_DATABASE_URL') ?: '';
if($url){
    $settings=parse_url($url);
    if(($settings['scheme'] ?? '')!=='mysql' || !in_array($settings['host'] ?? '',['localhost','127.0.0.1'],true) || !preg_match('#^/(?:test_presisios_|presisios_test_|kamalaya_test_)[a-z0-9_]+$#D',$settings['path'] ?? ''))throw new RuntimeException('Only an isolated loopback test database is allowed');
}
$_ENV['APP_ENV']='test';$_ENV['DATABASE_URL']=$url;$_ENV['DATABASE_PATH']=':memory:';
putenv('KAMALAYA_TEST_CLOCK=2026-11-26T17:45:00');
$db=new Database();if($db->one('SELECT count(*) n FROM users')['n']!==0)throw new RuntimeException('Use an empty test database');
$db->pdo->exec("INSERT INTO branches(id,name) VALUES(1,'A'),(2,'B');
INSERT INTO users(id,name,email,password,role,branch_id) VALUES(1,'Owner','owner@example.test','!fixture','owner',NULL),(3,'Manager','manager@example.test','!fixture','manager',1),(4,'Therapist A','therapist-a@example.test','!fixture','terapis',1),(5,'Therapist B','therapist-b@example.test','!fixture','terapis',1),(6,'Branch B therapist','therapist-c@example.test','!fixture','terapis',2),(7,'Cashier','cashier@example.test','!fixture','kasir',1);
INSERT INTO services(id,name,duration,price) VALUES(1,'Treatment',60,900000),(2,'Oil Add On',0,900000);
INSERT INTO branch_service_prices(branch_id,service_id,price) VALUES(1,1,900000),(1,2,900000);
INSERT INTO hrd_therapist_commissions(user_id,effective_from,commission_basis_points,updated_by,updated_at) VALUES(4,'2026-11-15',2850,1,'2026-11-01T11:00:00'),(4,'2026-12-01',4500,1,'2026-11-01T11:00:00'),(5,'2026-11-01',4000,1,'2026-11-01T11:00:00');
INSERT INTO attendance(user_id,day,arrived) VALUES(4,'2026-11-10','2026-11-10T11:00:00'),(4,'2026-11-16','2026-11-16T11:00:00'),(5,'2026-11-20','2026-11-20T11:00:00');
INSERT INTO hrd_violations(request_key,branch_id,employee_id,occurred_on,description,amount,created_by,created_at) VALUES('commission-fine',1,4,'2026-11-16','Test fine',7500,1,'2026-11-16T11:00:00')");
$ops=new Operations($db,new Access($db));$ops->user=$db->one('SELECT * FROM users WHERE id=1');$hr=new HrService($db,$ops);$checks=0;
function check(bool $ok,string $label):void{global $checks;if(!$ok)throw new RuntimeException($label);$checks++;}
function report(string $query='branch=1'):array{global $hr;return $hr->dispatch(Request::create('/api/hrd?'.$query,'GET'),'hrd',[]);}
function reject(callable $fn,int $status):void{try{$fn();throw new LogicException('Expected rejection');}catch(HttpException $e){check($e->getStatusCode()===$status,'Rejected with expected status');}}
function actor(int $id):void{global $db,$ops;$ops->user=$db->one('SELECT * FROM users WHERE id=?',[$id]);}
function fixture(int $id,int $therapist,string $end,int $price,int $discount=0,string $status='selesai',bool $paid=true,int $branch=1,?int $base=null,array $addons=[]):void{
    global $db;
    $db->run("INSERT INTO bookings(id,request_key,branch_id,customer,service_id,service_name,duration,price,discount,therapist_id,planned,block_end,room_end,kind,status,created_at,actual_end,base_price,addons) VALUES(?,?,?,'Test customer',1,'Treatment',60,?,?,?,?,?,?,'walk-in',?,?,?,?,?)",[$id,'commission-'.$id,$branch,$price,$discount,$therapist,$end,$end,$end,$status,$end,$end,$base,json_encode($addons)]);
    if($paid)$db->run("INSERT INTO payments(booking_id,method,amount,tendered,created_by,created_at) VALUES(?,'qris',?,?,1,'2026-11-26T17:00:00')",[$id,$price-$discount,$price-$discount]);
}
fixture(1,4,'2026-11-10T12:00:00',130000,10000);
fixture(2,4,'2026-11-11T12:00:00',100000,100000);
fixture(3,4,'2026-11-16T12:00:00',100002,2);
fixture(4,5,'2026-11-20T12:00:00',150000,50000,'selesai',true,1,100000,[['service_id'=>2,'name'=>'Oil Add On','unit_price'=>25000,'quantity'=>2]]);
fixture(10,4,'2026-11-20T12:00:00',500000,0,'selesai',false);
fixture(11,4,'2026-11-20T12:00:00',500000,0,'berlangsung');
fixture(12,4,'2026-11-20T12:00:00',500000,0,'dibatalkan');
fixture(13,4,'2026-12-01T12:00:00',200000,100000);
fixture(14,4,'2026-10-31T12:00:00',200000,100000);
fixture(15,6,'2026-11-20T12:00:00',200000,100000,'selesai',true,2);

$before=['bookings'=>$db->rows('SELECT * FROM bookings ORDER BY id'),'payments'=>$db->rows('SELECT * FROM payments ORDER BY id')];
$r=report();
$summaries=[];foreach($r['summaries'] as $summary)$summaries[$summary['therapist']['id']]=$summary;
$a=$summaries[4];$b=$summaries[5];$lines=array_column($a['treatments'],null,'id');
check($r['from']==='2026-11-01' && $r['to']==='2026-11-30','Current-month default period');
check($a['treatment_count']===3 && array_column($a['treatments'],'id')===[1,2,3],'Only completed paid treatments in the selected branch and completion period qualify');
check($lines[1]['basis_amount']===130000 && $lines[1]['commission']===32500,'Partial discount does not reduce 25 percent commission');
check($lines[1]['amount']===120000 && $lines[1]['base_price']===130000,'Legacy transaction retains original price and actual paid amount');
check($lines[2]['amount']===0 && $lines[2]['basis_amount']===100000 && $lines[2]['commission']===25000,'Fully discounted settled treatment still earns original-price commission');
check($lines[3]['commission_basis_points']===2850 && $lines[3]['basis_amount']===100002 && $lines[3]['commission']===28501,'Personal rate effective at completion and rounding remain correct');
check($a['basis_amount']===330002 && $a['commission']===86001,'Summary adds original transaction bases and per-treatment commissions');
check($a['attendance_days']===2 && $a['daily_allowance']===50000 && $a['fines']===7500 && $a['estimated_total']===128501,'Allowance and fines combine with corrected commission');
check($b['treatment_count']===1 && $b['basis_amount']===150000 && $b['commission']===60000,'Different therapist rate includes saved Add On prices before discount');
check($b['treatments'][0]['addon_total']===50000 && $b['treatments'][0]['base_price']===100000 && $b['treatments'][0]['amount']===100000,'Original Add On subtotal remains separate from net payment');
$filtered=report('branch=1&therapist=5');check(count($filtered['summaries'])===1 && $filtered['summaries'][0]['commission']===60000,'Therapist selector uses the same gross calculation');
check($db->rows('SELECT * FROM bookings ORDER BY id')===$before['bookings'] && $db->rows('SELECT * FROM payments ORDER BY id')===$before['payments'],'Calculating report leaves original transactions and receipts intact');
actor(3);check(report()['summaries'][0]['commission']===86001,'Manager receives corrected report');
reject(fn()=>report('branch=2'),403);actor(7);reject(fn()=>report(),403);actor(4);reject(fn()=>report(),403);actor(1);
$other=report('branch=2');check(count($other['summaries'])===1 && $other['summaries'][0]['basis_amount']===200000 && $other['summaries'][0]['commission']===50000,'Owner report remains branch-scoped');
$db->run('UPDATE services SET price=1000000 WHERE id IN (1,2)');$db->run('UPDATE branch_service_prices SET price=1000000 WHERE branch_id=1');
$changed=report();check($changed['summaries'][0]['basis_amount']===330002 && $changed['summaries'][1]['basis_amount']===150000,'Catalogue price changes do not recalculate transaction snapshots');
foreach([0,10000,130000] as $discount){
    $db->run('UPDATE bookings SET discount=? WHERE id=1',[$discount]);$db->run('UPDATE payments SET amount=?,tendered=? WHERE booking_id=1',[130000-$discount,130000-$discount]);
    $again=report('branch=1&therapist=4');$line=$again['summaries'][0]['treatments'][0];
    check($line['basis_amount']===130000 && $line['commission']===32500,'Zero, partial and full discounts have identical commission');
    check($line['amount']===130000-$discount,'Receipt amount still reflects the discount');
    check($again['summaries'][0]['commission']===86001,'Discount changes do not alter summary commission');
}
echo 'Passed '.$checks.' pre-discount commission, Add On snapshot, personal rate and report access checks ('.$db->connection['driver'].").\n";
