<?php
declare(strict_types=1);

require __DIR__ . '/koneksi-erapor.php';

const ANGGOTA = 'public.tabel_anggotakelas';
const NILAI = 'public.tabel_nilaiakhir';
const DESKRIPSI = 'public.tabel_deskripsi';
const ARSIP = 'erapor_keluar_siswa.arsip';

function json(array $values): string
{
    return json_encode(array_values($values), JSON_THROW_ON_ERROR);
}

function sekolah(PgSql\Connection $db): string
{
    $rows = query($db, 'SELECT sekolah_id FROM public.tabel_sekolah');
    if (count($rows) !== 1 || !$rows[0]['sekolah_id']) {
        throw new RuntimeException('Diperlukan tepat satu sekolah di instalasi ini.');
    }
    return $rows[0]['sekolah_id'];
}

function siswa(PgSql\Connection $db, string $nisn): array
{
    $rows = query($db, 'SELECT peserta_didik_id,nm_siswa FROM public.tabel_siswa WHERE btrim(nisn)=$1', [$nisn]);
    if (count($rows) !== 1 || !$rows[0]['peserta_didik_id']) {
        throw new RuntimeException('NISN tidak dapat dipastikan sebagai tepat satu siswa.');
    }
    return [$rows[0]['peserta_didik_id'] => $rows[0]['nm_siswa']];
}

function pratinjau(PgSql\Connection $db, string $sekolah, string $nisn): array
{
    $students = siswa($db, $nisn);
    $params = [SEMESTER, json(array_keys($students))];
    $members = query($db, <<<'SQL'
        SELECT a.ctid::text AS posisi, a.peserta_didik_id, a.anggota_rombel_id,
               k.nm_kelas, k.sekolah_id, to_jsonb(a)::text AS salinan
        FROM public.tabel_anggotakelas a
        LEFT JOIN public.tabel_kelas k USING (rombongan_belajar_id, semester_id)
        WHERE a.semester_id=$1
          AND a.peserta_didik_id IN (SELECT jsonb_array_elements_text($2::jsonb)::uuid)
        ORDER BY a.peserta_didik_id,a.anggota_rombel_id,a.ctid
        SQL, $params);
    $owners = [];
    $classes = array_fill_keys(array_keys($students), []);
    $gradeCounts = array_fill_keys(array_keys($students), 0);
    $descriptionCounts = $gradeCounts;
    foreach ($members as $row) {
        $id = $row['anggota_rombel_id'];
        if ($row['sekolah_id'] !== $sekolah || !$id || isset($owners[$id])) {
            throw new RuntimeException('Ada relasi rombel yang ganda, tidak lengkap, atau berbeda sekolah.');
        }
        $owners[$id] = $row['peserta_didik_id'];
        $classes[$row['peserta_didik_id']][] = $row['nm_kelas'];
    }
    $params[] = json(array_keys($owners));
    if (query($db, <<<'SQL'
        SELECT 1 FROM public.tabel_anggotakelas
        WHERE anggota_rombel_id IN (SELECT jsonb_array_elements_text($1::jsonb)::uuid)
        GROUP BY anggota_rombel_id HAVING count(*) > 1
        LIMIT 1
        SQL, [$params[2]])) {
        throw new RuntimeException('Ada ID anggota rombel yang juga dipakai oleh baris lain.');
    }
    $grades = catatan($db, NILAI, $params, $owners, $gradeCounts);
    $descriptions = catatan($db, DESKRIPSI, $params, $owners, $descriptionCounts);
    return compact('students', 'classes', 'gradeCounts', 'descriptionCounts', 'members', 'grades', 'descriptions', 'params');
}

function catatan(PgSql\Connection $db, string $table, array $params, array $owners, array &$counts): array
{
    $rows = query($db, str_replace('{table}', $table, <<<'SQL'
        SELECT n.ctid::text AS posisi, n.peserta_didik_id, n.anggota_rombel_id,
               n.semester_id, to_jsonb(n)::text AS salinan
        FROM {table} n
        WHERE (n.semester_id=$1
               AND n.peserta_didik_id IN (SELECT jsonb_array_elements_text($2::jsonb)::uuid))
           OR n.anggota_rombel_id IN (SELECT jsonb_array_elements_text($3::jsonb)::uuid)
        ORDER BY n.ctid
        SQL), $params);
    foreach ($rows as $row) {
        $owner = $owners[$row['anggota_rombel_id']] ?? null;
        if ($row['semester_id'] !== SEMESTER || !$owner
            || ($row['peserta_didik_id'] !== null && $row['peserta_didik_id'] !== $owner)) {
            throw new RuntimeException('Ada nilai atau deskripsi dengan relasi anggota atau semester yang tidak cocok.');
        }
        ++$counts[$owner];
    }
    return $rows;
}

