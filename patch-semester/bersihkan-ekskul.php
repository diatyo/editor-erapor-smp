<?php
declare(strict_types=1);

function connect_erapor(string $installation): PgSql\Connection
{
    $root = realpath($installation . '/wwwroot');
    if ($root === false || !is_file($root . '/app/Config/Paths.php') || !is_dir($root . '/public')) {
        throw new RuntimeException('Folder instalasi e-Rapor tidak ditemukan.');
    }
    $_SERVER['HTTP_HOST'] ??= 'localhost';
    define('FCPATH', $root . '/public/');
    chdir(FCPATH);
    require $root . '/app/Config/Paths.php';
    $paths = new Config\Paths();
    require $paths->systemDirectory . '/Boot.php';
    class EkskulCleanupBootstrap extends CodeIgniter\Boot
    {
        public static function prepare($paths): void
        {
            static::definePathConstants($paths);
            static::loadConstants();
            static::loadDotEnv($paths);
            static::defineEnvironment();
            static::loadEnvironmentBootstrap($paths);
            static::loadCommonFunctions();
            static::loadAutoloader();
        }
    }
    EkskulCleanupBootstrap::prepare($paths);
    $db = Config\Database::connect();
    $db->initialize();
    return $db->connID;
}

function query(PgSql\Connection $db, string $sql, array $params = []): array
{
    $result = @pg_query_params($db, $sql, $params);
    if ($result === false) {
        throw new RuntimeException('Operasi PostgreSQL gagal. Periksa skema, hak akses, atau aktivitas impor lain.');
    }
    return pg_fetch_all($result);
}

function verify_schema(PgSql\Connection $db): void
{
    $references = query($db, <<<'SQL'
        SELECT n.nspname || '.' || c.relname AS relation
        FROM pg_attribute a JOIN pg_class c ON c.oid=a.attrelid
        JOIN pg_namespace n ON n.oid=c.relnamespace
        WHERE a.attname='id_kelas_ekskul' AND a.attnum>0 AND NOT a.attisdropped
          AND c.relkind IN ('r','p','f') AND n.nspname NOT LIKE 'pg_%'
        ORDER BY 1
        SQL);
    if (array_column($references, 'relation') !== [
        'nilai.nilai_ekskul', 'public.tabel_kelas_ekskul', 'public.tabel_nilai_ekstra',
    ]) {
        throw new RuntimeException('Daftar tabel yang menyimpan ID detail ekskul berbeda dari skema e-Rapor yang diperiksa.');
    }

    $hooks = query($db, <<<'SQL'
        SELECT 1 FROM pg_trigger WHERE tgrelid='public.tabel_kelas_ekskul'::regclass
          AND NOT tgisinternal AND tgenabled <> 'D' AND (tgtype & 8) <> 0
        UNION ALL
        SELECT 1 FROM pg_rewrite WHERE ev_class='public.tabel_kelas_ekskul'::regclass
          AND ev_type='4' AND ev_enabled <> 'D'
        UNION ALL
        SELECT 1 FROM pg_constraint WHERE confrelid='public.tabel_kelas_ekskul'::regclass
          AND contype='f' AND confdeltype IN ('c','n','d')
        UNION ALL
        SELECT 1 FROM pg_class WHERE oid='public.tabel_kelas_ekskul'::regclass
          AND (relkind<>'r' OR relrowsecurity OR relhassubclass)
        UNION ALL
        SELECT 1 FROM pg_inherits WHERE inhrelid='public.tabel_kelas_ekskul'::regclass
        SQL);
    if ($hooks) {
        throw new RuntimeException('Penghapusan dibatalkan karena tabel detail memiliki aturan penghapusan atau struktur tambahan.');
    }
}

function covers_metadata(array $keep, array $candidate): bool
{
    if ($keep['type_id'] === null || $keep['type_id'] !== $candidate['type_id']
        || $keep['activity'] === '' || $keep['activity'] !== $candidate['activity']) {
        return false;
    }
    foreach (['decree', 'decree_date', 'weekly_hours'] as $field) {
        if ($candidate[$field] !== null && $candidate[$field] !== '' && $candidate[$field] !== $keep[$field]) {
            return false;
        }
    }
    return true;
}

