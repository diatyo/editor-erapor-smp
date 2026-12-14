use std::collections::{HashMap, HashSet};

use axum::{Json, extract::{Path, State}, http::StatusCode};
use serde::{Deserialize, Serialize};
use tokio_postgres::{GenericClient, Row};
use uuid::Uuid;

use crate::{ApiError, StateRef, database_error, db};

const MEMBERS: &str = "
    SELECT a.anggota_rombel_id::text AS member, a.rombongan_belajar_id::text AS regular,
        a.peserta_didik_id::text AS student, s.nm_siswa AS name, r.nm_kelas AS class,
        n.nilai_ekstra AS grade, n.deskripsi AS description, n.kd_nilai_ekstra::text AS score_id,
        n.xmin::text AS version
    FROM public.tabel_anggotakelas b
    JOIN public.tabel_anggotakelas a ON a.peserta_didik_id=b.peserta_didik_id AND a.semester_id=b.semester_id
    JOIN public.tabel_kelas r ON r.rombongan_belajar_id=a.rombongan_belajar_id AND r.semester_id=a.semester_id
        AND r.jenis_rombel=1 AND r.sekolah_id=$4::text::uuid
    JOIN public.tabel_siswa s ON s.peserta_didik_id=a.peserta_didik_id
    LEFT JOIN public.tabel_nilai_ekstra n ON n.anggota_rombel_id=a.anggota_rombel_id
        AND n.semester_id=a.semester_id AND n.peserta_didik_id=a.peserta_didik_id
        AND n.id_kelas_ekskul=$3::text::uuid AND n.ekskul_rombel_id=b.rombongan_belajar_id
        AND n.id_ekskul_baru=$5 AND n.semester=$6::text::numeric
    WHERE b.rombongan_belajar_id=$1::text::uuid AND b.semester_id=$2
    ORDER BY r.tingkat_pendidikan_id, r.nm_kelas, lower(s.nm_siswa), a.anggota_rombel_id";

#[derive(Serialize)]
pub(crate) struct Choice {
    id: String,
    name: String,
}

#[derive(Serialize)]
struct Member {
    id: String,
    name: String,
    class: String,
    grade: Option<String>,
    description: Option<String>,
    stamp: Option<String>,
    regular: String,
    student: String,
    #[serde(skip)]
    score_id: Option<String>,
}

#[derive(Serialize)]
pub(crate) struct Roster {
    detail: String,
    members: Vec<Member>,
}

struct Club {
    detail: String,
    school: String,
    category: i32,
    term: String,
}

#[derive(Deserialize)]
pub(crate) struct Batch {
    detail: String,
    changes: Vec<Change>,
}

#[derive(Deserialize)]
struct Change {
    member: String,
    regular: String,
    student: String,
    stamp: Option<String>,
    grade: String,
    description: Option<String>,
}

fn bad(message: &str) -> ApiError {
    (StatusCode::BAD_REQUEST, message.into())
}

fn conflict() -> ApiError {
    (StatusCode::CONFLICT, "Data ekskul atau nilai sudah berubah. Muat ulang sebelum menyimpan.".into())
}

fn choices(rows: Vec<Row>) -> Json<Vec<Choice>> {
    Json(rows.into_iter().map(|row| Choice { id: row.get(0), name: row.get(1) }).collect())
}

pub(crate) async fn semesters(State(state): StateRef) -> Result<Json<Vec<Choice>>, ApiError> {
    let client = db::connect(&state.database).await.map_err(database_error)?;
    let rows = client.query(
        "SELECT DISTINCT s.semester_id::text, s.nama_semester::text FROM public.semester s
         WHERE EXISTS (SELECT 1 FROM public.tabel_kelas k WHERE k.semester_id=s.semester_id AND k.jenis_rombel=51)
         ORDER BY 1 DESC", &[],
    ).await.map_err(database_error)?;
    Ok(choices(rows))
}

