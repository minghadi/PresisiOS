<?php
require dirname(__DIR__).'/vendor/autoload.php';
use App\{Access,CustomerService,Database,GoogleContactsImport,Operations};
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpKernel\Exception\HttpException;

$url=getenv('KAMALAYA_TEST_DATABASE_URL') ?: '';
if($url){$c=parse_url($url);if(($c['scheme']??'')!=='mysql' || !in_array($c['host']??'', ['localhost','127.0.0.1'],true) || !preg_match('#^/(?:test_presisios_|presisios_test_|kamalaya_test_)[a-z0-9_]+$#D',$c['path']??''))throw new RuntimeException('Only an isolated loopback test database is allowed');}
$_ENV['DATABASE_URL']=$url;$_ENV['DATABASE_PATH']=':memory:';$_ENV['APP_ENV']='test';putenv('KAMALAYA_TEST_CLOCK=2026-11-26T17:45:00');
$db=new Database();if($db->one('SELECT count(*) n FROM users')['n']!==0)throw new RuntimeException('Use an empty test database');
$db->pdo->exec("INSERT INTO branches(id,name) VALUES(1,'A'),(2,'B');INSERT INTO users(id,name,email,password,role,branch_id) VALUES(1,'Owner','owner@example.test','!fixture','owner',NULL),(2,'Manager','manager@example.test','!fixture','manager',1),(3,'Cashier','cashier@example.test','!fixture','kasir',1),(4,'Therapist','therapist@example.test','!fixture','terapis',1)");
$ops=new Operations($db,new Access($db));$ops->user=$db->one('SELECT * FROM users WHERE id=1');$service=new CustomerService($db,$ops);$checks=0;
function check(bool $ok,string $label):void{global $checks;if(!$ok)throw new RuntimeException($label);$checks++;}
function change(callable $fn):mixed{global $db;$db->begin();try{$v=$fn();$db->finish(true);return $v;}catch(Throwable $e){$db->finish(false);throw $e;}}
function reject(callable $fn,int $status=400):void{try{$fn();throw new LogicException('Expected rejection');}catch(HttpException $e){check($e->getStatusCode()===$status,'Expected rejection '.$status);}}
function csv(array $headers,array $rows,bool $bom=false):string{$f=fopen('php://temp','w+');fputcsv($f,$headers,',','"','',"\r\n");foreach($rows as $r)fputcsv($f,$r,',','"','',"\r\n");rewind($f);$text=stream_get_contents($f);fclose($f);return ($bom?"\xEF\xBB\xBF":'').$text;}
function runImport(array $p):array{global $service;return change(fn()=>$service->dispatch(Request::create('/api/customers/import','POST'),'customers/import',$p));}
function fingerprint():string{global $db;return hash('sha256',serialize([$db->rows('SELECT * FROM customers ORDER BY id'),$db->rows('SELECT * FROM customer_note_changes ORDER BY id'),$db->rows('SELECT * FROM audit ORDER BY id')]));}
function actor(int $id):void{global $db,$ops;$ops->user=$db->one('SELECT * FROM users WHERE id=?',[$id]);}

