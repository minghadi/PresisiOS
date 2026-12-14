<?php
/** Monetary boundary cases in an in-memory database, including a fully discounted bill. */
require dirname(__DIR__).'/vendor/autoload.php';
use App\{Access,Database,Operations};
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Session\Session;
use Symfony\Component\HttpFoundation\Session\Storage\MockArraySessionStorage;

$_ENV['DATABASE_URL']=''; $_ENV['DATABASE_PATH']=':memory:';
$_ENV['APP_ENV']='test'; putenv('KAMALAYA_TEST_CLOCK=2026-12-13T11:00:00');
$db=new Database();
$db->pdo->exec("INSERT INTO branches(id,name) VALUES(1,'Test');
INSERT INTO users(id,name,email,password,role,branch_id) VALUES(1,'Kasir','cashier@example.test','!fixture','kasir',1);
INSERT INTO cash(id,branch_id,day,opening,opened_by,closer_id) VALUES(1,1,'2026-12-13',0,1,1)");
$ops=new Operations($db,new Access($db));
$ops->user=$db->one('SELECT * FROM users WHERE id=1');
$request=Request::create('/api/','POST'); $request->setSession(new Session(new MockArraySessionStorage()));
$checks=0;
function check(bool $ok,string $label): void { global $checks; if(!$ok) throw new RuntimeException($label);$checks++; }
function pay(int $id,array $payload): void {
    global $db,$ops,$request;
    $db->begin();
    try { $ops->dispatch($request,'bookings/'.$id.'/pay',$payload);$db->finish(true); }
    catch(Throwable $error){$db->finish(false);throw $error;}
}
foreach ([[0,'tunai',0],[130000,'tunai',0],[25000,'qris',0],[null,'tunai',10000]] as $index=>[$discount,$method,$prior]) {
    $id=$index+1;
    $db->run("INSERT INTO bookings(id,request_key,branch_id,customer,service_name,duration,price,discount,planned,block_end,room_end,kind,status,created_at) VALUES(?,?,1,'Test','Refleksi',60,130000,?,'2026-12-13T11:00:00','2026-12-13T12:00:00','2026-12-13T12:00:00','walk-in','selesai','2026-12-13T11:00:00')",[$id,'payment-'.$id,$prior]);
    $expected=130000-($discount??$prior);
    $payload=['method'=>$method,'tendered'=>$expected,'reference'=>'REF','verified'=>true];
    if($discount!==null)$payload['discount']=$discount;
    pay($id,$payload);
    $payment=$db->one('SELECT * FROM payments WHERE booking_id=?',[$id]);
    check($payment['amount']===$expected && $payment['tendered']===$expected,'Net amount and tendered');
    check($db->one('SELECT discount FROM bookings WHERE id=?',[$id])['discount']===($discount??$prior),'Discount persisted');
    check($payment['cash_id']===($method==='tunai'?1:null),'Cash ledger allocation');
    pay($id,$payload);
    check($db->one('SELECT count(*) n FROM payments WHERE booking_id=?',[$id])['n']===1,'Retry does not duplicate payment');
}
check($db->one('SELECT count(*) n FROM discounts')['n']===0,'Direct discounts do not create approval requests');
$db->run("INSERT INTO bookings(id,request_key,branch_id,customer,service_name,duration,price,planned,block_end,room_end,kind,created_at) VALUES(99,'rollback',1,'Test','Refleksi',60,130000,'2026-12-13T11:00:00','2026-12-13T12:00:00','2026-12-13T12:00:00','walk-in','2026-12-13T11:00:00')");
try {pay(99,['discount'=>25000,'method'=>'qris','reference'=>'REF','verified'=>false]);throw new LogicException('Unverified payment allowed');}
catch(Symfony\Component\HttpKernel\Exception\HttpException $error){check($error->getStatusCode()===400,'Unverified payment rejected');}
check($db->one('SELECT discount FROM bookings WHERE id=99')['discount']===0 && !$db->one('SELECT id FROM payments WHERE booking_id=99'),'Payment failure rolls back discount');
echo "Passed {$checks} direct-discount monetary and rollback checks.",PHP_EOL;