pub(crate) async fn clubs(State(state): StateRef, Path(semester): Path<String>) -> Result<Json<Vec<Choice>>, ApiError> {
    let client = db::connect(&state.database).await.map_err(database_error)?;
    let rows = client.query(
        "SELECT k.rombongan_belajar_id::text, COALESCE(NULLIF(k.nm_kelas,''),'Ekskul tanpa nama')::text
         FROM public.tabel_kelas k WHERE k.semester_id=$1 AND k.jenis_rombel=51 ORDER BY 2,1", &[&semester],
    ).await.map_err(database_error)?;
    Ok(choices(rows))
}

async fn read_club(db: &impl GenericClient, semester: &str, id: &str) -> Result<Club, ApiError> {
    if Uuid::parse_str(id).is_err() { return Err(bad("ID ekskul tidak valid.")); }
    let rows = db.query(
        "SELECT e.id_kelas_ekskul::text AS detail, k.sekolah_id::text AS school, e.id_ekskul AS category,
            s.semester::text AS term
         FROM public.tabel_kelas k JOIN public.semester s USING (semester_id)
         JOIN public.tabel_kelas_ekskul e USING (rombongan_belajar_id)
         WHERE k.rombongan_belajar_id=$1::text::uuid AND k.semester_id=$2 AND k.jenis_rombel=51",
        &[&id, &semester],
    ).await.map_err(database_error)?;
    match rows.as_slice() {
        [row] => Ok(Club { detail: row.get("detail"), school: row.get("school"), category: row.get("category"), term: row.get("term") }),
        [] => Err((StatusCode::NOT_FOUND, "Detail kegiatan ekskul pada semester ini belum tersedia di e-Rapor.".into())),
        _ => Err((StatusCode::CONFLICT, "Ada detail ganda untuk ekskul ini. Periksa referensi e-Rapor.".into())),
    }
}

async fn read_roster(db: &impl GenericClient, semester: &str, id: &str, club: &Club) -> Result<Roster, ApiError> {
    let rows = db.query(MEMBERS, &[&id, &semester, &club.detail, &club.school, &club.category, &club.term])
        .await.map_err(database_error)?;
    let mut seen = HashSet::new();
    let mut membership_ids = HashSet::new();
    let mut members = Vec::with_capacity(rows.len());
    for row in rows {
        let student: String = row.get("student");
        let member_id: String = row.get("member");
        if !seen.insert(student.clone()) || !membership_ids.insert(member_id.clone()) {
            return Err((StatusCode::CONFLICT, "Ada keanggotaan atau nilai ganda untuk ekskul ini. Periksa data e-Rapor.".into()));
        }
        let score_id: Option<String> = row.get("score_id");
        let version: Option<String> = row.get("version");
        let stamp = score_id.as_ref().zip(version).map(|(id, version)| format!("{id}:{version}"));
        let class = row.get::<_, Option<String>>("class").unwrap_or_default();
        members.push(Member {
            id: member_id, name: row.get("name"), class, grade: row.get("grade"),
            description: row.get("description"), stamp, regular: row.get("regular"), student, score_id,
        });
    }
    Ok(Roster { detail: club.detail.clone(), members })
}

pub(crate) async fn roster(State(state): StateRef, Path((semester, id)): Path<(String,String)>) -> Result<Json<Roster>, ApiError> {
    let mut client = db::connect(&state.database).await.map_err(database_error)?;
    let tx = client.build_transaction().isolation_level(tokio_postgres::IsolationLevel::RepeatableRead)
        .read_only(true).start().await.map_err(database_error)?;
    let club = read_club(&tx, &semester, &id).await?;
    let roster = read_roster(&tx, &semester, &id, &club).await?;
    tx.commit().await.map_err(database_error)?;
    Ok(Json(roster))
}

