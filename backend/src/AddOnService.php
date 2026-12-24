<?php
namespace App;

/** Add On lines are immutable-price snapshots attached to the primary treatment. */
final class AddOnService
{
    public static function lines(array $booking): array
    {
        $value=$booking['addons'] ?? '[]';
        return is_array($value) ? $value : json_decode($value,true,512,JSON_THROW_ON_ERROR);
    }

    public static function present(array $booking): array
    {
        $booking['addons']=self::lines($booking);
        $booking['base_price']=$booking['base_price'] ?? $booking['price'];
        $booking['addon_total']=self::total($booking['addons']);
        $booking['addons_version']=$booking['addons_version'] ?? 1;
        return $booking;
    }

    public static function selection(mixed $input): array
    {
        Database::check(is_array($input) && array_is_list($input) && count($input)<=50,'Daftar Add On tidak valid. Maksimal 50 jasa tambahan.');
        $result=[];
        foreach($input as $line){
            Database::check(is_array($line),'Item Add On tidak valid.');
            $id=Database::integer($line['service_id'] ?? null,1);
            $quantity=Database::integer($line['quantity'] ?? 1,1,99);
            Database::check(!isset($result[$id]),'Add On yang sama hanya boleh tercantum satu kali.');
            $result[$id]=['service_id'=>$id,'quantity'=>$quantity];
        }
        ksort($result);return array_values($result);
    }

    public static function quote(Database $db,int $branch,mixed $input,array $saved=[]): array
    {
        $existing=array_column($saved,null,'service_id');$lines=[];
        foreach(self::selection($input) as $selected){
            $id=$selected['service_id'];$quantity=$selected['quantity'];$old=$existing[$id] ?? null;
            if(!$old || $quantity>$old['quantity']){
                $offer=CatalogService::offer($db,$branch,$id);
                Database::check($offer && $offer['duration']===0 && $offer['active'] && $offer['price']>0,'Add On tidak ditawarkan atau harga cabang belum diatur.',409);
            }
            $lines[]=['service_id'=>$id,'name'=>$old['name'] ?? $offer['name'],'unit_price'=>$old['unit_price'] ?? $offer['price'],'quantity'=>$quantity];
        }
        self::total($lines);return $lines;
    }

    public static function total(array $lines): int
    {
        $total=0;foreach($lines as $line)$total+=$line['unit_price']*$line['quantity'];
        return Database::integer($total,0,1000000000);
    }

    public static function save(Database $db,Operations $operations,array $booking,array $lines): array
    {
        $old=self::lines($booking);
        if($old===$lines)return $booking;
        Database::check(!$db->one('SELECT id FROM payments WHERE booking_id=?',[$booking['id']]),'Add On transaksi yang sudah dibayar tidak dapat diubah.',409);
        Database::check($booking['status']!=='dibatalkan','Add On transaksi yang dibatalkan tidak dapat diubah.',409);
        $base=$booking['base_price'] ?? $booking['price'];$price=Database::integer($base+self::total($lines),1,1000000000);
        $db->run('UPDATE bookings SET base_price=?,addons=?,price=?,addons_version=addons_version+1 WHERE id=?',[$base,json_encode($lines,JSON_UNESCAPED_UNICODE|JSON_THROW_ON_ERROR),$price,$booking['id']]);
        $operations->audit('Add On reservasi diubah',['booking_id'=>$booking['id'],'sebelum'=>$old,'sesudah'=>$lines,'subtotal'=>$price],$booking['branch_id']);
        return array_replace($booking,['base_price'=>$base,'addons'=>$lines,'price'=>$price,'addons_version'=>($booking['addons_version']??1)+1]);
    }
}
