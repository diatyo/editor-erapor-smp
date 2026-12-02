use std::{path::Path, process::Command, time::Duration};

use serde::Deserialize;
use tokio_postgres::{Client, Config, NoTls};

#[derive(Deserialize)]
struct Settings {
    host: String,
    port: u16,
    database: String,
    user: String,
    password: String,
}

pub fn configuration(root: &Path) -> Result<Config, &'static str> {
    let result = Command::new(root.join("php").join("php.exe"))
        .args(["-d", "display_errors=0", "-d", "log_errors=0"])
        .args(["-r", include_str!("connection.php"), "--"])
        .arg(root)
        .output()
        .map_err(|_| "PHP bawaan e-Rapor tidak dapat dijalankan. Periksa folder instalasi.")?;
    if !result.status.success() {
        return Err("Konfigurasi e-Rapor gagal dibaca melalui PHP bawaan.");
    }
    let settings: Settings = serde_json::from_slice(&result.stdout)
        .map_err(|_| "Konfigurasi database e-Rapor tidak dapat dibaca.")?;
    if !matches!(settings.host.as_str(), "localhost" | "127.0.0.1" | "::1") {
        return Err("Editor memerlukan PostgreSQL pada mesin yang sama.");
    }
    let mut config = Config::new();
    config
        .host(&settings.host)
        .port(settings.port)
        .dbname(&settings.database)
        .user(&settings.user)
        .password(&settings.password)
        .connect_timeout(Duration::from_secs(3))
        .options("-c statement_timeout=5000 -c lock_timeout=3000 -c DateStyle=ISO,YMD");
    Ok(config)
}

pub async fn connect(config: &Config) -> Result<Client, tokio_postgres::Error> {
    let (client, connection) = config.connect(NoTls).await?;
    tokio::spawn(async move {
        let _ = connection.await;
    });
    Ok(client)
}
