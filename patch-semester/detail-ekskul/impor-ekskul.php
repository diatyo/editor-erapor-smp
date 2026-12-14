<?php
declare(strict_types=1);
namespace EditorErapor\Ekskul;

use JsonException;
use RuntimeException;
use Throwable;

function erapor(string $root): \PgSql\Connection
{
    $root = realpath($root . '/wwwroot');
    if ($root === false || !is_dir($root . '/public')) {
        throw new RuntimeException('Folder instalasi e-Rapor tidak ditemukan.');
    }
    define('FCPATH', $root . '/public/');
    chdir(FCPATH);
    require $root . '/app/Config/Paths.php';
    $paths = new \Config\Paths();
    require $paths->systemDirectory . '/Boot.php';
    class EkskulBootstrap extends \CodeIgniter\Boot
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
    EkskulBootstrap::prepare($paths);
    $db = \Config\Database::connect();
    $db->initialize();
    return $db->connID;
}

function query(\PgSql\Connection $db, string $sql, array $args = []): array
{
    $result = @pg_query_params($db, $sql, $args);
    if ($result === false) {
        throw new RuntimeException('Operasi PostgreSQL gagal. Periksa skema, hak akses, atau transaksi yang sedang berjalan.');
    }
    return pg_fetch_all($result);
}

function start_transaction(\PgSql\Connection $db, bool $write): void
{
    query($db, $write ? 'BEGIN' : 'BEGIN ISOLATION LEVEL REPEATABLE READ READ ONLY');
    query($db, "SET LOCAL lock_timeout = '4s'");
    query($db, "SET LOCAL statement_timeout = '15s'");
}

function text_field(mixed $value, int $length, string $label): string
{
    if (!is_string($value) || mb_strlen(trim($value), 'UTF-8') > $length
        || preg_match('/[\x00-\x1f\x7f]/', $value)) {
        throw new RuntimeException("$label tidak sesuai format e-Rapor.");
    }
    return trim($value);
}

function uuid(mixed $value): ?string
{
    return is_string($value) && preg_match('/^[0-9a-f]{8}(?:-[0-9a-f]{4}){3}-[0-9a-f]{12}$/iD', $value)
        ? strtolower($value) : null;
}

function records(mixed $data): ?array
{
    $items = is_array($data) && isset($data['rows']) ? $data['rows'] : $data;
    return is_array($items) && array_is_list($items) ? $items : null;
}

function webservice(array $cfg, string $semester): array
{
    $address = trim((string)$cfg['alamat_ip']);
    if (!preg_match('#^https?://#i', $address)) {
        $address = 'http://' . $address;
    }
    $parts = parse_url($address);
    if (!$parts || !in_array(strtolower($parts['scheme'] ?? ''), ['http', 'https'], true)
        || empty($parts['host']) || isset($parts['user']) || isset($parts['pass'])
        || isset($parts['query']) || isset($parts['fragment'])
        || !in_array(rtrim($parts['path'] ?? '', '/'), ['', '/WebService'], true)) {
        throw new RuntimeException('Alamat Web Service di e-Rapor tidak valid.');
    }
    $scheme = strtolower($parts['scheme']);
    $host = strtolower($parts['host']);
    if ($scheme === 'http' && !in_array($host, ['127.0.0.1', 'localhost', '[::1]'], true)) {
        throw new RuntimeException('Untuk Web Service di luar mesin ini, gunakan alamat HTTPS di pengaturan e-Rapor.');
    }
    $port = $parts['port'] ?? ((int)$cfg['port'] ?: ($scheme === 'https' ? 443 : 5774));
    $token = trim((string)$cfg['key']);
    if ($port < 1 || $port > 65535 || !preg_match('/^[a-zA-Z0-9._~+\/=-]+$/D', $token)) {
        throw new RuntimeException('Port atau token Web Service di e-Rapor tidak valid.');
    }
    $params = ['npsn' => $cfg['npsn'], 'semester_id' => $semester];
    $params = http_build_query($params);
    $buffer = '';
    $curl = curl_init("$scheme://$host:$port/WebService/getSekolah?$params");
    curl_setopt_array($curl, [
        CURLOPT_HTTPHEADER => ['Accept: application/json', 'Authorization: Bearer ' . $token],
        CURLOPT_PROXY => '', CURLOPT_FOLLOWLOCATION => false, CURLOPT_CONNECTTIMEOUT => 8,
        CURLOPT_TIMEOUT => 60, CURLOPT_PROTOCOLS => CURLPROTO_HTTP | CURLPROTO_HTTPS,
        CURLOPT_WRITEFUNCTION => static function ($curl, string $chunk) use (&$buffer): int {
            if (strlen($buffer) + strlen($chunk) > 32 * 1024 * 1024) {
                return 0;
            }
            $buffer .= $chunk;
            return strlen($chunk);
        },
    ]);
    $ok = curl_exec($curl);
    $status = (int)curl_getinfo($curl, CURLINFO_HTTP_CODE);
    unset($curl);
    if ($ok === false || $status !== 200) {
        throw new RuntimeException("Web Service getSekolah gagal (HTTP $status). Coba Tes Koneksi Dapodik di e-Rapor.");
    }
    try {
        $payload = json_decode($buffer, true, 80, JSON_THROW_ON_ERROR);
    } catch (JsonException) {
        throw new RuntimeException("Web Service getSekolah tidak memberi JSON yang valid.");
    }
    if (!is_array($payload)) {
        throw new RuntimeException("Bentuk respons getSekolah tidak dikenali.");
    }
    return $payload;
}

