<?php
namespace App;

/** Additive booking snapshots; existing service IDs and transaction values stay intact. */
final class AddOnMigration
{
    public static function ensure(Database $db): void
    {
        $columns=$db->isMySql() ? array_column($db->rows("SELECT column_name FROM information_schema.columns WHERE table_schema=DATABASE() AND table_name='bookings'"),'column_name')
            : ($db->isPostgres() ? array_column($db->rows("SELECT column_name FROM information_schema.columns WHERE table_schema='public' AND table_name='bookings'"),'column_name') : array_column($db->rows('PRAGMA table_info(bookings)'),'name'));
        if(in_array('addons',$columns,true))return;
        if($db->isMySql()){
            $lock='presisios-addons-'.substr(hash('sha256',$db->connection['database']),0,24);
            Database::check((int)$db->one('SELECT GET_LOCK(?,15) acquired',[$lock])['acquired']===1,'Migrasi Add On sedang diproses. Coba kembali.',503);
            try{self::serverDuration($db);self::columns($db,$columns);}finally{$db->one('SELECT RELEASE_LOCK(?) released',[$lock]);}
        }elseif($db->isPostgres()){
            $own=!$db->writing;if($own)$db->begin();try{self::serverDuration($db);self::columns($db,$columns);if($own)$db->finish(true);}catch(\Throwable $e){if($own)$db->finish(false);throw $e;}
        }else{
            $sql=$db->one("SELECT sql FROM sqlite_master WHERE type='table' AND name='services'")['sql'];
            $updated=preg_replace('/CHECK\s*\(\s*duration\s+IN\s*\(\s*30\s*,\s*60\s*,\s*90\s*,\s*120\s*\)\s*\)/i','CHECK(duration IN (0,30,60,90,120))',$sql,1,$changed);
            $file=$db->pdo->query('PRAGMA database_list')->fetch()['file'];
            if($file && $db->one('SELECT id FROM users LIMIT 1'))$db->pdo->exec('VACUUM INTO '.$db->pdo->quote(dirname($file).'/pre-addons-'.date('Ymd-His').'-'.bin2hex(random_bytes(3)).'.sqlite3'));
            $db->pdo->exec('PRAGMA foreign_keys=OFF');$db->begin();
            try{
                if($changed){
                    $updated=preg_replace('/^CREATE TABLE\s+(?:IF NOT EXISTS\s+)?["`]?services["`]?/i','CREATE TABLE services_addon_migration',$updated);
                    $extras=$db->rows("SELECT sql FROM sqlite_master WHERE tbl_name='services' AND type IN ('index','trigger') AND sql IS NOT NULL");
                    $names=array_column($db->rows('PRAGMA table_info(services)'),'name');$list=implode(',',array_map(fn($v)=>'"'.str_replace('"','""',$v).'"',$names));
                    $db->pdo->exec($updated);$db->pdo->exec('INSERT INTO services_addon_migration('.$list.') SELECT '.$list.' FROM services');
                    $db->pdo->exec('DROP TABLE services; ALTER TABLE services_addon_migration RENAME TO services');
                    foreach($extras as $extra)$db->pdo->exec($extra['sql']);
                }
                self::columns($db,$columns);Database::check(!$db->rows('PRAGMA foreign_key_check'),'Relasi Add On gagal diverifikasi.',500);$db->finish(true);
            }catch(\Throwable $e){$db->finish(false);throw $e;}finally{$db->pdo->exec('PRAGMA foreign_keys=ON');}
        }
    }

    private static function serverDuration(Database $db): void
    {
        $maria=$db->isMySql() && str_contains(strtolower((string)$db->pdo->getAttribute(\PDO::ATTR_SERVER_VERSION)),'mariadb');
        $checks=$db->isMySql() ? $db->rows("SELECT c.CONSTRAINT_NAME name,c.CHECK_CLAUSE clause_text FROM information_schema.CHECK_CONSTRAINTS c JOIN information_schema.TABLE_CONSTRAINTS t ON t.CONSTRAINT_SCHEMA=c.CONSTRAINT_SCHEMA AND t.CONSTRAINT_NAME=c.CONSTRAINT_NAME".($maria?' AND c.TABLE_NAME=t.TABLE_NAME':'')." WHERE t.TABLE_SCHEMA=DATABASE() AND t.TABLE_NAME='services' AND t.CONSTRAINT_TYPE='CHECK'")
            : $db->rows("SELECT conname name,pg_get_constraintdef(oid) clause_text FROM pg_constraint WHERE conrelid='services'::regclass AND contype='c'");
        foreach($checks as $check){
            if(!preg_match('/\bduration\b/i',$check['clause_text']))continue;
            if(preg_match('/\b0\b/',$check['clause_text']))continue;
            if($maria && $check['name']==='duration'){
                // MariaDB column-level CHECKs are replaced through MODIFY COLUMN.
                $db->pdo->exec('ALTER TABLE services MODIFY COLUMN duration INTEGER NOT NULL CHECK(duration IN (0,30,60,90,120))');continue;
            }
            $name='"'.str_replace('"','""',$check['name']).'"';
            $drop=$db->isMySql() && !$maria ? 'DROP CHECK ' : 'DROP CONSTRAINT ';
            $db->pdo->exec('ALTER TABLE services '.$drop.$name.', ADD CONSTRAINT services_addon_duration CHECK(duration IN (0,30,60,90,120))');
        }
    }

    private static function columns(Database $db,array $columns): void
    {
        foreach(['base_price'=>'INTEGER','addons_version'=>'INTEGER NOT NULL DEFAULT 1','addons'=>($db->isMySql()?"LONGTEXT NOT NULL DEFAULT ('[]')":"TEXT NOT NULL DEFAULT '[]'")] as $name=>$definition){
            if(in_array($name,$columns,true))continue;
            try{$db->pdo->exec('ALTER TABLE bookings ADD COLUMN '.$name.' '.$definition);}
            catch(\PDOException $e){if(!in_array((string)$e->getCode(),['42S21','42701'],true) && !str_contains($e->getMessage(),'duplicate column'))throw $e;}
        }
    }
}
