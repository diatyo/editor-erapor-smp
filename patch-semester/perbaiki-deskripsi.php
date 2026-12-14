<?php
declare(strict_types=1);

require __DIR__ . '/koneksi-erapor.php';

const RAPOR = 'public.tabel_deskripsi';
const PATCH_SCHEMA = 'erapor_deskripsi_lokal';
const PATCH_FUNCTION = PATCH_SCHEMA . '.rapikan_titik_rapor';
const PATCH_TRIGGER = 'erapor_deskripsi_lokal_rapikan_titik';
const TP_IDS = '^([0-9a-f]{8}(-[0-9a-f]{4}){3}-[0-9a-f]{12}[|])+$';
const AWALAN = [
    'peng' => 'Mencapai Kompetensi dengan sangat baik dalam hal ',
    'ket' => 'Perlu peningkatan dalam hal ',
];

function teksRapi(string $part, string $row): string
{
    $teks = $row . '.deskripsi_' . $part . '_m';
    $sumber = $row . '.deskripsi_' . $part . '_o';
    $awalan = AWALAN[$part];
    $ids = TP_IDS;
    return <<<SQL
        CASE WHEN starts_with($teks, '$awalan') AND $sumber ~* '$ids'
             THEN regexp_replace(
                      regexp_replace($teks, '[.]{2,}[[:blank:]]*,', ',', 'g'),
                      '[.]{2,}([[:space:]]*)$', E'.\\\\1'
                  )
             ELSE $teks END
        SQL;
}

function statusPatch(PgSql\Connection $db): ?string
{
    $trigger = query($db, <<<'SQL'
        SELECT t.tgenabled, n.nspname, p.proname
        FROM pg_trigger t JOIN pg_proc p ON p.oid=t.tgfoid
        JOIN pg_namespace n ON n.oid=p.pronamespace
        WHERE t.tgrelid='public.tabel_deskripsi'::regclass AND t.tgname=$1 AND NOT t.tgisinternal
        SQL, [PATCH_TRIGGER])[0] ?? null;
    if ($trigger && $trigger['nspname'] . '.' . $trigger['proname'] !== PATCH_FUNCTION) {
        throw new RuntimeException('Nama trigger patch sudah digunakan oleh aturan PostgreSQL lain.');
    }
    return $trigger['tgenabled'] ?? null;
}

function kandidat(string $action): string
{
    $peng = teksRapi('peng', 'd');
    $ket = teksRapi('ket', 'd');
    $table = RAPOR;
    $filter = "d.deskripsi_peng_m ~ '[.]{2,}' OR d.deskripsi_ket_m ~ '[.]{2,}'";
    return <<<SQL
        WITH hasil AS MATERIALIZED (
            SELECT d.ctid AS posisi, d.deskripsi_peng_m AS peng_lama, d.deskripsi_ket_m AS ket_lama,
                   $peng AS peng_baru, $ket AS ket_baru
            FROM $table d
            WHERE d.semester_id=$1 AND ($filter)
        ), berbeda AS (
            SELECT * FROM hasil
            WHERE peng_lama IS DISTINCT FROM peng_baru OR ket_lama IS DISTINCT FROM ket_baru
        )
        $action
        SQL;
}

