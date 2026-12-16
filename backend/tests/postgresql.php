<?php
/** Integration tests against a disposable, loopback-only PostgreSQL cluster. */
require dirname(__DIR__).'/vendor/autoload.php';
use App\{Database, DatabaseConnection, PostgresTransfer};

$url = getenv('KAMALAYA_TEST_DATABASE_URL') ?: '';
$parts = parse_url($url);
if (!$parts || !in_array($parts['host'] ?? '', ['127.0.0.1','localhost','::1'], true) || !preg_match('~^/(kamalaya|presisios)_test_[a-z0-9_]+$~', $parts['path'] ?? '')) throw new RuntimeException('Tests require a dedicated loopback PostgreSQL test URL.');
$databaseName = ltrim($parts['path'], '/');
$prefix = preg_replace('~[^a-z0-9_]~', '', $databaseName);
$root = dirname(__DIR__).'/var/postgresql-tests-'.bin2hex(random_bytes(4));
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
$pdo->exec('INSERT INTO branch_service_prices VALUES(7,70,125000,1,3,NULL); INSERT INTO branch_product_prices VALUES(7,71,72000,0,2,NULL)');
$logo='data:image/png;base64,'.base64_encode(file_get_contents(dirname(__DIR__,2).'/frontend/public/logo.png'));
$pdo->prepare('UPDATE branches SET logo_data=?,version=4 WHERE id=7')->execute([$logo]);
$pdo->exec("INSERT INTO branches(id,name,deleted_at) VALUES(8,'Cabang arsip','2026-12-13T12:05:00')");
$query=$pdo->prepare('INSERT INTO branch_logo_chunks VALUES(?,?,?)');$query->bindValue(1,7,PDO::PARAM_INT);$query->bindValue(2,0,PDO::PARAM_INT);$query->bindValue(3,file_get_contents(dirname(__DIR__,2).'/frontend/public/logo.png'),PDO::PARAM_LOB);$query->execute();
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
PostgresTransfer::snapshot($sourcePath, $root.'/snapshot.sqlite3');
$snapshot = PostgresTransfer::sqlite($root.'/snapshot.sqlite3');
$_ENV['DATABASE_URL'] = $url;
$target = new Database(false);
$checks = 0;
function check(bool $ok, string $message): void { global $checks; if (!$ok) throw new RuntimeException($message); $checks++; }

$report = PostgresTransfer::copy($target, $root.'/snapshot.sqlite3');
check(count($report) === 40, 'All 40 tables must be verified.');
check(count(array_filter($report, fn($item) => $item['rows'] > 0)) === 40, 'Fixture covers every table.');
check($target->one('SELECT logo_data,version FROM branches WHERE id=7') === ['logo_data'=>$logo,'version'=>4],'Branch logo retained.');
check($target->one('SELECT deleted_at FROM branches WHERE id=8')['deleted_at']==='2026-12-13T12:05:00','Archived branch retained.');
check($target->one('SELECT customer_arrived_at FROM bookings WHERE id=101')['customer_arrived_at'] === '2026-12-13T10:58:00', 'Timestamps retained.');
check($target->one('SELECT wash_at FROM bookings WHERE id=101')['wash_at'] === '2026-12-13T10:59:00', 'Cuci timestamp retained.');
check($target->one('SELECT count(*) n FROM customer_note_changes WHERE booking_id IS NOT DISTINCT FROM ?', [null])['n'] === 1, 'Null note selectors work.');
check($target->one('SELECT count(*) n FROM customer_note_changes WHERE booking_id IS NOT DISTINCT FROM ?', [101])['n'] === 1, 'Visit note selectors work.');
try { PostgresTransfer::copy($target, $root.'/snapshot.sqlite3'); throw new LogicException('Nonempty import unexpectedly allowed.'); }
catch (RuntimeException $error) { check(str_contains($error->getMessage(), 'sudah') || str_contains($error->getMessage(), 'berisi'), 'Refuse existing destination.'); }
check(PostgresTransfer::compare($snapshot, $target->pdo) === $report, 'Refusal leaves all data unchanged.');

