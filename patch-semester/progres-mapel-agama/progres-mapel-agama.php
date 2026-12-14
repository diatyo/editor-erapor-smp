<?php
declare(strict_types=1);

namespace EraporProgresMapel;

use Config\Database;
use Config\Services;

const TITLE = 'Input Nilai Mata Pelajaran';
const TABLE = '~<table\b[^>]*\bid=["\']tbl_data["\'][^>]*>.*?</table>~is';
const BAR = '(<div\b(?=[^>]*\brole=["\']progressbar["\'])[^>]*>)\s*(\d+(?:\.\d+)?)%\s*(</div>)';

function readProgress($db, string $teacher, string $school, string $semester): ?array
{
    // Include the older Dapodik IDs used by pre-existing semester data.
    $result = $db->query(<<<'SQL'
        WITH agama (mapel_ids, label) AS (
            VALUES
                (ARRAY[100011000,100011070], ARRAY['islam']),
                (ARRAY[100012000,100012050], ARRAY['kristen','protestan','kristenprotestan','kristenprotestant']),
                (ARRAY[100013000,100013010], ARRAY['katolik','katholik','kristenkatolik','kristenkatholik']),
                (ARRAY[100014000,100014140], ARRAY['budha','buddha','budhis','buddhis']),
                (ARRAY[100015000,100015010], ARRAY['hindu']),
                (ARRAY[100016000,100016010], ARRAY['konghucu','khonghucu','konghuchu','khonghuchu']),
                (ARRAY[109011000,109011010], ARRAY['kepercayaan','penghayatkepercayaan','kepercayaankpdtuhanyme',
                    'kepercayaankepadatuhanyme','kepercayaanterhadaptuhanyangmahaesa','kepercayaanterhadaptuhanyme'])
        ), penugasan AS (
            SELECT DISTINCT p.semester_id, p.rombongan_belajar_id,
                coalesce(g.mata_pelajaran_id,p.mata_pelajaran_id) AS mapel_id,
                coalesce(asal.label,gabungan.label) AS peserta_agama
            FROM public.tabel_pembelajaran p
            JOIN public.tabel_ptk_terdaftar t ON t.ptk_terdaftar_id=p.ptk_terdaftar_id
            JOIN public.tabel_kelas k USING (rombongan_belajar_id,semester_id)
            LEFT JOIN tambah.mapel_gabung g ON g.mata_pelajaran_id_asal=p.mata_pelajaran_id
                AND g.tingkat_pendidikan_id=k.tingkat_pendidikan_id
            LEFT JOIN agama asal ON p.mata_pelajaran_id=ANY(asal.mapel_ids)
            LEFT JOIN agama gabungan ON g.mata_pelajaran_id=ANY(gabungan.mapel_ids)
            WHERE t.ptk_id=CAST(:teacher: AS uuid) AND t.soft_delete=0
                AND k.sekolah_id=CAST(:school: AS uuid) AND p.semester_id=:semester:
                AND k.jenis_rombel IN (1,16)
                AND EXISTS (SELECT 1 FROM public.tabel_mapel m WHERE m.mata_pelajaran_id=p.mata_pelajaran_id)
        ), scope AS (
            SELECT EXISTS (SELECT 1 FROM penugasan WHERE peserta_agama IS NOT NULL) AS punya_mapel_agama
        ), peserta AS (
            SELECT p.rombongan_belajar_id, p.mapel_id, a.peserta_didik_id,
                bool_or(EXISTS (
                    SELECT 1 FROM public.tabel_nilaiakhir n
                    WHERE n.semester_id=a.semester_id AND n.semester=CAST(:period: AS smallint)
                        AND n.anggota_rombel_id=a.anggota_rombel_id AND n.peserta_didik_id=a.peserta_didik_id
                        AND n.mata_pelajaran_id=p.mapel_id AND n.nilai_peng IS NOT NULL
                )) AS terisi
            FROM penugasan p
            JOIN public.tabel_anggotakelas a USING (rombongan_belajar_id,semester_id)
            JOIN public.tabel_siswa s USING (peserta_didik_id)
            CROSS JOIN scope
            WHERE scope.punya_mapel_agama AND (p.peserta_agama IS NULL
                OR lower(regexp_replace(coalesce(s.agama,''),'[^[:alpha:]]','','g'))=ANY(p.peserta_agama))
            GROUP BY p.rombongan_belajar_id, p.mapel_id, a.peserta_didik_id
        )
        SELECT scope.punya_mapel_agama::int AS berlaku,
            (SELECT count(*) FROM peserta) AS total,
            (SELECT count(*) FROM peserta WHERE terisi) AS terisi
        FROM scope
        SQL, ['teacher' => $teacher, 'school' => $school, 'semester' => $semester, 'period' => substr($semester, -1)]);
    if ($result === false || ! ($counts = $result->getRowArray())) {
        throw new \RuntimeException('Hitungan progres nilai tidak tersedia.');
    }
    return (int) $counts['berlaku'] === 1 ? ['total' => (int) $counts['total'], 'graded' => (int) $counts['terisi']] : null;
}

