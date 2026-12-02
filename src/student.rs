use std::collections::BTreeMap;

use axum::{Json, extract::{Path, State}, http::StatusCode};
use serde::{Deserialize, Serialize};
use tokio_postgres::{Client, GenericClient, Row, types::ToSql};
use uuid::Uuid;

use crate::{ApiError, StateRef, database_error, db};

const BASE: &str = "public.tabel_siswa";
const EXTRA: &str = "public.tabel_siswa_pelengkap";
const PAGE_SIZE: i64 = 25;
// Formulir Peserta Didik Dapodik, Agama & Kepercayaan (01–07).
// The abbreviated label for 07 fits the existing 25-character e-Rapor column.
const RELIGIONS: &[&str] = &[
    "Islam", "Kristen", "Katholik", "Hindu", "Budha", "Khonghucu", "Kepercayaan kpd Tuhan YME",
];

fn canonical_religion(value: &str) -> Option<&'static str> {
    let key = value.split_whitespace().collect::<Vec<_>>().join(" ").to_lowercase();
    match key.as_str() {
        "buddha" => Some("Budha"),
        "katolik" | "katholik" | "katolik roma" => Some("Katholik"),
        "konghucu" | "khong hu cu" | "kong hu cu" => Some("Khonghucu"),
        "protestan" | "kristen protestan" | "kristen/ protestan" | "kristen/protestan" => Some("Kristen"),
        "kepercayaan" | "kepercayaan kepada tuhan yme" | "kepercayaan terhadap tuhan yme" => {
            Some("Kepercayaan kpd Tuhan YME")
        }
        _ => RELIGIONS.iter().copied().find(|label| label.eq_ignore_ascii_case(&key)),
    }
}
const CLASS_CONTEXT: &str = "
    WITH latest_regular AS (
        SELECT max(semester_id) AS semester_id FROM public.tabel_kelas
        WHERE jenis_rombel = 1
    ), regular_classes AS (
        SELECT k.rombongan_belajar_id, k.semester_id, k.nm_kelas
        FROM public.tabel_kelas k JOIN latest_regular USING (semester_id)
        WHERE k.jenis_rombel = 1 AND btrim(k.nm_kelas) <> ''
    ), memberships AS (
        SELECT a.peserta_didik_id, array_agg(DISTINCT k.nm_kelas::text ORDER BY k.nm_kelas::text) AS classes
        FROM public.tabel_anggotakelas a JOIN regular_classes k USING (rombongan_belajar_id, semester_id)
        GROUP BY a.peserta_didik_id
    )";
const LIST_FILTER: &str = "
    FROM public.tabel_siswa s LEFT JOIN memberships m USING (peserta_didik_id)
    WHERE ($1 = '' OR strpos(lower(s.nm_siswa), lower($1)) > 0 OR s.nis = $1 OR s.nisn = $1)
      AND ($2::text IS NULL OR $2 = ANY(m.classes))";
const CONFLICT: &str = "Data siswa sudah berubah. Muat ulang siswa sebelum menyimpan.";

#[derive(Clone, Copy, Serialize)]
#[serde(rename_all = "lowercase")]
enum Kind { Text, Address, Phone, Date, Number, Gender, Religion, FamilyStatus, Occupation }

impl Kind {
    fn cast(self) -> &'static str {
        match self {
            Self::Date => "::date",
            Self::Number => "::numeric",
            _ => "",
        }
    }
}

#[derive(Serialize)]
pub(crate) struct Field {
    key: &'static str,
    label: &'static str,
    group: &'static str,
    kind: Kind,
    limit: usize,
    required: bool,
    #[serde(skip)]
    table: &'static str,
}

macro_rules! field {
    ($table:ident, $group:literal, $key:ident, $label:literal, $kind:ident, $limit:literal, $required:literal) => {
        Field { key: stringify!($key), label: $label, group: $group, kind: Kind::$kind,
            limit: $limit, required: $required, table: $table }
    };
}

