<?php
require dirname(__DIR__).'/vendor/autoload.php';
use App\{Access,AddOnService,CatalogService,CustomerService,Database,HrService,Operations};
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Session\Session;
use Symfony\Component\HttpFoundation\Session\Storage\MockArraySessionStorage;
use Symfony\Component\HttpKernel\Exception\HttpException;
$_ENV['APP_ENV']='test';$_ENV['DATABASE_URL']=getenv('KAMALAYA_TEST_DATABASE_URL') ?: '';$_ENV['DATABASE_PATH']=':memory:';putenv('KAMALAYA_TEST_CLOCK=2026-11-26T17:00:00');
$db=new Database();if($db->one('SELECT count(*) n FROM users')['n']!==0)throw new RuntimeException('Use an empty isolated test database');
$db->pdo->exec("INSERT INTO branches(id,name) VALUES(1,'A'),(2,'B');INSERT INTO users(id,name,email,password,role,branch_id,off_day,shift_start,shift_end) VALUES(1,'Owner','owner@example.test','!fixture','owner',NULL,6,'11:00','20:00'),(3,'Cashier','cashier@example.test','!fixture','kasir',1,6,'11:00','20:00'),(4,'Therapist','therapist@example.test','!fixture','terapis',1,6,'11:00','20:00');INSERT INTO services(id,name,duration,price) VALUES(1,'Treatment',60,100000);INSERT INTO branch_service_prices(branch_id,service_id,price) VALUES(1,1,100000);INSERT INTO therapist_services VALUES(4,1)");
$ops=new Operations($db,new Access($db));$ops->user=$db->one('SELECT * FROM users WHERE id=1');$catalog=new CatalogService($db,$ops);$checks=0;
function check(bool $ok,string $label):void{global $checks;if(!$ok)throw new RuntimeException($label);$checks++;}
function change(callable $fn):mixed{global $db;$db->begin();try{$v=$fn();$db->finish(true);return $v;}catch(Throwable $e){$db->finish(false);throw $e;}}
function request(string $path,?array $p=null):mixed{global $ops;$r=Request::create('/api/'.$path,$p===null?'GET':'POST');$r->setSession(new Session(new MockArraySessionStorage()));$route=explode('?',$path)[0];return $p===null?$ops->dispatch($r,$route,[]):change(fn()=>$ops->dispatch($r,$route,$p));}
function reject(callable $fn,int $status):void{try{$fn();throw new LogicException('Expected rejection');}catch(HttpException $e){check($e->getStatusCode()===$status,'Rejected with expected status');}}
function catalog(array $p):array{global $catalog;return change(fn()=>$catalog->dispatch(Request::create('/api/catalog','POST'),$p));}
function row(int $id):array{global $db;return $db->one('SELECT * FROM bookings WHERE id=?',[$id]);}
function book(string $key,string $time='11:00',array $extra=[]):array{return request('bookings',[...['request_key'=>$key,'branch_id'=>1,'customer'=>'Test customer','phone'=>'081234567890','service_id'=>1,'therapist_id'=>4,'planned'=>'2026-11-26T'.$time,'kind'=>'reservasi'],...$extra]);}
function pay(int $id,array $addons,int $discount=0,array $extra=[]):mixed{$b=row($id);$lines=AddOnService::quote($GLOBALS['db'],1,$addons,AddOnService::lines($b));$amount=($b['base_price']??$b['price'])+AddOnService::total($lines)-$discount;return request('bookings/'.$id.'/pay',['addons'=>$addons,'original_addons_version'=>$b['addons_version'],'discount'=>$discount,'original_discount'=>$b['discount'],'method'=>'tunai','tendered'=>$amount,...$extra]);}