function periksaRelasi(PgSql\Connection $db, array $params, bool $lock): void
{
    $tables = query($db, <<<'SQL'
        SELECT n.nspname, c.relname,
               bool_or(a.attname='anggota_rombel_id') AS anggota,
               (bool_or(a.attname='peserta_didik_id') AND bool_or(a.attname='semester_id')) AS siswa
        FROM pg_class c JOIN pg_namespace n ON n.oid=c.relnamespace
        JOIN pg_attribute a ON a.attrelid=c.oid
        WHERE n.nspname IN ('public','nilai','tambah')
          AND c.relkind IN ('r','p') AND NOT c.relispartition AND NOT a.attisdropped
          AND a.attname IN ('anggota_rombel_id','peserta_didik_id','semester_id')
          AND NOT (n.nspname='public' AND c.relname IN ('tabel_anggotakelas','tabel_nilaiakhir','tabel_deskripsi'))
        GROUP BY n.nspname,c.relname
        HAVING bool_or(a.attname='anggota_rombel_id')
            OR (bool_or(a.attname='peserta_didik_id') AND bool_or(a.attname='semester_id'))
        ORDER BY n.nspname,c.relname
        SQL);
    $blocked = [];
    foreach ($tables as $table) {
        $name = pg_escape_identifier($db, $table['nspname']) . '.' . pg_escape_identifier($db, $table['relname']);
        if ($lock) {
            query($db, 'LOCK TABLE ' . $name . ' IN SHARE MODE');
        }
        $conditions = [];
        $bind = [];
        if ($table['siswa'] === 't') {
            $conditions[] = '(semester_id::text=$1 AND peserta_didik_id::text IN (SELECT jsonb_array_elements_text($2::jsonb)))';
            array_push($bind, $params[0], $params[1]);
        }
        if ($table['anggota'] === 't') {
            $bind[] = $params[2];
            $conditions[] = 'anggota_rombel_id::text IN (SELECT jsonb_array_elements_text($' . count($bind) . '::jsonb))';
        }
        if (query($db, 'SELECT 1 FROM ' . $name . ' WHERE ' . implode(' OR ', $conditions) . ' LIMIT 1', $bind)) {
            $blocked[] = $table['relname'];
        }
    }
    if ($blocked) {
        throw new RuntimeException('Ada data terkait yang perlu diperiksa: ' . implode(', ', $blocked) . '.');
    }
}

function transaksi(PgSql\Connection $db, bool $write, callable $action, bool $restore = false): mixed
{
    query($db, $write ? 'BEGIN' : 'BEGIN ISOLATION LEVEL REPEATABLE READ READ ONLY');
    try {
        if ($write) {
            query($db, "SET LOCAL lock_timeout='5s'");
            query($db, "SET LOCAL statement_timeout='90s'");
            query($db, 'LOCK TABLE ' . ANGGOTA . ', ' . NILAI . ', ' . DESKRIPSI . ' IN SHARE ROW EXCLUSIVE MODE');
            query($db, 'LOCK TABLE public.tabel_siswa, public.tabel_kelas, public.tabel_sekolah IN SHARE MODE');
            $changed = query($db, <<<'SQL'
                WITH target(oid) AS (
                    VALUES ('public.tabel_anggotakelas'::regclass),
                           ('public.tabel_nilaiakhir'::regclass),
                           ('public.tabel_deskripsi'::regclass)
                )
                SELECT 1 FROM pg_trigger
                 WHERE tgrelid IN (SELECT oid FROM target)
                   AND NOT tgisinternal AND tgenabled <> 'D' AND (tgtype & $1::int) <> 0
                   AND NOT (tgrelid='public.tabel_deskripsi'::regclass
                       AND tgname='erapor_deskripsi_lokal_rapikan_titik'
                       AND tgfoid=to_regprocedure('erapor_deskripsi_lokal.rapikan_titik_rapor()')
                       AND (tgtype & 8)=0)
                UNION ALL
                SELECT 1 FROM pg_rewrite
                 WHERE ev_class IN (SELECT oid FROM target)
                   AND ev_type IN ('3','4') AND ev_enabled <> 'D'
                UNION ALL
                SELECT 1 FROM pg_constraint
                 WHERE confrelid IN (SELECT oid FROM target)
                   AND contype='f' AND confdeltype IN ('c','n','d')
                SQL, [$restore ? 4 : 8]);
            if ($changed) {
                throw new RuntimeException('Database memakai aturan tambahan saat menyimpan atau menghapus anggota/nilai.');
            }
        }
        $result = $action();
        query($db, $write ? 'COMMIT' : 'ROLLBACK');
        return $result;
    } catch (Throwable $e) {
        @pg_query($db, 'ROLLBACK');
        throw $e;
    }
}