foreach (['UPDATE customer_note_changes SET after_text=\'tamper\'', 'DELETE FROM customer_note_changes'] as $sql) {
    try { $target->pdo->exec($sql); throw new LogicException('Immutable log mutation allowed.'); }
    catch (PDOException $error) { check($error->getCode() === '23000', 'Immutable log trigger enforced.'); }
}
try { $target->pdo->exec("INSERT INTO therapist_services VALUES(9999,70)"); throw new LogicException('Invalid FK allowed.'); }
catch (PDOException $error) { check($error->getCode() === '23503', 'Foreign keys enforced.'); }

$second = new Database();
$target->begin();
$second->pdo->exec("SET lock_timeout='150ms'");
try { $second->begin(); throw new LogicException('Concurrent write lock bypassed.'); }
catch (PDOException $error) { check($error->getCode() === '55P03' && !$second->writing, 'Write lock timeout safely rolls back.'); }
$target->finish(true);
$second->begin(); $second->finish(true);
check(!$second->writing, 'Lock released with transaction.');

$backup = $root.'/backup.sql';
PostgresTransfer::backup($target, $backup);
check(str_starts_with(file_get_contents($backup), '-- Kamalaya PostgreSQL backup.'), 'SQL backup written.');
$adminSettings = $target->connection; $adminSettings['database'] = 'postgres';
$admin = DatabaseConnection::connect($adminSettings);
$restoreName = $prefix.'_restore'; $badName = $prefix.'_rollback';
foreach ([$restoreName, $badName] as $name) $admin->exec('CREATE DATABASE "'.$name.'"');
try {
    $restoreSettings = $target->connection; $restoreSettings['database'] = $restoreName;
    $restored = DatabaseConnection::connect($restoreSettings);
    $restored->exec(file_get_contents($backup));
    check(PostgresTransfer::compare($snapshot, $restored) === $report, 'Backup restore preserves every field, binary value and hash.');
    $restored = null;
    foreach (Database::IDENTITY_TABLES as $table) {
        $max = $target->one('SELECT coalesce(max(id),0) n FROM "'.$table.'"')['n'];
        $next = $target->one("SELECT nextval(pg_get_serial_sequence('$table','id')) n")['n'];
        check($next === $max + 1, 'Identity sequence follows imported IDs: '.$table);
    }
    $target->begin();
    $newId = $target->run('INSERT INTO products(name,price) VALUES(?,?)', ['After import', 1000]);
    $target->finish(true);
    check($newId > 71, 'RETURNING id is correct.');

    PostgresTransfer::snapshot($sourcePath, $root.'/invalid.sqlite3');
    $bad = new PDO('sqlite:'.$root.'/invalid.sqlite3');
    $bad->exec("INSERT INTO products(id,name,price) VALUES(2147483650,'Out of integer range',1)");
    $bad = null;
    $_ENV['DATABASE_URL'] = preg_replace('~/'.$databaseName.'(?=\?|$)~', '/'.$badName, $url);
    $rollback = new Database(false);
    try { PostgresTransfer::copy($rollback, $root.'/invalid.sqlite3'); throw new LogicException('Invalid import allowed.'); }
    catch (PDOException $error) { check($error->getCode() === '22003', 'Invalid data aborts the import.'); }
    check($rollback->one("SELECT count(*) n FROM pg_tables WHERE schemaname='public'")['n'] === 0, 'Failed import rolls back schema and all rows.');
    $rollback = null;
} finally {
    foreach ([$restoreName, $badName] as $name) $admin->exec('DROP DATABASE "'.$name.'" WITH (FORCE)');
}
echo 'Passed '.$checks.' PostgreSQL migration, full-data comparison, backup/restore, concurrency and rollback checks.'.PHP_EOL;
echo 'Fixture and verification artifacts: '.$root.PHP_EOL;
