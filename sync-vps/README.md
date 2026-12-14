# Sinkron kesiapan cetak rapor

Skrip membaca database e-Rapor SMP di VPS Windows, lalu memperbarui spreadsheet kesiapan cetak yang sudah memakai struktur **Beranda**, **Rekap kelas**, dan tab per rombel (`VII.1`, `VIII.1`, dan seterusnya). Spreadsheet tujuan harus memakai susunan kolom laporan kesiapan yang diharapkan skrip. Jika struktur atau daftar rombel berbeda, pratinjau berhenti sebelum menulis.

1. Aktifkan Google Sheets API, buat service account, lalu beri akses **Editor** pada spreadsheet tujuan. [Panduan Google](https://developers.google.com/workspace/guides/create-credentials#access_google_workspace_files_directly_with_a_service_account)
2. Jalankan **Siapkan Sinkron VPS.cmd** sebagai Administrator. Pada instalasi standar, folder kerja siap di `C:\ProgramData\eRapor-Sync`.
3. Isi `config.json` dengan NPSN, semester, dan ID spreadsheet tujuan milikmu. Tempatkan kunci service account di folder kerja sebagai `service-account.json`.
4. Jalankan **Aktifkan Sinkron VPS.cmd** sebagai Administrator. Pemasang memvalidasi koneksi dan struktur sheet, lalu membuat tugas Windows tiap menit.

Laporan mengikuti nilai, deskripsi, catatan wali kelas, absensi, kokurikuler, dan pemetaan rapor dari VPS. Waktu pemeriksaan terakhir tampil di **Beranda**. Simpan catatan manual pada tab tersendiri karena blok laporan kelas diperbarui oleh sinkronisasi.

Mode pratinjau `sync.php --cek` memeriksa tujuan tanpa menulis ke Google Sheets. Mode `sync.php --audit` memeriksa database lokal. Hasil terakhir tersimpan dalam `status-terakhir.txt` di folder kerja. Untuk menghentikan jadwal, nonaktifkan tugas `eRapor-Sinkron-Kelengkapan` lewat Task Scheduler.