// Simulate an existing schema and verify migration keeps original IDs and prices.
$db->run("INSERT INTO bookings(id,request_key,branch_id,customer,service_id,service_name,duration,price,therapist_id,planned,block_end,room_end,kind,status,created_at) VALUES(50,'legacy',1,'Legacy',1,'Treatment',60,100000,4,'2026-11-25T11:00:00','2026-11-25T12:00:00','2026-11-25T12:00:00','walk-in','selesai','2026-11-25T11:00:00')");
if($db->isMySql()){
    $maria=str_contains(strtolower((string)$db->pdo->getAttribute(PDO::ATTR_SERVER_VERSION)),'mariadb');
    if($maria)$db->pdo->exec('ALTER TABLE services MODIFY COLUMN duration INTEGER NOT NULL CHECK(duration IN (30,60,90,120))');
    else{
    $checksList=$db->rows("SELECT c.CONSTRAINT_NAME name,c.CHECK_CLAUSE clause_text FROM information_schema.CHECK_CONSTRAINTS c JOIN information_schema.TABLE_CONSTRAINTS t ON t.CONSTRAINT_SCHEMA=c.CONSTRAINT_SCHEMA AND t.CONSTRAINT_NAME=c.CONSTRAINT_NAME WHERE t.TABLE_SCHEMA=DATABASE() AND t.TABLE_NAME='services' AND t.CONSTRAINT_TYPE='CHECK'");
    $drop=str_contains(strtolower((string)$db->pdo->getAttribute(PDO::ATTR_SERVER_VERSION)),'mariadb')?'DROP CONSTRAINT ':'DROP CHECK ';
    foreach($checksList as $constraint)if(str_contains($constraint['clause_text'],'duration'))$db->pdo->exec('ALTER TABLE services '.$drop.'"'.$constraint['name'].'"');
    $db->pdo->exec('ALTER TABLE services ADD CONSTRAINT services_legacy_duration CHECK(duration IN (30,60,90,120))');
    }
}else{
    $sql=$db->one("SELECT sql FROM sqlite_master WHERE name='services'")['sql'];$sql=str_replace('CHECK(duration IN (0,30,60,90,120))','CHECK(duration IN (30,60,90,120))',$sql);$sql=preg_replace('/^CREATE TABLE\s+(?:IF NOT EXISTS\s+)?["`]?services["`]?/i','CREATE TABLE services_legacy_fixture',$sql);
    $columns=implode(',',array_map(fn($c)=>'"'.$c['name'].'"',$db->rows('PRAGMA table_info(services)')));
    $db->pdo->exec('PRAGMA foreign_keys=OFF');$db->pdo->exec($sql);$db->pdo->exec('INSERT INTO services_legacy_fixture('.$columns.') SELECT '.$columns.' FROM services');$db->pdo->exec('DROP TABLE services;ALTER TABLE services_legacy_fixture RENAME TO services');$db->pdo->exec('PRAGMA foreign_keys=ON');
}
foreach(['addons','base_price','addons_version'] as $column)$db->pdo->exec('ALTER TABLE bookings DROP COLUMN '.$column);
$before=$db->one('SELECT service_id,service_name,duration,price,planned,block_end FROM bookings WHERE id=50');$db->ensureAddOns();$db->ensureAddOns();
check($db->one('SELECT service_id,service_name,duration,price,planned,block_end FROM bookings WHERE id=50')===$before,'Existing booking values survive repeated migration');
check(row(50)['addons']==='[]' && row(50)['base_price']===null && row(50)['addons_version']===1,'Legacy bookings gain empty Add On snapshots');

