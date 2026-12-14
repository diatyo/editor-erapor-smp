<?php
declare(strict_types=1);

require __DIR__.'/sync.php';

const NAMA_TUGAS = 'eRapor-Sinkron-Kelengkapan';

function windowsTool(string $name): string
{
    return rtrim((string) getenv('SystemRoot'), '\\/') . '\\System32\\' . $name;
}

function proses(array $cmd): void
{
    $p=proc_open($cmd,[STDIN,STDOUT,STDERR],$pipes,null,null,['bypass_shell'=>true]);
    if (!is_resource($p) || proc_close($p)!==0) {
        throw new RuntimeException('Langkah instalasi gagal. Jalankan dari akun Administrator dan periksa pesan di atas.');
    }
}

function folderSync(): string
{
    $parent=realpath((string) getenv('ProgramData'));
    if (!$parent || !preg_match('~^[A-Za-z]:[\\\\/]~',$parent)) {
        throw new RuntimeException('Folder ProgramData Windows tidak ditemukan.');
    }
    return $parent . '\\eRapor-Sync';
}

function xmlJadwal(string $folder,string $php,string $start): string
{
    $escape=static fn(string $s): string=>htmlspecialchars($s,ENT_XML1|ENT_QUOTES,'UTF-8');
    $exe=$escape($php);
    $params=$escape('-d display_errors=0 -d log_errors=0 "' . $folder . '\\sync.php" --sync');
    $where=$escape($folder);
    $date=$escape($start);
    return <<<XML
        <?xml version="1.0" encoding="UTF-16"?>
        <Task version="1.2" xmlns="http://schemas.microsoft.com/windows/2004/02/mit/task">
          <RegistrationInfo>
            <Description>Audit kelengkapan rapor e-Rapor dan sinkronisasi Google Sheets.</Description>
          </RegistrationInfo>
          <Triggers>
            <TimeTrigger>
              <Repetition><Interval>PT1M</Interval></Repetition>
              <StartBoundary>$date</StartBoundary>
              <Enabled>true</Enabled>
            </TimeTrigger>
          </Triggers>
          <Principals>
            <Principal id="Sync">
              <UserId>S-1-5-18</UserId>
              <RunLevel>LeastPrivilege</RunLevel>
            </Principal>
          </Principals>
          <Settings>
            <MultipleInstancesPolicy>IgnoreNew</MultipleInstancesPolicy>
            <DisallowStartIfOnBatteries>false</DisallowStartIfOnBatteries>
            <StopIfGoingOnBatteries>false</StopIfGoingOnBatteries>
            <StartWhenAvailable>true</StartWhenAvailable>
            <Enabled>true</Enabled>
            <ExecutionTimeLimit>PT2M</ExecutionTimeLimit>
          </Settings>
          <Actions Context="Sync">
            <Exec><Command>$exe</Command><Arguments>$params</Arguments><WorkingDirectory>$where</WorkingDirectory></Exec>
          </Actions>
        </Task>
        XML;
}

function instalasi(string $mode): void
{
    if(PHP_OS_FAMILY!=='Windows')throw new RuntimeException('Pemasang ini untuk VPS Windows.');
    $folder=folderSync();
    if($mode==='--siapkan'){
        $existing=is_dir($folder);
        if(is_link($folder) || ($existing && !is_file($folder . '\\.erapor-sync-v1'))) {
            throw new RuntimeException('Folder eRapor-Sync sudah ada tetapi bukan hasil pemasang ini.');
        }
        if(!$existing && !@mkdir($folder)){
            throw new RuntimeException('Folder sinkron tidak bisa dibuat. Jalankan sebagai Administrator.');
        }
        if(strcasecmp((string)realpath($folder),$folder)!==0)throw new RuntimeException('Path instalasi sinkron berubah.');
        proses([windowsTool('icacls.exe'),$folder,'/inheritance:r','/grant:r',
            '*S-1-5-18:(OI)(CI)F','*S-1-5-32-544:(OI)(CI)F']);
        foreach(['sync.php','audit.php','koneksi-erapor.php','laporan.php','google-sheets.php'] as $file){
            if(is_link($folder.'\\'.$file)||!copy(__DIR__.'/'.$file,$folder.'\\'.$file)){
                throw new RuntimeException('Gagal menyalin berkas paket ke folder sinkron.');
            }
        }
        if(!is_file($folder.'\\config.json')){
            $initial=bacaJson(__DIR__.'/config.contoh.json');
            $initial['instalasi_erapor']=dirname(PHP_BINARY,2);
            $json=json_encode($initial,JSON_PRETTY_PRINT|JSON_UNESCAPED_SLASHES|JSON_THROW_ON_ERROR) . PHP_EOL;
            if(file_put_contents($folder.'\\config.json',$json,LOCK_EX)===false){
                throw new RuntimeException('Gagal membuat config.json.');
            }
        }
        if(file_put_contents($folder.'\\.erapor-sync-v1',"1\r\n",LOCK_EX)===false){
            throw new RuntimeException('Gagal menandai folder instalasi.');
        }
        echo "Folder siap: $folder",PHP_EOL;
        echo 'Simpan kunci Google service account sebagai service-account.json dalam folder itu.',PHP_EOL;
        return;
    }
    if($mode!=='--aktifkan')throw new RuntimeException('Gunakan langkah Siapkan atau Aktifkan.');
    if(is_link($folder) || strcasecmp((string)realpath($folder),$folder)!==0
        || !is_readable($folder.'\\.erapor-sync-v1')){
        throw new RuntimeException('Jalankan Siapkan Sinkron VPS.cmd lebih dulu.');
    }
    $key=$folder.'\\service-account.json';
    if(!is_file($key)||is_link($key))throw new RuntimeException('service-account.json belum tersedia di folder sinkron.');
    proses([windowsTool('icacls.exe'),$key,'/reset']);
    proses([windowsTool('icacls.exe'),$key,'/inheritance:r','/grant:r','*S-1-5-18:F','*S-1-5-32-544:F']);
    $config=configSync($folder.'\\config.json');
    $php=realpath($config['instalasi_erapor'].'/php/php.exe');
    if(!$php)throw new RuntimeException('PHP e-Rapor tidak ditemukan di instalasi dalam config.json.');
    proses([$php,'-d','display_errors=0','-d','log_errors=0',$folder.'\\sync.php','--cek']);
    $job=$folder.'\\jadwal.xml';
    $xml=xmlJadwal($folder,$php,gmdate('Y-m-d\TH:i:s\Z',time()+60));
    if(is_link($job)||file_put_contents($job,"\xFF\xFE" . mb_convert_encoding($xml,'UTF-16LE','UTF-8'),LOCK_EX)===false) {
        throw new RuntimeException('Gagal menulis jadwal Windows.');
    }
    proses([windowsTool('schtasks.exe'),'/Create','/TN',NAMA_TUGAS,'/XML',$job,'/RU','SYSTEM','/F']);
    proses([windowsTool('schtasks.exe'),'/Run','/TN',NAMA_TUGAS]);
    echo 'Scheduler diaktifkan tiap 1 menit. Hasil pertama tersedia di status-terakhir.txt.',PHP_EOL;
}

if (PHP_SAPI==='cli' && realpath($_SERVER['SCRIPT_FILENAME'] ?? '')===__FILE__) {
    try {
        instalasi($argv[1] ?? '');
    } catch (Throwable $error) {
        fwrite(STDERR,'Gagal. '.$error->getMessage().PHP_EOL);
        exit(1);
    }
}