pub(crate) async fn save(
    State(state): StateRef, Path((semester, id)): Path<(String,String)>, Json(batch): Json<Batch>,
) -> Result<Json<usize>, ApiError> {
    if batch.changes.is_empty() || batch.changes.len() > 1000 {
        return Err(bad("Simpan 1–1.000 nilai sekaligus."));
    }
    let mut requested = HashSet::new();
    for change in &batch.changes {
        if !requested.insert(&change.member) || !matches!(change.grade.as_str(), "1" | "2" | "3" | "4")
            || change.description.as_deref().is_some_and(|text| text.contains('\0')) {
            return Err(bad("Periksa predikat dan deskripsi setiap baris."));
        }
    }
    let mut client = db::connect(&state.database).await.map_err(database_error)?;
    let tx = client.transaction().await.map_err(database_error)?;
    tx.batch_execute(
        "LOCK TABLE public.semester, public.tabel_kelas, public.tabel_kelas_ekskul,
            public.tabel_anggotakelas, public.tabel_siswa IN SHARE MODE;
         LOCK TABLE public.tabel_nilai_ekstra IN SHARE ROW EXCLUSIVE MODE;",
    ).await.map_err(database_error)?;
    let has_hooks: bool = tx.query_one(
        "SELECT EXISTS (SELECT 1 FROM pg_trigger WHERE tgrelid='public.tabel_nilai_ekstra'::regclass
          AND NOT tgisinternal AND tgenabled<>'D') OR EXISTS (SELECT 1 FROM pg_rules
          WHERE schemaname='public' AND tablename='tabel_nilai_ekstra')", &[],
    ).await.map_err(database_error)?.get(0);
    if has_hooks {
        return Err((StatusCode::CONFLICT, "Tabel nilai memiliki aturan tambahan. Penyimpanan dihentikan.".into()));
    }
    let club = read_club(&tx, &semester, &id).await?;
    if club.detail != batch.detail { return Err(conflict()); }
    let roster = read_roster(&tx, &semester, &id, &club).await?;
    let members: HashMap<_,_> = roster.members.iter().map(|row| (row.id.as_str(), row)).collect();
    let mut changed = 0;
    for change in &batch.changes {
        let member = members.get(change.member.as_str()).ok_or_else(conflict)?;
        if member.stamp != change.stamp || member.student != change.student || member.regular != change.regular {
            return Err(conflict());
        }
        let description = match change.description.as_deref() {
            Some("") => None,
            Some(text) => Some(text),
            None => member.description.as_deref(),
        };
        if member.grade.as_deref() == Some(change.grade.as_str()) && member.description.as_deref() == description {
            continue;
        }
        let count = if let Some(score_id) = &member.score_id {
            tx.execute(
                "UPDATE public.tabel_nilai_ekstra SET nilai_ekstra=$2, deskripsi=$3
                 WHERE kd_nilai_ekstra=$1::text::uuid AND semester_id=$4 AND anggota_rombel_id=$5::text::uuid
                    AND peserta_didik_id=$6::text::uuid AND id_kelas_ekskul=$7::text::uuid
                    AND ekskul_rombel_id=$8::text::uuid AND id_ekskul_baru=$9 AND semester=$10::text::numeric",
                &[score_id, &change.grade, &description, &semester, &member.id, &member.student,
                  &club.detail, &id, &club.category, &club.term],
            ).await.map_err(database_error)?
        } else {
            tx.execute(
                "INSERT INTO public.tabel_nilai_ekstra
                 (kd_nilai_ekstra,semester_id,anggota_rombel_id,id_ekstra,nilai_ekstra,deskripsi,
                  peserta_didik_id,id_kelas_ekskul,ekskul_rombel_id,id_ekskul_baru,semester)
                 VALUES (gen_random_uuid(),$1,$2::text::uuid,$3::text::uuid,$4,$5,
                    $6::text::uuid,$7::text::uuid,$8::text::uuid,$9,$10::text::numeric)",
                &[&semester, &member.id, &member.regular, &change.grade, &description, &member.student,
                  &club.detail, &id, &club.category, &club.term],
            ).await.map_err(database_error)?
        };
        if count != 1 { return Err(conflict()); }
        changed += 1;
    }
    tx.commit().await.map_err(database_error)?;
    Ok(Json(changed))
}