function jalankan(PgSql\Connection $db, string $mode, string $semester): void
{
    if ($mode !== '--lepas' && !query($db, 'SELECT 1 FROM public.semester WHERE semester_id=$1', [$semester])) {
        throw new RuntimeException('Kode semester tidak ditemukan di database e-Rapor.');
    }
    query($db, $mode === '--cek' ? 'BEGIN READ ONLY' : 'BEGIN');
    try {
        query($db, "SET LOCAL lock_timeout='5s'");
        query($db, "SET LOCAL statement_timeout='90s'");
        if ($mode !== '--cek') {
            query($db, 'LOCK TABLE ' . RAPOR . ' IN SHARE ROW EXCLUSIVE MODE');
        }
        $rows = query($db, <<<'SQL'
            SELECT 1 FROM pg_class WHERE oid='public.tabel_deskripsi'::regclass
               AND relkind='r' AND NOT relispartition AND NOT relhassubclass
            SQL);
        if (!$rows) {
            throw new RuntimeException('Struktur tabel deskripsi berbeda dari instalasi yang didukung.');
        }
        $status = statusPatch($db);

        if ($mode === '--lepas') {
            if ($status !== null) {
                query($db, 'DROP TRIGGER ' . PATCH_TRIGGER . ' ON ' . RAPOR);
            }
            query($db, 'COMMIT');
            echo 'Perapian otomatis dilepas. Deskripsi yang sudah dirapikan tetap tersimpan.', PHP_EOL;
            return;
        }

        $counts = query($db, kandidat(<<<'SQL'
            SELECT count(*) AS baris,
                   count(*) FILTER(WHERE peng_lama IS DISTINCT FROM peng_baru) AS capaian,
                   count(*) FILTER(WHERE ket_lama IS DISTINCT FROM ket_baru) AS peningkatan
            FROM berbeda
            SQL), [$semester])[0];
        echo "Semester $semester | Baris untuk dirapikan {$counts['baris']} | "
            . "Capaian {$counts['capaian']} | Peningkatan {$counts['peningkatan']}", PHP_EOL;
        if ($mode === '--cek') {
            echo 'Perapian saat simpan ', in_array($status, ['O', 'A'], true) ? 'aktif' : 'belum aktif', PHP_EOL;
            query($db, 'ROLLBACK');
            return;
        }

        $peng = teksRapi('peng', 'NEW');
        $ket = teksRapi('ket', 'NEW');
        $function = PATCH_FUNCTION;
        query($db, 'CREATE SCHEMA IF NOT EXISTS ' . PATCH_SCHEMA);
        query($db, <<<SQL
            CREATE OR REPLACE FUNCTION $function() RETURNS trigger
            LANGUAGE plpgsql SET search_path=pg_catalog AS \$\$
            BEGIN
                IF TG_OP = 'INSERT' THEN
                    NEW.deskripsi_peng_m := $peng;
                    NEW.deskripsi_ket_m := $ket;
                ELSE
                    IF (NEW.deskripsi_peng_m, NEW.deskripsi_peng_o)
                        IS DISTINCT FROM (OLD.deskripsi_peng_m, OLD.deskripsi_peng_o) THEN
                        NEW.deskripsi_peng_m := $peng;
                    END IF;
                    IF (NEW.deskripsi_ket_m, NEW.deskripsi_ket_o)
                        IS DISTINCT FROM (OLD.deskripsi_ket_m, OLD.deskripsi_ket_o) THEN
                        NEW.deskripsi_ket_m := $ket;
                    END IF;
                END IF;
                RETURN NEW;
            END;
            \$\$
            SQL);
        if ($status === null) {
            query($db, 'CREATE TRIGGER ' . PATCH_TRIGGER . ' BEFORE INSERT OR UPDATE OF
                deskripsi_peng_m,deskripsi_peng_o,deskripsi_ket_m,deskripsi_ket_o
                ON ' . RAPOR . ' FOR EACH ROW EXECUTE FUNCTION ' . PATCH_FUNCTION . '()');
        } elseif (!in_array($status, ['O', 'A'], true)) {
            query($db, 'ALTER TABLE ' . RAPOR . ' ENABLE TRIGGER ' . PATCH_TRIGGER);
        }
        $table = RAPOR;
        $written = query($db, kandidat(<<<SQL
            , perbaikan AS (
                UPDATE $table d
                SET deskripsi_peng_m=b.peng_baru, deskripsi_ket_m=b.ket_baru
                FROM berbeda b WHERE d.ctid=b.posisi
                RETURNING (d.deskripsi_peng_m, d.deskripsi_ket_m)
                    IS NOT DISTINCT FROM (b.peng_baru, b.ket_baru) AS cocok
            )
            SELECT count(*) AS baris, count(*) FILTER (WHERE cocok) AS cocok FROM perbaikan
            SQL), [$semester])[0];
        if ($written['baris'] !== $counts['baris'] || $written['cocok'] !== $counts['baris']
            || !in_array(statusPatch($db), ['O', 'A'], true)) {
            throw new RuntimeException('Perubahan tidak sesuai verifikasi. Transaksi dibatalkan.');
        }
        query($db, 'COMMIT');
        echo "Selesai. {$written['baris']} baris dirapikan. Perapian saat simpan aktif.", PHP_EOL;
    } catch (Throwable $error) {
        @pg_query($db, 'ROLLBACK');
        throw $error;
    }
}

if (PHP_SAPI === 'cli' && realpath($_SERVER['SCRIPT_FILENAME'] ?? '') === __FILE__) {
    try {
        $mode = $argv[2] ?? '';
        $semester = $argv[3] ?? '';
        if (!in_array($mode, ['', '--pasang', '--cek', '--lepas'], true)
            || ($mode !== '--lepas' && !preg_match('/^20[0-9]{2}[12]$/D', $semester))) {
            throw new RuntimeException('Gunakan --pasang, --cek, atau --lepas dengan kode semester yang valid.');
        }
        jalankan(connect_erapor($argv[1] ?? 'C:/newappraporsmp2025'), $mode, $semester);
    } catch (Throwable $error) {
        fwrite(STDERR, 'Patch dihentikan. ' . $error->getMessage() . PHP_EOL);
        exit(1);
    }
}
