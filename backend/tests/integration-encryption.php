<?php
require dirname(__DIR__).'/vendor/autoload.php';
use App\{Access,AiService,Database,IntegrationVault,Operations};
use Symfony\Component\Dotenv\Dotenv;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpKernel\Exception\HttpException;

$_ENV['APP_ENV']='test';$_ENV['DATABASE_URL']=getenv('KAMALAYA_TEST_DATABASE_URL') ?: '';$_ENV['DATABASE_PATH']=':memory:';
$portableOnly=in_array('--portable-only',$argv,true);$checks=0;
function check(bool $ok,string $label):void{global $checks;if(!$ok)throw new RuntimeException($label);$checks++;}
function reject(callable $call,string $label):void{try{$call();throw new LogicException('Expected rejection: '.$label);}catch(HttpException $error){check($error->getStatusCode()===503,$label);}}
function setKey(?string $key):void{if($key===null){unset($_ENV['INTEGRATION_ENCRYPTION_KEY']);putenv('INTEGRATION_ENCRYPTION_KEY');}else{$_ENV['INTEGRATION_ENCRYPTION_KEY']=$key;putenv('INTEGRATION_ENCRYPTION_KEY='.$key);}}

$master=base64_encode(random_bytes(32));setKey($master);$vault=new IntegrationVault('Linux');
foreach(['apify','firecrawl','brightdata'] as $provider){
    foreach(['test-only-key-1234',str_repeat('A',4096)] as $plain){
        $encrypted=$vault->encrypt($provider,$plain);
        check(str_starts_with($encrypted,'KIC1') && !str_contains($encrypted,$plain),'Only encrypted credential bytes are stored');
        check($vault->decrypt($provider,$encrypted)===$plain,'Portable encryption round trip');
        check($vault->encrypt($provider,$plain)!==$encrypted,'Each save uses a fresh IV');
    }
}
$encrypted=$vault->encrypt('apify','test-only-key-1234');
reject(fn()=>$vault->decrypt('firecrawl',$encrypted),'Ciphertext remains bound to its provider');
$changed=$encrypted;$changed[strlen($changed)-1]=chr(ord($changed[strlen($changed)-1])^1);
reject(fn()=>$vault->decrypt('apify',$changed),'Modified ciphertext is rejected');
reject(fn()=>$vault->decrypt('apify',substr($encrypted,0,25)),'Truncated envelope is rejected');
setKey(base64_encode(random_bytes(32)));reject(fn()=>$vault->decrypt('apify',$encrypted),'Wrong server key is rejected');
foreach(['0','not-base64',base64_encode(random_bytes(31)),base64_encode(random_bytes(33))] as $invalid){setKey($invalid);reject(fn()=>$vault->encrypt('apify','test-only-key'),'Invalid master key is rejected without fallback');}
setKey(null);reject(fn()=>$vault->encrypt('apify','test-only-key'),'Linux without configured key returns an actionable error');
reject(fn()=>$vault->decrypt('apify',$encrypted),'Portable ciphertext requires its master key');
reject(fn()=>$vault->decrypt('apify','legacy-Windows-protected-data'),'Linux rejects legacy DPAPI without invoking PowerShell');

if(!$portableOnly && PHP_OS_FAMILY==='Windows'){
    $process=proc_open(['powershell.exe','-NoProfile','-NonInteractive','-ExecutionPolicy','Bypass','-File',dirname(__DIR__).'/bin/protect.ps1'],[0=>['pipe','r'],1=>['pipe','w'],2=>['pipe','w']],$pipes,null,null,['bypass_shell'=>true,'create_no_window'=>true]);
    if(!is_resource($process))throw new RuntimeException('Windows compatibility fixture unavailable');
    fwrite($pipes[0],'test-legacy-api-key');fclose($pipes[0]);$legacy=base64_decode(trim(stream_get_contents($pipes[1])),true);fclose($pipes[1]);stream_get_contents($pipes[2]);fclose($pipes[2]);
    check(proc_close($process)===0 && $legacy!==false,'Original Windows protect script creates fixture');
    setKey($master);check((new IntegrationVault())->decrypt('apify',$legacy)==='test-legacy-api-key','Existing DPAPI rows remain readable after portable configuration');
    setKey(null);$windows=new IntegrationVault();$legacyNew=$windows->encrypt('apify','test-windows-api-key');check($windows->decrypt('apify',$legacyNew)==='test-windows-api-key','Windows compatibility fallback still round trips');
}

