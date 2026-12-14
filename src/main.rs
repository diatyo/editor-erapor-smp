mod db;
mod grades;
mod student;

use std::{env, net::Ipv4Addr, path::PathBuf, process::ExitCode, sync::Arc};

use axum::{
    Router,
    extract::{DefaultBodyLimit, Request, State},
    http::{HeaderValue, StatusCode, header},
    middleware::{self, Next},
    response::{Html, IntoResponse, Response},
    routing::{get, post},
};
use subtle::ConstantTimeEq;
use tokio_postgres::Config;
use uuid::Uuid;

const PORT: u16 = 8765;

struct AppState {
    database: Config,
    access_code: String,
    host: String,
    proxy_host: Option<String>,
}

type StateRef = State<Arc<AppState>>;
type ApiError = (StatusCode, String);

fn database_error(error: tokio_postgres::Error) -> ApiError {
    let code = error.code().map(|code| code.code()).unwrap_or("koneksi");
    eprintln!("Operasi database gagal ({code}).");
    match code {
        "40P01" | "55P03" | "57014" => (StatusCode::SERVICE_UNAVAILABLE, "Database sedang sibuk. Coba lagi.".into()),
        "23505" => (StatusCode::CONFLICT, "Data berbenturan dengan data lain. Periksa nilai dan muat ulang siswa.".into()),
        _ => (StatusCode::INTERNAL_SERVER_ERROR, "Operasi database gagal. Periksa layanan e-Rapor.".into()),
    }
}

async fn request_policy(State(state): StateRef, request: Request, next: Next) -> Response {
    let headers = request.headers();
    let host = headers.get(header::HOST).and_then(|host| host.to_str().ok());
    if host != Some(state.host.as_str()) && !state.proxy_host.as_deref().is_some_and(|proxy| host == Some(proxy)) {
        return StatusCode::FORBIDDEN.into_response();
    }
    if request.uri().path().starts_with("/api/") {
        let token = headers
            .get(header::AUTHORIZATION)
            .and_then(|value| value.to_str().ok())
            .and_then(|value| value.strip_prefix("Bearer "));
        if !token.is_some_and(|token| bool::from(token.as_bytes().ct_eq(state.access_code.as_bytes()))) {
            return (StatusCode::UNAUTHORIZED, "Kode akses tidak cocok.").into_response();
        }
    }
    let mut response = next.run(request).await;
    let headers = response.headers_mut();
    headers.insert(header::CACHE_CONTROL, HeaderValue::from_static("no-store"));
    headers.insert(header::X_CONTENT_TYPE_OPTIONS, HeaderValue::from_static("nosniff"));
    headers.insert(header::REFERRER_POLICY, HeaderValue::from_static("no-referrer"));
    headers.insert(header::CONTENT_SECURITY_POLICY, HeaderValue::from_static(
        "default-src 'none'; script-src 'self'; style-src 'self'; connect-src 'self'; base-uri 'none'; frame-ancestors 'none'; form-action 'none'",
    ));
    response
}

async fn run() -> Result<(), String> {
    let mut root = PathBuf::from(r"C:\newappraporsmp2025");
    let mut check = false;
    let mut port = PORT;
    let mut proxy_host = None;
    let mut args = env::args_os().skip(1);
    while let Some(arg) = args.next() {
        match arg.to_str() {
            Some("--check") => check = true,
            Some("--install-dir") => root = args.next().map(PathBuf::from)
                .ok_or("Isi lokasi setelah --install-dir.")?,
            Some("--port") => port = args.next().and_then(|arg| arg.to_str()?.parse::<u16>().ok())
                .filter(|port| *port != 0).ok_or("Isi --port dengan angka 1–65535.")?,
            Some("--tailscale-host") => {
                let value = args.next().and_then(|arg| arg.into_string().ok())
                    .ok_or("Isi --tailscale-host dengan nama perangkat Tailscale.")?;
                let authority: axum::http::uri::Authority = value.parse()
                    .map_err(|_| "Nama perangkat Tailscale tidak valid.")?;
                if !authority.host().ends_with(".ts.net") || authority.as_str().contains('@')
                    || authority.host().split('.').any(|label| label.is_empty()
                        || !label.bytes().all(|byte| byte.is_ascii_alphanumeric() || byte == b'-')) {
                    return Err("Gunakan hostname Tailscale *.ts.net dengan port jika diperlukan.".into());
                }
                proxy_host = Some(value);
            }
            _ => return Err("Gunakan --check, --install-dir, --port, atau --tailscale-host.".into()),
        }
    }
    let database = db::configuration(&root)?;
    let connection = db::connect(&database).await
        .map_err(|error| database_error(error).1.to_owned())?;
    student::verify(&connection, check).await?;
    if check {
        return Ok(());
    }
    drop(connection);
    let mut bytes = [0u8; 16];
    getrandom::fill(&mut bytes).map_err(|_| "Gagal membuat kode akses.")?;
    let access_code = Uuid::from_bytes(bytes).simple().to_string();
    let listener = tokio::net::TcpListener::bind((Ipv4Addr::LOCALHOST, port)).await
        .map_err(|error| format!("Gagal membuka port {port}. Tutup editor lama jika masih aktif. {error}"))?;
    let host = format!("127.0.0.1:{port}");
    println!("Buka http://{host}/ pada mesin ini.");
    if let Some(proxy) = &proxy_host {
        println!("Alamat Tailscale Serve  https://{proxy}/");
    }
    println!("Kode akses  {access_code}");
    println!("Tutup jendela ini untuk menghentikan editor.");
    let state = Arc::new(AppState { database, access_code, host, proxy_host });
    let router = Router::new()
        .route("/", get(|| async { Html(include_str!("index.html")) }))
        .route("/nilai-ekskul", get(|| async { Html(include_str!("grades.html")) }))
        .route("/grades.js", get(|| async { ([(header::CONTENT_TYPE, "text/javascript; charset=utf-8")], include_str!("grades.js")) }))
        .route("/style.css", get(|| async { ([(header::CONTENT_TYPE, "text/css; charset=utf-8")], include_str!("style.css")) }))
        .route("/app.js", get(|| async { ([(header::CONTENT_TYPE, "text/javascript; charset=utf-8")], include_str!("app.js")) }))
        .route("/api/session", get(|| async { StatusCode::NO_CONTENT }))
        .route("/api/fields", get(student::fields))
        .route("/api/search", post(student::list))
        .route("/api/student/{id}", get(student::detail).post(student::save))
        .route("/api/grades/semesters", get(grades::semesters))
        .route("/api/grades/{semester}", get(grades::clubs))
        .route("/api/grades/{semester}/{id}", get(grades::roster).post(grades::save)
            .layer(DefaultBodyLimit::max(2 * 1024 * 1024)))
        .layer(DefaultBodyLimit::max(128 * 1024))
        .layer(middleware::from_fn_with_state(state.clone(), request_policy))
        .with_state(state);
    axum::serve(listener, router).await.map_err(|error| error.to_string())
}

#[tokio::main]
async fn main() -> ExitCode {
    match run().await {
        Ok(()) => ExitCode::SUCCESS,
        Err(error) => {
            eprintln!("{error}");
            ExitCode::FAILURE
        }
    }
}