function school_details(array $payload, string $semester, string $school, string $npsn): array
{
    $containers = records($payload) ?? [$payload];
    if (!array_is_list($payload)) {
        $containers[] = $payload;
        if (is_array($payload['data'] ?? null)) {
            array_push($containers, ...(records($payload['data']) ?? [$payload['data']]));
        }
    }
    $byRombel = [];
    foreach ($containers as $container) {
        if (!is_array($container)) {
            continue;
        }
        if (isset($container['sekolah_id']) && uuid($container['sekolah_id']) !== $school
            || isset($container['npsn']) && trim((string)$container['npsn']) !== $npsn) {
            throw new RuntimeException('Identitas sekolah dari Dapodik berbeda dengan pengaturan e-Rapor.');
        }
        $details = $container['ekstrakurikuler'] ?? $container['ekskul'] ?? $container['data_ekskul'] ?? null;
        $rows = records($details) ?? (is_array($details) && isset($details['rombongan_belajar_id']) ? [$details] : []);
        foreach ($rows as $detail) {
            if (!is_array($detail) || isset($detail['semester_id']) && (string)$detail['semester_id'] !== $semester) {
                continue;
            }
            $id = uuid($detail['rombongan_belajar_id'] ?? null);
            if (!$id) {
                continue;
            }
            if (isset($byRombel[$id]) && $byRombel[$id] !== $detail) {
                throw new RuntimeException('Data Rinci Sekolah memiliki detail yang berbeda untuk satu ID rombel ekskul.');
            }
            $byRombel[$id] = $detail;
        }
    }
    return $byRombel;
}

function index_rows(array $rows, string $column): array
{
    $out = [];
    foreach ($rows as $row) {
        $out[$row[$column]][] = $row;
    }
    return $out;
}

function one(array $index, string $key, string $label): ?array
{
    $matches = $index[$key] ?? [];
    if (count($matches) > 1) {
        throw new RuntimeException("Data ganda pada $label. Impor dihentikan.");
    }
    return $matches[0] ?? null;
}

