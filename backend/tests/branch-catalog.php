<?php
/** Branch prices, transaction snapshots, permissions and raster logo attributes. */
require dirname(__DIR__).'/vendor/autoload.php';
use App\{Access,BranchService,CatalogService,Database,Operations};
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Session\Session;
use Symfony\Component\HttpFoundation\Session\Storage\MockArraySessionStorage;
use Symfony\Component\HttpKernel\Exception\HttpException;

$_ENV['APP_ENV']='test';$_ENV['DATABASE_URL']=getenv('KAMALAYA_TEST_DATABASE_URL') ?: '';$_ENV['DATABASE_PATH']=':memory:';
putenv('KAMALAYA_TEST_CLOCK=2026-11-26T11:00:00');
$db=new Database();$ops=new Operations($db,new Access($db));$catalog=new CatalogService($db,$ops);$branches=new BranchService($db,$ops);
if($db->one('SELECT count(*) n FROM users')['n']!==0)throw new RuntimeException('Use an empty isolated test database.');
$db->run("INSERT INTO branches(id,name) VALUES(1,'Surabaya'),(2,'Sidoarjo')");
$db->run("INSERT INTO users(id,name,email,password,role,branch_id) VALUES(1,'Owner','owner@example.test','!fixture','owner',NULL),(2,'Manager','manager@example.test','!fixture','manager',1),(3,'Kasir','cashier@example.test','!fixture','kasir',1),(4,'Terapis A','a@example.test','!fixture','terapis',1),(5,'Terapis B','b@example.test','!fixture','terapis',2)");
$db->run("INSERT INTO services(id,name,duration,price) VALUES(1,'Refleksi',60,130000),(2,'Aroma',60,150000)");
$db->run("INSERT INTO products(id,name,price) VALUES(1,'Minyak',75000)");
$db->run('INSERT INTO therapist_services VALUES(4,1),(5,1)');
$ops->user=$db->one('SELECT * FROM users WHERE id=1');$checks=0;
function check(bool $ok,string $label): void{global $checks;if(!$ok)throw new RuntimeException($label);$checks++;}
function change(callable $action): mixed{global $db;$db->begin();try{$result=$action();$db->finish(true);return $result;}catch(Throwable $e){$db->finish(false);throw $e;}}
function rejected(callable $action,int $status): void{try{change($action);throw new LogicException('Expected rejection');}catch(HttpException $e){check($e->getStatusCode()===$status,'Rejected with expected status');}}
function writeCatalog(array $p): array{global $catalog;return change(fn()=>$catalog->dispatch(Request::create('/api/catalog','POST'),$p));}
function item(int $branch,int $id=1,string $kind='service'): ?array{global $db;return CatalogService::offer($db,$branch,$id,$kind);}
function requestFor(string $path,string $method='GET'): Request{$r=Request::create('/api/'.$path,$method);$r->setSession(new Session(new MockArraySessionStorage()));return $r;}
check(item(1)['price']===130000 && item(2)['price']===130000,'Existing price preserved in both branches');
$initialA=item(1);writeCatalog(['action'=>'edit','branch_id'=>1,...$initialA,'price'=>120000,'active'=>true]);
check(item(1)['price']===120000 && item(2)['price']===130000,'Branch A override does not change B');
rejected(fn()=>$catalog->dispatch(requestFor('catalog','POST'),['action'=>'edit','branch_id'=>1,...$initialA,'price'=>1,'active'=>true]),409);
writeCatalog(['action'=>'edit','branch_id'=>2,...item(2),'price'=>165000,'active'=>true]);
check(item(1)['price']===120000 && item(2)['price']===165000,'Independent branch revisions and prices');
check($db->one('SELECT price FROM services WHERE id=1')['price']===130000,'Shared definition price retained as migration fallback');
writeCatalog(['action'=>'edit','branch_id'=>1,...item(1,1,'product'),'price'=>80000,'active'=>true]);
writeCatalog(['action'=>'edit','branch_id'=>2,...item(2,1,'product'),'price'=>70000,'active'=>true]);
check(item(1,1,'product')['price']===80000 && item(2,1,'product')['price']===70000 && item(1)['price']===120000,'Product and service prices isolated by branch and kind');
$definition=['action'=>'create','kind'=>'service','name'=>'Exclusive','duration'=>30,'price'=>90000,'active'=>true];
$new=writeCatalog($definition+['branch_id'=>1]);
check(item(1,$new['id'])['active']===1 && item(2,$new['id'])['active']===0,'New offer enabled only in selected branch');
rejected(fn()=>$catalog->dispatch(requestFor('catalog','POST'),$definition+['branch_id'=>1]),409);
$same=writeCatalog([...$definition,'branch_id'=>2,'price'=>110000]);
check($same['id']===$new['id'] && item(1,$same['id'])['price']===90000 && item(2,$same['id'])['price']===110000,'Another branch can offer the same canonical service at its own price');
$booking=['customer'=>'Test customer','service_id'=>1,'planned'=>'2026-11-27T11:00','kind'=>'walk-in','price'=>1];
$a=change(fn()=>$ops->dispatch(requestFor('bookings','POST'),'bookings',[...$booking,'request_key'=>'branch-a','branch_id'=>1,'therapist_id'=>4]));
$b=change(fn()=>$ops->dispatch(requestFor('bookings','POST'),'bookings',[...$booking,'request_key'=>'branch-b','branch_id'=>2,'therapist_id'=>5]));
check($db->one('SELECT price FROM bookings WHERE id=?',[$a['id']])['price']===120000 && $db->one('SELECT price FROM bookings WHERE id=?',[$b['id']])['price']===165000,'Reservations snapshot server-side branch price and ignore forged client price');
writeCatalog(['action'=>'edit','branch_id'=>1,...item(1),'price'=>125000,'active'=>true]);
check($db->one('SELECT price FROM bookings WHERE id=?',[$a['id']])['price']===120000,'Existing booking price remains unchanged');
writeCatalog(['action'=>'delete','branch_id'=>1,...item(1)]);
check(item(1)===null && item(2)['price']===165000,'Removing an offer affects only its branch');
rejected(fn()=>$ops->dispatch(requestFor('bookings','POST'),'bookings',[...$booking,'request_key'=>'deleted-offer','branch_id'=>1,'planned'=>'2026-11-27T13:00']),400);
$restored=writeCatalog(['action'=>'create','branch_id'=>1,'kind'=>'service','name'=>'Refleksi','duration'=>60,'price'=>128000,'active'=>true]);
check($restored['id']===1 && item(1)['price']===128000,'Restoring a branch offer keeps therapist assignment ID');
writeCatalog(['action'=>'delete','branch_id'=>1,...item(1,1,'product')]);
check(item(1,1,'product')===null && item(2,1,'product')['price']===70000,'Product removal isolated');
$db->run("INSERT INTO role_permissions(role,feature,level) VALUES('manager','catalog',2)");$ops->user=$db->one('SELECT * FROM users WHERE id=2');
rejected(fn()=>$catalog->dispatch(Request::create('/api/catalog?branch=2'),[]),403);
rejected(fn()=>$catalog->dispatch(requestFor('catalog','POST'),['action'=>'edit','branch_id'=>2,...item(2),'price'=>1,'active'=>true]),403);
writeCatalog(['action'=>'edit','branch_id'=>1,...item(1),'price'=>129000,'active'=>true]);check(item(1)['price']===129000 && item(2)['price']===165000,'Scoped manager can set own branch price');
rejected(fn()=>$catalog->dispatch(requestFor('catalog','POST'),['action'=>'edit','branch_id'=>1,...item(1),'name'=>'Changed globally','active'=>true]),403);
rejected(fn()=>$branches->save(1,['name'=>'Surabaya','version'=>1]),403);
$db->run("INSERT INTO role_permissions(role,feature,level) VALUES('manager','branches',2)");
$png=file_get_contents(dirname(__DIR__,2).'/frontend/public/logo.png');$uri='data:image/png;base64,'.base64_encode($png);
$saved=change(fn()=>$branches->save(1,['name'=>'Surabaya','version'=>1,'logo_data'=>$uri]));
check($saved['branch']['has_logo'] && $saved['branch']['version']===2,'Logo attribute saved with revision');
check(!BranchService::listing($db,2)[0]['has_logo'],'Other branch logo unchanged');
check(!array_key_exists('logo_data',$saved['branch']) && !str_contains(json_encode(BranchService::listing($db)),'data:image'),'Branch metadata does not repeat full image payload');
$ops->user=$db->one('SELECT * FROM users WHERE id=3');
$image=$branches->dispatch(requestFor('branches/1/logo'),'branches/1/logo',[]);
check($image->getContent()===$png && $image->headers->get('Content-Type')==='image/png','Cashier can read exact own-branch logo without branch-edit access');
rejected(fn()=>$branches->dispatch(requestFor('branches/2/logo'),'branches/2/logo',[]),403);
$ops->user=$db->one('SELECT * FROM users WHERE id=2');
rejected(fn()=>$branches->save(2,['name'=>'Other','version'=>1,'logo_data'=>$uri]),403);
rejected(fn()=>$branches->save(1,['name'=>'Surabaya','version'=>1,'logo_data'=>null]),409);
foreach(['data:image/svg+xml;base64,'.base64_encode('<svg/>'),'data:image/png;base64,'.base64_encode('fake'),'data:image/jpeg;base64,'.base64_encode($png),'data:image/png;base64,'.base64_encode(str_repeat('a',2097153))] as $bad)rejected(fn()=>$branches->save(1,['name'=>'Surabaya','version'=>2,'logo_data'=>$bad]),400);
$jpg=file_get_contents(dirname(__DIR__,2).'/frontend/public/voucher-logo-gold.jpg');
$next=change(fn()=>$branches->save(1,['name'=>'Surabaya baru','version'=>2,'logo_data'=>'data:image/jpeg;base64,'.base64_encode($jpg)]));
check($next['branch']['version']===3 && $next['branch']['name']==='Surabaya baru','Name and replacement logo saved atomically');
check($branches->dispatch(requestFor('branches/1/logo'),'branches/1/logo',[])->getContent()===$jpg,'Replacement JPEG served exactly');
$reset=change(fn()=>$branches->save(1,['name'=>'Surabaya baru','version'=>3,'logo_data'=>null]));
check(!$reset['branch']['has_logo'] && $reset['branch']['logo_url']==='/logo.png','Logo removal restores original default');
$audit=$db->one("SELECT * FROM audit WHERE action='Cabang diperbarui' ORDER BY id DESC LIMIT 1");
check($audit['user_id']===2 && $audit['branch_id']===1 && !str_contains($audit['details'],'base64') && str_contains($audit['details'],'logo_sha256'),'Logo audit records actor and before/after fingerprints without image duplication');
$db->run("INSERT INTO role_permissions(role,feature,level) VALUES('kasir','catalog',1)");$ops->user=$db->one('SELECT * FROM users WHERE id=3');
check(count($catalog->dispatch(Request::create('/api/catalog?branch=1'),[])['items'])===3,'Read-only branch catalogue available');
rejected(fn()=>$catalog->dispatch(requestFor('catalog','POST'),['action'=>'create']),403);
$ops->user=$db->one('SELECT * FROM users WHERE id=1');
$big=file_get_contents(dirname(__DIR__,2).'/frontend/public/voucher-spa-background.png');
change(fn()=>$branches->save(1,['name'=>'Surabaya baru','version'=>4,'logo_data'=>'data:image/png;base64,'.base64_encode($big)]));
check($db->one('SELECT count(*) n FROM branch_logo_chunks WHERE branch_id=1')['n']>1,'Large logos stored in bounded packets');
check($branches->dispatch(requestFor('branches/1/logo'),'branches/1/logo',[])->getContent()===$big,'Large logo served without loss');
rejected(fn()=>$branches->save(1,['name'=>'Surabaya baru','version'=>5,'logo_data'=>'data:image/png;base64,ZmFrZQ==']),400);
check($branches->dispatch(requestFor('branches/1/logo'),'branches/1/logo',[])->getContent()===$big,'Invalid replacement preserves stored image');
echo "Passed {$checks} branch catalogue, reservation snapshot, logo and access checks (".$db->connection['driver'].").",PHP_EOL;