$oil=catalog(['action'=>'create','branch_id'=>1,'kind'=>'service','name'=>'Oil Add On','duration'=>0,'price'=>25000,'active'=>true])['id'];
$pack=catalog(['action'=>'create','branch_id'=>1,'kind'=>'service','name'=>'Warm Pack','duration'=>0,'price'=>15000,'active'=>true])['id'];
check(CatalogService::offer($db,1,$oil)['duration']===0,'Catalogue supports duration-free Add On');
$state=request('state?branch=1&day=2026-11-26');check(array_column($state['services'],'id')===[1] && count($state['addons'])===2,'Add Ons are separate from scheduled treatment choices');
reject(fn()=>book('standalone','11:00',['service_id'=>$oil]),400);
foreach([[['service_id'=>1]], [['service_id'=>$oil,'quantity'=>0]], [['service_id'=>$oil,'quantity'=>1.5]], [['service_id'=>$oil],['service_id'=>$oil]], [['service_id'=>999999]], 'invalid'] as $input)reject(fn()=>book('bad-'.bin2hex(random_bytes(3)),'11:00',['addons'=>$input]),is_array($input) && isset($input[0]['service_id']) && in_array($input[0]['service_id'],[1,999999],true)?409:400);
$id=book('with-addons','11:00',['addons'=>[['service_id'=>$oil,'quantity'=>1,'unit_price'=>1,'name'=>'Client override']]])['id'];$booking=row($id);$lines=AddOnService::lines($booking);
check($booking['price']===125000 && $booking['base_price']===100000 && $lines[0]['unit_price']===25000 && $lines[0]['name']==='Oil Add On','Price and name come from branch catalogue, never client overrides');
check($booking['duration']===60 && $booking['block_end']==='2026-11-26T12:15:00','Add On does not extend treatment or reservation buffer');
check($booking['addons_version']===2,'Initial Add On selection has a revision');
check(book('with-addons','11:00',['addons'=>[['service_id'=>$oil,'quantity'=>1]]])['id']===$id,'Booking retry preserves the same Add On selection');
reject(fn()=>book('with-addons','11:00',['addons'=>[['service_id'=>$oil,'quantity'=>2]]]),409);
$baseOffer=CatalogService::offer($db,1,1);catalog(['action'=>'edit','branch_id'=>1,...$baseOffer,'price'=>120000,'active'=>true]);
$offer=CatalogService::offer($db,1,$oil);catalog(['action'=>'edit','branch_id'=>1,...$offer,'price'=>35000,'active'=>true]);
check(AddOnService::quote($db,1,[['service_id'=>$oil,'quantity'=>2]],$lines)[0]['unit_price']===25000,'Existing Add On price remains a transaction snapshot');
$db->run("INSERT INTO cash(branch_id,day,opening,opened_by,closer_id) VALUES(1,'2026-11-26',0,1,3)");
$old=row($id);reject(fn()=>pay($id,[['service_id'=>$oil],['service_id'=>$pack,'quantity'=>2]],5000,['tendered'=>1]),400);check(row($id)===$old && !$db->one('SELECT id FROM payments WHERE booking_id=?',[$id]),'Failed payment rolls back Add Ons, total, revision and payment');
reject(fn()=>pay($id,[['service_id'=>$oil],['service_id'=>$pack]],0,['original_addons_version'=>1]),409);
pay($id,[['service_id'=>$oil],['service_id'=>$pack,'quantity'=>2]],5000);$booking=row($id);
check($booking['price']===155000 && $booking['discount']===5000 && $db->one('SELECT amount FROM payments WHERE booking_id=?',[$id])['amount']===150000,'Payment includes saved/new Add Ons and direct discount');
check($booking['duration']===60 && $booking['block_end']===$old['block_end'],'Adding Add Ons at payment does not change allocation');
pay($id,[['service_id'=>$oil],['service_id'=>$pack,'quantity'=>2]],5000);check($db->one('SELECT count(*) n FROM payments WHERE booking_id=?',[$id])['n']===1,'Retry does not duplicate payment');
reject(fn()=>pay($id,[['service_id'=>$oil]],5000),409);
$db->run("UPDATE bookings SET status='selesai',actual_end='2026-11-26T12:00:00' WHERE id=?",[$id]);
$report=(new HrService($db,$ops))->dispatch(Request::create('/api/hrd?branch=1&from=2026-11-01&to=2026-11-30','GET'),'hrd',[]);$summary=array_values(array_filter($report['summaries'],fn($s)=>$s['therapist']['id']===4))[0];
check($summary['basis_amount']===155000 && $summary['commission']===38750 && $summary['treatment_count']===1,'Add On participates in therapist commission before discount without increasing treatment count');
check($summary['treatments'][0]['basis_amount']===155000 && $summary['treatments'][0]['amount']===150000,'Commission basis and collected payment remain separate amounts');
$profile=(new CustomerService($db,$ops))->dispatch(Request::create('/api/customers/'.$booking['customer_id'],'GET'),'customers/'.$booking['customer_id'],[]);check(count($profile['visits'][0]['addons'])===2 && $profile['visits'][0]['total']===150000,'Customer history shows Add On snapshots and the complete paid bill');
$csv=request('export?branch=1')->getContent();check(str_contains($csv,'Oil Add On x1 @25000') && str_contains($csv,'Warm Pack x2 @15000') && str_contains($csv,'addon_total'),'CSV includes Add On itemization');
$state=request('state?branch=1&day=2026-11-26');check($state['cash'][0]['calculated']===150000,'Cash totals include Add On payments');
$unpaid=book('remove-before-payment','12:30',['addons'=>[['service_id'=>$oil,'quantity'=>1]]])['id'];
$offer=CatalogService::offer($db,1,$oil);catalog(['action'=>'edit','branch_id'=>1,...$offer,'price'=>35000,'active'=>false]);
reject(fn()=>book('inactive-addon','14:00',['addons'=>[['service_id'=>$oil,'quantity'=>1]]]),409);
reject(fn()=>pay($unpaid,[['service_id'=>$oil,'quantity'=>2]]),409);
check(AddOnService::quote($db,1,[['service_id'=>$oil,'quantity'=>1]],AddOnService::lines(row($unpaid)))[0]['unit_price']===35000,'Saved inactive Add On remains available at its original price');
pay($unpaid,[]);check(row($unpaid)['price']===120000 && AddOnService::lines(row($unpaid))===[],'Removing Add On before payment restores the primary treatment subtotal');
$huge=catalog(['action'=>'create','branch_id'=>1,'kind'=>'service','name'=>'Limit Add On','duration'=>0,'price'=>1000000000,'active'=>true])['id'];
reject(fn()=>book('gross-limit','14:00',['addons'=>[['service_id'=>$huge,'quantity'=>1]]]),400);
echo 'Passed '.$checks.' Add On catalogue, legacy migration, booking, payment, commission and snapshot checks ('.$db->connection['driver'].").\n";