function arsipkan(PgSql\Connection $db, string $school, array $plan): string
{
    periksaRelasi($db, $plan['params'], true);
    query($db, 'CREATE SCHEMA IF NOT EXISTS erapor_keluar_siswa');
    query($db, 'CREATE TABLE IF NOT EXISTS ' . ARSIP . ' (
        id uuid PRIMARY KEY DEFAULT gen_random_uuid(), sekolah_id uuid NOT NULL,
        semester_id text NOT NULL, dibuat timestamptz NOT NULL DEFAULT now(),
        siswa jsonb NOT NULL, anggota jsonb NOT NULL, nilai jsonb NOT NULL, deskripsi jsonb NOT NULL,
        dipulihkan timestamptz
    )');
    $snapshot = static fn(array $rows): string => '[' . implode(',', array_column($rows, 'salinan')) . ']';
    $archive = query($db, 'INSERT INTO ' . ARSIP . ' (sekolah_id,semester_id,siswa,anggota,nilai,deskripsi)
        VALUES ($1,$2,$3::jsonb,$4::jsonb,$5::jsonb,$6::jsonb) RETURNING id',
        [$school, SEMESTER, $plan['params'][1], $snapshot($plan['members']),
         $snapshot($plan['grades']), $snapshot($plan['descriptions'])]);
    foreach ([DESKRIPSI => $plan['descriptions'], NILAI => $plan['grades'], ANGGOTA => $plan['members']] as $table => $rows) {
        $deleted = query($db, 'DELETE FROM ' . $table . ' WHERE semester_id=$1
            AND ctid IN (SELECT jsonb_array_elements_text($2::jsonb)::tid) RETURNING 1',
            [SEMESTER, json(array_column($rows, 'posisi'))]);
        if (count($deleted) !== count($rows)) {
            throw new RuntimeException('Jumlah baris berubah saat disimpan.');
        }
    }
    return $archive[0]['id'];
}

function pulihkan(PgSql\Connection $db, string $nisn): void
{
    $school = sekolah($db);
    if (!query($db, 'SELECT to_regclass($1) AS arsip', [ARSIP])[0]['arsip']) {
        throw new RuntimeException('Belum ada arsip pengeluaran siswa di database ini.');
    }
    $student = siswa($db, $nisn);
    $archives = query($db, 'SELECT id FROM ' . ARSIP
        . ' WHERE sekolah_id=$1 AND semester_id=$2 AND siswa=$3::jsonb AND dipulihkan IS NULL ORDER BY dibuat DESC LIMIT 1',
        [$school, SEMESTER, json(array_keys($student))]);
    if (!$archives) {
        throw new RuntimeException('Tidak ada arsip siswa ini pada semester terpilih.');
    }
    $id = $archives[0]['id'];
    echo 'Arsip ', reset($student), ' yang akan dipulihkan: ', $id, PHP_EOL;
    if (!konfirmasi('PULIHKAN ' . SEMESTER)) {
        return;
    }
    transaksi($db, true, function () use ($db, $school, $id, $nisn) {
        if (sekolah($db) !== $school) {
            throw new RuntimeException('Sekolah tujuan berubah.');
        }
        $plan = pratinjau($db, $school, $nisn);
        $rows = query($db, 'SELECT siswa::text, anggota::text, nilai::text, deskripsi::text FROM ' . ARSIP
            . ' WHERE id=$1 AND sekolah_id=$2 AND semester_id=$3 AND dipulihkan IS NULL FOR UPDATE',
            [$id, $school, SEMESTER]);
        if (count($rows) !== 1 || $plan['members'] || $plan['grades'] || $plan['descriptions']
            || json_decode($rows[0]['siswa'], true, 512, JSON_THROW_ON_ERROR) !== array_keys($plan['students'])) {
            throw new RuntimeException('Arsip atau data siswa sudah berubah. Pemulihan dibatalkan.');
        }
        $members = query($db, <<<'SQL'
            SELECT a.anggota_rombel_id AS id, k.sekolah_id
            FROM jsonb_populate_recordset(NULL::public.tabel_anggotakelas,$1::jsonb) a
            LEFT JOIN public.tabel_kelas k USING (rombongan_belajar_id,semester_id)
            WHERE a.semester_id=$2
              AND NOT EXISTS (SELECT 1 FROM public.tabel_anggotakelas b WHERE a.anggota_rombel_id=b.anggota_rombel_id)
            SQL, [$rows[0]['anggota'], SEMESTER]);
        if (count($members) !== count(json_decode($rows[0]['anggota'], true, 512, JSON_THROW_ON_ERROR))
            || array_diff(array_column($members, 'sekolah_id'), [$school])) {
            throw new RuntimeException('Ada kelas yang berubah atau ID anggota yang sudah terpakai.');
        }
        foreach ([ANGGOTA => 'anggota', NILAI => 'nilai', DESKRIPSI => 'deskripsi'] as $table => $column) {
            query($db, 'INSERT INTO ' . $table . ' SELECT * FROM jsonb_populate_recordset(NULL::'
                . $table . ',$1::jsonb)', [$rows[0][$column]]);
        }
        query($db, 'UPDATE ' . ARSIP . ' SET dipulihkan=now() WHERE id=$1', [$id]);
    }, true);
    echo 'Anggota rombel, nilai akhir, dan deskripsi rapor dalam arsip dipulihkan.', PHP_EOL;
}

