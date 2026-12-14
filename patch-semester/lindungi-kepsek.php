<?php
declare(strict_types=1);

require_once __DIR__ . '/koneksi-erapor.php';

const NAMA_TRIGGER = 'erapor_kepsek_lokal_pertahankan_nama';

function sekolah(PgSql\Connection $db): array
{
    $rows = query($db, <<<'SQL'
        SELECT s.sekolah_id, s.nama, s.nm_kepsek,
            regexp_replace(coalesce(s.nip_kepsek,''),'[^0-9]','','g') AS nip,
            (SELECT min(p.nama) FROM public.tabel_ptk p
                WHERE regexp_replace(coalesce(p.nip,''),'[^0-9]','','g') =
                    regexp_replace(coalesce(s.nip_kepsek,''),'[^0-9]','','g')
                  AND regexp_replace(coalesce(p.nip,''),'[^0-9]','','g') ~ '^[0-9]{18}$') AS nama_ptk
        FROM public.tabel_sekolah s
        SQL);
    if (count($rows) !== 1) {
        throw new RuntimeException('Diperlukan tepat satu sekolah di database e-Rapor.');
    }
    return $rows[0];
}

function profil(PgSql\Connection $db, string $id): ?array
{
    $info = query($db, "SELECT to_regclass('erapor_kepsek_lokal.nama_tetap') AS relation");
    if ($info[0]['relation'] === null) {
        return null;
    }
    return query($db, 'SELECT nip, nama FROM erapor_kepsek_lokal.nama_tetap WHERE sekolah_id=$1::uuid', [$id])[0] ?? null;
}

function triggerAktif(PgSql\Connection $db): bool
{
    $state = query($db, <<<'SQL'
        SELECT t.tgenabled, n.nspname AS function_schema, p.proname AS function_name
        FROM pg_trigger t JOIN pg_proc p ON p.oid=t.tgfoid JOIN pg_namespace n ON n.oid=p.pronamespace
        WHERE t.tgrelid='public.tabel_sekolah'::regclass AND t.tgname=$1 AND NOT t.tgisinternal
        SQL, [NAMA_TRIGGER]);
    if (!$state) {
        return false;
    }
    if ($state[0]['function_schema'] !== 'erapor_kepsek_lokal' || $state[0]['function_name'] !== 'pertahankan_nama') {
        throw new RuntimeException('Nama pengunci sudah dipakai aturan lain.');
    }
    return in_array($state[0]['tgenabled'], ['O', 'A'], true);
}

