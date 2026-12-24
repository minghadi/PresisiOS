<?php
/** Pending treatments survive cash closing; yesterday's bills use today's ledger. */
require dirname(__DIR__).'/vendor/autoload.php';
use App\{Access,Database,Operations};
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Session\Session;
use Symfony\Component\HttpFoundation\Session\Storage\MockArraySessionStorage;
use Symfony\Component\HttpKernel\Exception\HttpException;

$url=getenv('KAMALAYA_TEST_DATABASE_URL') ?: '';
if($url){
    $settings=parse_url($url);
    if(($settings['scheme'] ?? '')!=='mysql' || !in_array($settings['host'] ?? '',['localhost','127.0.0.1'],true) || !preg_match('#^/(?:test_presisios_|presisios_test_|kamalaya_test_)[a-z0-9_]+$#D',$settings['path'] ?? ''))throw new RuntimeException('Only an isolated loopback test database is allowed');
}
$_ENV['APP_ENV']='test';$_ENV['DATABASE_URL']=$url;$_ENV['DATABASE_PATH']=':memory:';
putenv('KAMALAYA_TEST_CLOCK=2026-11-25T19:30:00');
$db=new Database();if($db->one('SELECT count(*) n FROM users')['n']!==0)throw new RuntimeException('Use an empty test database');
$db->pdo->exec("INSERT INTO branches(id,name) VALUES(1,'A'),(2,'B');
INSERT INTO users(id,name,email,password,role,branch_id) VALUES(1,'Owner','owner@example.test','!fixture','owner',NULL),(3,'Cashier','cashier@example.test','!fixture','kasir',1),(4,'Therapist','therapist@example.test','!fixture','terapis',1),(5,'Other cashier','other@example.test','!fixture','kasir',1),(6,'Branch B cashier','branch-b@example.test','!fixture','kasir',2),(7,'OB','ob@example.test','!fixture','ob',1);
INSERT INTO services(id,name,duration,price) VALUES(1,'Treatment',60,100000)");
$ops=new Operations($db,new Access($db));$ops->user=$db->one('SELECT * FROM users WHERE id=3');$checks=0;
function check(bool $ok,string $label):void{global $checks;if(!$ok)throw new RuntimeException($label);$checks++;}
function call(string $path,?array $payload=null):mixed{
    global $db,$ops;
    $r=Request::create('/api/'.$path,$payload===null?'GET':'POST');$r->setSession(new Session(new MockArraySessionStorage()));
    if($payload===null)return $ops->dispatch($r,explode('?',$path)[0],[]);
    $db->begin();try{$result=$ops->dispatch($r,$path,$payload);$db->finish(true);return $result;}catch(Throwable $e){$db->finish(false);throw $e;}
}
function reject(callable $fn,int $status):void{try{$fn();throw new LogicException('Expected rejection');}catch(HttpException $e){check($e->getStatusCode()===$status,'Rejected with expected status');}}
function actor(int $id):void{global $db,$ops;$ops->user=$db->one('SELECT * FROM users WHERE id=?',[$id]);}
function booking(int $id,string $status='berlangsung',string $day='2026-11-25',int $branch=1):void{
    global $db;
    $db->run("INSERT INTO bookings(id,request_key,branch_id,customer,service_id,service_name,duration,price,therapist_id,planned,block_end,room_end,kind,status,created_at) VALUES(?,?,?,'Test customer',1,'Treatment',60,100000,4,?,?,?,'walk-in',?,?)",[$id,'rollover-'.$id,$branch,$day.'T18:00:00',$day.'T19:00:00',$day.'T19:00:00',$status,$day.'T18:00:00']);
}
function close(array $extra=[]):mixed{return call('cash',['action'=>'close','branch_id'=>1,'actual'=>250000,...$extra]);}

call('cash',['action'=>'open','branch_id'=>1,'opening'=>150000,'closer_id'=>3]);
$yesterdayCash=$db->one('SELECT * FROM cash WHERE closed_at IS NULL');
booking(1);booking(2);booking(3,'menunggu');booking(4,'selesai');booking(5,'dibatalkan');booking(6,'menunggu','2026-11-27');booking(7,'berlangsung','2026-11-25',2);
call('bookings/2/pay',['method'=>'tunai','tendered'=>100000]);
putenv('KAMALAYA_TEST_CLOCK=2026-11-26T10:00:00');
$state=call('state?branch=1&day=2026-11-26');
check($state['cash'][0]['pending']===['active_treatments'=>2,'unpaid_bookings'=>3],'Warning counts include old active/finished/waiting bills, exclude cancelled/future/other branch');
$before=$db->rows('SELECT id,status,planned,price,discount FROM bookings ORDER BY id');
$auditCount=$db->one('SELECT count(*) n FROM audit')['n'];
foreach([null,false,'true',1] as $confirmation)reject(fn()=>close(['confirm_pending'=>$confirmation]),409);
check($db->one('SELECT closed_at FROM cash WHERE id=?',[$yesterdayCash['id']])['closed_at']===null && $db->one('SELECT count(*) n FROM audit')['n']===$auditCount,'Unconfirmed closing changes neither session nor audit');
actor(5);reject(fn()=>close(['confirm_pending'=>true]),403);
actor(6);reject(fn()=>close(['confirm_pending'=>true]),403);
actor(7);reject(fn()=>close(['confirm_pending'=>true]),403);
actor(3);reject(fn()=>close(['confirm_pending'=>true,'actual'=>249999]),400);
check($db->one('SELECT closed_at FROM cash WHERE id=?',[$yesterdayCash['id']])['closed_at']===null,'A cash discrepancy still needs a reason');
close(['confirm_pending'=>true]);
$closed=$db->one('SELECT * FROM cash WHERE id=?',[$yesterdayCash['id']]);
check($closed['day']==='2026-11-25' && $closed['closed_at']==='2026-11-26T10:00:00' && $closed['actual']===250000 && $closed['expected']===250000,'Yesterday session closes with pending treatment after explicit confirmation');
check($db->rows('SELECT id,status,planned,price,discount FROM bookings ORDER BY id')===$before,'Closing preserves all treatment status, schedule and bills');
$audit=$db->one("SELECT * FROM audit WHERE action='Kas: close' ORDER BY id DESC LIMIT 1");$details=json_decode($audit['details'],true);
check($audit['user_id']===3 && $details['confirm_pending']===true && $details['cash_id']===$yesterdayCash['id'] && $details['pending']===$state['cash'][0]['pending'],'Closing audit records cashier, confirmation, session and remaining counts');
call('cash',['action'=>'open','branch_id'=>1,'opening'=>10000,'closer_id'=>3]);
$todayCash=$db->one('SELECT * FROM cash WHERE closed_at IS NULL');
check($todayCash['day']==='2026-11-26' && $todayCash['id']!==$yesterdayCash['id'],'Today session opens while old bills and treatments remain');
$state=call('state?branch=1&day=2026-11-26');
check(count(array_intersect([1,3,4],array_column($state['bookings'],'id')))===3,'POS state carries unpaid previous-day reservations');
call('bookings/1/pay',['method'=>'tunai','tendered'=>100000,'discount'=>5000]);
$payment=$db->one('SELECT * FROM payments WHERE booking_id=1');
check($payment['cash_id']===$todayCash['id'] && $payment['amount']===95000 && $payment['created_at']==='2026-11-26T10:00:00','Yesterday active unpaid reservation is paid into today session and timestamp');
check($db->one('SELECT status,planned FROM bookings WHERE id=1')===['status'=>'berlangsung','planned'=>'2026-11-25T18:00:00'],'Payment preserves old booking date and active status');
call('bookings/1/pay',['method'=>'tunai','tendered'=>100000,'discount'=>5000]);
check($db->one('SELECT count(*) n FROM payments WHERE booking_id=1')['n']===1,'Payment retry does not duplicate receipts');
call('bookings/3/pay',['method'=>'qris','reference'=>'TEST-QRIS','verified'=>true]);
$nonCash=$db->one('SELECT * FROM payments WHERE booking_id=3');
check($nonCash['cash_id']===null && $nonCash['created_at']==='2026-11-26T10:00:00','Non-cash payment for old bill uses today date without increasing physical cash');
$state=call('state?branch=1&day=2026-11-26');$sessions=array_column($state['cash'],null,'id');
check($sessions[$todayCash['id']]['calculated']===105000 && $sessions[$yesterdayCash['id']]['calculated']===250000 && $sessions[$yesterdayCash['id']]['expected']===250000,'New receipts increase only current cash; old closing totals remain fixed');
check(count($state['payments'])===2 && array_sum(array_column($state['payments'],'amount'))===195000,'Daily receipts include previous-day bookings by payment date');
$oldState=call('state?branch=1&day=2026-11-25');
check(count($oldState['payments'])===1 && $oldState['payments'][0]['amount']===100000,'Yesterday receipts exclude payments received today');
reject(fn()=>close(['actual'=>105000]),409);
actor(1);close(['actual'=>105000,'confirm_pending'=>true]);
check($db->one('SELECT status FROM bookings WHERE id=1')['status']==='berlangsung','Owner can confirm closing without completing an active treatment');
call('cash',['action'=>'open','branch_id'=>1,'opening'=>0,'closer_id'=>3]);
$db->run("UPDATE bookings SET status='selesai' WHERE id IN (1,2)");
$db->run("UPDATE bookings SET status='dibatalkan' WHERE id=4");
$state=call('state?branch=1&day=2026-11-26');
check($state['cash'][0]['pending']===['active_treatments'=>0,'unpaid_bookings'=>0],'Only future bookings and another branch do not trigger closing warning');
close(['actual'=>0]);
check($db->one('SELECT count(*) n FROM cash WHERE closed_at IS NULL')['n']===0,'Normal closing remains available when no work is pending');
echo 'Passed '.$checks.' cash rollover, confirmation, access, audit and prior-day payment checks ('.$db->connection['driver'].").\n";
