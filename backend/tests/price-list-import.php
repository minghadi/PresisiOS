<?php
require dirname(__DIR__).'/vendor/autoload.php';
use App\{Database,PriceListImport};
$path = $argv[1] ?? '';
if (!is_file($path)) throw new RuntimeException('Pass the source Markdown path as the first argument.');
$markdown = file_get_contents($path);
$checks = 0;
function verify(bool $ok,string $message): void { global $checks; if (!$ok) throw new RuntimeException($message); $checks++; }
$items = PriceListImport::parse($markdown,30);
verify(count($items) === 51,'All 51 explicitly priced duration choices.');
$keyed = []; foreach ($items as $item) $keyed[$item['name'].'|'.$item['duration']] = $item['price'];
verify(($keyed['Foot Reflexology|30'] ?? null) === 60000 && $keyed['Foot Reflexology|60'] === 100000 && $keyed['Foot Reflexology|90'] === 130000,'Reflexology combines the two source tables.');
verify(!isset($keyed['Foot Reflexology|120']) && !isset($keyed['Hot Stone Massage|60']),'Unavailable duration cells omitted.');
verify(($keyed['Ratus|30'] ?? null) === 90000,'User-confirmed Ratus duration.');
verify($keyed['Body Massage + Body Scrub + Body Mask + Ratus + Shower|120'] === 285000,'Body spa package price retained.');
verify($keyed['Thai Massage & Shiatsu Massage & Aromatherapy Massage|120'] === 280000,'Combination name and price retained.');
try { PriceListImport::parse($markdown); throw new LogicException('Missing Ratus duration accepted.'); }
catch (RuntimeException $e) { verify(str_contains($e->getMessage(),'Durasi Ratus'),'Unspecified duration requires explicit resolution.'); }
foreach ([str_replace('Rp 130.000','Rp 0',$markdown),str_replace('| 60 menit |','| 45 menit |',$markdown)] as $bad) {
    try { PriceListImport::parse($bad,30); throw new LogicException('Invalid table accepted.'); }
    catch (RuntimeException $e) { verify(true,'Reject invalid price/header.'); }
}
$root = dirname(__DIR__).'/var/price-list-tests-'.bin2hex(random_bytes(4)); mkdir($root,0700,true);
$_ENV['APP_ENV']='test'; $_ENV['DATABASE_URL']=''; $_ENV['DATABASE_PATH']=$root.'/fixture.sqlite3';
$db = new Database();
$db->pdo->exec("INSERT INTO branches(id,name) VALUES(1,'Fixture branch');
INSERT INTO users(id,name,email,password,role,branch_id) VALUES(1,'Owner','owner@fixture.test','fixture','owner',NULL),(2,'Therapist','therapist@fixture.test','fixture','terapis',1),(3,'Cashier','cashier@fixture.test','fixture','kasir',1);
INSERT INTO services(id,name,duration,price,active) VALUES(1,'Refleksi',60,130000,1),(2,'Foot Reflexology',60,9000,0),(3,'Pijat aromaterapi',60,150000,1),(4,'Old test service',90,100000,1);
UPDATE services SET deleted_at='2026-01-01T00:00:00' WHERE id=2;
INSERT INTO therapist_services VALUES(2,1),(2,3);
INSERT INTO products(id,name,price) VALUES(1,'Product retained',75000);
INSERT INTO inventory_items(id,branch_id,name,unit) VALUES(1,1,'Supply retained','botol');
INSERT INTO inventory_movements(request_key,payload_hash,branch_id,item_id,direction,quantity_milli,day,pic_id,pic_name,item_name,unit,note,created_by,created_at) VALUES('fixture-stock','fixture',1,1,'in',5000,'2026-11-26',3,'Cashier','Supply retained','botol','',1,'2026-11-26T11:00:00');
INSERT INTO bookings(id,request_key,branch_id,customer,service_id,service_name,duration,price,therapist_id,planned,block_end,room_end,kind,status,created_by,created_at) VALUES(1,'fixture-booking',1,'Fixture customer',1,'Refleksi',60,130000,2,'2026-11-26T11:00:00','2026-11-26T12:00:00','2026-11-26T12:00:00','walk-in','menunggu',1,'2026-11-26T11:00:00');
INSERT INTO payments(booking_id,method,amount,tendered,created_by,created_at) VALUES(1,'tunai',130000,130000,1,'2026-11-26T11:00:00');");
$db->pdo->exec('INSERT INTO branch_service_prices VALUES(1,2,77777,1,2,NULL); INSERT INTO branch_product_prices VALUES(1,1,77000,1,2,NULL)');
$logoBytes=file_get_contents(dirname(__DIR__,2).'/frontend/public/logo.png');
$db->run('UPDATE branches SET logo_data=?,version=2 WHERE id=1',['chunked:image/png:'.hash('sha256',$logoBytes)]);
$chunk=$db->prepare('INSERT INTO branch_logo_chunks VALUES(1,0,?)');$chunk->bindValue(1,$logoBytes,PDO::PARAM_LOB);$chunk->execute();
require __DIR__.'/whatsapp-fixture.php';
$waFixture=seedWhatsAppFixture($db->pdo,1,1);
$before = $db->rows('SELECT * FROM services ORDER BY id');
$booking = $db->one('SELECT * FROM bookings WHERE id=1');
$db->pdo->exec("CREATE TRIGGER price_import_failure BEFORE INSERT ON services WHEN NEW.name='Thai Massage' BEGIN SELECT RAISE(ABORT,'Fixture import failure'); END");
try { PriceListImport::replace($db,$items,['file'=>'fixture']); throw new LogicException('Injected write failure accepted.'); }
catch (PDOException $e) { verify(str_contains($e->getMessage(),'Fixture import failure'),'Injected failure reached after catalog archive.'); }
verify(!$db->writing && $before === $db->rows('SELECT * FROM services ORDER BY id'),'Failure rolls back the entire catalog replacement.');
verify($db->one('SELECT count(*) n FROM audit')['n'] === 0,'Failed import leaves no audit side effects.');
$db->pdo->exec('DROP TRIGGER price_import_failure');
$result = PriceListImport::replace($db,$items,['file'=>'fixture','ratus_duration_confirmed'=>30]);
verify($result['active_variants'] === 51 && $result['previous_variants_removed'] === 3,'Only new price list remains in active catalog.');
verify($result['equivalent_assignments_copied'] === 2,'Existing equivalent therapist skills retained.');
verify($db->one("SELECT id,price,deleted_at FROM services WHERE name='Foot Reflexology' AND duration=60") === ['id'=>2,'price'=>100000,'deleted_at'=>null],'Matching archived key reuses stable ID.');
verify($db->one('SELECT active FROM services WHERE id=1')['active'] === 0 && $db->one('SELECT deleted_at FROM services WHERE id=1')['deleted_at'] !== null,'Old service removed from active list.');
verify($booking === $db->one('SELECT * FROM bookings WHERE id=1'),'Existing reservation preserves name, price and service ID.');
verify($db->one('SELECT amount FROM payments WHERE booking_id=1')['amount'] === 130000,'Past payment unaffected.');
verify($db->one('SELECT count(*) n FROM therapist_services WHERE user_id=2')['n'] === 4,'Old booking competencies retained alongside two new equivalents.');
verify($db->one('SELECT skills_version,version,password FROM users WHERE id=2') === ['skills_version'=>2,'version'=>1,'password'=>'fixture'],'Only skills revision changes; session and credential stay intact.');
verify($db->one('SELECT price FROM products WHERE id=1')['price'] === 75000 && $db->one('SELECT quantity_milli FROM inventory_movements WHERE item_id=1')['quantity_milli'] === 5000,'Products and supplies retained.');
verify($db->one('SELECT price FROM branch_service_prices WHERE branch_id=1 AND service_id=2')['price']===77777,'Branch service price survives shared price-list import.');
verify($db->one('SELECT price FROM branch_product_prices WHERE branch_id=1 AND product_id=1')['price']===77000,'Branch product price retained.');
verify($db->one('SELECT chunk_data FROM branch_logo_chunks WHERE branch_id=1')['chunk_data']===$logoBytes,'Branch image bytes retained.');
verify($db->one('SELECT body FROM whatsapp_messages WHERE id=302')['body']==='Tanya reservasi 日本','WhatsApp messages survive price-list import.');
verify($db->one('SELECT direction,recipient_phone FROM whatsapp_messages WHERE id=303')===['direction'=>'outgoing','recipient_phone'=>'628120000'],'Outgoing messages and recipient survive price-list import.');
verify($db->one('SELECT value_data FROM whatsapp_auth WHERE account_id=301')['value_data']===$waFixture['auth'],'Encrypted WhatsApp auth bytes preserved.');
$ids = $db->rows('SELECT id,name,duration,price FROM services WHERE deleted_at IS NULL ORDER BY id');
$repeat = PriceListImport::replace($db,$items,['file'=>'fixture']);
verify($ids === $db->rows('SELECT id,name,duration,price FROM services WHERE deleted_at IS NULL ORDER BY id'),'Repeated import preserves IDs without duplicate services.');
verify($repeat['equivalent_assignments_copied'] === 0,'Repeated import does not duplicate assignments.');
verify($db->rows('PRAGMA foreign_key_check') === [],'Foreign keys remain valid.');
echo 'Passed '.$checks.' price-list parsing, atomic replacement, rollback, history and assignment checks.'.PHP_EOL;
