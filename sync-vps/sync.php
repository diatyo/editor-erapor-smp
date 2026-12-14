<?php
declare(strict_types=1);

require __DIR__.'/audit.php';
require __DIR__.'/laporan.php';
require __DIR__.'/google-sheets.php';

function configSync(string $path): array
{
    $config=bacaJson($path);
    foreach (['instalasi_erapor','npsn','semester','spreadsheet_id'] as $key) {
        if (!is_string($config[$key] ?? null) || trim($config[$key])==='') {
            throw new RuntimeException("Isi $key dalam config.json.");
        }
    }
    if (!preg_match('/^20\d{2}[12]$/D',$config['semester']) || !preg_match('/^\d{8}$/D',$config['npsn'])) {
        throw new RuntimeException('Kode semester atau NPSN pada config.json tidak valid.');
    }
    $config['ca_file'] = $config['ca_file'] ?? null;
    if ($config['ca_file']!==null && (!is_string($config['ca_file']) || !is_readable($config['ca_file']))) {
        throw new RuntimeException('Berkas CA pada config.json tidak bisa dibaca.');
    }
    return $config;
}

if (PHP_SAPI==='cli' && realpath($_SERVER['SCRIPT_FILENAME'] ?? '')===__FILE__) {
    $mode=$argv[1] ?? '--sync';
    $lock=null;
    $exit=0;
    date_default_timezone_set('Asia/Jakarta');
    try {
        if (!in_array($mode,['--sync','--cek','--audit'],true))throw new RuntimeException('Gunakan --sync, --cek, atau --audit.');
        $config=configSync($argv[2] ?? __DIR__.'/config.json');
        if ($mode==='--sync') {
            $lock=@fopen(__DIR__.'/sinkron.lock','c');
            if ($lock===false)throw new RuntimeException('File kunci sinkronisasi tidak dapat dibuka.');
            if (!flock($lock,LOCK_EX|LOCK_NB)) {
                echo 'Sinkronisasi sebelumnya masih berjalan.',PHP_EOL;
                exit(0);
            }
        }
        $audit=auditRapor($config['instalasi_erapor'],$config['semester'],$config['npsn']);
        $reports=olahAudit($audit);
        if ($mode==='--audit') {
            $message=sprintf('Audit lokal OK | %s | %d kelas | %d siswa.',
                $config['semester'],count($reports),count($audit['students']));
        } else {
            $api=new GoogleSheets($config['spreadsheet_id'],bacaJson(__DIR__.'/service-account.json'),$config['ca_file']);
            $metadata=$api->metadata();
            $tabs=daftarTab($metadata,$reports);
            $old=$api->nilai(rentangBaca($reports));
            $period=$audit['info']['nama_semester'];
            $plan=rencanakan($tabs,$old,$reports,$config['semester'],$period,date('d/m/Y H:i'));
            if ($mode==='--sync')$api->tulis($plan['requests']);
            $message=sprintf('%s | Semester %s | %d kelas | %d siswa | %d siswa perlu dicek.',
                $mode==='--sync'?'Sinkron berhasil':'Pratinjau OK. Spreadsheet belum ditulis.',
                $config['semester'],count($reports),$plan['totals'][0],$plan['totals'][1]);
        }
    } catch (Throwable $e) {
        $exit=1;
        $message='Gagal. ' . $e->getMessage();
    } finally {
        if ($mode==='--sync') {
            $status=date('Y-m-d H:i:s') . ' WIB | ' . $message . PHP_EOL;
            @file_put_contents(__DIR__.'/status-terakhir.txt',$status,LOCK_EX);
        }
        echo $message,PHP_EOL;
        if(is_resource($lock))fclose($lock);
    }
    exit($exit);
}