function pasang(PgSql\Connection $db, array $expected, string $nama): void
{
    query($db, 'BEGIN');
    try {
        query($db, "SET LOCAL lock_timeout = '5s'");
        query($db, 'LOCK TABLE public.tabel_sekolah IN SHARE ROW EXCLUSIVE MODE');
        $current = sekolah($db);
        if ($current['sekolah_id'] !== $expected['sekolah_id'] || $current['nip'] !== $expected['nip']
            || $current['nm_kepsek'] !== $expected['nm_kepsek']) {
            throw new RuntimeException('Data kepala sekolah berubah setelah pratinjau. Jalankan ulang.');
        }
        $other = query($db, 'SELECT 1 FROM pg_trigger WHERE tgrelid=\'public.tabel_sekolah\'::regclass
            AND NOT tgisinternal AND tgenabled <> \'D\' AND tgname<>$1', [NAMA_TRIGGER]);
        if ($other) {
            throw new RuntimeException('Tabel Sekolah memiliki pengaturan otomatis lain. Periksa sebelum memasang.');
        }
        $limits = query($db, <<<'SQL'
            SELECT character_maximum_length AS max
            FROM information_schema.columns
            WHERE table_schema='public' AND table_name='tabel_sekolah' AND column_name='nm_kepsek'
            SQL);
        $limit = (int) ($limits[0]['max'] ?? 0);
        if (!preg_match('/^[0-9]{18}$/D', $current['nip']) || $limit < 1 || mb_strlen($nama, 'UTF-8') > $limit) {
            throw new RuntimeException('NIP kepala sekolah atau panjang nama tidak sesuai dengan tabel e-Rapor.');
        }

        query($db, 'CREATE SCHEMA IF NOT EXISTS erapor_kepsek_lokal');
        query($db, <<<'SQL'
            CREATE TABLE IF NOT EXISTS erapor_kepsek_lokal.nama_tetap (
                sekolah_id uuid PRIMARY KEY,
                nip text NOT NULL CHECK (nip ~ '^[0-9]{18}$'),
                nama text NOT NULL CHECK (btrim(nama) <> '')
            )
            SQL);
        query($db, <<<'SQL'
            CREATE OR REPLACE FUNCTION erapor_kepsek_lokal.pertahankan_nama()
            RETURNS trigger LANGUAGE plpgsql SET search_path = pg_catalog AS $$
            DECLARE nama_lokal text;
            BEGIN
                SELECT p.nama INTO nama_lokal
                FROM erapor_kepsek_lokal.nama_tetap p
                WHERE p.sekolah_id=NEW.sekolah_id
                  AND p.nip=regexp_replace(coalesce(NEW.nip_kepsek,''),'[^0-9]','','g');
                IF nama_lokal IS NOT NULL THEN
                    NEW.nm_kepsek := nama_lokal;
                END IF;
                RETURN NEW;
            END;
            $$
            SQL);
        if (!triggerAktif($db)) {
            query($db, 'DROP TRIGGER IF EXISTS ' . NAMA_TRIGGER . ' ON public.tabel_sekolah');
            query($db, 'CREATE TRIGGER ' . NAMA_TRIGGER . ' BEFORE INSERT OR UPDATE OF nm_kepsek,nip_kepsek ON public.tabel_sekolah
                FOR EACH ROW EXECUTE FUNCTION erapor_kepsek_lokal.pertahankan_nama()');
        }
        query($db, <<<'SQL'
            INSERT INTO erapor_kepsek_lokal.nama_tetap(sekolah_id,nip,nama) VALUES($1::uuid,$2,$3)
            ON CONFLICT(sekolah_id) DO UPDATE SET nip=excluded.nip,nama=excluded.nama
            SQL, [$current['sekolah_id'], $current['nip'], $nama]);
        $written = query($db, 'UPDATE public.tabel_sekolah SET nm_kepsek=$2 WHERE sekolah_id=$1::uuid RETURNING nm_kepsek',
            [$current['sekolah_id'], $nama]);
        if (count($written) !== 1 || $written[0]['nm_kepsek'] !== $nama || !triggerAktif($db)) {
            throw new RuntimeException('Perlindungan belum terverifikasi.');
        }
        query($db, 'COMMIT');
    } catch (Throwable $error) {
        @pg_query($db, 'ROLLBACK');
        throw $error;
    }
}

function jalankan(array $args): void
{
    $db = connect_erapor($args[1] ?? 'C:\\newappraporsmp2025');
    $mode = $args[2] ?? '';
    if (!in_array($mode, ['', '--cek', '--lepas'], true)) {
        throw new RuntimeException('Gunakan --cek untuk memeriksa atau --lepas untuk menonaktifkan.');
    }
    query($db, 'BEGIN ISOLATION LEVEL REPEATABLE READ READ ONLY');
    try {
        $row = sekolah($db);
        $setting = profil($db, $row['sekolah_id']);
        $enabled = triggerAktif($db);
    } finally {
        query($db, 'ROLLBACK');
    }
    $active = $setting && $setting['nip'] === $row['nip'] && $enabled;
    echo 'Sekolah ', $row['nama'], PHP_EOL;
    echo 'Nama di referensi e-Rapor ', $row['nm_kepsek'] ?? 'Belum terisi', PHP_EOL;
    if ($row['nama_ptk']) {
        echo 'Nama di data PTK ', $row['nama_ptk'], PHP_EOL;
    }
    echo 'Pengunci untuk kepala sekolah ini ', $active ? 'AKTIF' : 'BELUM AKTIF', PHP_EOL;
    if ($active) {
        echo 'Nama yang dipertahankan ', $setting['nama'], PHP_EOL;
    }
    if ($mode === '--cek') {
        return;
    }
    if ($mode === '--lepas') {
        if (!$setting) {
            return;
        }
        echo 'Ketik LEPAS untuk menonaktifkan pengunci, atau Enter untuk batal. ';
        if (trim((string) fgets(STDIN)) === 'LEPAS') {
            query($db, 'DELETE FROM erapor_kepsek_lokal.nama_tetap WHERE sekolah_id=$1::uuid', [$row['sekolah_id']]);
            echo 'Pengunci dilepas. Nama akan mengikuti impor Dapodik berikutnya.', PHP_EOL;
        }
        return;
    }
    if (!preg_match('/^[0-9]{18}$/D', $row['nip'])) {
        throw new RuntimeException('NIP kepala sekolah belum valid di data sekolah e-Rapor.');
    }
    echo 'Masukkan nama lengkap kepala sekolah beserta gelar, atau Enter untuk batal. ', PHP_EOL;
    $nama = trim((string) fgets(STDIN));
    if ($nama === '') {
        return;
    }
    if (!mb_check_encoding($nama, 'UTF-8') || preg_match('/[\x00-\x1f\x7f]/', $nama)) {
        throw new RuntimeException('Nama mengandung karakter yang tidak didukung.');
    }
    echo 'Nama yang akan dipertahankan ', $nama, PHP_EOL;
    echo 'Ketik SIMPAN untuk memasang pengunci, atau Enter untuk batal. ';
    if (trim((string) fgets(STDIN)) !== 'SIMPAN') {
        echo 'Dibatalkan.', PHP_EOL;
        return;
    }
    pasang($db, $row, $nama);
    echo 'Pengunci aktif. Nama bergelar dipertahankan selama NIP kepala sekolah tetap sama.', PHP_EOL;
}

if (PHP_SAPI === 'cli' && realpath($_SERVER['SCRIPT_FILENAME'] ?? '') === __FILE__) {
    try {
        jalankan($argv);
    } catch (Throwable $error) {
        fwrite(STDERR, ($error instanceof RuntimeException ? $error->getMessage() : 'Pemasang gagal mengakses e-Rapor.') . PHP_EOL);
        exit(1);
    }
}
