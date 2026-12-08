<?php
declare(strict_types=1);

namespace EraporEkskulV2\Admin;

use Config\Database;
use Config\Services;
use PgSql\Connection;
use RuntimeException;

final class Rejected extends RuntimeException {}

function registerRoutes(): void
{
    $routes = service('routes');
    $routes->get('input_nilai_ekskul_admin', static fn () => handle(false));
    $routes->post('input_nilai_ekskul_admin', static fn () => handle(true));
}

function uuid(mixed $value): bool
{
    return is_string($value) && preg_match('/^[a-f0-9]{8}(?:-[a-f0-9]{4}){3}-[a-f0-9]{12}$/iD', $value) === 1;
}

function query(Connection $db, string $sql, array $args = []): array
{
    $result = @pg_query_params($db, $sql, $args);
    if ($result === false) {
        throw new RuntimeException('Kueri ekskul gagal.');
    }
    return pg_fetch_all($result);
}

function activities(Connection $db, array $scope): array
{
    [$school, $semester] = $scope;
    $rows = query($db, <<<'SQL'
        SELECT DISTINCT rombongan_belajar_id AS id, coalesce(nullif(nm_kelas,''),'Ekskul tanpa nama') AS name
        FROM public.tabel_kelas
        WHERE sekolah_id=$1::uuid AND semester_id=$2 AND jenis_rombel=51
        ORDER BY name, id
        SQL, [$school, $semester]);
    foreach ($rows as &$row) {
        $row['inactive'] = in_array($row['id'], $scope[2], true);
    }
    return $rows;
}

function roster(Connection $db, array $scope, string $activity, bool $inspect = false): array
{
    [$school, $semester, $hidden] = $scope;
    $inactive = in_array($activity, $hidden, true);
    if ($inactive && !$inspect) {
        throw new Rejected('Ekskul ini dinonaktifkan untuk semester tersebut.', 404);
    }
    $details = query($db, <<<'SQL'
        SELECT d.id_kelas_ekskul AS id,d.id_ekskul AS category
        FROM public.tabel_kelas k LEFT JOIN public.tabel_kelas_ekskul d USING (rombongan_belajar_id)
        WHERE k.rombongan_belajar_id=$1::uuid AND k.sekolah_id=$2::uuid
          AND k.semester_id=$3 AND k.jenis_rombel=51
        SQL, [$activity, $school, $semester]);
    if (!$details) {
        throw new Rejected('Rombel ekskul tidak ditemukan di sekolah dan semester ini.', 404);
    }
    $issue = count($details) > 1 ? 'Detail rombel ekskul ganda.' : '';
    if (!$issue && (!uuid($details[0]['id']) || $details[0]['category'] === null)) {
        $issue = 'Detail rombel ekskul belum lengkap.';
    }
    if ($issue && !$inspect) {
        throw new Rejected($issue, 409);
    }
    $detail = $issue ? ['id' => null, 'category' => null] : $details[0];
    $members = query($db, <<<'SQL'
        SELECT DISTINCT a.anggota_rombel_id AS member,a.peserta_didik_id AS person,
            r.rombongan_belajar_id AS regular,r.nm_kelas AS class,s.nm_siswa AS name,
            s.nis,s.nisn,n.nilai_ekstra AS grade,n.deskripsi AS description,
            n.kd_nilai_ekstra AS score,n.kd_nilai_ekstra::text || ':' || n.xmin::text AS stamp
        FROM public.tabel_anggotakelas b
        JOIN public.tabel_anggotakelas a ON a.peserta_didik_id=b.peserta_didik_id AND a.semester_id=b.semester_id
        JOIN public.tabel_kelas r ON r.rombongan_belajar_id=a.rombongan_belajar_id
            AND r.semester_id=a.semester_id AND r.jenis_rombel=1 AND r.sekolah_id=$4::uuid
        JOIN public.tabel_siswa s ON s.peserta_didik_id=a.peserta_didik_id
        LEFT JOIN public.tabel_nilai_ekstra n ON n.anggota_rombel_id=a.anggota_rombel_id
            AND n.semester_id=a.semester_id AND n.peserta_didik_id=a.peserta_didik_id
            AND n.id_kelas_ekskul=$3::uuid AND n.ekskul_rombel_id=b.rombongan_belajar_id
            AND n.id_ekskul_baru=$5::int AND n.semester=$6::numeric
        WHERE b.rombongan_belajar_id=$1::uuid AND b.semester_id=$2
        ORDER BY class,name,member
        SQL, [$activity, $semester, $detail['id'], $school, $detail['category'], substr($semester, -1)]);
    $indexed = [];
    $people = [];
    foreach ($members as $member) {
        if (isset($indexed[$member['member']]) || isset($people[$member['person']])) {
            throw new Rejected('Ada keanggotaan atau nilai ganda pada rombel ekskul ini. Periksa datanya terlebih dahulu.', 409);
        }
        $indexed[$member['member']] = $member;
        $people[$member['person']] = true;
    }
    return [$detail, $indexed, !$inactive && !$issue, $issue ?: ($inactive ? 'Rombel nonaktif. Nilai hanya dapat dilihat.' : '')];
}