function detail_values(array $detail, string $name, ?array $old, array $refById): ?array
{
    $id = $detail['jenis_ekskul_id'] ?? $detail['id_jenis_ekskul'] ?? $detail['id_ekskul'] ?? $old['id_ekskul'] ?? null;
    $ref = $id !== null ? one($refById, (string)$id, 'referensi jenis ekskul') : null;
    if (!$ref) {
        return null;
    }
    $sk = $detail['sk_ekskul'] ?? $detail['nomor_sk_ekskul'] ?? $old['sk_ekskul'] ?? '';
    $date = $detail['tgl_sk_ekskul'] ?? $detail['tanggal_sk_ekskul'] ?? $old['tgl_sk_ekskul'] ?? null;
    $hours = $detail['jam_kegiatan_per_minggu'] ?? $old['jam_kegiatan_per_minggu'] ?? null;
    if ($date === '' || $date === '0000-00-00') {
        $date = null;
    }
    if ($date !== null && (!is_string($date) || !preg_match('/^(\d{4})-(\d{2})-(\d{2})$/D', $date, $parts)
        || !checkdate((int)$parts[2], (int)$parts[3], (int)$parts[1]))) {
        throw new RuntimeException("Tanggal SK untuk $name tidak valid.");
    }
    if ($hours !== null && (!is_scalar($hours) || !preg_match('/^\d{1,3}(?:\.\d{1,3})?$/D', (string)$hours))) {
        throw new RuntimeException("Jumlah jam kegiatan untuk $name tidak valid.");
    }
    return [
        'id_ekskul' => $ref['id_ekskul'],
        'nm_ekskul' => text_field($detail['nm_ekskul'] ?? $detail['nama_ekskul'] ?? $old['nm_ekskul'] ?? $name, 80, 'Nama kegiatan'),
        'sk_ekskul' => text_field($sk, 80, 'Nomor SK'),
        'tgl_sk_ekskul' => $date,
        'jam_kegiatan_per_minggu' => $hours === null ? null : (string)$hours,
    ];
}

function mutate(\PgSql\Connection $db, string $sql, array $args): void
{
    if (count(query($db, $sql . ' RETURNING 1', $args)) !== 1) {
        throw new RuntimeException('Jumlah baris yang berubah berbeda dari pratinjau.');
    }
}

