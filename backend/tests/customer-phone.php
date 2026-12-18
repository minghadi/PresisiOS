<?php
require dirname(__DIR__).'/vendor/autoload.php';
use App\CustomerService;
use Symfony\Component\HttpKernel\Exception\HttpException;

$cases=json_decode(file_get_contents(__DIR__.'/customer-phone-cases.json'),true,512,JSON_THROW_ON_ERROR);
$checks=0;
foreach($cases['valid'] as [$input,$expected]){
    if(CustomerService::phone($input)!==$expected)throw new RuntimeException('Phone format was not normalized');
    if(CustomerService::phoneKey($input)!==CustomerService::phoneKey($expected))throw new RuntimeException('Customer/WhatsApp identity changed');
    $checks+=2;
}
foreach($cases['invalid'] as $input){
    try{CustomerService::phone($input);throw new RuntimeException('Invalid phone accepted');}
    catch(HttpException $error){if($error->getStatusCode()!==400)throw $error;$checks++;}
}
echo 'Passed '.$checks." customer phone validation and identity checks.\n";