function save(Connection $db, array $scope, string $activity, array $input): array
{
    if (!uuid($input['detail'] ?? null) || !is_array($edits = $input['changes'] ?? null)
        || !array_is_list($edits) || count($edits) < 1 || count($edits) > 1000) {
        throw new Rejected('Pilih 1 sampai 1.000 nilai dengan detail ekskul yang valid.', 400);
    }
    $seen = [];
    foreach ($edits as $edit) {
        if (!is_array($edit) || !uuid($edit['member'] ?? null) || isset($seen[$edit['member']])
            || !uuid($edit['person'] ?? null) || !uuid($edit['regular'] ?? null)
            || !array_key_exists('stamp', $edit) || ($edit['stamp'] !== null && (!is_string($edit['stamp']) || strlen($edit['stamp']) > 60))
            || !in_array($edit['grade'] ?? null, ['1', '2', '3', '4'], true)
            || !is_string($edit['description'] ?? null) || strlen($edit['description']) > 131068 || str_contains($edit['description'], "\0")) {
            throw new Rejected('Predikat, deskripsi, atau identitas salah satu baris tidak valid.', 400);
        }
        $seen[$edit['member']] = true;
    }

    query($db, 'BEGIN');
    try {
        query($db, "SET LOCAL lock_timeout = '5s'");
        query($db, "SET LOCAL statement_timeout = '30s'");
        query($db, 'LOCK TABLE public.tabel_kelas, public.tabel_kelas_ekskul, public.tabel_anggotakelas, public.tabel_siswa IN SHARE MODE');
        query($db, 'LOCK TABLE public.tabel_nilai_ekstra IN SHARE ROW EXCLUSIVE MODE');
        $hooks = query($db, <<<'SQL'
            SELECT EXISTS (SELECT 1 FROM pg_trigger WHERE tgrelid='public.tabel_nilai_ekstra'::regclass
                AND NOT tgisinternal AND tgenabled<>'D') OR EXISTS (SELECT 1 FROM pg_rules
                WHERE schemaname='public' AND tablename='tabel_nilai_ekstra') AS present
            SQL);
        if ($hooks[0]['present'] !== 'f') {
            throw new Rejected('Tabel nilai memiliki aturan tambahan. Penyimpanan dihentikan.', 409);
        }
        [$detail, $members] = roster($db, $scope, $activity);
        $conflict = 'Keanggotaan atau nilai sudah berubah. Muat ulang daftar sebelum menyimpan.';
        if ($detail['id'] !== $input['detail']) {
            throw new Rejected($conflict, 409);
        }
        $semester = $scope[1];
        $stamps = [];
        foreach ($edits as $edit) {
            $row = $members[$edit['member']] ?? null;
            if (!$row || $row['stamp'] !== $edit['stamp'] || $row['person'] !== $edit['person'] || $row['regular'] !== $edit['regular']) {
                throw new Rejected($conflict, 409);
            }
            $grade = $edit['grade'];
            $description = $edit['description'] === '' ? null : $edit['description'];
            if ($row['score'] !== null) {
                $result = query($db, <<<'SQL'
                    UPDATE public.tabel_nilai_ekstra SET nilai_ekstra=$2,deskripsi=$3
                    WHERE kd_nilai_ekstra=$1::uuid AND xmin::text=$4
                    RETURNING kd_nilai_ekstra::text || ':' || xmin::text AS stamp
                    SQL, [$row['score'], $grade, $description, explode(':', $row['stamp'], 2)[1]]);
            } else {
                $result = query($db, <<<'SQL'
                    INSERT INTO public.tabel_nilai_ekstra
                        (kd_nilai_ekstra,semester_id,anggota_rombel_id,id_ekstra,nilai_ekstra,deskripsi,
                         peserta_didik_id,id_kelas_ekskul,ekskul_rombel_id,id_ekskul_baru,semester)
                    VALUES (gen_random_uuid(),$1,$2::uuid,$3::uuid,$4,$5,$6::uuid,$7::uuid,$8::uuid,$9::int,$10::numeric)
                    RETURNING kd_nilai_ekstra::text || ':' || xmin::text AS stamp
                    SQL, [$semester, $row['member'], $row['regular'], $grade, $description, $row['person'],
                          $detail['id'], $activity, $detail['category'], substr($semester, -1)]);
            }
            if (count($result) !== 1) {
                throw new Rejected($conflict, 409);
            }
            $stamps[$row['member']] = $result[0]['stamp'];
        }
        query($db, 'COMMIT');
        return $stamps;
    } catch (\Throwable $error) {
        @pg_query($db, 'ROLLBACK');
        throw $error;
    }
}