function apply_detail(\PgSql\Connection $db, string $rombel, array $change): void
{
    $args = array_merge([$rombel], array_values($change['values']));
    if ($change['current']) {
        mutate($db, 'UPDATE public.tabel_kelas_ekskul SET id_ekskul=$2, nm_ekskul=$3, sk_ekskul=$4,
            tgl_sk_ekskul=$5, jam_kegiatan_per_minggu=$6 WHERE rombongan_belajar_id=$1', $args);
    } else {
        mutate($db, 'INSERT INTO public.tabel_kelas_ekskul
            (id_kelas_ekskul,rombongan_belajar_id,id_ekskul,nm_ekskul,sk_ekskul,tgl_sk_ekskul,jam_kegiatan_per_minggu)
            VALUES (gen_random_uuid(),$1,$2,$3,$4,$5,$6)', $args);
    }
}

function school_detail_plan(\PgSql\Connection $db, array $details, string $semester, string $school): array
{
    $classes = index_rows(query($db, 'SELECT rombongan_belajar_id, nm_kelas
        FROM public.tabel_kelas WHERE sekolah_id=$1 AND semester_id=$2 AND jenis_rombel=51
        ORDER BY nm_kelas, rombongan_belajar_id', [$school, $semester]), 'rombongan_belajar_id');
    $stored = index_rows(query($db, 'SELECT e.*,e.xmin::text AS version FROM public.tabel_kelas_ekskul e
        WHERE EXISTS (SELECT 1 FROM public.tabel_kelas k WHERE k.rombongan_belajar_id=e.rombongan_belajar_id
            AND k.sekolah_id=$1 AND k.semester_id=$2 AND k.jenis_rombel=51)', [$school, $semester]), 'rombongan_belajar_id');
    $reference = index_rows(query($db, 'SELECT id_ekskul FROM public.refekstra_kurikuler WHERE u_smp=1'), 'id_ekskul');
    $changes = [];
    $skipped = 0;
    foreach ($details as $id => $detail) {
        $class = one($classes, $id, 'ID rombel ekskul');
        if (!$class) {
            $skipped++;
            continue;
        }
        $old = one($stored, $id, "detail ekskul {$class['nm_kelas']}");
        $next = detail_values($detail, $class['nm_kelas'], $old, $reference);
        if (!$next || $old && $next['id_ekskul'] !== $old['id_ekskul']) {
            $changes[$id] = ['name' => $class['nm_kelas'], 'note' => 'Jenis kegiatan belum cocok dengan referensi e-Rapor.', 'write' => null];
            continue;
        }
        $dirty = !$old || array_intersect_key($old, $next) != $next;
        $changes[$id] = ['name' => $class['nm_kelas'], 'note' => !$dirty ? 'Sudah sama'
            : ($old ? 'Perbarui detail' : 'Tambah detail'), 'write' => $dirty ? ['current' => $old, 'values' => $next] : null];
    }
    return ['items' => $changes, 'unmatched' => $skipped, 'classes' => count($classes)];
}

function import_school_details(\PgSql\Connection $db, array $config, string $semester, bool $previewOnly): void
{
    echo 'Membaca detail ekstrakurikuler dari Data Sekolah Dapodik...', PHP_EOL;
    $school = $config['sekolah_id'];
    $payload = webservice($config, $semester);
    $details = school_details($payload, $semester, $school, $config['npsn']);
    if (!$details) {
        throw new RuntimeException('getSekolah tidak mengirim detail ekskul ber-ID rombel untuk semester ini. Tidak ada perubahan disimpan.');
    }
    start_transaction($db, false);
    $plan = school_detail_plan($db, $details, $semester, $school);
    query($db, 'COMMIT');
    echo 'Rombel ekskul e-Rapor: ', $plan['classes'], PHP_EOL;
    echo 'Detail Dapodik tanpa padanan rombel pada semester ini: ', $plan['unmatched'], PHP_EOL;
    $total = 0;
    foreach ($plan['items'] as $item) {
        echo "{$item['name']} | {$item['note']}", PHP_EOL;
        $total += (int)($item['write'] !== null);
    }
    if ($total === 0 || $previewOnly) {
        echo "$total perubahan detail. Tidak ada perubahan disimpan.", PHP_EOL;
        return;
    }
    echo "$total perubahan detail. Ketik IMPOR untuk menyimpan, atau tekan Enter untuk batal: ";
    if (trim((string)fgets(STDIN)) !== 'IMPOR') {
        echo 'Dibatalkan. Tidak ada perubahan.', PHP_EOL;
        return;
    }
    start_transaction($db, true);
    try {
        query($db, 'LOCK TABLE public.tabel_kelas,public.refekstra_kurikuler IN SHARE MODE');
        query($db, 'LOCK TABLE public.tabel_kelas_ekskul IN SHARE ROW EXCLUSIVE MODE');
        $hooks = query($db, "SELECT 1 FROM pg_trigger WHERE NOT tgisinternal AND tgenabled <> 'D'
            AND tgrelid='public.tabel_kelas_ekskul'::regclass
            UNION ALL SELECT 1 FROM pg_rules WHERE schemaname='public' AND tablename='tabel_kelas_ekskul'");
        if ($hooks || school_detail_plan($db, $details, $semester, $school) !== $plan) {
            throw new RuntimeException('Data berubah atau tabel memiliki aturan tambahan. Jalankan pratinjau ulang.');
        }
        foreach ($plan['items'] as $rombel => $item) {
            if ($item['write']) {
                apply_detail($db, $rombel, $item['write']);
            }
        }
    } catch (Throwable $error) {
        @pg_query($db, 'ROLLBACK');
        throw $error;
    }
    try {
        query($db, 'COMMIT');
    } catch (Throwable) {
        throw new RuntimeException('Status komit belum pasti. Jalankan ulang pratinjau sebelum mencoba lagi.');
    }
    echo "$total detail ekskul tersimpan.", PHP_EOL;
}

function diagnose(\PgSql\Connection $db, string $semester): void
{
    echo 'Nama kelas ekskul (contoh: PASUS): ';
    $club = text_field(trim((string)fgets(STDIN)), 80, 'Nama ekskul');
    echo 'Nama rombel reguler (contoh: IX.8): ';
    $regular = text_field(trim((string)fgets(STDIN)), 30, 'Nama rombel reguler');
    if ($club === '' || $regular === '') {
        throw new RuntimeException('Nama ekskul dan rombel reguler harus diisi.');
    }
    $rows = query($db, 'SELECT k.nm_kelas,
        (SELECT count(*) FROM public.tabel_kelas_ekskul e WHERE e.rombongan_belajar_id=k.rombongan_belajar_id) AS details,
        (SELECT count(DISTINCT x.peserta_didik_id) FROM public.tabel_anggotakelas x
         WHERE x.rombongan_belajar_id=k.rombongan_belajar_id AND x.semester_id=k.semester_id) AS club_members,
        (SELECT count(*) FROM public.tabel_kelas r WHERE r.jenis_rombel=1 AND r.semester_id=k.semester_id
         AND r.sekolah_id=k.sekolah_id AND lower(btrim(r.nm_kelas))=lower($3)) AS regular_groups,
        (SELECT count(DISTINCT a.peserta_didik_id)
         FROM public.tabel_anggotakelas a JOIN public.tabel_kelas r USING (rombongan_belajar_id,semester_id)
         WHERE r.jenis_rombel=1 AND r.semester_id=k.semester_id AND r.sekolah_id=k.sekolah_id
            AND lower(btrim(r.nm_kelas))=lower($3)
            AND EXISTS (SELECT 1 FROM public.tabel_anggotakelas x
                JOIN public.tabel_siswa s USING(peserta_didik_id)
                WHERE x.rombongan_belajar_id=k.rombongan_belajar_id AND x.semester_id=k.semester_id
                    AND x.peserta_didik_id=a.peserta_didik_id)) AS matched
        FROM public.tabel_kelas k WHERE k.semester_id=$1 AND k.jenis_rombel=51
            AND (lower(btrim(k.nm_kelas))=lower($2) OR EXISTS (
               SELECT 1 FROM public.tabel_kelas_ekskul e WHERE e.rombongan_belajar_id=k.rombongan_belajar_id
                 AND lower(btrim(e.nm_ekskul))=lower($2)))
        ORDER BY k.nm_kelas, k.rombongan_belajar_id', [$semester, $club, $regular]);
    if (!$rows) {
        echo "Rombel ekskul $club belum ditemukan di semester $semester.", PHP_EOL;
    }
    foreach ($rows as $row) {
        echo "{$row['nm_kelas']} | Detail {$row['details']} | Anggota ekskul {$row['club_members']}",
            " | Rombel reguler $regular ditemukan: {$row['regular_groups']}",
            " | Anggota yang juga terdaftar di $regular: {$row['matched']}", PHP_EOL;
    }
}

function run(array $args): void
{
    $db = erapor($args[1] ?? 'C:\\newappraporsmp2025');
    $semesters = index_rows(query($db, 'SELECT DISTINCT semester_id,nama_semester
        FROM public.semester ORDER BY semester_id DESC'), 'semester_id');
    if (!$semesters) {
        throw new RuntimeException('Daftar semester belum tersedia di e-Rapor.');
    }
    echo 'Ambil Ekskul Dapodik', PHP_EOL;
    foreach ($semesters as $id => $entries) {
        echo "  $id  {$entries[0]['nama_semester']}", PHP_EOL;
    }
    $semester = isset($args[2]) && !str_starts_with($args[2], '--') ? $args[2] : '';
    if ($semester === '') {
        $latest = array_key_first($semesters);
        echo "Ketik kode semester [Enter = $latest]: ";
        $input = fgets(STDIN);
        if ($input === false) {
            return;
        }
        $semester = trim($input) ?: (string)$latest;
    }
    if (!preg_match('/^\d{5}$/D', $semester) || !isset($semesters[$semester])) {
        throw new RuntimeException('Kode semester tidak ditemukan di e-Rapor.');
    }
    if (in_array('--diagnosa', $args, true)) {
        diagnose($db, $semester);
        return;
    }
    $settings = query($db, 'SELECT DISTINCT k.alamat_ip,k.port,k."key",k.npsn,s.sekolah_id
        FROM tambah.koneksi k JOIN public.tabel_sekolah s ON btrim(s.npsn)=btrim(k.npsn)
        WHERE coalesce(btrim(k."key"), \'\') <> \'\'');
    if (count($settings) !== 1 || !preg_match('/^\d{8}$/D', trim($settings[0]['npsn']))) {
        throw new RuntimeException('Diperlukan satu konfigurasi Web Service Dapodik yang cocok dengan sekolah di e-Rapor.');
    }
    $config = $settings[0];
    $config['npsn'] = trim($config['npsn']);
    import_school_details($db, $config, $semester, in_array('--check', $args, true));
}
if (PHP_SAPI === 'cli' && realpath($_SERVER['SCRIPT_FILENAME'] ?? '') === __FILE__) {
    try {
        run($argv);
    } catch (RuntimeException $error) {
        fwrite(STDERR, $error->getMessage() . PHP_EOL);
        exit(1);
    } catch (Throwable) {
        fwrite(STDERR, 'Impor gagal. Periksa instalasi e-Rapor dan konfigurasi Web Service.' . PHP_EOL);
        exit(1);
    }
}
