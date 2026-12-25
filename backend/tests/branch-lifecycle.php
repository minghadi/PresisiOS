<?php
/** Run only against in-memory SQLite or an empty dedicated MySQL test database. */
require dirname(__DIR__).'/vendor/autoload.php';
use App\{Access,BranchService,CatalogService,Database,Operations};
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Session\Session;
use Symfony\Component\HttpFoundation\Session\Storage\MockArraySessionStorage;
use Symfony\Component\HttpKernel\Exception\HttpException;
$_ENV['APP_ENV']='test';$_ENV['DATABASE_URL']=getenv('KAMALAYA_TEST_DATABASE_URL') ?: '';$_ENV['DATABASE_PATH']=':memory:';
putenv('KAMALAYA_TEST_CLOCK=2026-11-26T11:00:00');
$db=new Database();if($db->one('SELECT count(*) n FROM users')['n']!==0)throw new RuntimeException('Use an empty isolated test database');
$db->run("INSERT INTO branches(id,name) VALUES(1,'A'),(2,'B')");
$db->run("INSERT INTO users(id,name,email,password,role,branch_id) VALUES(1,'Owner','owner@example.test','!fixture','owner',NULL),(2,'Manager','manager@example.test','!fixture','manager',2)");
$db->run("INSERT INTO services(id,name,duration,price) VALUES(1,'Refleksi',60,130000)");
$ops=new Operations($db,new Access($db));$ops->user=$db->one('SELECT * FROM users WHERE id=1');$service=new BranchService($db,$ops);$checks=0;
function check(bool $ok,string $label):void{global $checks;if(!$ok)throw new RuntimeException($label);$checks++;}
function change(callable $action):mixed{global $db;$db->begin();try{$result=$action();$db->finish(true);return $result;}catch(Throwable $e){$db->finish(false);throw $e;}}
function reject(callable $action,int $code):void{try{change($action);throw new LogicException('Expected rejection');}catch(HttpException $e){check($e->getStatusCode()===$code,'Expected rejection '.$code);}}
function request(string $path):Request{$r=Request::create('/api/'.$path);$r->setSession(new Session(new MockArraySessionStorage()));return $r;}
function deleteBranch(int $id,int $version=1,string $confirmation='HAPUS'):array{global $service;return change(fn()=>$service->delete($id,['version'=>$version,'confirmation'=>$confirmation,'permanent'=>true]));}
$logo='data:image/png;base64,iVBORw0KGgoAAAANSUhEUgAAAAEAAAABCAQAAAC1HAwCAAAAC0lEQVR42mP8/x8AAwMCAO+/l1sAAAAASUVORK5CYII=';
$created=change(fn()=>$service->create(['name'=>'C','logo_data'=>$logo]))['branch'];$id=$created['id'];
check($created['name']==='C' && $created['timezone']==='Asia/Jakarta' && $created['has_logo'],'New branch with logo');
check(count(BranchService::listing($db))===3 && CatalogService::offer($db,$id,1)['price']===130000,'New branch appears with fallback prices');
reject(fn()=>$service->create(['name'=>' c ']),409);
reject(fn()=>$service->create(['name'=>'']),400);
reject(fn()=>$service->create(['name'=>'Invalid image','logo_data'=>'data:image/png;base64,ZmFrZQ==']),400);
check($db->one('SELECT count(*) n FROM branches')['n']===3,'Invalid creation rolls back entirely');
$ops->user=$db->one('SELECT * FROM users WHERE id=2');
reject(fn()=>$service->create(['name'=>'Forbidden']),403);
reject(fn()=>$service->delete($id,['version'=>$created['version'],'confirmation'=>'HAPUS','permanent'=>true]),403);
$db->run("INSERT INTO role_permissions VALUES('manager','branches',2)");
reject(fn()=>$service->create(['name'=>'Cross-scope creation']),403);
reject(fn()=>$service->delete($id,['version'=>$created['version'],'confirmation'=>'HAPUS','permanent'=>true]),403);
$ops->user=$db->one('SELECT * FROM users WHERE id=1');
$auditCount=$db->one('SELECT count(*) n FROM audit')['n'];
reject(fn()=>$service->delete($id,['version'=>$created['version'],'confirmation'=>'HAPUS']),409);
foreach(['','hapus','Hapus',' HAPUS','HAPUS ',null,123] as $confirmation)reject(fn()=>$service->delete($id,['version'=>$created['version'],'confirmation'=>$confirmation,'permanent'=>true]),400);
reject(fn()=>$service->delete($id,['version'=>0,'confirmation'=>'HAPUS','permanent'=>true]),409);
check($db->one('SELECT count(*) n FROM audit')['n']===$auditCount && $db->one('SELECT deleted_at FROM branches WHERE id=?',[$id])['deleted_at']===null,'Failed confirmation leaves data and audit unchanged');
$db->run('INSERT INTO branch_service_prices VALUES(?,?,125000,1,1,NULL)',[$id,1]);
$db->run('INSERT INTO customers(branch_id,name,name_key,created_at) VALUES(?,?,?,?)',[$id,'Historical customer','historical customer',Database::stamp()]);
$db->run("INSERT INTO users(id,name,email,password,role,branch_id,active) VALUES(3,'Inactive C','c@example.test','!fixture','kasir',?,0),(4,'Inactive A','a@example.test','!fixture','kasir',1,0)",[$id]);
$db->run('INSERT INTO login_attempts("key",count,since) VALUES(?,1,1),(?,1,1)',['127.0.0.1:c@example.test','127.0.0.1:a@example.test']);
$db->run("INSERT INTO products(id,name,price) VALUES(1,'Shared product',75000)");
$db->run('INSERT INTO branch_product_prices VALUES(?,1,50000,1,1,NULL)',[$id]);
$db->run("INSERT INTO customers(id,branch_id,name,name_key,created_at) VALUES(2,1,'Other customer','other customer','2026-11-26T11:00:00')");
foreach([[$id,3,1], [1,4,2]] as [$bid,$uid,$row]){
    $db->run("INSERT INTO cash(id,branch_id,day,opening,opened_by,closer_id,closed_at) VALUES(?,?,'2026-11-26',100000,1,1,'2026-11-26T20:00:00')",[$row,$bid]);
    $db->run("INSERT INTO rooms(id,branch_id,name) VALUES(?,?,'Historical room')",[$row,$bid]);
    $db->run("INSERT INTO bookings(id,request_key,branch_id,customer,customer_id,service_id,service_name,duration,price,therapist_id,room_id,planned,block_end,room_end,kind,status,created_by,created_at) VALUES(?,?,?,'Customer',?,1,'Refleksi',60,130000,?,?,'2026-11-26T11:00','2026-11-26T12:00','2026-11-26T12:00','reservasi','selesai',1,'2026-11-26T11:00:00')",[$row,'booking-'.$row,$bid,$row,$uid,$row]);
    $db->run("INSERT INTO payments(id,booking_id,method,amount,tendered,cash_id,created_by,created_at) VALUES(?,?,'tunai',130000,130000,?,1,'2026-11-26T12:00:00')",[$row,$row,$row]);
    $db->run("INSERT INTO discounts(id,booking_id,amount,reason,state,requested_by,decided_by,created_at) VALUES(?,?,1000,'Old discount','disetujui',1,1,'2026-11-26T11:00:00')",[$row,$row]);
    $db->run("INSERT INTO movements(cash_id,amount,reason,created_by,created_at) VALUES(?,1000,'Old cash movement',1,'2026-11-26T11:00:00')",[$row]);
    $db->run("INSERT INTO gift_vouchers(request_key,branch_id,customer_id,customer,code,amount,method,tendered,cash_id,created_by,created_at) VALUES(?,?,?,'Customer',?,100000,'tunai',100000,?,1,'2026-11-26T11:00:00')",['voucher-'.$row,$bid,$row,'GV-'.$row,$row]);
    $db->run("INSERT INTO customer_note_changes(customer_id,booking_id,revision,before_text,after_text,user_id,actor_name,created_at) VALUES(?,?,1,'','Visit note',?,'Staff','2026-11-26T11:00:00')",[$row,$row,$uid]);
    $db->run("INSERT INTO customer_note_changes(customer_id,revision,before_text,after_text,user_id,actor_name,created_at) VALUES(?,1,'','Profile note',?,'Staff','2026-11-26T11:00:00')",[$row,$uid]);
    $db->run("INSERT INTO inventory_items(id,branch_id,name,unit) VALUES(?,?,'Supply','pcs')",[$row,$bid]);
    $db->run("INSERT INTO inventory_movements(request_key,payload_hash,branch_id,item_id,direction,quantity_milli,day,pic_id,pic_name,item_name,unit,note,created_by,created_at) VALUES(?,?,?,?,'in',1000,'2026-11-26',?,'Staff','Supply','pcs','',1,'2026-11-26T11:00:00')",['stock-'.$row,str_repeat('a',64),$bid,$row,$uid]);
    $db->run("INSERT INTO therapist_queue VALUES(?,'2026-11-26',1)",[$bid]);
    $db->run("INSERT INTO therapist_queue_order VALUES(?,'2026-11-26',?,0)",[$bid,$uid]);
    $db->run("INSERT INTO attendance(user_id,day,arrived) VALUES(?,'2026-11-26','2026-11-26T11:00:00')",[$uid]);
    $db->run("INSERT INTO exceptions VALUES(?,'2026-11-27','libur','Reason')",[$uid]);
    $db->run("INSERT INTO skills VALUES(?,'Refleksi')",[$uid]);$db->run('INSERT INTO therapist_services VALUES(?,1)',[$uid]);
    $db->run("INSERT INTO hrd_rates VALUES(?,'2026-11-01',2500,25000,1,'2026-11-26T11:00:00')",[$bid]);
    $db->run("INSERT INTO hrd_therapist_commissions VALUES(?,'2026-11-01',2500,1,'2026-11-26T11:00:00')",[$uid]);
    $db->run("INSERT INTO hrd_violations(request_key,branch_id,employee_id,occurred_on,description,amount,created_by,created_at) VALUES(?,?,?,'2026-11-26','Old fine',10000,1,'2026-11-26T11:00:00')",['fine-'.$row,$bid,$uid]);
    $db->run("INSERT INTO audit(branch_id,user_id,action,details,created_at) VALUES(?,1,'Old audit','{}','2026-11-26T11:00:00')",[$bid]);
    $db->run("INSERT INTO studio_drafts(title,brief,platform,duration,tone,goal,sources,created_by,updated_at) VALUES('Legacy draft','Archived content','TikTok',30,'Warm','Archive','Legacy source',?,'2026-11-26T11:00:00')",[$uid]);
}
function fingerprint():string{global $db;$state=[];foreach(App\MySqlTransfer::TABLES as $table)$state[$table]=$db->rows('SELECT * FROM "'.$table.'"');return hash('sha256',serialize($state));}
$before=fingerprint();
try{$db->pdo->exec('DELETE FROM customer_note_changes WHERE customer_id=1');throw new LogicException('Immutable log deletion allowed');}catch(PDOException $e){check(str_contains($e->getMessage(),'Log catatan'),'Direct note deletion still blocked');}
$db->begin();$db->run('UPDATE branches SET deleted_at=? WHERE id=?',['purging:test',$id]);
try{$db->pdo->exec('DELETE FROM customer_note_changes WHERE customer_id=2');throw new LogicException('Other branch note deletion allowed');}catch(PDOException $e){check(str_contains($e->getMessage(),'Log catatan'),'Purge marker cannot delete other branch notes');}$db->finish(false);
check(fingerprint()===$before,'Trigger refusal preserves all rows');
$db->pdo->exec($db->isMySql() ? "CREATE TRIGGER fail_branch_delete BEFORE DELETE ON branches FOR EACH ROW SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT='Injected failure'" : "CREATE TRIGGER fail_branch_delete BEFORE DELETE ON branches BEGIN SELECT RAISE(ABORT,'Injected failure'); END");
try{deleteBranch($id,$created['version']);throw new LogicException('Injected failure missing');}catch(PDOException $e){check(str_contains($e->getMessage(),'Injected failure'),'Failure injected after child deletion');}
check(fingerprint()===$before,'Late failure restores all branch data and immutable logs');$db->pdo->exec('DROP TRIGGER fail_branch_delete');
$db->run("INSERT INTO audit(branch_id,user_id,action,details,created_at) VALUES(1,3,'Cross branch reference','{}','2026-11-26T11:00:00')");$cross=fingerprint();
reject(fn()=>$service->delete($id,['version'=>$created['version'],'confirmation'=>'HAPUS','permanent'=>true]),409);
check(fingerprint()===$cross,'Cross-branch staff reference rolls back every deletion');$db->run("DELETE FROM audit WHERE action='Cross branch reference'");
$protected=[];foreach(['cash','rooms','customers','bookings','gift_vouchers','inventory_items','inventory_movements','hrd_rates','hrd_violations','therapist_queue','therapist_queue_order'] as $table)$protected[$table]=$db->rows('SELECT * FROM '.$table.' WHERE branch_id=1');
deleteBranch($id,$created['version']);
check(!$db->one('SELECT id FROM branches WHERE id=?',[$id]),'Branch physically removed');
foreach(['cash','rooms','customers','bookings','gift_vouchers','inventory_items','inventory_movements','hrd_rates','hrd_violations','therapist_queue','therapist_queue_order','branch_logo_chunks','branch_service_prices','branch_product_prices','audit'] as $table)check($db->one('SELECT count(*) n FROM '.$table.' WHERE branch_id=?',[$id])['n']===0,'Target rows removed: '.$table);
foreach(['attendance','exceptions','skills','therapist_services','hrd_therapist_commissions'] as $table)check($db->one('SELECT count(*) n FROM '.$table.' WHERE user_id=3')['n']===0,'Staff rows removed: '.$table);
check(!$db->one('SELECT id FROM users WHERE id=3'),'Inactive branch staff removed');
check(!$db->one('SELECT id FROM studio_drafts WHERE created_by=3') && $db->one('SELECT id FROM studio_drafts WHERE created_by=4')!==null,'Legacy content is removed only with its deleted branch and no longer blocks deletion');
check(!$db->one('SELECT "key" FROM login_attempts WHERE "key"=?',['127.0.0.1:c@example.test']) && $db->one('SELECT "key" FROM login_attempts WHERE "key"=?',['127.0.0.1:a@example.test'])!==null,'Login attempt records removed only for deleted staff');
check(!$db->one('SELECT id FROM payments WHERE booking_id=1') && !$db->one('SELECT id FROM discounts WHERE booking_id=1') && !$db->one('SELECT id FROM movements WHERE cash_id=1') && !$db->one('SELECT id FROM customer_note_changes WHERE customer_id=1'),'Booking, cash and note dependents removed');
foreach($protected as $table=>$rows)check($db->rows('SELECT * FROM '.$table.' WHERE branch_id=1')===$rows,'Other branch rows unchanged: '.$table);
check($db->one('SELECT count(*) n FROM customer_note_changes WHERE customer_id=2')['n']===2 && $db->one('SELECT count(*) n FROM payments WHERE booking_id=2')['n']===1,'Other branch immutable notes and money preserved');
check(CatalogService::offer($db,1,1)['price']===130000 && $db->one('SELECT price FROM products WHERE id=1')['price']===75000,'Shared catalogue preserved');
check($db->one("SELECT branch_id,details FROM audit WHERE action='Cabang dihapus permanen'")===['branch_id'=>null,'details'=>json_encode(['id'=>$id])],'Only minimal global deletion audit remains');
reject(fn()=>$service->dispatch(request('branches/'.$id.'/logo'),'branches/'.$id.'/logo',[]),404);reject(fn()=>$ops->branch($id),404);
check($ops->state(request('state?branch='.$id))['branch_id']===1,'Deleted selection falls back to active branch');
$again=change(fn()=>$service->create(['name'=>'C']))['branch'];
check($again['version']!==$created['version'],'Name reusable with a new revision generation');
reject(fn()=>$service->delete($again['id'],['version'=>$created['version'],'confirmation'=>'HAPUS','permanent'=>true]),409);
reject(fn()=>$service->delete(999,['version'=>1,'confirmation'=>'HAPUS','permanent'=>true]),404);
reject(fn()=>$service->delete(2,['version'=>1,'confirmation'=>'HAPUS','permanent'=>true]),409);
$db->run('UPDATE users SET active=0 WHERE id=2');
$db->run("INSERT INTO cash(branch_id,day,opening,opened_by,closer_id) VALUES(2,'2026-11-26',0,1,1)");
reject(fn()=>$service->delete(2,['version'=>1,'confirmation'=>'HAPUS','permanent'=>true]),409);
$db->run('UPDATE cash SET closed_at=? WHERE branch_id=2',[Database::stamp()]);
$db->run("INSERT INTO bookings(request_key,branch_id,customer,service_id,service_name,duration,price,planned,block_end,room_end,kind,created_at) VALUES('active-reservation',2,'Test',1,'Refleksi',60,130000,'2026-11-27T11:00','2026-11-27T12:00','2026-11-27T12:00','reservasi',?)",[Database::stamp()]);
reject(fn()=>$service->delete(2,['version'=>1,'confirmation'=>'HAPUS','permanent'=>true]),409);
$db->run("UPDATE bookings SET status='dibatalkan'");deleteBranch(2);
deleteBranch(1);
check($ops->defaultBranch()===$again['id'] && $ops->dispatch(request('bootstrap'),'bootstrap',[])['active_branch_id']===$again['id'],'Deleting branch one preserves bootstrap default');
check($ops->state(request('state'))['branch_id']===$again['id'],'State without branch uses remaining active branch');
reject(fn()=>$service->delete($again['id'],['version'=>$again['version'],'confirmation'=>'HAPUS','permanent'=>true]),409);
check($db->one('SELECT count(*) n FROM branches WHERE deleted_at IS NULL')['n']===1,'Last active branch preserved');
check($db->one("SELECT count(*) n FROM audit WHERE action='Cabang dihapus permanen' AND user_id=1 AND branch_id IS NULL")['n']===3,'Global deletion audit identifies actor');
if(!$db->isMySql())check(!$db->rows('PRAGMA foreign_key_check'),'All historical references valid');
echo "Passed {$checks} branch creation, permanent deletion, rollback, isolation and confirmation checks (".$db->connection['driver'].").",PHP_EOL;
