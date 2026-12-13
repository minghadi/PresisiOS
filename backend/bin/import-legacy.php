<?php
// VACUUM INTO includes committed WAL data in a consistent SQLite snapshot.
$source = $argv[1] ?? dirname(__DIR__,2).'/data/kamalaya.sqlite3';
$target = $argv[2] ?? dirname(__DIR__).'/var/kamalaya.sqlite3';
if (!is_file($source) || file_exists($target)) {
    fwrite(STDERR,"Sumber tidak ditemukan atau database tujuan sudah ada. Pilih tujuan baru.\n"); exit(1);
}
if (!is_dir(dirname($target))) { mkdir(dirname($target),0700,true); }
$db = new PDO('sqlite:file:'.str_replace('\\','/',realpath($source)).'?mode=ro',null,null,[PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION]);
$db->exec('PRAGMA busy_timeout=15000');
$db->exec('VACUUM INTO '.$db->quote($target));
$copy = new PDO('sqlite:'.$target);
if ($copy->query('PRAGMA integrity_check')->fetchColumn() !== 'ok') { throw new RuntimeException('Pemeriksaan integritas gagal.'); }
if ($copy->query("SELECT name FROM sqlite_master WHERE type='table' AND name='studio_drafts'")->fetchColumn()) {
    $copy->exec("UPDATE studio_drafts SET status='hold' WHERE status='processing'");
}
echo "Database berhasil disalin dan diperiksa.\n";