function konfirmasi(string $phrase): bool
{
    echo 'Ketik ', $phrase, ' untuk lanjut: ';
    if (trim((string) fgets(STDIN)) === $phrase) {
        return true;
    }
    echo 'Dibatalkan. Database tidak diubah.', PHP_EOL;
    return false;
}

try {
    $mode = $argv[2] ?? '';
    if (!in_array($mode, ['', '--cek', '--pulihkan'], true)) {
        throw new RuntimeException('Pilihan yang tersedia: --cek atau --pulihkan.');
    }
    $db = connect_erapor($argv[1] ?? 'C:/newappraporsmp2025');
    $semester = $argv[3] ?? '';
    if (!preg_match('/^20[0-9]{2}[12]$/D', $semester)
        || !query($db, 'SELECT 1 FROM public.semester WHERE semester_id=$1', [$semester])) {
        throw new RuntimeException('Kode semester tidak ditemukan di e-Rapor.');
    }
    define('SEMESTER', $semester);
    echo 'Masukkan NISN siswa: ';
    $nisn = trim((string) fgets(STDIN));
    if (!preg_match('/^[0-9]{10}$/D', $nisn)) {
        throw new RuntimeException('Masukkan NISN 10 angka.');
    }
    if ($mode === '--pulihkan') {
        pulihkan($db, $nisn);
        exit(0);
    }
    [$school, $plan] = transaksi($db, false, function () use ($db, $nisn) {
        $school = sekolah($db);
        $plan = pratinjau($db, $school, $nisn);
        echo 'Semester ', SEMESTER, PHP_EOL;
        foreach ($plan['students'] as $id => $name) {
            $classes = $plan['classes'][$id];
            printf("%s | Rombel: %s | Nilai akhir: %d | Deskripsi rapor: %d\n", $name,
                $classes ? implode(', ', array_unique($classes)) : 'tidak ada',
                $plan['gradeCounts'][$id], $plan['descriptionCounts'][$id]);
        }
        periksaRelasi($db, $plan['params'], false);
        return [$school, $plan];
    });
    if (!$plan['members']) {
        echo 'Siswa sudah tidak punya keanggotaan rombel pada semester ini.', PHP_EOL;
        exit(0);
    }
    if ($mode === '--cek' || !konfirmasi('KELUARKAN ' . SEMESTER)) {
        exit(0);
    }
    $archive = transaksi($db, true, function () use ($db, $plan, $school, $nisn) {
        if (sekolah($db) !== $school || pratinjau($db, $school, $nisn) !== $plan) {
            throw new RuntimeException('Data berubah setelah pratinjau. Jalankan ulang untuk memeriksa data terbaru.');
        }
        return arsipkan($db, $school, $plan);
    });
    printf("Selesai. Diarsipkan %d keanggotaan rombel, %d nilai akhir, dan %d deskripsi rapor.\n",
        count($plan['members']), count($plan['grades']), count($plan['descriptions']));
    echo 'ID arsip: ', $archive, PHP_EOL;
} catch (Throwable $e) {
    fwrite(STDERR, 'Dihentikan. ' . $e->getMessage() . PHP_EOL);
    exit(1);
}
