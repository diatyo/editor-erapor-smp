<?php
declare(strict_types=1);

const HOOK = 'app/ThirdParty/ekskul-v2-hook.php';
const ANCHOR = 'exit(CodeIgniter\Boot::bootWeb($paths));';

function replace_file(string $path, string $contents): void
{
    $temp = tempnam(dirname($path), 'ekskul-');
    if ($temp === false || file_put_contents($temp, $contents, LOCK_EX) !== strlen($contents)) {
        if ($temp !== false) {
            @unlink($temp);
        }
        throw new RuntimeException('Gagal menyiapkan file ' . basename($path));
    }
    if (!@rename($temp, $path)) {
        @unlink($temp);
        throw new RuntimeException('Tidak bisa mengganti ' . basename($path) . '. Periksa izin folder.');
    }
}

function install(array $args): void
{
    $dir = realpath(($args[1] ?? 'C:\\newappraporsmp2025') . '/wwwroot');
    if ($dir === false) {
        throw new RuntimeException('Folder wwwroot e-Rapor tidak ditemukan.');
    }
    $index = $dir . '/public/index.php';
    $events = $dir . '/app/Config/Events.php';
    $backup = $dir . '/writable/ekskul-v2-index-original.txt';
    $eventsBackup = $dir . '/writable/ekskul-v2-events-original.txt';
    $old = @file_get_contents($index);
    $oldEvents = @file_get_contents($events);
    if ($old === false || $oldEvents === false
        || !str_contains($oldEvents, 'namespace Config;') || substr_count($old, ANCHOR) !== 1
        || !is_dir($dir . '/app/ThirdParty') || !is_dir($dir . '/public/assets') || !is_dir($dir . '/writable')) {
        throw new RuntimeException('Struktur e-Rapor tidak sesuai dengan paket ini.');
    }
    $eol = str_contains($old, "\r\n") ? "\r\n" : "\n";
    $managed = implode($eol, [
        '// BEGIN EKSKUL V2',
        'if (is_file(FCPATH . \'../' . HOOK . '\')) {',
        '    require FCPATH . \'../' . HOOK . '\';',
        '}',
        '// END EKSKUL V2',
        '',
    ]);
    $attached = str_contains($old, $managed);
    if (!$attached && str_contains($old, '// BEGIN EKSKUL V2')) {
        throw new RuntimeException('Ada blok Ekskul V2 dengan format berbeda. Instalasi dihentikan.');
    }
    $eventsEol = str_contains($oldEvents, "\r\n") ? "\r\n" : "\n";
    $eventBlock = implode($eventsEol, [
        '',
        '// BEGIN EKSKUL V2 EVENT',
        '\CodeIgniter\Events\Events::on(\'post_system\', static function (): void {',
        '    if (function_exists(\'EraporEkskulV2\enhanceResponse\')) {',
        '        \EraporEkskulV2\enhanceResponse();',
        '    }',
        '});',
        '// END EKSKUL V2 EVENT',
        '',
    ]);
    $eventAttached = str_contains($oldEvents, $eventBlock);
    if (!$eventAttached && str_contains($oldEvents, '// BEGIN EKSKUL V2 EVENT')) {
        throw new RuntimeException('Ada event Ekskul V2 dengan format berbeda. Instalasi dihentikan.');
    }
    $adminBlock = implode($eventsEol, [
        '',
        '// BEGIN EKSKUL ADMIN ROUTES',
        '\CodeIgniter\Events\Events::on(\'pre_system\', static function (): void {',
        '    if (is_file(APPPATH . \'ThirdParty/ekskul-v2-admin.php\')) {',
        '        require_once APPPATH . \'ThirdParty/ekskul-v2-admin.php\';',
        '        \EraporEkskulV2\Admin\registerRoutes();',
        '    }',
        '});',
        '// END EKSKUL ADMIN ROUTES',
        '',
    ]);
    $adminAttached = str_contains($oldEvents, $adminBlock);
    if (!$adminAttached && str_contains($oldEvents, '// BEGIN EKSKUL ADMIN ROUTES')) {
        throw new RuntimeException('Ada rute admin ekskul dengan format berbeda. Instalasi dihentikan.');
    }
    if (($args[2] ?? '') === '--uninstall') {
        if ($attached) {
            replace_file($index, str_replace($managed, '', $old));
        }
        if ($eventAttached || $adminAttached) {
            replace_file($events, str_replace([$eventBlock, $adminBlock], '', $oldEvents));
        }
        echo 'Integrasi dilepas. Halaman asli e-Rapor tersedia.', PHP_EOL;
        return;
    }
    $payload = [];
    foreach ([
        'exceljs.min.js' => 'public/assets/exceljs-ekskul-v2.min.js',
        'ekskul-v2-excel.js' => 'public/assets/ekskul-v2-excel.js',
        'ekskul-v2.js' => 'public/assets/ekskul-v2.js',
        'LICENSE-ExcelJS.txt' => 'public/assets/ekskul-v2-excel-LICENSE.txt',
        'ekskul-v2-admin.php' => 'app/ThirdParty/ekskul-v2-admin.php',
        'ekskul-v2-progress.php' => 'app/ThirdParty/ekskul-v2-progress.php',
        'ekskul-v2-hook.php' => HOOK,
    ] as $source => $target) {
        $contents = @file_get_contents(__DIR__ . '/' . $source);
        if ($contents === false || $contents === '') {
            throw new RuntimeException('Paket tidak lengkap. File ' . $source . ' tidak ditemukan.');
        }
        $payload[$target] = $contents;
    }
    $profile = __DIR__ . '/ekskul-v2-nonaktif.json';
    if (is_file($profile)) {
        $contents = @file_get_contents($profile);
        if ($contents === false || !is_array(json_decode($contents, true))) {
            throw new RuntimeException('Profil ekskul nonaktif tidak bisa dibaca.');
        }
        $payload['writable/ekskul-v2-nonaktif.json'] = $contents;
    }
    if (!$attached && !file_exists($backup)) {
        replace_file($backup, $old);
    }
    if (!$eventAttached && !file_exists($eventsBackup)) {
        replace_file($eventsBackup, $oldEvents);
    }
    foreach ($payload as $target => $contents) {
        replace_file($dir . '/' . $target, $contents);
    }
    if (!$eventAttached || !$adminAttached) {
        replace_file($events, $oldEvents . ($eventAttached ? '' : $eventBlock) . ($adminAttached ? '' : $adminBlock));
    }
    if (!$attached) {
        replace_file($index, str_replace(ANCHOR, $managed . ANCHOR, $old));
    }
    echo 'Terpasang. Admin: /input_nilai_ekskul_admin | Pembina: /input_nilai_ekskul_v2', PHP_EOL;
}

try {
    install($argv);
} catch (RuntimeException $error) {
    fwrite(STDERR, $error->getMessage() . PHP_EOL);
    exit(1);
}