function handle(bool $write)
{
    $response = Services::response()->setHeader('Cache-Control', 'private, no-store')
        ->setHeader('X-Content-Type-Options', 'nosniff')->setHeader('X-Frame-Options', 'DENY');
    $session = session();
    $school = $session->get('sesrsmp26_idsekolah');
    $semester = $session->get('sesrsmp26_semester_id');
    $semesterName = $session->get('sesrsmp26_nama_semester');
    $account = $session->get('sesrsmp26_id');
    if (!$session->get('isLoggedIn') || $session->get('sesrsmp26_level') !== 'Admin'
        || !uuid($account) || !uuid($school) || !is_string($semester) || !preg_match('/^20\d{2}[12]$/D', $semester)
        || !is_string($semesterName)) {
        return $response->setStatusCode(403)->setJSON(['message' => 'Halaman ini memerlukan akun admin e-Rapor yang aktif.']);
    }
    $context = [$account, $school, $semester];
    $token = $session->get('ekskul_v2_admin_token');
    $request = Services::request();
    if ($write && (!is_array($token) || ($token['context'] ?? null) !== $context || !is_string($token['value'] ?? null)
        || !hash_equals($token['value'], $request->getHeaderLine('X-Ekskul-CSRF')))) {
        return $response->setStatusCode(403)->setJSON(['message' => 'Sesi admin berubah. Muat ulang halaman.']);
    }
    try {
        $db = Database::connect();
        $db->initialize();
        $profile = \EraporEkskulV2\activityProfile();
        $scope = [$school, $semester, ($profile['semester'] ?? null) === $semesterName ? $profile['nonaktif'] : []];
        if (!$write) {
            if (!is_array($token) || ($token['context'] ?? null) !== $context || !is_string($token['value'] ?? null)) {
                $token = ['context' => $context, 'value' => bin2hex(random_bytes(32))];
                $session->set('ekskul_v2_admin_token', $token);
            }
            return $response->setContentType('text/html')->setBody(page(activities($db->connID, $scope), $semesterName, $semester, $token['value']));
        }
        $body = $request->getBody();
        if (!preg_match('~^application/json(?:\s*;|$)~i', $request->getHeaderLine('Content-Type'))
            || !is_string($body) || strlen($body) > 2 * 1024 * 1024) {
            throw new Rejected('Kirim perubahan sebagai JSON dengan ukuran paling banyak 2 MB.', 400);
        }
        $input = json_decode($body, true);
        if (!is_array($input) || !uuid($input['activity'] ?? null) || !in_array($input['action'] ?? null, ['roster', 'save'], true)) {
            throw new Rejected('Permintaan ekskul tidak valid.', 400);
        }
        $activity = strtolower($input['activity']);
        if ($input['action'] === 'save') {
            return $response->setJSON(['stamps' => save($db->connID, $scope, $activity, $input)]);
        }
        [$detail, $members, $editable, $notice] = roster($db->connID, $scope, $activity, true);
        foreach ($members as &$member) {
            unset($member['score']);
        }
        unset($member);
        return $response->setJSON(['detail' => $detail['id'], 'members' => array_values($members),
            'editable' => $editable, 'notice' => $notice]);
    } catch (Rejected $error) {
        return $response->setStatusCode($error->getCode())->setJSON(['message' => $error->getMessage()]);
    } catch (\Throwable) {
        log_message('error', 'Ekskul V2 admin: operasi database atau halaman gagal.');
        return $response->setStatusCode(500)->setJSON(['message' => 'Operasi ekskul gagal. Muat ulang dan cek nilai sebelum mencoba lagi.']);
    }
}