function removal_plan(PgSql\Connection $db, string $semester, string $school): array
{
    $rows = query($db, <<<'SQL'
        WITH groups AS (
            SELECT DISTINCT rombongan_belajar_id, nm_kelas
            FROM public.tabel_kelas
            WHERE semester_id=$1 AND sekolah_id=$2::uuid AND jenis_rombel=51
        ), duplicates AS (
            SELECT e.rombongan_belajar_id
            FROM public.tabel_kelas_ekskul e
            WHERE e.rombongan_belajar_id IN (SELECT rombongan_belajar_id FROM groups)
            GROUP BY e.rombongan_belajar_id HAVING count(*) > 1
        )
        SELECT e.ctid::text AS location, e.xmin::text AS version, e.id_kelas_ekskul AS detail_id,
               e.rombongan_belajar_id AS group_id, g.nm_kelas AS label, e.id_ekskul AS type_id,
               coalesce(btrim(e.nm_ekskul),'') AS activity, coalesce(btrim(e.sk_ekskul),'') AS decree,
               e.tgl_sk_ekskul AS decree_date, e.jam_kegiatan_per_minggu AS weekly_hours,
               (SELECT count(*) FROM public.tabel_kelas k
                WHERE k.rombongan_belajar_id=e.rombongan_belajar_id) AS group_uses,
               EXISTS (SELECT 1 FROM public.tabel_kelas_ekskul other
                       WHERE other.id_kelas_ekskul=e.id_kelas_ekskul
                         AND other.rombongan_belajar_id IS DISTINCT FROM e.rombongan_belajar_id) AS shared_id,
               (EXISTS (SELECT 1 FROM public.tabel_nilai_ekstra n WHERE n.id_kelas_ekskul=e.id_kelas_ekskul)
                OR EXISTS (SELECT 1 FROM nilai.nilai_ekskul n WHERE n.id_kelas_ekskul=e.id_kelas_ekskul)) AS used_by_grade
        FROM public.tabel_kelas_ekskul e JOIN duplicates d USING (rombongan_belajar_id)
        JOIN groups g USING (rombongan_belajar_id)
        ORDER BY g.nm_kelas,e.rombongan_belajar_id,e.id_kelas_ekskul,e.ctid
        SQL, [$semester, $school]);
    $groups = [];
    foreach ($rows as $row) {
        $groups[$row['group_id']][] = $row;
    }

    $plan = [];
    foreach ($groups as $groupId => $details) {
        $keep = null;
        $remove = [];
        if ($details[0]['group_uses'] !== '1' || in_array('t', array_column($details, 'shared_id'), true)) {
            $reason = 'ID dipakai bersama rombel, semester, atau sekolah lain';
        } else {
            $reason = 'jenis, nama, atau rincian SK/jam berbeda, atau nilai memakai beberapa ID';
            foreach ($details as $candidate) {
                foreach ($details as $detail) {
                    if (!covers_metadata($candidate, $detail)
                        || ($detail['used_by_grade'] === 't' && $detail['detail_id'] !== $candidate['detail_id'])) {
                        continue 2;
                    }
                }
                $keep = $candidate;
                $remove = array_values(array_filter($details, fn ($detail) => $detail['location'] !== $keep['location']));
                $reason = '';
                break;
            }
        }
        $plan[$groupId] = ['label' => $details[0]['label'], 'keep' => $keep, 'remove' => $remove, 'reason' => $reason];
    }
    return $plan;
}

function report(PgSql\Connection $db, array $plan, string $semester, string $school): int
{
    $total = 0;
    foreach ($plan as $group) {
        $count = count($group['remove']);
        $total += $count;
        if ($count) {
            echo "  {$group['label']} | Simpan ID {$group['keep']['detail_id']}; hapus $count detail ganda.", PHP_EOL;
        } else {
            echo "  {$group['label']} | Lewati: {$group['reason']}.", PHP_EOL;
        }
    }
    $sharedNames = query($db, <<<'SQL'
        SELECT min(nm_kelas) AS label, count(DISTINCT rombongan_belajar_id) AS total
        FROM public.tabel_kelas
        WHERE semester_id=$1 AND sekolah_id=$2::uuid AND jenis_rombel=51
          AND nullif(btrim(nm_kelas),'') IS NOT NULL
        GROUP BY lower(btrim(nm_kelas)) HAVING count(DISTINCT rombongan_belajar_id)>1
        ORDER BY 1
        SQL, [$semester, $school]);
    foreach ($sharedNames as $group) {
        echo "  {$group['label']} | {$group['total']} ID rombel berbeda memakai nama yang sama; periksa di Dapodik.", PHP_EOL;
    }
    echo "Detail ganda yang dapat dihapus: $total.", PHP_EOL;
    return $total;
}

