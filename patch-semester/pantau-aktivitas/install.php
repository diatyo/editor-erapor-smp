<?php
declare(strict_types=1);

const BEGIN_EVENT = '// BEGIN ERAPOR AKTIVITAS GURU';
const END_EVENT = '// END ERAPOR AKTIVITAS GURU';

function replaceFile(string $path, string $contents): void
{
    $temp = tempnam(dirname($path), 'aktivitas-');
    if ($temp === false) {
        throw new RuntimeException('Tidak bisa menyiapkan ' . basename($path) . '.');
    }
    try {
        if (file_put_contents($temp, $contents) !== strlen($contents) || ! @rename($temp, $path)) {
            throw new RuntimeException('Tidak bisa menulis ' . basename($path) . '. Periksa izin folder.');
        }
    } finally {
        if (is_file($temp)) {
            unlink($temp);
        }
    }
}

function createStorage(string $root): void
{
    define('FCPATH', $root . '/public/');
    chdir(FCPATH);
    $_SERVER['HTTP_HOST'] ??= 'localhost';
    require $root . '/app/Config/Paths.php';
    $paths = new Config\Paths();
    require $paths->systemDirectory . '/Boot.php';
    $bootstrap = new class extends CodeIgniter\Boot {
        public static function prepare(Config\Paths $paths): void
        {
            static::definePathConstants($paths);
            static::loadConstants();
            static::loadDotEnv($paths);
            static::defineEnvironment();
            static::loadEnvironmentBootstrap($paths);
            static::loadCommonFunctions();
            static::loadAutoloader();
        }
    };
    $bootstrap->prepare($paths);
    require_once __DIR__ . '/aktivitas-pengguna.php';
    $db = EraporAktivitas\db();
    EraporAktivitas\query($db, <<<'SQL'
        CREATE TABLE IF NOT EXISTS public.erapor_aktivitas_pengguna (
            sekolah_id uuid NOT NULL,
            akun_id uuid NOT NULL,
            terakhir_aktif timestamptz,
            halaman_terakhir varchar(160),
            waktu_halaman timestamptz,
            PRIMARY KEY (sekolah_id, akun_id)
        )
        SQL);
    EraporAktivitas\readActivity($db, '00000000-0000-0000-0000-000000000000');
}

function run(string $installation, bool $remove): void
{
    $root = realpath($installation . '/wwwroot');
    $events = $root . '/app/Config/Events.php';
    $contents = $root !== false ? @file_get_contents($events) : false;
    if ($contents === false || ! str_contains($contents, 'namespace Config;') || str_ends_with(rtrim($contents), '?>')
        || ! is_dir($root . '/app/ThirdParty') || ! is_dir($root . '/public/assets') || ! is_dir($root . '/writable')) {
        throw new RuntimeException('Struktur folder e-Rapor SMP tidak sesuai dengan paket ini.');
    }
    $eol = str_contains($contents, "\r\n") ? "\r\n" : "\n";
    $begin = strpos($contents, BEGIN_EVENT);
    $end = strpos($contents, END_EVENT);
    if (substr_count($contents, BEGIN_EVENT) > 1 || substr_count($contents, END_EVENT) > 1
        || ($begin === false) !== ($end === false) || ($begin !== false && $end < $begin)) {
        throw new RuntimeException('Blok patch di Events.php tidak lengkap.');
    }
    if ($remove) {
        if ($begin !== false) {
            $length = $end + strlen(END_EVENT) - $begin;
            if (substr($contents, $begin + $length, strlen($eol)) === $eol) {
                $length += strlen($eol);
            }
            replaceFile($events, substr_replace($contents, '', $begin, $length));
        }
        echo 'Pemantauan aktivitas dilepas. Catatan aktivitas terakhir masih tersimpan.', PHP_EOL;
        return;
    }

    $block = <<<'PHP'
        // BEGIN ERAPOR AKTIVITAS GURU
        \CodeIgniter\Events\Events::on('pre_system', static function (): void {
            require_once APPPATH . 'ThirdParty/aktivitas-pengguna.php';
            \EraporAktivitas\registerRoutes();
        });
        \CodeIgniter\Events\Events::on('post_system', static function (): void {
            \EraporAktivitas\enhanceResponse();
        });
        // END ERAPOR AKTIVITAS GURU
        PHP;
    $block = str_replace("\n", $eol, str_replace("\r\n", "\n", $block));
    $payload = [];
    foreach (['aktivitas-pengguna.php' => 'app/ThirdParty', 'erapor-aktivitas.js' => 'public/assets',
        'erapor-aktivitas.css' => 'public/assets'] as $name => $destination) {
        $file = @file_get_contents(__DIR__ . '/' . $name);
        if ($file === false || $file === '') {
            throw new RuntimeException('Paket tidak lengkap. File ' . $name . ' tidak ditemukan.');
        }
        $payload[$root . '/' . $destination . '/' . $name] = $file;
    }
    createStorage($root);
    foreach ($payload as $target => $file) {
        replaceFile($target, $file);
    }
    $patched = $begin === false
        ? $contents . $eol . $block . $eol
        : substr_replace($contents, $block, $begin, $end + strlen(END_EVENT) - $begin);
    if ($patched !== $contents) {
        replaceFile($events, $patched);
    }
    echo 'Terpasang. Buka Data Pengguna > Pantau Aktivitas Guru sebagai admin.', PHP_EOL;
}

try {
    run($argv[1] ?? 'C:\\newappraporsmp2025', ($argv[2] ?? '') === '--lepas');
} catch (Throwable $error) {
    $detail = $error instanceof RuntimeException && ! $error instanceof CodeIgniter\Database\Exceptions\DatabaseException
        ? $error->getMessage() : 'Periksa apakah PostgreSQL e-Rapor berjalan dan folder instalasi bisa ditulis.';
    fwrite(STDERR, 'Instalasi gagal. ' . $detail . PHP_EOL);
    exit(1);
}
