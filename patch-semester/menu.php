<?php
declare(strict_types=1);

function jalankanProses(array $command): bool
{
    $process = proc_open($command, [STDIN, STDOUT, STDERR], $pipes, null, null, ['bypass_shell' => true]);
    if (!is_resource($process)) {
        throw new RuntimeException('Proses tidak bisa dijalankan.');
    }
    return proc_close($process) === 0;
}

try {
    // The child process reads the remaining lines from the same Windows input handle.
    stream_set_chunk_size(STDIN, 1);
    $install = realpath($argv[1] ?? 'C:/newappraporsmp2025');
    if ($install === false || !is_file($install . '/php/php.exe')) {
        throw new RuntimeException('Folder instalasi e-Rapor tidak ditemukan.');
    }
    $root = dirname(__DIR__);
    $php = [$install . '/php/php.exe', '-d', 'display_errors=0', '-d', 'log_errors=0'];
    $run = static fn(string $file, string ...$args): bool =>
        jalankanProses([...$php, $file, $install, ...$args]);

    $actions = [
        '1' => ['Pasang Ekskul V2 dan perbaikan titik deskripsi', true],
        '2' => ['Buka editor biodata dan nilai ekskul', false],
        '3' => ['Ambil rombel dan anggota ekskul dari Dapodik', true],
        '4' => ['Ambil detail ekskul dari Data Sekolah Dapodik', true],
        '5' => ['Cek anggota ekskul per kelas reguler', true],
        '6' => ['Bersihkan detail ekskul ganda', true],
        '7' => ['Lindungi nama kepala sekolah', false],
        '8' => ['Ganti guru pengampu', true],
        '9' => ['Keluarkan siswa dari semester', true],
        '10' => ['Pulihkan arsip siswa', true],
        '11' => ['Cek status perbaikan titik deskripsi', true],
        '12' => ['Atur URL e-Rapor untuk domain dan IP', false],
        '13' => ['Pasang pemantauan aktivitas guru', false],
        '14' => ['Perbaiki progres nilai mapel agama', false],
    ];
    echo 'Paket Patch e-Rapor SMP 2025.2', PHP_EOL, 'Instalasi ', $install, PHP_EOL;
    foreach ($actions as $key => [$label]) {
        echo '  ', $key, '. ', $label, PHP_EOL;
    }
    echo '  0. Keluar', PHP_EOL, 'Pilih menu: ';
    $choice = trim((string) fgets(STDIN));
    if ($choice === '' || $choice === '0') {
        exit(0);
    }
    if (!isset($actions[$choice])) {
        throw new RuntimeException('Pilihan menu tidak tersedia.');
    }
    $semester = '';
    if ($actions[$choice][1]) {
        echo 'Masukkan kode semester, misalnya 20262 untuk 2026/2027 Genap: ';
        $semester = trim((string) fgets(STDIN));
        if (!preg_match('/^20[0-9]{2}[12]$/D', $semester)) {
            throw new RuntimeException('Masukkan kode semester lima angka dengan akhiran 1 atau 2.');
        }
    }

    $deskripsi = __DIR__ . '/perbaiki-deskripsi.php';
    $result = match ($choice) {
        '1' => $run($deskripsi, '--cek', $semester)
            && $run($root . '/ekskul-v2/install.php')
            && $run($deskripsi, '--pasang', $semester),
        '2' => is_file($root . '/editor-erapor.exe')
            ? jalankanProses([$root . '/editor-erapor.exe', '--install-dir', $install])
            : throw new RuntimeException('editor-erapor.exe tidak ditemukan. Gunakan ZIP Windows dari GitHub Releases.'),
        '3' => $run(__DIR__ . '/rombel-ekskul/impor-ekskul.php', $semester),
        '4' => $run(__DIR__ . '/detail-ekskul/impor-ekskul.php', $semester),
        '5' => $run(__DIR__ . '/detail-ekskul/impor-ekskul.php', $semester, '--diagnosa'),
        '6' => $run(__DIR__ . '/bersihkan-ekskul.php', $semester),
        '7' => $run(__DIR__ . '/lindungi-kepsek.php'),
        '8' => $run(__DIR__ . '/ganti-pengampu.php', $semester),
        '9' => $run(__DIR__ . '/keluarkan-siswa.php', '', $semester),
        '10' => $run(__DIR__ . '/keluarkan-siswa.php', '--pulihkan', $semester),
        '11' => $run($deskripsi, '--cek', $semester),
        '12' => $run(__DIR__ . '/base-url.php'),
        '13' => $run(__DIR__ . '/pantau-aktivitas/install.php'),
        '14' => $run(__DIR__ . '/progres-mapel-agama/install.php'),
    };
    exit($result ? 0 : 1);
} catch (Throwable $error) {
    fwrite(STDERR, $error->getMessage() . PHP_EOL);
    exit(1);
}