$existing=CustomerService::resolve($db,1,'Sari Putri','081234567890');
$db->run("INSERT INTO customer_note_changes(customer_id,revision,before_text,after_text,user_id,actor_name,created_at) VALUES(?,1,'','Existing note',1,'Owner',?)",[$existing,Database::stamp()]);
$text=csv(['First Name','Middle Name','Last Name','Phone 1 - Label','Phone 1 - Value','Phone 2 - Value','Phone 3 - Value','Notes','Email 1 - Value'],[
    [' SARI ','','PUTRI','Mobile','+62 812-3456-7890','','','Do not overwrite existing note','ignored@example.test'],
    ['Budi','','Santoso','Mobile','+628115555000','','','New profile note',''],
    ['budi','','santoso','Home','08115555000','','','',''],
    ['Mei','','Lin','Mobile','+65 8123 4567','','',"Prefers quiet, says \"hello\".\nSecond line.",''],
    ['No number','','','','','','','',''],
    ['Bad number','','','Mobile','8.123E+11','','','',''],
    ['Rina','','','Mobile','not a phone','0062822223333',"'+44 7700 900123",'Extra number note',''],
],true);
$payload=['action'=>'preview','branch_id'=>1,'filename'=>'contacts.csv','content'=>base64_encode($text)];
$before=fingerprint();$preview=runImport($payload);
check($preview['summary']===['total'=>7,'ready'=>3,'imported'=>0,'duplicates'=>2,'invalid'=>2],'Preview distinguishes new contacts, existing/file duplicates and invalid phones');
check(fingerprint()===$before,'Preview changes no customer, note or audit');
check($preview['items'][1]['name']==='Budi Santoso' && $preview['items'][1]['phone']==='08115555000','Current Google name columns and Indonesian normalization');
check($preview['items'][3]['phone']==='+6581234567' && str_contains($preview['items'][3]['notes'],"\"hello\".\nSecond line."),'International number and multiline comma/quote notes remain intact');
check($preview['items'][6]['phone']==='0822223333' && str_contains($preview['items'][6]['notes'],'+447700900123') && count($preview['items'][6]['warnings'])===2,'First valid phone selected, invalid phones reported and additional phones preserved in notes');
reject(fn()=>runImport([...$payload,'action'=>'import']),409);
reject(fn()=>runImport([...$payload,'action'=>'import','preview_hash'=>$preview['preview_hash'],'confirmed'=>1]),409);
reject(fn()=>runImport([...$payload,'action'=>'import','preview_hash'=>$preview['preview_hash'],'confirmed'=>true,'branch_id'=>2]),409);
actor(4);reject(fn()=>runImport($payload),403);actor(3);reject(fn()=>runImport([...$payload,'branch_id'=>2]),403);
$db->run("INSERT INTO role_permissions(role,feature,level) VALUES('kasir','customers',1)");reject(fn()=>runImport($payload),403);
$db->run("DELETE FROM role_permissions WHERE role='kasir' AND feature='customers'");
actor(2);$result=runImport([...$payload,'action'=>'import','preview_hash'=>$preview['preview_hash'],'confirmed'=>true]);
check($result['summary']===['total'=>7,'ready'=>0,'imported'=>3,'duplicates'=>2,'invalid'=>2],'Manager imports valid rows only');
check($db->one('SELECT count(*) n FROM customers WHERE branch_id=1')['n']===4,'Only three new customers are created');
$notes=$db->rows('SELECT * FROM customer_note_changes WHERE customer_id!=? ORDER BY id',[$existing]);
check(count($notes)===3 && $notes[0]['user_id']===2 && $notes[0]['actor_name']==='Manager' && $notes[0]['revision']===1 && $notes[0]['created_at']==='2026-11-26T17:45:00','Imported notes have immutable revision, actor and timestamp');
check($db->one('SELECT after_text,revision FROM customer_note_changes WHERE customer_id=?',[$existing])===['after_text'=>'Existing note','revision'=>1],'Duplicate import preserves original notes');
$audit=$db->one("SELECT * FROM audit WHERE action='Customer diimpor dari Google CSV' ORDER BY id DESC LIMIT 1");
check($audit['user_id']===2 && $audit['branch_id']===1 && !str_contains($audit['details'],'08115555000') && !str_contains($audit['details'],'New profile note') && json_decode($audit['details'],true)['summary']['imported']===3,'Audit contains actor, branch and counts without contact/note contents');
$count=$db->one('SELECT count(*) n FROM customer_note_changes')['n'];$again=runImport([...$payload,'action'=>'import','preview_hash'=>$preview['preview_hash'],'confirmed'=>true]);
check($again['summary']['imported']===0 && $again['summary']['duplicates']===5 && $db->one('SELECT count(*) n FROM customer_note_changes')['n']===$count,'Repeated import creates neither duplicate customers nor note revisions');
$search=$service->dispatch(Request::create('/api/customers?branch=1&q=08115555','GET'),'customers',[]);
check(count($search['items'])===1 && $search['items'][0]['name']==='Budi Santoso','Imported contacts are searchable by canonical phone');
$id=$search['items'][0]['id'];change(fn()=>$service->dispatch(Request::create('/api/customers/'.$id.'/notes','POST'),'customers/'.$id.'/notes',['booking_id'=>null,'body'=>'Updated by staff','revision'=>1]));
check($db->one('SELECT count(*) n FROM customer_note_changes WHERE customer_id=?',[$id])['n']===2,'Subsequent staff note edits continue the import log');
actor(1);$branch2=runImport([...$payload,'branch_id'=>2]);
check($branch2['summary']['ready']===4 && $branch2['summary']['duplicates']===1,'Duplicate matching is scoped to each branch');
$legacy=GoogleContactsImport::parse(csv(['Name','Given Name','Additional Name','Family Name','Phone 1 - Type','Phone 1 - Value','Notes'],[
    ['Full Name','Ignored','','Ignored','Mobile',"'628123456789",'Legacy note'],['','Given','Middle','Family','Mobile','081211111111',''],
]));
check($legacy[0]['name']==='Full Name' && $legacy[0]['phone']==='08123456789' && $legacy[1]['name']==='Given Middle Family','Legacy Google CSV and Excel phone apostrophe are supported');
$multiple=GoogleContactsImport::parse(csv(['Name','Phone 1 - Value','Phone 2 - Value'],[['Shared number','+62812345678 ::: 0812345678','+6587654321']]));
check($multiple[0]['phone']==='0812345678' && substr_count($multiple[0]['notes'],'+6587654321')===1,'Repeated phone formats collapse before keeping additional numbers');
$samePhone=runImport([...$payload,'content'=>base64_encode(csv(['Name','Phone 1 - Value'],[['Different person','08115555000']]))]);
check($samePhone['summary']['ready']===1,'Different names sharing a family phone are not merged');
foreach([
    ['filename'=>'contacts.txt'],['filename'=>'../contacts.csv'],['filename'=>'C:\\contacts.csv'],['content'=>'not valid base64!'],['content'=>[]],['content'=>base64_encode('')],['action'=>'wrong'],['content'=>base64_encode("Name,Phone 1 - Value\nBad,081234\0")],['content'=>base64_encode("Name,Phone 1 - Value\nBad,\xff")],
] as $bad)reject(fn()=>runImport([...$payload,...$bad]));
foreach([
    'Name;Phone 1 - Value'."\n".'Bad;081234',
    "Name,Phone 1 - Value,Name\nBad,081234,Bad", "Name,Phone 1 - Value\n", "Name,Phone 1 - Value,Notes\nGood,081234,\"unfinished", csv(['Name','Mobile Phone'],[['Bad','081234']]),
] as $bad)reject(fn()=>GoogleContactsImport::parse($bad));
reject(fn()=>GoogleContactsImport::parse('Name,Phone 1 - Value'."\n".str_repeat('a',GoogleContactsImport::MAX_BYTES)));
reject(fn()=>GoogleContactsImport::parse("Name,Phone 1 - Value\n".str_repeat("Person,0812345678\n",GoogleContactsImport::MAX_ROWS+1)));
$badRows=GoogleContactsImport::parse("Name,Phone 1 - Value,Notes\nBad,081234\nGood,0812345678,ok\n");
check($badRows[0]['status']==='invalid' && $badRows[1]['status']==='ready','Malformed row width is reported without losing valid rows');
$longNote=GoogleContactsImport::parse(csv(['Name','Phone 1 - Value','Notes'],[['Long note','0812345678',str_repeat('a',4001)]]));
check($longNote[0]['status']==='invalid','Overlong notes are reported instead of silently truncated');
$atomic=[...$payload,'content'=>base64_encode(csv(['Name','Phone 1 - Value','Notes'],[['Atomic first','081299900001','one'],['Atomic second','081299900002','two']]))];
$ready=runImport($atomic);$before=fingerprint();
$db->pdo->exec($db->isMySql()?"CREATE TRIGGER fail_import_note BEFORE INSERT ON customer_note_changes FOR EACH ROW SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT='Injected import failure'":"CREATE TRIGGER fail_import_note BEFORE INSERT ON customer_note_changes BEGIN SELECT RAISE(ABORT,'Injected import failure'); END");
try{runImport([...$atomic,'action'=>'import','preview_hash'=>$ready['preview_hash'],'confirmed'=>true]);throw new LogicException('Expected failure');}catch(PDOException $e){check(str_contains($e->getMessage(),'Injected import failure'),'Injected note failure reached');}
check(fingerprint()===$before,'Import failure rolls back customers, note logs and audit atomically');$db->pdo->exec('DROP TRIGGER fail_import_note');
check(!isset((new Access($db))->permissions('owner')['studio']) && !in_array('studio',array_column((new Access($db))->matrix()['features'],'id'),true),'Removed Content Studio is absent from permissions and access table');
$db->run("INSERT INTO role_permissions(role,feature,level) VALUES('kasir','studio',2)");check(!isset((new Access($db))->permissions('kasir')['studio']),'A legacy permission cannot restore the removed feature');
echo 'Passed '.$checks.' Google CSV parsing, preview, branch access, duplicate, notes, rollback and feature removal checks ('.$db->connection['driver'].").\n";