function replaceOverall(string $html, string $table, float $original, int $graded, int $total): string
{
    preg_match_all('~<tr\b[^>]*>(?:(?!</?tr\b).)*</tr>~is', $table, $rows);
    $values = [];
    $index = null;
    foreach ($rows[0] as $row) {
        if (str_contains($row, 'Tidak ada peserta ekskul aktif') || ! preg_match('~' . BAR . '~i', $row, $bar)
            || ! preg_match('~\baria-valuenow=["\'](\d+(?:\.\d+)?)["\']~i', $bar[1], $num)) {
            continue;
        }
        if (str_contains($row, TITLE)) {
            $index = count($values);
        }
        $values[] = (float) $num[1];
    }
    if ($index === null || abs($values[$index] - $original) >= .01) {
        return $html;
    }
    $oldMean = array_sum($values) / count($values);
    if ($total > 0) {
        $values[$index] = 100 * $graded / $total;
    } else {
        unset($values[$index]);
    }
    $mean = $values === [] ? 0.0 : array_sum($values) / count($values);
    return preg_replace_callback('~(<div\b[^>]*\bid=["\']progres["\'][^>]*>\s*)' . BAR . '~is',
        static function (array $match) use ($mean, $oldMean): string {
            if (abs((float) $match[3] - $oldMean) > .51) {
                return $match[0];
            }
            $value = rtrim(rtrim(number_format($mean, 2, '.', ''), '0'), '.');
            $tag = preg_replace('~\bwidth\s*:\s*\d+(?:\.\d+)?%~i', 'width: ' . $value . '%', $match[2], 1, $width);
            $tag = preg_replace('~\baria-valuenow=["\']\d+(?:\.\d+)?["\']~i', 'aria-valuenow="' . $value . '"', $tag ?? '', 1, $aria);
            return $width === 1 && $aria === 1 ? $match[1] . $tag . $value . '%' . $match[4] : $match[0];
        }, $html, 1) ?? $html;
}

function renderProgress(string $html, int $graded, int $total): string
{
    if (! preg_match(TABLE, $html, $source, PREG_OFFSET_CAPTURE)) {
        return $html;
    }
    [$table, $offset] = $source[0];
    $previous = null;
    $updated = preg_replace_callback('~<tr\b[^>]*>(?:(?!</?tr\b).)*</tr>~is',
        static function (array $match) use ($graded, $total, &$previous): string {
            $row = $match[0];
            if (! preg_match_all('~(<td\b[^>]*>)(.*?)(</td>)~is', $row, $cells, PREG_SET_ORDER | PREG_OFFSET_CAPTURE)
                || count($cells) !== 4 || trim(strip_tags($cells[1][2][0])) !== TITLE
                || ! preg_match('~' . BAR . '~i', $cells[3][2][0], $bar)
                || ! preg_match('~\baria-valuenow=["\'](\d+(?:\.\d+)?)["\']~i', $bar[1], $num)) {
                return $row;
            }
            $previous = (float) $num[1];
            $value = number_format($total > 0 ? 100 * $graded / $total : 0, 2, '.', '');
            $color = $total > 0 && $graded === $total ? 'success' : 'warning';
            $status = $total === 0 ? 'Tidak ada peserta mapel pada penugasan ini'
                : ($graded > 0 ? 'Sudah dikerjakan' : 'Belum dikerjakan');
            $info = "$graded dari $total penilaian siswa terisi";
            $progress = '<div class="progress-bar progress-bar-striped bg-' . $color . '" role="progressbar"'
                . ' style="width: ' . $value . '%;" aria-valuenow="' . $value . '" aria-valuemin="0" aria-valuemax="100">'
                . $value . '%</div><small class="d-block mt-1">' . $info . '</small>';
            $badge = '<span class="badge bg-' . ($graded > 0 ? 'success' : 'secondary') . '">' . $status . '</span>';
            $row = substr_replace($row, $progress, $cells[3][2][1], strlen($cells[3][2][0]));
            return substr_replace($row, $badge, $cells[2][2][1], strlen($cells[2][2][0]));
        }, $table) ?? $table;
    if ($previous === null) {
        return $html;
    }
    $html = substr_replace($html, $updated, $offset, strlen($table));
    return replaceOverall($html, $table, $previous, $graded, $total);
}

function enhanceDashboard(): void
{
    $request = Services::request();
    if (! $request instanceof \CodeIgniter\HTTP\IncomingRequest || strtoupper($request->getMethod()) !== 'GET'
        || ! in_array(trim($request->getUri()->getRoutePath(), '/'), ['dashboard', 'dashboard/guru'], true)) {
        return;
    }
    $response = Services::response();
    $body = $response->getBody();
    if ($response->getStatusCode() !== 200 || ! is_string($body) || ! str_contains($body, TITLE)) {
        return;
    }
    $session = session();
    $teacher = $session->get('sesrsmp26_akses_id');
    $school = $session->get('sesrsmp26_idsekolah');
    $semester = $session->get('sesrsmp26_semester_id');
    $uuid = '/\A[a-f0-9]{8}(?:-[a-f0-9]{4}){3}-[a-f0-9]{12}\z/i';
    if (! $session->get('isLoggedIn') || $session->get('sesrsmp26_level') !== 'Guru'
        || ! is_string($teacher) || ! preg_match($uuid, $teacher) || ! is_string($school) || ! preg_match($uuid, $school)
        || ! is_string($semester) || ! preg_match('/\A20\d{2}[12]\z/', $semester)) {
        return;
    }
    try {
        $counts = readProgress(Database::connect(), $teacher, $school, $semester);
        if ($counts === null) {
            return;
        }
        $updated = renderProgress($body, $counts['graded'], $counts['total']);
        if ($updated !== $body) {
            $response->removeHeader('Content-Length');
            $response->setBody($updated);
        }
    } catch (\Throwable) {
        log_message('error', 'Progres mapel agama tidak dapat dihitung.');
    }
}