static FIELDS: &[Field] = &[
    field!(BASE, "Identitas siswa", nm_siswa, "Nama siswa", Text, 100, true),
    field!(BASE, "Identitas siswa", nisn, "NISN", Text, 13, false),
    field!(BASE, "Identitas siswa", nis, "NIS", Text, 20, true),
    field!(BASE, "Identitas siswa", tempat_lahir, "Tempat lahir", Text, 50, false),
    field!(BASE, "Identitas siswa", tanggal_lahir, "Tanggal lahir", Date, 10, false),
    field!(BASE, "Identitas siswa", jenis_kelamin, "Jenis kelamin", Gender, 1, false),
    field!(BASE, "Identitas siswa", agama, "Agama", Religion, 25, false),
    field!(BASE, "Identitas siswa", alamat_siswa, "Alamat siswa", Address, 4000, false),
    field!(BASE, "Identitas siswa", telepon_siswa, "Telepon siswa", Phone, 20, false),
    field!(BASE, "Penerimaan sekolah", diterima_tanggal, "Diterima tanggal", Date, 10, false),
    field!(EXTRA, "Penerimaan sekolah", diterima_kelas, "Diterima di kelas", Text, 20, false),
    field!(EXTRA, "Penerimaan sekolah", sekolah_asal, "Asal sekolah", Text, 100, false),
    field!(EXTRA, "Keluarga dan orang tua", status_dalam_kel, "Status dalam keluarga", FamilyStatus, 30, false),
    field!(EXTRA, "Keluarga dan orang tua", anak_ke, "Anak ke", Number, 3, false),
    field!(BASE, "Keluarga dan orang tua", nm_ayah, "Nama ayah", Text, 100, false),
    field!(BASE, "Keluarga dan orang tua", pekerjaan_ayah, "Pekerjaan ayah", Occupation, 30, false),
    field!(BASE, "Keluarga dan orang tua", nm_ibu, "Nama ibu", Text, 100, false),
    field!(BASE, "Keluarga dan orang tua", pekerjaan_ibu, "Pekerjaan ibu", Occupation, 30, false),
    field!(EXTRA, "Keluarga dan orang tua", alamat_ortu, "Alamat orang tua", Address, 4000, false),
    field!(EXTRA, "Keluarga dan orang tua", telepon_ortu, "Telepon orang tua", Phone, 20, false),
    field!(BASE, "Wali", nm_wali, "Nama wali", Text, 100, false),
    field!(BASE, "Wali", pekerjaan_wali, "Pekerjaan wali", Occupation, 30, false),
    field!(EXTRA, "Wali", alamat_wali, "Alamat wali", Address, 4000, false),
    field!(EXTRA, "Wali", telepon_wali, "Telepon wali", Phone, 20, false),
    field!(EXTRA, "Kelulusan", no_ijasahnas, "Nomor ijazah nasional", Text, 100, false),
    field!(EXTRA, "Kelulusan", no_transkrip, "Nomor transkrip nilai", Text, 100, false),
    field!(EXTRA, "Kelulusan", tgl_lulus, "Tanggal lulus", Date, 10, false),
];

#[derive(Serialize)]
pub(crate) struct FieldDefinition {
    #[serde(flatten)]
    field: &'static Field,
    #[serde(skip_serializing_if = "Vec::is_empty")]
    options: Vec<String>,
}

fn reference_options(rows: &[Row], group: &str, defaults: &[&str]) -> Vec<String> {
    let mut options: BTreeMap<String, String> = defaults.iter()
        .map(|label| (label.to_lowercase(), (*label).to_owned())).collect();
    for row in rows {
        if row.get::<_, &str>("category") == group {
            let label: String = row.get("label");
            options.entry(label.to_lowercase()).or_insert(label);
        }
    }
    options.into_values().collect()
}

pub(crate) async fn fields(State(state): StateRef) -> Result<Json<Vec<FieldDefinition>>, ApiError> {
    let client = db::connect(&state.database).await.map_err(database_error)?;
    let rows = client.query(
        "SELECT DISTINCT category, btrim(label) AS label
         FROM (
             SELECT 'family'::text AS category, status_dalam_kel AS label FROM public.tabel_siswa_pelengkap
             UNION ALL SELECT 'occupation', pekerjaan_ayah FROM public.tabel_siswa
             UNION ALL SELECT 'occupation', pekerjaan_ibu FROM public.tabel_siswa
             UNION ALL SELECT 'occupation', pekerjaan_wali FROM public.tabel_siswa
         ) labels
         WHERE btrim(label) <> '' ORDER BY category, label", &[],
    ).await.map_err(database_error)?;
    let family = reference_options(&rows, "family", &["Anak Kandung", "Anak Tiri", "Anak Angkat"]);
    let occupations = reference_options(&rows, "occupation", &["Tidak Bekerja", "Lainnya"]);
    Ok(Json(FIELDS.iter().map(|field| {
        let options = match field.kind {
            Kind::Religion => RELIGIONS.iter().map(|label| (*label).to_owned()).collect(),
            Kind::FamilyStatus => family.clone(),
            Kind::Occupation => occupations.clone(),
            _ => Vec::new(),
        };
        FieldDefinition { field, options }
    }).collect()))
}

