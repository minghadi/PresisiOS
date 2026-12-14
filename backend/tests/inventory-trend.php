<?php
require dirname(__DIR__).'/vendor/autoload.php';
use App\{Access,Database,InventoryService,Operations};
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpKernel\Exception\HttpException;

$_ENV['DATABASE_URL']='';$_ENV['DATABASE_PATH']=':memory:';$_ENV['APP_ENV']='test';
putenv('KAMALAYA_TEST_CLOCK=2026-11-26T11:00:00');
$db=new Database();$ops=new Operations($db,new Access($db));$service=new InventoryService($db,$ops);
$db->pdo->exec("INSERT INTO branches(id,name) VALUES(1,'A'),(2,'B');
INSERT INTO users(id,name,email,password,role,branch_id) VALUES(1,'Kasir','cashier@example.test','!fixture','kasir',1),(2,'Owner','owner@example.test','!fixture','owner',NULL);
INSERT INTO inventory_items(id,branch_id,name,unit,active) VALUES(1,1,'Minyak','liter',1),(2,1,'Kosong','botol',1),(3,2,'Cabang lain','liter',1),(4,1,'Arsip','pcs',0)");
$ops->user=$db->one('SELECT * FROM users WHERE id=1');
$checks=0;
function check(bool $ok,string $label): void{global $checks;if(!$ok)throw new RuntimeException($label);$checks++;}
function trend(int $id,int $branch=1): array{global $service;return $service->dispatch(Request::create('/api/inventory/items/'.$id.'/trend?branch='.$branch),'inventory/items/'.$id.'/trend',[]);}
function denied(callable $action,int $status): void{try{$action();throw new LogicException('Expected rejection');}catch(HttpException $e){check($e->getStatusCode()===$status,'Access/not-found status');}}
$index=0;
function movement(int $item,int $branch,string $day,string $direction,int $quantity): void{
    global $db,$index;
    $db->run("INSERT INTO inventory_movements(request_key,payload_hash,branch_id,item_id,direction,quantity_milli,day,pic_id,pic_name,item_name,unit,note,created_by,created_at) VALUES(?,?,?,?,?,?,?,1,'Kasir','Snapshot','liter','',1,'2026-11-26T11:00:00')",['trend-'.++$index,'fixture',$branch,$item,$direction,$quantity,$day]);
}
movement(1,1,'2026-10-01','in',10000);movement(1,1,'2026-10-27','out',1500);
movement(1,1,'2026-10-28','in',1250);movement(1,1,'2026-11-10','out',2500);movement(1,1,'2026-11-10','in',500);movement(1,1,'2026-11-26','in',250);
movement(1,1,'2026-11-27','in',999000); // Out-of-window rows must not leak into today's balance.
movement(3,2,'2026-11-26','in',999000);movement(4,1,'2026-10-01','in',5000);
for($i=0;$i<130;$i++)movement(1,1,'2026-11-26','in',1);
$data=trend(1);
check($data['from']==='2026-10-28' && $data['to']==='2026-11-26','Exactly 30 days including today');
check(count($data['days'])===30 && count(array_unique(array_column($data['days'],'day')))===30,'One point per date');
check($data['opening_milli']===8500,'Opening balance includes all older history');
check($data['in_milli']===2130 && $data['out_milli']===2500 && $data['balance_milli']===8130,'All movements included with exact thousandths, including beyond a ledger page');
check($data['days'][0]['day']===$data['from'] && $data['days'][0]['balance_milli']===9750,'First date is included');
check($data['days'][1]['balance_milli']===9750 && $data['days'][1]['in_milli']===0,'Quiet days carry stock forward');
$tenth=array_values(array_filter($data['days'],fn($day)=>$day['day']==='2026-11-10'))[0];
check($tenth['in_milli']===500 && $tenth['out_milli']===2500 && $tenth['balance_milli']===7750,'Same-day entries aggregated');
check($data['days'][29]['in_milli']===380 && $data['days'][29]['balance_milli']===8130,'Today included; tomorrow excluded');
check(array_sum(array_column($data['days'],'in_milli'))===$data['in_milli'],'Daily incoming matches period total');
check($data['item']['unit']==='liter','Item unit retained');
$empty=trend(2);check(count($empty['days'])===30 && array_sum(array_column($empty['days'],'balance_milli'))===0,'Empty items show 30 zero points');
$archive=trend(4);check(count(array_unique(array_column($archive['days'],'balance_milli')))===1 && $archive['balance_milli']===5000,'Inactive historical items and quiet carried stock remain readable');
denied(fn()=>trend(3),404);denied(fn()=>trend(3,2),403);denied(fn()=>trend(999),404);
$db->run("INSERT INTO role_permissions(role,feature,level) VALUES('kasir','inventory',1)");
check(trend(1)['balance_milli']===8130,'Read-only inventory permission can view graph');
denied(fn()=>$service->dispatch(Request::create('/api/inventory/items','POST'),'inventory/items',[]),403);
$db->run("UPDATE role_permissions SET level=0 WHERE role='kasir' AND feature='inventory'");
denied(fn()=>trend(1),403);
$ops->user=$db->one('SELECT * FROM users WHERE id=2');check(trend(3,2)['balance_milli']===999000,'Owner can view selected authorized branch');
foreach(['2027-01-02T11:00:00'=>'2026-12-04','2028-03-01T11:00:00'=>'2028-02-01'] as $clock=>$expected){
    putenv('KAMALAYA_TEST_CLOCK='.$clock);$window=trend(2);check($window['from']===$expected && count($window['days'])===30,'Calendar window across year and leap February');
}
echo "Passed {$checks} inventory trend aggregation, date and access checks.",PHP_EOL;
