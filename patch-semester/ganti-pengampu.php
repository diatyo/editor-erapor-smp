<?php
declare(strict_types=1);

require __DIR__ . '/koneksi-erapor.php';

function pilihan(PgSql\Connection $db, string $semester, string $kelas, string $mapel, string $guru): array
{
    $ajaran = substr($semester, 0, 4);
    $rows = query($db, <<<'SQL'
        SELECT p.pembelajaran_id, p.ptk_terdaftar_id AS asal, k.sekolah_id,
               g.nama AS guru_asal, p.xmin::text AS versi
        FROM public.tabel_pembelajaran p
        JOIN public.tabel_kelas k USING (rombongan_belajar_id, semester_id)
        JOIN public.tabel_ptk_terdaftar t ON t.ptk_terdaftar_id=p.ptk_terdaftar_id
            AND t.sekolah_id=k.sekolah_id AND t.tahun_ajaran_id=$4
        JOIN public.tabel_ptk g USING (ptk_id)
        WHERE p.semester_id=$1 AND k.jenis_rombel=1
            AND lower(btrim(k.nm_kelas))=lower($2)
            AND lower(btrim(p.nama_mata_pelajaran))=lower($3)
            AND p.is_dapo=1 AND (p.induk_pembelajaran IS NULL OR p.induk_pembelajaran=p.pembelajaran_id)
        SQL, [$semester, $kelas, $mapel, $ajaran]);
    if (count($rows) !== 1) {
        throw new RuntimeException('Kelas dan mata pelajaran harus cocok dengan tepat satu pembelajaran utama.');
    }
    $assignment = $rows[0];
    $target = query($db, <<<'SQL'
        SELECT t.ptk_terdaftar_id, g.nama
        FROM public.tabel_ptk_terdaftar t JOIN public.tabel_ptk g USING (ptk_id)
        WHERE t.sekolah_id=$1 AND t.tahun_ajaran_id=$2 AND t.soft_delete=0
            AND t.jenis_keluar_id IS NULL AND lower(btrim(g.nama))=lower($3)
        SQL, [$assignment['sekolah_id'], $ajaran, $guru]);
    if (count($target) !== 1) {
        throw new RuntimeException('Nama guru tujuan harus cocok dengan tepat satu registrasi aktif di sekolah dan tahun ajaran ini.');
    }
    return [$assignment, $target[0]];
}

try {
    $db = connect_erapor($argv[1] ?? 'C:/newappraporsmp2025');
    $semester = $argv[2] ?? '';
    if (!preg_match('/^20[0-9]{2}[12]$/D', $semester)
        || !query($db, 'SELECT 1 FROM public.semester WHERE semester_id=$1', [$semester])) {
        throw new RuntimeException('Kode semester tidak ditemukan di e-Rapor.');
    }
    $inputs = [];
    foreach (['Kelas reguler', 'Nama mata pelajaran', 'Nama lengkap guru pengganti'] as $label) {
        echo $label, ': ';
        $value = trim((string) fgets(STDIN));
        if ($value === '') {
            throw new RuntimeException('Isian kosong. Perubahan dibatalkan.');
        }
        $inputs[] = $value;
    }
    query($db, 'BEGIN ISOLATION LEVEL REPEATABLE READ READ ONLY');
    try {
        $plan = pilihan($db, $semester, ...$inputs);
    } finally {
        query($db, 'ROLLBACK');
    }
    [$from, $to] = $plan;
    echo "$semester | {$inputs[0]} | {$inputs[1]}", PHP_EOL;
    echo "{$from['guru_asal']} -> {$to['nama']}", PHP_EOL;
    if ($from['asal'] === $to['ptk_terdaftar_id'] || in_array('--cek', $argv, true)) {
        exit(0);
    }
    echo 'Ketik SIMPAN untuk mengganti pengampu: ';
    if (trim((string) fgets(STDIN)) !== 'SIMPAN') {
        exit(0);
    }
    query($db, 'BEGIN');
    query($db, "SET LOCAL lock_timeout='5s'");
    query($db, 'LOCK TABLE public.semester,public.tabel_kelas,public.tabel_ptk,public.tabel_ptk_terdaftar IN SHARE MODE');
    query($db, 'LOCK TABLE public.tabel_pembelajaran IN SHARE ROW EXCLUSIVE MODE');
    if (pilihan($db, $semester, ...$inputs) !== $plan) {
        throw new RuntimeException('Data berubah setelah pratinjau. Jalankan ulang.');
    }
    if (query($db, <<<'SQL'
        SELECT 1 FROM pg_trigger WHERE tgrelid='public.tabel_pembelajaran'::regclass
            AND NOT tgisinternal AND tgenabled <> 'D' AND (tgtype & 16) <> 0
        UNION ALL
        SELECT 1 FROM pg_rules WHERE schemaname='public' AND tablename='tabel_pembelajaran'
        SQL)) {
        throw new RuntimeException('Tabel pembelajaran memiliki aturan otomatis yang perlu diperiksa.');
    }
    $updated = query($db, <<<'SQL'
        UPDATE public.tabel_pembelajaran SET ptk_terdaftar_id=$1
        WHERE pembelajaran_id=$2 AND semester_id=$3 AND ptk_terdaftar_id=$4 AND xmin::text=$5
        RETURNING ptk_terdaftar_id
        SQL, [$to['ptk_terdaftar_id'], $from['pembelajaran_id'], $semester, $from['asal'], $from['versi']]);
    if (count($updated) !== 1 || $updated[0]['ptk_terdaftar_id'] !== $to['ptk_terdaftar_id']) {
        throw new RuntimeException('Hasil simpan tidak cocok dengan pratinjau.');
    }
    query($db, 'COMMIT');
    echo 'Guru pengampu berhasil diperbarui di e-Rapor.', PHP_EOL;
} catch (Throwable $error) {
    if (isset($db) && pg_transaction_status($db) !== PGSQL_TRANSACTION_IDLE) {
        @pg_query($db, 'ROLLBACK');
    }
    fwrite(STDERR, $error->getMessage() . PHP_EOL);
    exit(1);
}