function run(array $args): void
{
    $db = connect_erapor($args[1] ?? 'C:\\newappraporsmp2025');
    $semester = $args[2] ?? '';
    if ($semester === '') {
        echo 'Ketik kode semester (contoh 20261 untuk 2026/2027 Ganjil): ';
        $semester = trim((string) fgets(STDIN));
    }
    if (!preg_match('/^\d{4}[12]$/D', $semester)) {
        throw new RuntimeException('Gunakan kode semester lima angka, misalnya 20261.');
    }

    query($db, 'BEGIN ISOLATION LEVEL REPEATABLE READ READ ONLY');
    try {
        query($db, "SET LOCAL statement_timeout = '30s'");
        $schools = query($db, <<<'SQL'
            SELECT DISTINCT k.sekolah_id, btrim(s.npsn) AS npsn, p.nama_semester
            FROM public.tabel_kelas k JOIN public.tabel_sekolah s USING (sekolah_id)
            JOIN public.semester p USING (semester_id)
            WHERE k.semester_id=$1 AND k.jenis_rombel=51
            SQL, [$semester]);
        if (count($schools) !== 1) {
            throw new RuntimeException('Perlu tepat satu sekolah dengan rombel ekskul di semester yang dipilih.');
        }
        $school = $schools[0]['sekolah_id'];
        echo "Pratinjau | Semester {$schools[0]['nama_semester']} ($semester) | NPSN {$schools[0]['npsn']}", PHP_EOL;
        verify_schema($db);
        $plan = removal_plan($db, $semester, $school);
        $total = report($db, $plan, $semester, $school);
    } finally {
        @pg_query($db, 'ROLLBACK');
    }

    if (!$total || in_array('--check', $args, true)) {
        return;
    }
    echo "Ketik BERSIHKAN $semester untuk menghapus $total detail di atas, atau Enter untuk batal: ";
    if (trim((string) fgets(STDIN)) !== "BERSIHKAN $semester") {
        echo 'Dibatalkan.', PHP_EOL;
        return;
    }

    query($db, 'BEGIN');
    try {
        query($db, "SET LOCAL lock_timeout = '5s'");
        query($db, "SET LOCAL statement_timeout = '30s'");
        query($db, 'LOCK TABLE public.tabel_kelas, public.tabel_nilai_ekstra, nilai.nilai_ekskul IN SHARE MODE');
        query($db, 'LOCK TABLE public.tabel_kelas_ekskul IN SHARE ROW EXCLUSIVE MODE');
        verify_schema($db);
        if (removal_plan($db, $semester, $school) !== $plan) {
            throw new RuntimeException('Data berubah sejak pratinjau. Jalankan ulang skrip untuk melihat rencana terbaru.');
        }
        $removed = 0;
        foreach ($plan as $groupId => $group) {
            foreach ($group['remove'] as $detail) {
                $rows = query($db, <<<'SQL'
                    DELETE FROM ONLY public.tabel_kelas_ekskul
                    WHERE ctid=$1::tid AND xmin::text=$2 AND id_kelas_ekskul=$3::uuid
                      AND rombongan_belajar_id=$4::uuid
                    RETURNING 1
                    SQL, [$detail['location'], $detail['version'], $detail['detail_id'], $groupId]);
                $removed += count($rows);
            }
        }
        if ($removed !== $total) {
            throw new RuntimeException('Jumlah detail yang terhapus berbeda dari pratinjau. Semua perubahan dibatalkan.');
        }
        query($db, 'COMMIT');
        echo "Selesai. $removed detail ganda dibersihkan dari semester $semester.", PHP_EOL;
    } catch (Throwable $error) {
        @pg_query($db, 'ROLLBACK');
        throw $error;
    }
}

if (PHP_SAPI === 'cli') {
    try {
        run($argv);
    } catch (RuntimeException $error) {
        fwrite(STDERR, $error->getMessage() . PHP_EOL);
        exit(1);
    } catch (Throwable) {
        fwrite(STDERR, 'Skrip gagal. Periksa instalasi e-Rapor, layanan PostgreSQL, dan izin database.' . PHP_EOL);
        exit(1);
    }
}