function page(array $activities, string $semesterName, string $semester, string $token): string
{
    helper('url');
    $escape = static fn (string $value): string => htmlspecialchars($value, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');
    $options = ['active' => '', 'inactive' => ''];
    $names = array_count_values(array_column($activities, 'name'));
    foreach ($activities as $activity) {
        $name = $activity['name'] ?: 'Ekskul tanpa nama';
        if (($names[$activity['name']] ?? 0) > 1) {
            $name .= ' · ID ' . substr($activity['id'], -8);
        }
        $options[$activity['inactive'] ? 'inactive' : 'active'] .= '<option value="' . $escape($activity['id']) . '">' . $escape($name) . '</option>';
    }
    $choices = '<option value="">Pilih ekskul</option>' . $options['active'];
    if ($options['inactive'] !== '') {
        $choices .= '<optgroup label="Rombel nonaktif · hanya lihat">' . $options['inactive'] . '</optgroup>';
    }
    $css = $escape(base_url('assets/css/bootstrap.min.css'));
    $dashboard = $escape(site_url('dashboard'));
    $term = $escape($semesterName);
    $period = substr($semester, -1);
    $scripts = '';
    foreach (['exceljs-ekskul-v2.min.js', 'ekskul-v2-excel.js', 'ekskul-v2.js'] as $asset) {
        $scripts .= '<script defer src="' . $escape(base_url('assets/' . $asset . '?v=4')) . '"></script>';
    }
    return <<<HTML
        <!doctype html><html lang="id"><head><meta charset="utf-8">
        <meta name="viewport" content="width=device-width,initial-scale=1">
        <title>Input Nilai Ekskul · Admin e-Rapor</title><link rel="stylesheet" href="$css"></head>
        <body class="bg-light"><main class="container-fluid px-3 px-lg-4 py-4">
        <a href="$dashboard" class="btn btn-outline-secondary mb-3">Dashboard e-Rapor</a>
        <h1 class="h4">Input Nilai Ekskul · Admin</h1><p class="text-muted">$term</p>
        <div class="card card-body mb-3"><label for="kls_ekskul" class="form-label">Ekstrakurikuler</label>
        <select id="kls_ekskul" class="form-select">$choices</select></div>
        <input id="semesterke" type="hidden" value="$period">
        <div id="table-data" class="card card-body" data-admin-token="$token"></div>
        </main>$scripts</body></html>
        HTML;
}
