<?php
/** Integration tests against a disposable, loopback-only MySQL cluster. */
require dirname(__DIR__).'/vendor/autoload.php';
use App\{Database, DatabaseConnection, PostgresTransfer, MySqlTransfer};

$url = getenv('KAMALAYA_TEST_DATABASE_URL') ?: '';
$parts = parse_url($url);
if (!$parts || ($parts['scheme'] ?? '') !== 'mysql' || !in_array($parts['host'] ?? '', ['127.0.0.1','localhost','::1'], true) || !preg_match('~^/test_presisios_[a-z0-9_]+$~', $parts['path'] ?? '')) throw new RuntimeException('Tests require a dedicated loopback MySQL test URL.');
$databaseName = ltrim($parts['path'], '/');
$prefix = preg_replace('~[^a-z0-9_]~', '', $databaseName);
$root = dirname(__DIR__).'/var/mysql-tests-'.bin2hex(random_bytes(4));
mkdir($root, 0700, true);
$sourcePath = $root.'/source.sqlite3';
$_ENV['DATABASE_URL'] = '';
$_ENV['DATABASE_PATH'] = $sourcePath;
$source = new Database();
$pdo = $source->pdo;
$pdo->exec("INSERT INTO branches(id,name) VALUES(7,'Cabang uji');
INSERT INTO users(id,name,email,password,role,branch_id) VALUES(41,'Owner Test','owner@example.test','!fixture','owner',NULL),(42,'Terapis Test','terapis@example.test','!no-login','terapis',7);
INSERT INTO products(id,name,price) VALUES(71,'Produk uji',75000);
INSERT INTO services(id,name,duration,price) VALUES(70,'Refleksi',60,130000);
INSERT INTO skills VALUES(42,'Refleksi'); INSERT INTO therapist_services VALUES(42,70);
INSERT INTO role_permissions VALUES('manager','hrd',1);
INSERT INTO therapist_queue VALUES(7,'2026-12-13',4); INSERT INTO therapist_queue_order VALUES(7,'2026-12-13',42,0);
INSERT INTO rooms(id,branch_id,name) VALUES(6,7,'Arsip lama');
INSERT INTO attendance VALUES(42,'2026-12-13','2026-12-13T10:50:00',1,'2026-12-13T11:00:00');
INSERT INTO exceptions VALUES(42,'2026-12-14','libur','Uji');
INSERT INTO cash(id,branch_id,day,opening,opened_by,closer_id) VALUES(12,7,'2026-12-13',100000,41,41);
INSERT INTO customers(id,branch_id,name,name_key,phone,phone_key,created_at) VALUES(81,7,'Sari 日本','sari 日本','+62 812 0000','628120000','2026-12-13T11:00:00');
INSERT INTO gift_vouchers(id,request_key,branch_id,customer_id,customer,code,amount,method,tendered,cash_id,created_by,created_at) VALUES(90,'fixture-voucher',7,81,'Sari 日本','KGV-FIXTURE',175000,'tunai',200000,12,41,'2026-12-13T11:00:00');
INSERT INTO bookings(id,request_key,branch_id,customer,service_id,service_name,duration,price,discount,therapist_id,room_id,planned,block_end,room_end,kind,status,actual_start,actual_end,created_by,created_at,customer_id,customer_arrived_at) VALUES(101,'fixture-booking',7,'Sari 日本',70,'Refleksi',60,130000,10000,42,6,'2026-12-13T11:00:00','2026-12-13T12:00:00','2026-12-13T12:00:00','walk-in','selesai','2026-12-13T11:00:00','2026-12-13T12:00:00',41,'2026-12-13T10:55:00',81,'2026-12-13T10:58:00');
INSERT INTO payments(id,booking_id,method,amount,tendered,cash_id,created_by,created_at) VALUES(102,101,'tunai',120000,130000,12,41,'2026-12-13T12:01:00');
INSERT INTO discounts(id,booking_id,amount,reason,state,requested_by,decided_by,created_at,decided_at) VALUES(103,101,10000,'Uji','disetujui',41,41,'2026-12-13T11:00:00','2026-12-13T11:01:00');
INSERT INTO movements VALUES(104,12,5000,'Uji',41,'2026-12-13T12:05:00');
INSERT INTO audit VALUES(105,7,41,'Uji','{\"message\":\"日本\"}','2026-12-13T12:05:00');
INSERT INTO login_attempts VALUES('fixture',2,1797138000.125);
INSERT INTO ai_knowledge VALUES(106,'Pengetahuan','Isi','owner',1,'2026-12-13T12:05:00');
INSERT INTO studio_drafts(id,title,brief,platform,duration,tone,goal,sources,created_by,updated_at) VALUES(107,'Draft','Brief','Instagram',30,'Hangat','Uji','Sumber',41,'2026-12-13T12:05:00');
INSERT INTO hrd_rates VALUES(7,'2026-12-01',2500,25000,41,'2026-12-13T12:05:00');
INSERT INTO hrd_therapist_commissions VALUES(42,'2026-12-01',3000,41,'2026-12-13T12:05:00');
INSERT INTO hrd_violations VALUES(108,'fixture-fine',7,42,'2026-12-13','Uji',15000,41,'2026-12-13T12:05:00');
INSERT INTO customer_note_changes VALUES(109,81,101,1,'','Catatan 日本',41,'Owner Test','2026-12-13T12:05:00');
INSERT INTO customer_note_changes VALUES(110,81,NULL,1,'','Profil',41,'Owner Test','2026-12-13T12:05:00');");
$pdo->exec("UPDATE bookings SET wash_at='2026-12-13T10:59:00' WHERE id=101");
$pdo->exec("UPDATE gift_vouchers SET expires_on='2027-06-30' WHERE id=90");
$pdo->exec("INSERT INTO branches(id,name,deleted_at) VALUES(8,'Cabang arsip','2026-12-13T12:05:00')");
$pdo->exec('INSERT INTO branch_service_prices VALUES(7,70,125000,1,3,NULL); INSERT INTO branch_product_prices VALUES(7,71,72000,0,2,NULL)');
$logoBytes=file_get_contents(dirname(__DIR__,2).'/frontend/public/voucher-spa-background.png');
$logo='chunked:image/png:'.hash('sha256',$logoBytes);
$pdo->prepare('UPDATE branches SET logo_data=?,version=4 WHERE id=7')->execute([$logo]);
foreach(str_split($logoBytes,49152) as $part=>$chunk){$query=$pdo->prepare('INSERT INTO branch_logo_chunks VALUES(?,?,?)');$query->bindValue(1,7,PDO::PARAM_INT);$query->bindValue(2,$part,PDO::PARAM_INT);$query->bindValue(3,$chunk,PDO::PARAM_LOB);$query->execute();}
$insert = $pdo->prepare('INSERT INTO integration_credentials VALUES(?,?,?,?)');
$blob = "\x00\xff\x10'\\\r\n\x80";
$insert->bindValue(1, 'firecrawl'); $insert->bindValue(2, $blob, PDO::PARAM_LOB); $insert->bindValue(3, 'test'); $insert->bindValue(4, '2026-12-13T12:05:00'); $insert->execute();
$insert = $pdo->prepare('UPDATE ai_knowledge SET body=? WHERE id=106');
$insert->execute(["Apostrophe ' and slash \\ and newline\n日本"]);
$pdo->exec("INSERT INTO users(id,name,email,password,role,branch_id) VALUES(43,'Kasir fixture','cashier@example.test','!fixture','kasir',7);
INSERT INTO inventory_items(id,branch_id,name,unit) VALUES(201,7,'Minyak 日本','liter');
INSERT INTO inventory_movements(id,request_key,payload_hash,branch_id,item_id,direction,quantity_milli,day,pic_id,pic_name,item_name,unit,note,created_by,created_at) VALUES(202,'fixture-stock','fixture-hash',7,201,'in',1250,'2026-12-13',43,'Kasir fixture','Minyak 日本','liter','Fixture',41,'2026-12-13T12:05:00');");
require __DIR__.'/whatsapp-fixture.php';
$waFixture=seedWhatsAppFixture($pdo);
$pdo->exec("INSERT INTO services(id,name,duration,price) VALUES(72,'Add On 日本',0,15000)");
$pdo->prepare('UPDATE bookings SET base_price=100000,addons=?,addons_version=2 WHERE id=101')->execute([json_encode([['service_id'=>72,'name'=>'Add On 日本','unit_price'=>15000,'quantity'=>2]],JSON_UNESCAPED_UNICODE)]);
PostgresTransfer::snapshot($sourcePath, $root.'/snapshot.sqlite3');
$snapshot = PostgresTransfer::sqlite($root.'/snapshot.sqlite3');
$_ENV['DATABASE_URL'] = $url;
$target = new Database(false);
$checks = 0;
function check(bool $ok, string $message): void { global $checks; if (!$ok) throw new RuntimeException($message); $checks++; }
$previousEnvironment = $_ENV['APP_ENV'] ?? null;
$_ENV['APP_ENV'] = 'test';
$_ENV['DATABASE_URL'] = preg_replace('~/'.preg_quote($databaseName,'~').'(?=\?|$)~', '/presisi', $url);
try { DatabaseConnection::settings(); throw new LogicException('Test process accepted production database.'); }
catch (RuntimeException $error) { check(str_contains($error->getMessage(), 'database uji'), 'Test processes reject operational server databases.'); }
finally {
    $_ENV['DATABASE_URL'] = $url;
    if ($previousEnvironment === null) unset($_ENV['APP_ENV']); else $_ENV['APP_ENV'] = $previousEnvironment;
}
$report = MySqlTransfer::copy($target, $root.'/snapshot.sqlite3');
check(count($report) === 40, 'All 40 tables verified.');
check(count(array_filter($report, fn($item) => $item['rows'] > 0)) === 40, 'Every table covered by fixtures.');
check($target->one('SELECT logo_data,version FROM branches WHERE id=7') === ['logo_data'=>$logo,'version'=>4],'Branch logo and revision retained.');
check($target->one('SELECT deleted_at FROM branches WHERE id=8')['deleted_at']==='2026-12-13T12:05:00','Archived branch retained through transfer.');
check($target->one('SELECT price FROM branch_service_prices WHERE branch_id=7 AND service_id=70')['price'] === 125000,'Branch service price retained.');
check($target->one('SELECT price FROM branch_product_prices WHERE branch_id=7 AND product_id=71')['price'] === 72000,'Branch product price retained.');
check($target->one('SELECT customer_arrived_at FROM bookings WHERE id=101')['customer_arrived_at'] === '2026-12-13T10:58:00', 'Timestamps retained.');
check($target->one('SELECT wash_at FROM bookings WHERE id=101')['wash_at'] === '2026-12-13T10:59:00', 'Cuci timestamp retained.');
check($target->one('SELECT expires_on FROM gift_vouchers WHERE id=90')['expires_on'] === '2027-06-30','Voucher expiry retained.');
check($target->one('SELECT direction,sender_phone,recipient_phone FROM whatsapp_messages WHERE id=303') === ['direction'=>'outgoing','sender_phone'=>'628999999999','recipient_phone'=>'628120000'],'Outgoing direction and both phone identities survive transfer.');
check($target->one('SELECT messages_cleared_at FROM whatsapp_accounts WHERE id=301')['messages_cleared_at']==='2026-12-14T00:00:00','Cleared archive boundary survives transfer and complete-column backup comparison.');
check($target->one('SELECT deleted_at,body FROM whatsapp_messages WHERE id=304')===['deleted_at'=>'2026-12-15T11:03:00','body'=>''],'Removed message marker and erased content survive transfer and backup comparison.');
check($target->one('SELECT duration FROM services WHERE id=72')['duration']===0 && $target->one('SELECT base_price,addons_version FROM bookings WHERE id=101')===['base_price'=>100000,'addons_version'=>2],'Add On service and transaction base price survive transfer.');
check(App\AddOnService::lines($target->one('SELECT addons FROM bookings WHERE id=101'))===[['service_id'=>72,'name'=>'Add On 日本','unit_price'=>15000,'quantity'=>2]],'Add On item names, unit prices and quantities survive backup comparison.');
foreach ([null,101] as $id) check($target->one('SELECT count(*) n FROM customer_note_changes WHERE booking_id IS NOT DISTINCT FROM ?', [$id])['n'] === 1, 'Null-safe note selector.');
check($target->one('SELECT sum(amount) n FROM payments')['n'] === 120000, 'Aggregate money retains JSON integer type.');
try { MySqlTransfer::copy($target, $root.'/snapshot.sqlite3'); throw new LogicException('Nonempty import unexpectedly allowed.'); }
catch (RuntimeException $error) { check(str_contains($error->getMessage(), 'berisi'), 'Existing data protected.'); }
check(MySqlTransfer::compare($snapshot, $target->pdo) === $report, 'Refusal preserves all values.');
foreach (['UPDATE customer_note_changes SET after_text=\'tamper\'', 'DELETE FROM customer_note_changes'] as $sql) {
    try { $target->pdo->exec($sql); throw new LogicException('Immutable log mutation allowed.'); }
    catch (PDOException $error) { check($error->getCode() === '23000' && str_contains($error->getMessage(),'Log catatan'), 'Immutable log trigger.'); }
}
foreach (["INSERT INTO therapist_services VALUES(9999,70)",
    "INSERT INTO cash(branch_id,day,opening) VALUES(7,'2026-12-14',0)",
    "INSERT INTO customer_note_changes(customer_id,booking_id,revision,before_text,after_text,user_id,actor_name,created_at) VALUES(81,NULL,1,'','dup',41,'Owner','2026-12-13T12:05:00')",
    "INSERT INTO customer_note_changes(customer_id,booking_id,revision,before_text,after_text,user_id,actor_name,created_at) VALUES(81,101,1,'','dup',41,'Owner','2026-12-13T12:05:00')"] as $sql) {
    try { $target->pdo->exec($sql); throw new LogicException('Relational/uniqueness rule bypassed.'); }
    catch (PDOException $error) { check($error->getCode() === '23000', 'Foreign key or partial uniqueness enforced.'); }
}
$target->begin();
$target->run("INSERT INTO discounts(booking_id,amount,reason,state,created_at) VALUES(101,1000,'Test','menunggu','2026-12-13T12:05:00')");
try { $target->run("INSERT INTO discounts(booking_id,amount,reason,state,created_at) VALUES(101,1000,'Test','menunggu','2026-12-13T12:05:00')"); throw new LogicException('Duplicate pending discount.'); }
catch (PDOException $error) { check($error->getCode() === '23000', 'One pending discount per booking.'); }
$target->finish(false);
$second = new Database();
$target->begin();
$second->pdo->exec('SET SESSION innodb_lock_wait_timeout=1');
try { $second->begin(); throw new LogicException('Concurrent write lock bypassed.'); }
catch (PDOException $error) { check(($error->errorInfo[1] ?? 0) === 1205 && !$second->writing, 'Concurrent write timeout safely rolled back.'); }
$target->finish(true);
$second->begin(); $second->finish(true);
check(!$second->writing, 'Transaction releases write lock.');
$backup = $root.'/backup.sql';
MySqlTransfer::backup($target, $backup);
check(str_starts_with(file_get_contents($backup), '-- Kamalaya MySQL backup.'), 'SQL backup produced.');
check(str_contains(file_get_contents($backup),'SET @kamalaya_backup_blob=CONCAT('),'Large WhatsApp auth records use packet-sized backup statements.');
$admin = DatabaseConnection::connect($target->connection);
$created = [];
try {
    foreach (['_restore','_rollback','_legacy','_incoming'] as $suffix) {
        $name = $databaseName.$suffix;
        $admin->exec('CREATE DATABASE "'.$name.'" CHARACTER SET utf8mb4 COLLATE utf8mb4_bin');
        $created[] = $name;
    }
    $restoreSettings = $target->connection; $restoreSettings['database'] = $databaseName.'_restore';
    $restored = DatabaseConnection::connect($restoreSettings);
    // The dump emits one INSERT per line. Send complete statements separately,
    // like the mysql client, so a large image does not exceed max_allowed_packet.
    $statement='';
    foreach(file($backup) as $line){$statement.=$line;if(str_ends_with(rtrim($line),';')){$restored->exec($statement);$statement='';}}
    check(trim($statement)==='','Backup statements fully consumed.');
    check(MySqlTransfer::compare($snapshot, $restored) === $report, 'Restored SQL backup preserves all columns, binary credentials and Unicode.');
    $restored = null;
    PostgresTransfer::snapshot($sourcePath,$root.'/incoming-only.sqlite3');
    $incomingSource=new PDO('sqlite:'.$root.'/incoming-only.sqlite3');$incomingSource->exec('DELETE FROM whatsapp_messages WHERE id IN (303,304)');$incomingSource->exec('ALTER TABLE whatsapp_messages DROP COLUMN direction');$incomingSource->exec('ALTER TABLE whatsapp_messages DROP COLUMN deleted_at');$incomingSource->exec('ALTER TABLE whatsapp_accounts DROP COLUMN messages_cleared_at');
    foreach(['base_price','addons','addons_version'] as $column)$incomingSource->exec('ALTER TABLE bookings DROP COLUMN '.$column);$incomingSource=null;
    try{MySqlTransfer::compare(PostgresTransfer::sqlite($root.'/incoming-only.sqlite3'),$target->pdo);throw new LogicException('Legacy source accepted missing Add On snapshots');}
    catch(RuntimeException $error){check(str_contains($error->getMessage(),'Add On'),'Legacy comparison refuses missing Add On snapshots.');}
    $_ENV['DATABASE_URL']=preg_replace('~/'.preg_quote($databaseName,'~').'(?=\\?|$)~','/'.$databaseName.'_incoming',$url);
    $incomingTarget=new Database(false);MySqlTransfer::copy($incomingTarget,$root.'/incoming-only.sqlite3');
    check($incomingTarget->one("SELECT direction FROM whatsapp_messages WHERE id=302")['direction']==='incoming','Legacy WhatsApp source defaults to incoming without rewriting its fields.');
    check($incomingTarget->one('SELECT messages_cleared_at FROM whatsapp_accounts WHERE id=301')['messages_cleared_at']===null,'Legacy WhatsApp source has no archive boundary.');
    check($incomingTarget->one('SELECT deleted_at FROM whatsapp_messages WHERE id=302')['deleted_at']===null,'Legacy WhatsApp messages default to visible.');
    check($incomingTarget->one('SELECT base_price,addons,addons_version FROM bookings WHERE id=101')===['base_price'=>null,'addons'=>'[]','addons_version'=>1],'Older backups without Add On fields gain empty defaults.');
    $incomingTarget->pdo->exec('ALTER TABLE whatsapp_messages DROP COLUMN deleted_at');$incomingTarget->ensureWhatsApp();
    check($incomingTarget->one('SELECT deleted_at,body FROM whatsapp_messages WHERE id=302')===['deleted_at'=>null,'body'=>'Tanya reservasi 日本'],'Existing messages gain removal marker without losing content.');
    $incomingTarget->pdo->exec('ALTER TABLE whatsapp_accounts DROP COLUMN messages_cleared_at');$incomingTarget->ensureWhatsApp();
    check($incomingTarget->one('SELECT messages_cleared_at FROM whatsapp_accounts WHERE id=301')['messages_cleared_at']===null,'Existing accounts gain an empty archive boundary without deleting messages.');
    $incomingTarget->pdo->exec("UPDATE whatsapp_accounts SET messages_cleared_at='2026-12-14T00:00:00' WHERE id=301");
    try{MySqlTransfer::compare(PostgresTransfer::sqlite($root.'/incoming-only.sqlite3'),$incomingTarget->pdo);throw new LogicException('Legacy source accepted newer archive boundary');}
    catch(RuntimeException $error){check(str_contains($error->getMessage(),'batas arsip'),'Legacy comparison refuses a missing cleared archive boundary.');}
    $incomingTarget->pdo->exec('UPDATE whatsapp_accounts SET messages_cleared_at=NULL WHERE id=301');
    $incomingTarget->pdo->exec("UPDATE whatsapp_messages SET deleted_at='2026-12-15T11:03:00' WHERE id=302");
    try{MySqlTransfer::compare(PostgresTransfer::sqlite($root.'/incoming-only.sqlite3'),$incomingTarget->pdo);throw new LogicException('Legacy source accepted removed target');}
    catch(RuntimeException $error){check(str_contains($error->getMessage(),'penanda pesan'),'Legacy comparison refuses missing message removal markers.');}
    $incomingTarget->pdo->exec('UPDATE whatsapp_messages SET deleted_at=NULL WHERE id=302');
    $incomingTarget->pdo->exec("UPDATE whatsapp_messages SET direction='outgoing' WHERE id=302");
    try{MySqlTransfer::compare(PostgresTransfer::sqlite($root.'/incoming-only.sqlite3'),$incomingTarget->pdo);throw new LogicException('Legacy source accepted outgoing target');}
    catch(RuntimeException $error){check(str_contains($error->getMessage(),'pesan keluar'),'Legacy comparison refuses an outgoing target.');}
    $incomingTarget=null;$_ENV['DATABASE_URL']=$url;
    foreach (Database::IDENTITY_TABLES as $table) {
        $max = $target->one('SELECT coalesce(max(id),0) n FROM "'.$table.'"')['n'];
        $next = $target->one('SELECT auto_increment n FROM information_schema.tables WHERE table_schema=DATABASE() AND table_name=?', [$table])['n'];
        check($next > $max, 'Auto-increment follows imported IDs: '.$table);
    }
    $target->begin();
    $newId = $target->run('INSERT INTO products(name,price) VALUES(?,?)', ['After import', 1000]);
    $target->finish(false);
    check($newId > 71, 'New ID returned after import.');
    PostgresTransfer::snapshot($sourcePath, $root.'/legacy-no-wash.sqlite3');
    $legacySource = new PDO('sqlite:'.$root.'/legacy-no-wash.sqlite3');
    $legacySource->exec('ALTER TABLE bookings DROP COLUMN wash_at');
    $legacySource->exec('ALTER TABLE gift_vouchers DROP COLUMN expires_on');
    $legacySource->exec("DROP TRIGGER customer_notes_no_delete; CREATE TRIGGER customer_notes_no_delete BEFORE DELETE ON customer_note_changes BEGIN SELECT RAISE(ABORT,'Log catatan tidak dapat dihapus'); END;");
    $legacySource->exec('DROP TABLE whatsapp_message_parts; DROP TABLE whatsapp_messages; DROP TABLE whatsapp_contacts; DROP TABLE whatsapp_auth; DROP TABLE whatsapp_accounts');
    $legacySource->exec('DROP TABLE branch_service_prices; DROP TABLE branch_product_prices; DROP TABLE branch_logo_chunks; ALTER TABLE branches DROP COLUMN logo_data; ALTER TABLE branches DROP COLUMN version; ALTER TABLE branches DROP COLUMN deleted_at');
    $legacySource = null;
    $_ENV['DATABASE_URL'] = preg_replace('~/'.preg_quote($databaseName,'~').'(?=\?|$)~', '/'.$databaseName.'_legacy', $url);
    $legacyTarget = new Database(false);
    $legacyReport = MySqlTransfer::copy($legacyTarget,$root.'/legacy-no-wash.sqlite3');
    check(count($legacyReport) === 40 && $legacyTarget->one('SELECT wash_at FROM bookings WHERE id=101')['wash_at'] === null,'Old sources import with Cuci left NULL.');
    check($legacyTarget->one('SELECT logo_data,version FROM branches WHERE id=7') === ['logo_data'=>null,'version'=>1] && $legacyTarget->one('SELECT count(*) n FROM branch_service_prices')['n']===0,'Legacy sources retain default logos and shared fallback prices.');
    $legacyVoucher = $legacyTarget->one('SELECT * FROM gift_vouchers WHERE id=90');
    check($legacyVoucher['expires_on'] === null && App\GiftVoucher::present($legacyVoucher)['expires_on'] === '2027-06-30','Legacy voucher expiry derives from issue date without rewriting source data.');
    $legacyTarget->pdo->exec('ALTER TABLE bookings DROP COLUMN wash_at');
    $legacyTarget->pdo->exec('ALTER TABLE gift_vouchers DROP COLUMN expires_on');
    $legacyTarget->pdo->exec("DROP TRIGGER customer_notes_no_delete; CREATE TRIGGER customer_notes_no_delete BEFORE DELETE ON customer_note_changes FOR EACH ROW SIGNAL SQLSTATE '23000' SET MESSAGE_TEXT='Log catatan tidak dapat dihapus';");
    $legacyTarget->pdo->exec('DROP TABLE whatsapp_message_parts; DROP TABLE whatsapp_messages; DROP TABLE whatsapp_contacts; DROP TABLE whatsapp_auth; DROP TABLE whatsapp_accounts');
    $legacyTarget->pdo->exec('DROP TABLE branch_service_prices; DROP TABLE branch_product_prices; DROP TABLE branch_logo_chunks; ALTER TABLE branches DROP COLUMN logo_data; ALTER TABLE branches DROP COLUMN version; ALTER TABLE branches DROP COLUMN deleted_at');
    $upgraded = new Database();
    check($upgraded->one('SELECT wash_at FROM bookings WHERE id=101')['wash_at'] === null,'Existing MySQL tables gain a nullable Cuci column.');
    check($upgraded->one('SELECT expires_on FROM gift_vouchers WHERE id=90')['expires_on'] === null,'Existing MySQL tables gain a nullable expiry column.');
    check(MySqlTransfer::compare(PostgresTransfer::sqlite($root.'/legacy-no-wash.sqlite3'),$upgraded->pdo) === $legacyReport,'Additive migration preserves every old column.');
    $upgraded = null; $legacyTarget = null;
    PostgresTransfer::snapshot($sourcePath, $root.'/invalid.sqlite3');
    $bad = new PDO('sqlite:'.$root.'/invalid.sqlite3');
    $bad->exec("INSERT INTO products(id,name,price) VALUES(2147483650,'Out of integer range',1)");
    $bad = null;
    $_ENV['DATABASE_URL'] = preg_replace('~/'.preg_quote($databaseName,'~').'(?=\?|$)~', '/'.$databaseName.'_rollback', $url);
    $rollback = new Database(false);
    try { MySqlTransfer::copy($rollback, $root.'/invalid.sqlite3'); throw new LogicException('Invalid import allowed.'); }
    catch (PDOException $error) { check($error->getCode() === '22003', 'Out of range import aborts.'); }
    MySqlTransfer::assertEmpty($rollback);
    check($rollback->one('SELECT count(*) n FROM products')['n'] === 0 && $rollback->one('SELECT count(*) n FROM branches')['n'] === 0, 'Failed import rolls back every data row; initialized schema is retained.');
    $rollback = null;
} finally {
    foreach ($created as $name) $admin->exec('DROP DATABASE "'.$name.'"');
}
echo 'Passed '.$checks.' MySQL migration, complete-data comparison, backup/restore, constraints, concurrency and rollback checks.'.PHP_EOL;
echo 'Fixture artifacts: '.$root.PHP_EOL;