#[derive(Deserialize)]
pub(crate) struct Search {
    query: String,
    page: u32,
    class_name: Option<String>,
}

#[derive(Serialize)]
struct Summary {
    id: String,
    name: String,
    nis: String,
    nisn: Option<String>,
    classes: Vec<String>,
}

#[derive(Serialize)]
pub(crate) struct Results {
    students: Vec<Summary>,
    total: i64,
    page: i64,
    pages: i64,
    class_options: Vec<String>,
    semester: Option<String>,
}

pub(crate) async fn list(
    State(state): StateRef,
    Json(form): Json<Search>,
) -> Result<Json<Results>, ApiError> {
    let query = form.query.trim();
    if query.chars().count() > 100 || query.contains('\0') || form.page == 0 {
        return Err(bad_request("Masukkan hingga 100 karakter nama, NIS, atau NISN."));
    }
    let mut client = db::connect(&state.database).await.map_err(database_error)?;
    let tx = client.build_transaction()
        .isolation_level(tokio_postgres::IsolationLevel::RepeatableRead)
        .read_only(true)
        .start().await.map_err(database_error)?;
    let class_name = form.class_name.as_deref();
    if class_name.is_some_and(|name| name.contains('\0') || name.chars().count() > 255) {
        return Err(bad_request("Nama kelas tidak valid."));
    }
    let class_info = tx.query_one(&format!("{CLASS_CONTEXT}
        SELECT COALESCE((SELECT max(nama_semester) FROM public.semester WHERE semester_id = l.semester_id),
            l.semester_id)::text AS semester,
            ARRAY(SELECT DISTINCT nm_kelas::text FROM regular_classes ORDER BY 1) AS options
        FROM latest_regular l"), &[]).await.map_err(database_error)?;
    let semester = class_info.get("semester");
    let class_options: Vec<String> = class_info.get("options");
    let total: i64 = tx.query_one(&format!("{CLASS_CONTEXT} SELECT count(*) {LIST_FILTER}"), &[&query, &class_name])
        .await.map_err(database_error)?.get(0);
    let pages = ((total + PAGE_SIZE - 1) / PAGE_SIZE).max(1);
    let page = i64::from(form.page).min(pages);
    let offset = (page - 1) * PAGE_SIZE;
    let rows = tx.query(
        &format!("{CLASS_CONTEXT} SELECT s.peserta_didik_id::text AS id, s.nm_siswa, s.nis, s.nisn,
                 COALESCE(m.classes, ARRAY[]::text[]) AS classes {LIST_FILTER}
             ORDER BY ($1 <> '' AND (s.nis = $1 OR coalesce(s.nisn = $1, false))) DESC,
             lower(s.nm_siswa), s.peserta_didik_id LIMIT $3 OFFSET $4"),
        &[&query, &class_name, &PAGE_SIZE, &offset],
    ).await.map_err(database_error)?;
    tx.commit().await.map_err(database_error)?;
    let students = rows.into_iter().map(|row| Summary {
        id: row.get("id"), name: row.get("nm_siswa"), nis: row.get("nis"), nisn: row.get("nisn"),
        classes: row.get("classes"),
    }).collect();
    Ok(Json(Results { students, total, page, pages, class_options, semester }))
}

#[derive(Deserialize, Serialize, PartialEq)]
struct Version {
    base: String,
    extra: Option<String>,
}

#[derive(Serialize)]
pub(crate) struct Student {
    values: BTreeMap<&'static str, Option<String>>,
    version: Version,
}

#[derive(Deserialize)]
pub(crate) struct Edit {
    changes: BTreeMap<String, String>,
    version: Version,
}

fn bad_request(message: impl Into<String>) -> ApiError {
    (StatusCode::BAD_REQUEST, message.into())
}

fn conflict() -> ApiError {
    (StatusCode::CONFLICT, CONFLICT.into())
}

fn not_found() -> ApiError {
    (StatusCode::NOT_FOUND, "Siswa tidak ditemukan.".into())
}

fn validate_id(id: &str) -> Result<(), ApiError> {
    Uuid::parse_str(id).map(|_| ()).map_err(|_| not_found())
}

fn detail_sql() -> String {
    let columns: Vec<_> = FIELDS.iter().map(|field| {
        let alias = if field.table == BASE { "s" } else { "p" };
        format!("{alias}.{}::text AS {}", field.key, field.key)
    }).collect();
    format!("SELECT {}, s.xmin::text AS base_version, p.xmin::text AS extra_version
         FROM {BASE} s LEFT JOIN {EXTRA} p USING (peserta_didik_id)
         WHERE s.peserta_didik_id = $1::text::uuid", columns.join(", "))
}

async fn read(db: &impl GenericClient, id: &str) -> Result<Student, ApiError> {
    let row = db.query_opt(&detail_sql(), &[&id]).await.map_err(database_error)?.ok_or_else(not_found)?;
    let values = FIELDS.iter().map(|field| {
        let mut value: Option<String> = row.get(field.key);
        if matches!(field.kind, Kind::Religion)
            && let Some(label) = value.as_deref().and_then(canonical_religion) {
            value = Some(label.to_owned());
        }
        (field.key, value)
    }).collect();
    let version = Version { base: row.get("base_version"), extra: row.get("extra_version") };
    Ok(Student { values, version })
}

pub(crate) async fn detail(
    State(state): StateRef,
    Path(id): Path<String>,
) -> Result<Json<Student>, ApiError> {
    validate_id(&id)?;
    let client = db::connect(&state.database).await.map_err(database_error)?;
    read(&client, &id).await.map(Json)
}

fn valid_date(value: &str) -> bool {
    let value = value.as_bytes();
    if value.len() != 10 || value[4] != b'-' || value[7] != b'-'
        || !value.iter().enumerate().all(|(i, byte)| i == 4 || i == 7 || byte.is_ascii_digit()) {
        return false;
    }
    let digits = |part: &[u8]| part.iter().fold(0_u32, |sum, digit| sum * 10 + u32::from(digit - b'0'));
    let (year, month, day) = (digits(&value[..4]), digits(&value[5..7]), digits(&value[8..]));
    let leap = year % 4 == 0 && (year % 100 != 0 || year % 400 == 0);
    let max_day = match month {
        2 => if leap { 29 } else { 28 },
        4 | 6 | 9 | 11 => 30,
        1 | 3 | 5 | 7 | 8 | 10 | 12 => 31,
        _ => 0,
    };
    year > 0 && (1..=max_day).contains(&day)
}

fn validate_value(field: &Field, value: &str) -> Result<Option<String>, ApiError> {
    let value = value.trim();
    if value.is_empty() {
        return if field.required { Err(bad_request(format!("{} wajib diisi.", field.label))) } else { Ok(None) };
    }
    if matches!(field.kind, Kind::Religion) {
        return canonical_religion(value).map(|label| Some(label.to_owned()))
            .ok_or_else(|| bad_request("Pilih agama atau kepercayaan dari daftar Dapodik."));
    }
    if value.contains('\0') || value.chars().count() > field.limit {
        return Err(bad_request(format!("{} maksimal {} karakter dan harus berupa teks valid.", field.label, field.limit)));
    }
    let message = match field.kind {
        Kind::Date if !valid_date(value) => "harus berupa tanggal yang valid.",
        Kind::Number if !value.bytes().all(|byte| byte.is_ascii_digit()) => "harus berupa bilangan 0–999.",
        Kind::Gender if !matches!(value, "L" | "P") => "harus L atau P.",
        _ => return Ok(Some(value.to_owned())),
    };
    Err(bad_request(format!("{} {message}", field.label)))
}

type Change = (&'static Field, Option<String>);

async fn lock_row(tx: &impl GenericClient, table: &str, id: &str) -> Result<Option<Row>, ApiError> {
    tx.query_opt(
        &format!("SELECT xmin::text AS version FROM {table} WHERE peserta_didik_id = $1::text::uuid FOR UPDATE"),
        &[&id],
    ).await.map_err(database_error)
}

async fn write_changes(
    tx: &impl GenericClient,
    table: &str,
    id: &str,
    changes: &[Change],
    insert: bool,
) -> Result<(), ApiError> {
    if changes.is_empty() { return Ok(()); }
    let mut params: Vec<&(dyn ToSql + Sync)> = vec![&id];
    let mut columns = Vec::new();
    let mut values = Vec::new();
    for (field, value) in changes {
        params.push(value);
        columns.push(field.key);
        let parameter = params.len();
        let cast = field.kind.cast();
        values.push(format!("${parameter}::text{cast}"));
    }
    let sql = if insert {
        format!("INSERT INTO {table} (peserta_didik_id, {}) VALUES ($1::text::uuid, {})",
            columns.join(", "), values.join(", "))
    } else {
        let assignments: Vec<_> = columns.iter().zip(&values)
            .map(|(column, value)| format!("{column} = {value}")).collect();
        format!("UPDATE {table} SET {} WHERE peserta_didik_id = $1::text::uuid", assignments.join(", "))
    };
    if tx.execute(&sql, &params).await.map_err(database_error)? != 1 { return Err(conflict()); }
    Ok(())
}

pub(crate) async fn save(
    State(state): StateRef,
    Path(id): Path<String>,
    Json(edit): Json<Edit>,
) -> Result<Json<Student>, ApiError> {
    validate_id(&id)?;
    let mut base = Vec::new();
    let mut extra = Vec::new();
    for (key, value) in edit.changes {
        let field = FIELDS.iter().find(|field| field.key == key)
            .ok_or_else(|| bad_request("Kolom edit tidak dikenal."))?;
        let changes = if field.table == BASE { &mut base } else { &mut extra };
        changes.push((field, validate_value(field, &value)?));
    }
    let mut client = db::connect(&state.database).await.map_err(database_error)?;
    let tx = client.transaction().await.map_err(database_error)?;
    let base_row = lock_row(&tx, BASE, &id).await?.ok_or_else(not_found)?;
    let base_version: String = base_row.get("version");
    if base_version != edit.version.base { return Err(conflict()); }

    // Installed schema has no unique constraint on the extra student ID.
    // Serialize creation with other table writers when the extra row is missing.
    if edit.version.extra.is_none() && !extra.is_empty() {
        tx.batch_execute("LOCK TABLE public.tabel_siswa_pelengkap IN SHARE ROW EXCLUSIVE MODE")
            .await.map_err(database_error)?;
    }
    let extra_row = lock_row(&tx, EXTRA, &id).await?;
    let extra_version: Option<String> = extra_row.map(|row| row.get("version"));
    if extra_version != edit.version.extra { return Err(conflict()); }
    if extra_version.is_none() { extra.retain(|(_, value)| value.is_some()); }

    write_changes(&tx, BASE, &id, &base, false).await?;
    write_changes(&tx, EXTRA, &id, &extra, extra_version.is_none()).await?;
    let updated = read(&tx, &id).await?;
    tx.commit().await.map_err(database_error)?;
    Ok(Json(updated))
}

pub(crate) async fn verify(client: &Client, check: bool) -> Result<(), String> {
    client.prepare(&detail_sql()).await.map_err(|error| database_error(error).1)?;
    client.prepare(&format!("{CLASS_CONTEXT}
        SELECT m.classes, s.nama_semester FROM memberships m CROSS JOIN public.semester s LIMIT 0"))
        .await.map_err(|error| database_error(error).1)?;
    if check {
        for field in FIELDS {
            let allowed: bool = client.query_one(
                "SELECT has_column_privilege($1::text, $2::text, 'UPDATE')",
                &[&field.table, &field.key],
            ).await.map_err(|error| database_error(error).1)?.get(0);
            if !allowed { return Err(format!("Hak edit {} belum tersedia.", field.label)); }
        }
        let insert: bool = client.query_one(
            "SELECT has_table_privilege($1::text, 'INSERT')", &[&EXTRA],
        ).await.map_err(|error| database_error(error).1)?.get(0);
        if !insert { return Err("Hak membuat data pelengkap belum tersedia.".into()); }
        for table in [BASE, EXTRA] {
            let row = client.query_one(
                &format!("SELECT count(*), count(DISTINCT peserta_didik_id) FROM {table}"), &[],
            ).await.map_err(|error| database_error(error).1)?;
            let (total, unique): (i64, i64) = (row.get(0), row.get(1));
            if total != unique { return Err(format!("ID siswa tidak unik di {table}.")); }
            println!("{table}: {total} baris dengan ID siswa unik.");
        }
        println!("Database e-Rapor terhubung. Hak edit {} kolom tersedia.", FIELDS.len());
    }
    Ok(())
}
