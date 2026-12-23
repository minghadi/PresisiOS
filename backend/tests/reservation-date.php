<?php
require dirname(__DIR__).'/vendor/autoload.php';
use App\{Access,Database,Operations};
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Session\Session;
use Symfony\Component\HttpFoundation\Session\Storage\MockArraySessionStorage;
use Symfony\Component\HttpKernel\Exception\HttpException;

$_ENV['DATABASE_URL']='';$_ENV['DATABASE_PATH']=':memory:';$_ENV['APP_ENV']='test';putenv('KAMALAYA_TEST_CLOCK=2026-11-26T23:59:00');
$db=new Database();
$db->pdo->exec("INSERT INTO branches(id,name) VALUES(1,'Test');
INSERT INTO users(id,name,email,password,role,branch_id,off_day,shift_start,shift_end) VALUES(1,'Cashier','cashier@example.test','!fixture','kasir',1,6,'11:00','20:00'),(2,'Therapist','therapist@example.test','!fixture','terapis',1,6,'11:00','20:00');
INSERT INTO services(id,name,duration,price) VALUES(1,'Test service',30,100000);
INSERT INTO branch_service_prices(branch_id,service_id,price) VALUES(1,1,100000);
INSERT INTO therapist_services(user_id,service_id) VALUES(2,1)");
$ops=new Operations($db,new Access($db));$ops->user=$db->one('SELECT * FROM users WHERE id=1');$checks=0;
function booking(string $key,string $planned,int $expected=200):?int{
    global $db,$ops,$checks;
    $db->begin();
    try{
        $request=Request::create('/api/bookings','POST');$request->setSession(new Session(new MockArraySessionStorage()));
        $result=$ops->dispatch($request,'bookings',['request_key'=>$key,'branch_id'=>1,'customer'=>'Test customer','phone'=>'081234567890','service_id'=>1,'therapist_id'=>2,'kind'=>'reservasi','planned'=>$planned]);
        if($expected!==200)throw new RuntimeException('Invalid reservation accepted');
        $db->finish(true);$checks++;return $result['id'];
    }catch(HttpException $error){$db->finish(false);if($error->getStatusCode()!==$expected)throw $error;$checks++;return null;}
}
$id=booking('elapsed-today','2026-11-26T11:00');
if($db->one('SELECT planned FROM bookings WHERE id=?',[$id])['planned']!=='2026-11-26T11:00:00')throw new RuntimeException('Elapsed reservation was not saved');$checks++;
booking('previous-day','2026-11-25T19:00',400);
booking('previous-day-last-minute','2026-11-25T23:59',400);
booking('future','2026-11-27T11:00');
booking('today-conflict','2026-11-26T11:00',409);
booking('outside-hours','2026-11-26T10:00',400);
booking('close-buffer','2026-11-26T19:30',400);
echo 'Passed '.$checks." reservation date, elapsed time, capacity and operating-hour checks.\n";
