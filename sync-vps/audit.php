<?php
declare(strict_types=1);

require_once __DIR__ . '/koneksi-erapor.php';

function auditRapor(string $install, string $semester, string $npsn): array
{
    $db = connect_erapor($install);
    query($db, 'BEGIN ISOLATION LEVEL REPEATABLE READ READ ONLY');
    try {
    query($db, "SET LOCAL statement_timeout='18s'");
    query($db, "SET LOCAL lock_timeout='3s'");
    $arg = [$semester];
    $info = query($db, 'SELECT nama_semester FROM public.semester WHERE semester_id=$1',$arg)[0] ?? null;
    $schools = query($db, 'SELECT sekolah_id,btrim(npsn) AS npsn FROM public.tabel_sekolah');
    if (!$info || count($schools)!==1 || $schools[0]['npsn']!==$npsn) {
        throw new RuntimeException('Semester atau NPSN database ini berbeda dari config.json.');
    }

    $base=<<<'SQL'
        WITH roster AS (
            SELECT a.anggota_rombel_id, a.peserta_didik_id AS siswa_id, a.rombongan_belajar_id AS kelas_id,
                   c.nm_kelas AS kelas, c.tingkat_pendidikan_id AS tingkat, a.semester_id,
                   s.nm_siswa AS siswa, s.nis,
                   lower(regexp_replace(coalesce(s.agama,''),'[^[:alpha:]]','','g')) AS agama
            FROM public.tabel_anggotakelas a
            JOIN public.tabel_kelas c USING (rombongan_belajar_id,semester_id)
            JOIN public.tabel_siswa s USING (peserta_didik_id)
            WHERE a.semester_id=$1 AND c.jenis_rombel=1
        )
        SQL;

    $classes=query($db, <<< 'SQL'
        SELECT c.rombongan_belajar_id AS kelas_id, c.nm_kelas AS kelas,
               c.tingkat_pendidikan_id AS tingkat,g.nama AS wali
        FROM public.tabel_kelas c LEFT JOIN public.tabel_ptk g USING (ptk_id)
        WHERE c.semester_id=$1 AND c.jenis_rombel=1
        SQL,$arg);

    $students=query($db,$base . <<<'SQL'
        , target_ko AS (
            SELECT a.peserta_didik_id AS siswa_id, a.anggota_kelompok_id, a.kelompok_id,
                   k.idklp_kokurikuler, t.id_subdimensi, d.id_dimensi
            FROM projec.tabel_anggotaklp_kokurikuler a
            JOIN projec.tabel_klp_kokurikuler g USING (kelompok_id,semester_id,fase)
            JOIN projec.tabel_kokurikuler_perklp k USING (kelompok_id,semester_id,fase)
            LEFT JOIN projec.targetcapaian_kokurikuler t ON t.id_kegiatan=k.id_kegiatan
                 AND t.fase=k.fase AND t.jenjang='SMP' AND t.status=1
            LEFT JOIN projec.dpl_subdimensi d ON d.id_subdimensi=t.id_subdimensi
            WHERE a.semester_id=$1 AND g.status=1 AND k.status=1
        ), actual_ko AS (
            SELECT n.peserta_didik_id AS siswa_id, n.anggota_kelompok_id, n.kelompok_id,
                   n.idklp_kokurikuler, n.id_sudimensi, n.id_dimensi
            FROM projec.tabel_nildplkokurikuler n
            JOIN projec.dpl_subdimensi s ON s.id_subdimensi=n.id_sudimensi AND s.id_dimensi=n.id_dimensi
            JOIN projec.profil_lulusan d ON d.id_dimensi=n.id_dimensi
            WHERE n.semester_id=$1 AND n.nilai IN (1,2,3)
            GROUP BY 1,2,3,4,5,6
        ), ko AS (
            SELECT t.siswa_id, count(DISTINCT t.idklp_kokurikuler) AS kegiatan,
                   count(DISTINCT (t.idklp_kokurikuler,t.id_subdimensi))
                       FILTER (WHERE t.id_subdimensi IS NOT NULL) AS ekspektasi,
                   count(DISTINCT (t.idklp_kokurikuler,t.id_subdimensi))
                       FILTER (WHERE n.siswa_id IS NOT NULL) AS terisi
            FROM target_ko t
            LEFT JOIN actual_ko n ON n.siswa_id=t.siswa_id AND n.anggota_kelompok_id=t.anggota_kelompok_id
                AND n.kelompok_id=t.kelompok_id AND n.idklp_kokurikuler=t.idklp_kokurikuler
                AND n.id_sudimensi=t.id_subdimensi AND n.id_dimensi=t.id_dimensi
            GROUP BY t.siswa_id
        )
        SELECT r.siswa_id,r.kelas_id,r.siswa,r.nis,
               CASE WHEN c.terisi THEN 'Lengkap' WHEN c.total>0 THEN 'Kosong' ELSE 'Belum ada entri' END AS catatan,
               CASE WHEN h.terisi THEN 'Lengkap' WHEN h.total>0 THEN 'Isian tidak lengkap' ELSE 'Belum ada entri' END AS absensi,
               coalesce(ko.kegiatan,0) AS ko_kegiatan, coalesce(ko.ekspektasi,0) AS ko_target, coalesce(ko.terisi,0) AS ko_dinilai,
               EXISTS (SELECT 1 FROM actual_ko a WHERE a.siswa_id=r.siswa_id) AS ko_bisa_digenerate,
               EXISTS (
                   SELECT 1 FROM projec.tabel_deskripsikurikuler d
                   WHERE d.semester_id=r.semester_id AND d.peserta_didik_id=r.siswa_id
                     AND coalesce(d.deskripsi,'') ~ '[^[:space:]]'
               ) AS ko_deskripsi
        FROM roster r
        LEFT JOIN ko USING(siswa_id)
        LEFT JOIN LATERAL (
            SELECT count(*) AS total, bool_or(coalesce(d.deskripsi,'') ~ '[^[:space:]]') AS terisi
            FROM public.tabel_cat_wali d
            WHERE d.rombongan_belajar_id=r.kelas_id AND d.peserta_didik_id=r.siswa_id
                AND d.semester_id=r.semester_id AND d.semester::text=right($1,1)
        ) c ON true
        LEFT JOIN LATERAL (
            SELECT count(*) AS total, bool_or(d.sakit>=0 AND d.izin>=0 AND d.tanpa_keterangan>=0) AS terisi
            FROM public.tabel_kehadiran d
            WHERE d.anggota_rombel_id=r.anggota_rombel_id AND d.peserta_didik_id=r.siswa_id
                AND d.semester_id=r.semester_id AND d.semester::text=right($1,1)
        ) h ON true
        ORDER BY r.kelas_id, r.siswa, r.siswa_id
        SQL,$arg);

    $grades=query($db,$base . <<<'SQL'
        , penugasan AS (
            SELECT DISTINCT r.siswa_id,r.kelas_id,b.anggota_rombel_id,k.rombongan_belajar_id,k.jenis_rombel,
                   p.mata_pelajaran_id, p.nama_mata_pelajaran, p.semester_id,
                   coalesce(nullif(btrim(m.nm_lokal),''),p.nama_mata_pelajaran) AS mapel,
                   coalesce(nullif(btrim(ref.nm_ringkas),''),nullif(btrim(m.nm_lokal),''),p.nama_mata_pelajaran) AS singkat,
                   m.mata_pelajaran_id IS NOT NULL AND coalesce(m.urut_rapor,0)>0 AS mapped
            FROM roster r
            JOIN public.tabel_anggotakelas b ON b.peserta_didik_id=r.siswa_id AND b.semester_id=r.semester_id
            JOIN public.tabel_kelas k ON k.rombongan_belajar_id=b.rombongan_belajar_id AND k.semester_id=b.semester_id
            JOIN public.tabel_pembelajaran p ON p.rombongan_belajar_id=k.rombongan_belajar_id AND p.semester_id=k.semester_id
            LEFT JOIN public.tabel_map_mapelk2013 m ON m.mata_pelajaran_id=p.mata_pelajaran_id
                AND m.kurikulum_id=k.kurikulum_id AND m.tingkat_pendidikan_id=k.tingkat_pendidikan_id
            LEFT JOIN public.tabel_mapel ref ON ref.mata_pelajaran_id=p.mata_pelajaran_id
            WHERE k.jenis_rombel IN (1,16)
                AND (k.jenis_rombel<>1 OR k.rombongan_belajar_id=r.kelas_id)
                AND (p.induk_pembelajaran IS NULL OR p.induk_pembelajaran=p.pembelajaran_id)
                AND p.mata_pelajaran_id<>500050000
                AND CASE p.mata_pelajaran_id
                    WHEN 100011070 THEN r.agama='islam'
                    WHEN 100012050 THEN r.agama IN ('kristen','protestan','kristenprotestan')
                    WHEN 100013010 THEN r.agama IN ('katolik','katholik','kristenkatolik','kristenkatholik')
                    WHEN 100014140 THEN r.agama IN ('budha','buddha','budhis','buddhis')
                    ELSE true END
        ), nilai AS (
            SELECT peserta_didik_id, anggota_rombel_id, mata_pelajaran_id,
                   bool_or(nilai_peng IS NOT NULL) AS terisi
            FROM public.tabel_nilaiakhir
            WHERE semester_id=$1 AND semester::text=right($1,1)
            GROUP BY 1,2,3
        ), desk AS (
            SELECT peserta_didik_id, anggota_rombel_id, rombongan_belajar_id, mata_pelajaran_id,
                   bool_or(coalesce(deskripsi_peng_m,'') ~ '[^[:space:]]' OR
                           coalesce(deskripsi_ket_m,'') ~ '[^[:space:]]') AS terisi
            FROM public.tabel_deskripsi
            WHERE semester_id=$1 AND semester::text=right($1,1)
            GROUP BY 1,2,3,4
        )
        SELECT p.siswa_id,p.kelas_id,p.mata_pelajaran_id AS mapel_id,min(p.mapel) AS mapel,
               min(p.singkat) AS singkat,bool_or(p.mapped) AS mapped,
               coalesce(bool_or(n.terisi),false) AS ada_nilai,
               coalesce(bool_or(d.terisi),false) AS ada_deskripsi
        FROM penugasan p
        LEFT JOIN nilai n ON n.peserta_didik_id=p.siswa_id AND n.anggota_rombel_id=p.anggota_rombel_id
            AND n.mata_pelajaran_id=p.mata_pelajaran_id
        LEFT JOIN desk d ON d.peserta_didik_id=p.siswa_id AND d.anggota_rombel_id=p.anggota_rombel_id
            AND d.rombongan_belajar_id=p.rombongan_belajar_id AND d.mata_pelajaran_id=p.mata_pelajaran_id
        GROUP BY 1,2,3
        ORDER BY 2,1,4
        SQL,$arg);
    $roster = array_column($students, 'kelas_id', 'siswa_id');
    if (!$classes || !$students || count($roster)!==count($students) || !$grades) {
        throw new RuntimeException('Rombel, data siswa, atau pembelajaran masih kosong atau ganda.');
    }
    return compact('semester','info','classes','students','grades');
    } finally {
        query($db,'ROLLBACK');
    }
}
