<?php
declare(strict_types=1);

const START = '// BEGIN ERAPOR PROGRES MAPEL AGAMA';
const END = '// END ERAPOR PROGRES MAPEL AGAMA';

function replaceFile(string $path, string $content): void
{
    $temp = tempnam(dirname($path), 'mapel-');
    if ($temp === false) {
        throw new RuntimeException('Tidak bisa menulis folder ' . dirname($path) . '.');
    }
    try {
        if (file_put_contents($temp, $content) !== strlen($content) || ! @rename($temp, $path)) {
            throw new RuntimeException('Tidak bisa mengganti ' . basename($path) . '. Periksa izin folder.');
        }
    } finally {
        if (is_file($temp)) {
            unlink($temp);
        }
    }
}

function install(string $installation, bool $remove): void
{
    $root = realpath($installation . '/wwwroot');
    if ($root === false || ! is_dir($root . '/app/ThirdParty')) {
        throw new RuntimeException('Folder wwwroot e-Rapor SMP tidak ditemukan.');
    }
    $events = $root . '/app/Config/Events.php';
    $previous = @file_get_contents($events);
    if ($previous === false || ! str_contains($previous, 'namespace Config;') || str_ends_with(rtrim($previous), '?>')) {
        throw new RuntimeException('Events.php tidak sesuai dengan paket ini.');
    }
    $newline = str_contains($previous, "\r\n") ? "\r\n" : "\n";
    $pattern = '~(?m)^' . preg_quote(START, '~') . '\R.*?^' . preg_quote(END, '~') . '(?:\R|$)~s';
    $base = preg_replace($pattern, '', $previous, -1, $blocks);
    if ($base === null || $blocks > 1 || substr_count($previous, START) !== $blocks || substr_count($previous, END) !== $blocks) {
        throw new RuntimeException('Blok progres agama di Events.php tidak lengkap atau ganda.');
    }
    if ($remove) {
        if ($blocks === 1) {
            replaceFile($events, $base);
        }
        echo 'Patch progres mapel agama dilepas.', PHP_EOL;
        return;
    }

    $block = <<<'PHP'
        // BEGIN ERAPOR PROGRES MAPEL AGAMA
        \CodeIgniter\Events\Events::on('post_system', static function (): void {
            $patch = APPPATH . 'ThirdParty/progres-mapel-agama.php';
            if (is_file($patch)) {
                require_once $patch;
                \EraporProgresMapel\enhanceDashboard();
            }
        }, \CodeIgniter\Events\Events::PRIORITY_LOW);
        // END ERAPOR PROGRES MAPEL AGAMA
        PHP;
    $block = str_replace("\n", $newline, str_replace("\r\n", "\n", $block)) . $newline;
    $content = @file_get_contents(__DIR__ . '/progres-mapel-agama.php');
    if ($content === false || $content === '') {
        throw new RuntimeException('Ekstrak seluruh isi ZIP sebelum menjalankan pemasang.');
    }
    replaceFile($root . '/app/ThirdParty/progres-mapel-agama.php', $content);
    $updated = $blocks === 1 ? preg_replace_callback($pattern, static fn () => $block, $previous, 1) : $base . $newline . $block;
    if ($updated !== null && $updated !== $previous) {
        replaceFile($events, $updated);
    }
    echo 'Patch terpasang. Muat ulang Dashboard Guru.', PHP_EOL;
}

try {
    install($argv[1] ?? 'C:\\newappraporsmp2025', ($argv[2] ?? '') === '--lepas');
} catch (Throwable $error) {
    fwrite(STDERR, 'Pemasangan gagal. ' . $error->getMessage() . PHP_EOL);
    exit(1);
}