setKey($master);$db=new Database();if($db->one('SELECT count(*) n FROM users')['n']!==0)throw new RuntimeException('Use an empty isolated database');
$db->pdo->exec("INSERT INTO branches(id,name) VALUES(1,'Test');INSERT INTO users(id,name,email,password,role,branch_id) VALUES(1,'Owner','owner@example.test','!fixture','owner',NULL),(2,'Manager','manager@example.test','!fixture','manager',1)");
$ops=new Operations($db,new Access($db));$ops->user=$db->one('SELECT * FROM users WHERE id=1');$api=new AiService($db,$ops);
function request(string $path,?array $payload=null):array{global $db,$api;$r=Request::create('/api/'.$path,$payload===null?'GET':'POST');if($payload!==null)$db->begin();try{$result=$api->dispatch($r,$path,$payload??[]);if($payload!==null)$db->finish(true);return $result;}catch(Throwable $error){if($payload!==null)$db->finish(false);throw $error;}}
foreach(['apify','firecrawl','brightdata'] as $provider){
    $plain='test-only-'.$provider.'-key-9876';request('integrations/'.$provider,['key'=>$plain]);
    $row=$db->one('SELECT * FROM integration_credentials WHERE provider=?',[$provider]);$bytes=is_resource($row['encrypted'])?stream_get_contents($row['encrypted']):$row['encrypted'];
    check($vault->decrypt($provider,$bytes)===$plain && $row['suffix']==='9876','Integration saves encrypted BLOB and masked suffix');
    $listing=json_encode(request('integrations'));check(!str_contains($listing,$plain) && !str_contains($listing,$master) && str_contains($listing,'9876'),'API response contains no plaintext key or server key');
    request('integrations/'.$provider,['key'=>$plain.'-updated']);$updated=$db->one('SELECT encrypted FROM integration_credentials WHERE provider=?',[$provider])['encrypted'];if(is_resource($updated))$updated=stream_get_contents($updated);
    check($vault->decrypt($provider,$updated)===$plain.'-updated','Replacing a provider key stores the replacement');
}
$before=$db->one("SELECT * FROM integration_credentials WHERE provider='apify'");setKey('invalid');reject(fn()=>request('integrations/apify',['key'=>'test-replacement-key']),'Invalid encryption configuration does not overwrite a provider key');
check($db->one("SELECT * FROM integration_credentials WHERE provider='apify'")===$before,'Failed save preserves stored ciphertext');
setKey(null);request('integrations/apify',['action'=>'delete']);check(!$db->one("SELECT provider FROM integration_credentials WHERE provider='apify'"),'Owner can remove a stored key without decrypting it');
$ops->user=$db->one('SELECT * FROM users WHERE id=2');try{request('integrations/apify',['key'=>'test-manager-denied']);throw new LogicException('Manager saved integration without permission');}catch(HttpException $error){check($error->getStatusCode()===403,'Integration access control remains enforced');}
$audits=json_encode($db->rows('SELECT details FROM audit'));check(!str_contains($audits,'test-only-') && !str_contains($audits,$master),'Audit never contains credentials');

if(!$portableOnly){
    $directory=dirname(__DIR__).'/var/integration-key-tests-'.bin2hex(random_bytes(5));mkdir($directory,0700,true);$envFile=$directory.'/.env.local';$original="APP_ENV=test\nAPP_SECRET=test-fixture-secret\n";file_put_contents($envFile,$original);
    $childEnv=getenv();unset($childEnv['INTEGRATION_ENCRYPTION_KEY']);
    $run=function(string $action)use($envFile,$childEnv):array{$process=proc_open([PHP_BINARY,dirname(__DIR__).'/bin/integration-key.php',$action,'--env-file',$envFile],[0=>['pipe','r'],1=>['pipe','w'],2=>['pipe','w']],$pipes,null,$childEnv,['bypass_shell'=>true,'create_no_window'=>true]);if(!is_resource($process))throw new RuntimeException('CLI fixture process unavailable');fclose($pipes[0]);$out=stream_get_contents($pipes[1]);fclose($pipes[1]);$err=stream_get_contents($pipes[2]);fclose($pipes[2]);return [proc_close($process),$out.$err];};
    try{
        [$code,$output]=$run('--initialize');$contents=file_get_contents($envFile);$values=(new Dotenv())->parse($contents);$generated=$values['INTEGRATION_ENCRYPTION_KEY']??'';
        check($code===0 && strlen(base64_decode($generated,true))===32 && str_starts_with($contents,$original),'CLI initializes one key and preserves existing environment');
        check(!str_contains($output,$generated),'CLI never prints the generated key');
        [$code]=$run('--initialize');check($code===0 && file_get_contents($envFile)===$contents,'Repeated initialization never rotates an existing key');
        [$code]=$run('--check');check($code===0 && file_get_contents($envFile)===$contents,'CLI readiness check does not modify configuration');
        file_put_contents($envFile,$original."INTEGRATION_ENCRYPTION_KEY=invalid\n");$invalidContents=file_get_contents($envFile);[$code,$output]=$run('--initialize');check($code!==0 && file_get_contents($envFile)===$invalidContents && !str_contains($output,'test-fixture-secret'),'Invalid configured key is not overwritten or exposed');
    }finally{unlink($envFile);rmdir($directory);}
}
echo 'Passed '.$checks.' integration encryption, credential storage and configuration checks ('.$db->connection['driver'].($portableOnly?', proc_open disabled':'').").\n";
