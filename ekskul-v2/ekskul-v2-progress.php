<?php
namespace EraporEkskulV2;

function activityProgress($db, string $teacher, string $school, string $semester, array $hidden): array
{
    // Match the grade form: one enrolment per student and extracurricular group.
    $result = $db->query(<<<'SQL'
        WITH target AS (
            SELECT DISTINCT activity.rombongan_belajar_id, activity.semester_id
            FROM public.tabel_kelas activity
            WHERE activity.ptk_id = CAST(:teacher: AS uuid)
              AND activity.sekolah_id = CAST(:school: AS uuid)
              AND activity.semester_id = :semester:
              AND activity.jenis_rombel = 51
              AND NOT EXISTS (
                  SELECT 1 FROM jsonb_array_elements_text(CAST(:hidden: AS jsonb)) hidden(id)
                  WHERE activity.rombongan_belajar_id = CAST(hidden.id AS uuid)
              )
        ), participants AS (
            SELECT target.rombongan_belajar_id, member.peserta_didik_id,
                bool_or(grade.nilai_ekstra IN ('1', '2', '3', '4')) AS graded
            FROM target
            JOIN public.tabel_anggotakelas member USING (rombongan_belajar_id, semester_id)
            JOIN public.tabel_kelas_ekskul detail USING (rombongan_belajar_id)
            JOIN public.tabel_siswa student ON student.peserta_didik_id = member.peserta_didik_id
            JOIN public.tabel_anggotakelas regular_member ON regular_member.peserta_didik_id = member.peserta_didik_id
                AND regular_member.semester_id = member.semester_id
            JOIN public.tabel_kelas regular ON regular.rombongan_belajar_id = regular_member.rombongan_belajar_id
                AND regular.semester_id = regular_member.semester_id
                AND regular.sekolah_id = CAST(:school: AS uuid) AND regular.jenis_rombel = 1
            LEFT JOIN public.tabel_nilai_ekstra grade ON grade.anggota_rombel_id = regular_member.anggota_rombel_id
                AND grade.peserta_didik_id = member.peserta_didik_id AND grade.semester_id = member.semester_id
                AND grade.ekskul_rombel_id = target.rombongan_belajar_id AND grade.id_kelas_ekskul = detail.id_kelas_ekskul
                AND grade.id_ekskul_baru = detail.id_ekskul AND grade.semester = CAST(:period: AS smallint)
            GROUP BY target.rombongan_belajar_id, member.peserta_didik_id
        )
        SELECT count(*) AS total, count(*) FILTER (WHERE graded) AS graded FROM participants
        SQL, [
        'teacher' => $teacher,
        'school' => $school,
        'semester' => $semester,
        'period' => substr($semester, -1),
        'hidden' => json_encode($hidden, JSON_THROW_ON_ERROR),
    ]);
    if ($result === false || !($counts = $result->getRowArray())) {
        throw new \RuntimeException('Hasil penghitungan ekskul tidak tersedia.');
    }
    return ['total' => (int) $counts['total'], 'graded' => (int) $counts['graded']];
}

function renderProgress(string $html, int $graded, int $total): string
{
    $value = number_format($total > 0 ? $graded * 100 / $total : 0, 2, '.', '');
    $color = $total > 0 && $graded === $total ? 'success' : 'warning';
    $message = $total === 0 ? 'Tidak ada peserta ekskul aktif' : ($graded > 0 ? 'Sudah dikerjakan' : 'Belum dikerjakan');
    $info = "$graded dari $total peserta ekskul aktif sudah dinilai";
    return preg_replace_callback('~<tr\b[^>]*>(?:(?!</?tr\b).)*</tr>~is', static function (array $match) use ($value, $color, $message, $info, $graded): string {
        $row = $match[0];
        if (!preg_match('~<td\b[^>]*>\s*Input Nilai Ekstrakurikuler \(Pembina\)\s*</td>~i', $row)
            || !str_contains($row, 'role="progressbar"')) {
            return $row;
        }
        $status = $graded > 0 ? 'success' : 'secondary';
        $index = 0;
        return preg_replace_callback('~(<td\b[^>]*>).*?(</td>)~is', static function (array $cell) use (&$index, $value, $color, $message, $info, $status): string {
            $index++;
            if ($index === 3) {
                return $cell[1] . '<span class="badge bg-' . $status . ' font-13 fw-normal">' . $message . '</span>' . $cell[2];
            }
            if ($index === 4) {
                return $cell[1] . '<div class="progress-bar progress-bar-striped bg-' . $color . '" role="progressbar"'
                    . ' style="width: ' . $value . '%;" aria-valuenow="' . $value . '" aria-valuemin="0" aria-valuemax="100">'
                    . $value . '%</div><small class="d-block mt-1">' . $info . '</small>' . $cell[2];
            }
            return $cell[0];
        }, $row) ?? $row;
    }, $html) ?? $html;
}

function updateDashboardProgress(string $html): string
{
    if (!str_contains($html, 'Input Nilai Ekstrakurikuler (Pembina)') || !($profile = activityProfile())) {
        return $html;
    }
    $session = session();
    if (!$session->get('isLoggedIn') || $session->get('sesrsmp26_level') !== 'Guru'
        || $session->get('sesrsmp26_nama_semester') !== $profile['semester']) {
        return $html;
    }
    $teacher = $session->get('sesrsmp26_akses_id');
    $school = $session->get('sesrsmp26_idsekolah');
    $semester = $session->get('sesrsmp26_semester_id');
    $uuid = '/^[a-f0-9]{8}(?:-[a-f0-9]{4}){3}-[a-f0-9]{12}$/iD';
    if (!is_string($teacher) || !preg_match($uuid, $teacher) || !is_string($school) || !preg_match($uuid, $school)
        || !is_string($semester) || !preg_match('/^20\d{2}[12]$/D', $semester)) {
        return $html;
    }
    try {
        $counts = activityProgress(\Config\Database::connect(), $teacher, $school, $semester, $profile['nonaktif']);
        return renderProgress($html, $counts['graded'], $counts['total']);
    } catch (\Throwable) {
        log_message('error', 'Ekskul V2: progres ekskul aktif tidak bisa dihitung.');
        return $html;
    }
}
