<?php
require dirname(__DIR__).'/vendor/autoload.php';
if (is_file(dirname(__DIR__).'/.env.local')) (new Symfony\Component\Dotenv\Dotenv())->load(dirname(__DIR__).'/.env.local');
$options = getopt('',['source:','ratus-duration:','apply']);
try {
    $source = $options['source'] ?? '';
    if (!is_file($source)) throw new RuntimeException('Gunakan --source=PATH untuk file Markdown price list.');
    $markdown = file_get_contents($source);
    $duration = isset($options['ratus-duration']) ? filter_var($options['ratus-duration'],FILTER_VALIDATE_INT) : null;
    if ($duration === false) throw new RuntimeException('Durasi Ratus tidak valid.');
    $items = App\PriceListImport::parse($markdown,$duration);
    $provenance = ['file'=>basename($source),'sha256'=>hash('sha256',$markdown),'ratus_duration_confirmed'=>$duration];
    if (!isset($options['apply'])) {
        echo json_encode(['preview'=>true,'variants'=>count($items),'treatment_names'=>count(array_unique(array_column($items,'name'))),'source'=>$provenance,'items'=>$items],JSON_PRETTY_PRINT|JSON_UNESCAPED_UNICODE),PHP_EOL;
        exit;
    }
    $db = new App\Database();
    if (!$db->isMySql()) throw new RuntimeException('CLI operasional ini memerlukan koneksi MySQL aktif.');
    $prefix = dirname(__DIR__).'/var/pre-price-list-'.date('Ymd-His').'-'.bin2hex(random_bytes(4));
    App\MySqlTransfer::backup($db,$prefix.'.sql');
    file_put_contents($prefix.'.source.md',$markdown);
    $result = App\PriceListImport::replace($db,$items,$provenance);
    $report = ['applied'=>true,'backup'=>basename($prefix.'.sql'),'source'=>$provenance,'result'=>$result];
    file_put_contents($prefix.'.report.json',json_encode($report,JSON_PRETTY_PRINT|JSON_UNESCAPED_UNICODE));
    echo json_encode($report,JSON_PRETTY_PRINT|JSON_UNESCAPED_UNICODE),PHP_EOL;
} catch (Throwable $error) {
    fwrite(STDERR,'Import belum selesai: '.$error->getMessage().PHP_EOL);
    exit(1);
}
