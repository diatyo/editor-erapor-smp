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

function webservice(array $cfg, string $semester, string $operation): array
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
    if ($operation === 'getRombonganBelajar') {
        $params += ['jenis_rombel' => 51, 'limit' => 1000];
    }
    $params = http_build_query($params);
    $buffer = '';
    $curl = curl_init("$scheme://$host:$port/WebService/$operation?$params");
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
        throw new RuntimeException("Web Service $operation gagal (HTTP $status). Coba Tes Koneksi Dapodik di e-Rapor.");
    }
    try {
        $payload = json_decode($buffer, true, 80, JSON_THROW_ON_ERROR);
    } catch (JsonException) {
        throw new RuntimeException("Web Service $operation tidak memberi JSON yang valid.");
    }
    if (!is_array($payload)) {
        throw new RuntimeException("Bentuk respons $operation tidak dikenali.");
    }
    return $payload;
}

function rombel_rows(array $payload): array
{
    $rows = records($payload);
    if ($rows === null || (isset($payload['results']) && is_numeric($payload['results'])
        && (int)$payload['results'] > count($rows))) {
        throw new RuntimeException('Respons rombel tidak lengkap. Impor dihentikan.');
    }
    return $rows;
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

function source_groups(array $rows, string $semester, string $school, array $schoolDetails): array
{
    $groups = [];
    foreach ($rows as $row) {
        if (!is_array($row) || (string)($row['semester_id'] ?? '') !== $semester) {
            continue;
        }
        $kind = $row['jenis_rombel'] ?? $row['jenis_rombel_id'] ?? $row['jenis_rombel_str'] ?? '';
        if ((string)$kind !== '51' && !in_array(strtolower(trim((string)$kind)), ['ekstrakurikuler', 'ekskul'], true)) {
            continue;
        }
        $id = uuid($row['rombongan_belajar_id'] ?? null);
        if (!$id || isset($groups[$id]) || (isset($row['sekolah_id']) && uuid($row['sekolah_id']) !== $school)) {
            throw new RuntimeException('Dapodik mengembalikan ID rombel ekskul ganda, tidak valid, atau berbeda sekolah.');
        }
        $name = text_field($row['nama'] ?? $row['nama_rombel'] ?? '', 30, 'Nama rombel');
        if ($name === '') {
            throw new RuntimeException('Nama salah satu rombel ekskul kosong.');
        }
        $detail = $row['ekstrakurikuler'] ?? $row['ekskul'] ?? null;
        if (is_array($detail) && ($list = records($detail)) !== null) {
            if (count($list) > 1) {
                throw new RuntimeException("Rombel $name memiliki lebih dari satu detail kegiatan.");
            }
            $detail = $list[0] ?? null;
        }
        $detail = array_replace(is_array($detail) ? $detail : $row, $schoolDetails[$id] ?? []);
        $members = records($row['anggota_rombel'] ?? $detail['anggota_rombel'] ?? null);
        $groups[$id] = [
            'name' => $name, 'teacher' => uuid($row['ptk_id'] ?? $detail['ptk_id'] ?? null),
            'detail' => $detail, 'members' => $members,
            'from_school' => isset($schoolDetails[$id]),
        ];
    }
    if (!$groups) {
        throw new RuntimeException("Dapodik tidak mengembalikan rombel ekskul jenis 51 untuk semester $semester. Periksa semester aktif Dapodik.");
    }
    return $groups;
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

function detail_values(array $detail, string $name, ?array $old, array $refById, array $refByName): ?array
{
    $id = $detail['jenis_ekskul_id'] ?? $detail['id_jenis_ekskul'] ?? $detail['id_ekskul'] ?? $old['id_ekskul'] ?? null;
    $ref = $id !== null ? one($refById, (string)$id, 'referensi jenis ekskul') : null;
    if ($id === null) {
        $ref = one($refByName, mb_strtolower($name, 'UTF-8'), 'nama referensi ekskul');
    }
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

function plan(\PgSql\Connection $db, array $source, string $semester, string $school): array
{
    $ids = '{' . implode(',', array_keys($source)) . '}';
    $classes = index_rows(query($db, 'SELECT rombongan_belajar_id, sekolah_id, semester_id,
        jenis_rombel, nm_kelas, ptk_id, xmin::text AS version FROM public.tabel_kelas
        WHERE rombongan_belajar_id = ANY($1::uuid[])', [$ids]), 'rombongan_belajar_id');
    $details = index_rows(query($db, 'SELECT e.*, xmin::text AS version FROM public.tabel_kelas_ekskul e
        WHERE rombongan_belajar_id = ANY($1::uuid[])', [$ids]), 'rombongan_belajar_id');
    $members = query($db, "SELECT anggota_rombel_id, rombongan_belajar_id, peserta_didik_id,
        semester_id, rombongan_belajar_id::text || ':' || peserta_didik_id::text AS pair
        FROM public.tabel_anggotakelas");
    $byId = index_rows($members, 'anggota_rombel_id');
    $byPair = index_rows(array_filter($members, fn($row) => $row['semester_id'] === $semester), 'pair');
    $students = index_rows(query($db, 'SELECT peserta_didik_id FROM public.tabel_siswa'), 'peserta_didik_id');
    $teachers = index_rows(query($db, 'SELECT ptk_id FROM public.tabel_ptk WHERE soft_delete = 0'), 'ptk_id');
    $reference = query($db, 'SELECT id_ekskul, lower(btrim(nm_ekskul)) AS label
        FROM public.refekstra_kurikuler WHERE u_smp = 1');
    $refById = index_rows($reference, 'id_ekskul');
    $refByName = index_rows($reference, 'label');
    $result = [];
    $incomingMembers = [];

    foreach ($source as $id => $group) {
        $name = $group['name'];
        $current = one($classes, $id, "rombel $name");
        $oldDetail = one($details, $id, "detail ekskul $name");
        if ($current && ($current['semester_id'] !== $semester || $current['sekolah_id'] !== $school
            || $current['jenis_rombel'] !== '51')) {
            throw new RuntimeException("ID rombel $name sudah dipakai untuk jenis, semester, atau sekolah berbeda.");
        }
        if (!$current && $oldDetail) {
            throw new RuntimeException("Detail $name sudah ada tanpa rombel induk. Periksa data di e-Rapor.");
        }
        $entry = ['name' => $name, 'class' => null, 'detail' => null, 'members' => [],
            'skip' => [], 'existing_members' => 0, 'from_school' => $group['from_school']];
        $detail = detail_values($group['detail'], $name, $oldDetail, $refById, $refByName);
        if (!$detail) {
            $entry['skip'][] = 'Jenis kegiatan belum cocok. Periksa Sekolah > Data Rinci Sekolah > Ekstrakurikuler di Dapodik.';
            $result[$id] = $entry;
            continue;
        }
        if ($oldDetail && $oldDetail['id_ekskul'] !== $detail['id_ekskul']) {
            $entry['skip'][] = 'Kode kegiatan berbeda dari e-Rapor. Periksa pemetaan yang sudah digunakan.';
            $result[$id] = $entry;
            continue;
        }
        $teacher = $group['teacher'] ?? $current['ptk_id'] ?? null;
        if ($teacher !== null && !one($teachers, $teacher, "guru pembina $name")) {
            $entry['skip'][] = 'Guru pembina Dapodik belum terdaftar di e-Rapor.';
            $result[$id] = $entry;
            continue;
        }
        if (!$current || $current['nm_kelas'] !== $name || $current['ptk_id'] !== $teacher) {
            $entry['class'] = ['current' => $current, 'name' => $name, 'teacher' => $teacher];
        }
        $diff = !$oldDetail;
        foreach ($detail as $key => $value) {
            $diff = $diff || $oldDetail[$key] !== $value;
        }
        if ($diff) {
            $entry['detail'] = ['current' => $oldDetail, 'values' => $detail];
        }

        $unknown = 0;
        if ($group['members'] === null) {
            $entry['skip'][] = 'Web Service tidak menyertakan daftar anggota.';
        }
        $incomingPairs = [];
        foreach ($group['members'] ?? [] as $member) {
            $memberId = uuid($member['anggota_rombel_id'] ?? null);
            $student = uuid($member['peserta_didik_id'] ?? null);
            if (!$memberId || !$student || (isset($member['rombongan_belajar_id'])
                && uuid($member['rombongan_belajar_id']) !== $id)) {
                throw new RuntimeException("ID anggota pada rombel $name tidak valid.");
            }
            $pair = "$id:$student";
            if (isset($incomingMembers[$memberId]) || isset($incomingPairs[$pair])) {
                throw new RuntimeException("Dapodik mengembalikan anggota ganda untuk $name.");
            }
            $incomingMembers[$memberId] = true;
            $incomingPairs[$pair] = true;
            $oldMember = one($byId, $memberId, "ID anggota $name");
            if ($oldMember && ($oldMember['pair'] !== $pair || $oldMember['semester_id'] !== $semester)) {
                throw new RuntimeException("ID anggota $name sudah dipakai di rombel atau semester berbeda.");
            }
            if (one($byPair, $pair, "anggota $name")) {
                $entry['existing_members']++;
            } elseif (one($students, $student, "siswa $name")) {
                $entry['members'][$memberId] = $student;
            } else {
                $unknown++;
            }
        }
        if ($unknown > 0) {
            $entry['skip'][] = "$unknown anggota belum terdaftar sebagai siswa di e-Rapor.";
        }
        $result[$id] = $entry;
    }
    return $result;
}

function mutate(\PgSql\Connection $db, string $sql, array $args): void
{
    if (count(query($db, $sql . ' RETURNING 1', $args)) !== 1) {
        throw new RuntimeException('Jumlah baris yang berubah berbeda dari pratinjau.');
    }
}

function apply_plan(\PgSql\Connection $db, array $plan, string $semester, string $school): void
{
    foreach ($plan as $id => $item) {
        if ($change = $item['class']) {
            $args = [$id, $semester, $change['name'], $change['teacher'], $school];
            if ($change['current']) {
                mutate($db, 'UPDATE public.tabel_kelas SET nm_kelas=$3, ptk_id=$4
                    WHERE rombongan_belajar_id=$1 AND semester_id=$2 AND sekolah_id=$5 AND jenis_rombel=51', $args);
            } else {
                mutate($db, 'INSERT INTO public.tabel_kelas
                    (rombongan_belajar_id, semester_id, nm_kelas, ptk_id, sekolah_id, tingkat_pendidikan_id, jenis_rombel, kurikulum_id)
                    VALUES ($1,$2,$3,$4,$5,0,51,99)', $args);
            }
        }
        if ($change = $item['detail']) {
            $args = array_merge([$id], array_values($change['values']));
            if ($change['current']) {
                mutate($db, 'UPDATE public.tabel_kelas_ekskul SET id_ekskul=$2, nm_ekskul=$3, sk_ekskul=$4,
                    tgl_sk_ekskul=$5, jam_kegiatan_per_minggu=$6 WHERE rombongan_belajar_id=$1', $args);
            } else {
                mutate($db, 'INSERT INTO public.tabel_kelas_ekskul
                    (id_kelas_ekskul,rombongan_belajar_id,id_ekskul,nm_ekskul,sk_ekskul,tgl_sk_ekskul,jam_kegiatan_per_minggu)
                    VALUES (gen_random_uuid(),$1,$2,$3,$4,$5,$6)', $args);
            }
        }
        foreach ($item['members'] as $member => $student) {
            mutate($db, 'INSERT INTO public.tabel_anggotakelas
                (anggota_rombel_id,peserta_didik_id,rombongan_belajar_id,semester_id) VALUES ($1,$2,$3,$4)',
                [$member, $student, $id, $semester]);
        }
    }
}

function preview(array $plan): int
{
    $total = 0;
    foreach ($plan as $item) {
        $changes = (int)($item['class'] !== null) + (int)($item['detail'] !== null) + count($item['members']);
        $total += $changes;
        $class = !$item['class'] ? 'tetap' : ($item['class']['current'] ? 'perbarui' : 'tambah');
        echo "{$item['name']} | Rombel $class | Detail ", $item['detail'] ? 'simpan' : 'tetap',
            $item['from_school'] ? ' (Data Sekolah)' : '',
            ' | Anggota +', count($item['members']), " ({$item['existing_members']} sudah ada)", PHP_EOL;
        foreach ($item['skip'] as $note) {
            echo "  $note", PHP_EOL;
        }
    }
    return $total;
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
    echo 'Mengambil rombel dan Data Rinci Sekolah dari Web Service Dapodik...', PHP_EOL;
    $rows = rombel_rows(webservice($config, $semester, 'getRombonganBelajar'));
    $school = webservice($config, $semester, 'getSekolah');
    $details = school_details($school, $semester, $config['sekolah_id'], $config['npsn']);
    if (!$details) {
        echo 'Respons Data Sekolah tidak menyertakan detail ekskul ber-ID rombel. Alat akan memakai detail dari rombel atau padanan yang sudah ada.', PHP_EOL;
    }
    $source = source_groups($rows, $semester, $config['sekolah_id'], $details);
    start_transaction($db, false);
    $plan = plan($db, $source, $semester, $config['sekolah_id']);
    query($db, 'COMMIT');
    echo "Pratinjau semester {$semesters[$semester][0]['nama_semester']}", PHP_EOL;
    $total = preview($plan);
    if ($total === 0) {
        echo 'Tidak ada perubahan yang dapat disimpan.', PHP_EOL;
        return;
    }
    if (in_array('--check', $args, true)) {
        echo "Pratinjau selesai. $total perubahan belum disimpan.", PHP_EOL;
        return;
    }
    echo "$total perubahan. Ketik IMPOR untuk menyimpan, atau tekan Enter untuk batal: ";
    if (trim((string)fgets(STDIN)) !== 'IMPOR') {
        echo 'Dibatalkan. Tidak ada perubahan.', PHP_EOL;
        return;
    }

    start_transaction($db, true);
    try {
        query($db, 'LOCK TABLE public.tabel_siswa,public.tabel_ptk,public.refekstra_kurikuler
            IN SHARE MODE');
        query($db, 'LOCK TABLE public.tabel_kelas,public.tabel_kelas_ekskul,public.tabel_anggotakelas
            IN SHARE ROW EXCLUSIVE MODE');
        $hooks = query($db, "SELECT 1 FROM pg_trigger WHERE NOT tgisinternal AND tgenabled <> 'D'
            AND tgrelid IN ('public.tabel_kelas'::regclass,'public.tabel_kelas_ekskul'::regclass,'public.tabel_anggotakelas'::regclass)
            UNION ALL SELECT 1 FROM pg_rules WHERE schemaname='public'
            AND tablename IN ('tabel_kelas','tabel_kelas_ekskul','tabel_anggotakelas')");
        if ($hooks || plan($db, $source, $semester, $config['sekolah_id']) !== $plan) {
            throw new RuntimeException('Database berubah atau memiliki aturan tambahan. Impor dihentikan. Jalankan pratinjau ulang.');
        }
        apply_plan($db, $plan, $semester, $config['sekolah_id']);
    } catch (Throwable $error) {
        @pg_query($db, 'ROLLBACK');
        throw $error;
    }
    try {
        query($db, 'COMMIT');
    } catch (Throwable) {
        throw new RuntimeException('Status komit belum pasti. Jalankan ulang pratinjau sebelum mencoba lagi.');
    }
    echo "Tersimpan. $total perubahan pada rombel, detail, atau anggota ekskul.", PHP_EOL;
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
