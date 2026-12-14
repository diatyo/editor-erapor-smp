# Pilihan patch semester

Menu utama berada di **Paket Patch e-Rapor.cmd** pada folder induk. Jalankan dari mesin Windows yang menjalankan e-Rapor SMP 2025.2. Sebelum tindakan yang mengubah data operasional, cocokkan pratinjau dengan sekolah, semester, kelas, dan sasaran yang dipilih.

Mode baca saja dari folder paket

~~~cmd
"C:\newappraporsmp2025\php\php.exe" patch-semester\perbaiki-deskripsi.php "C:\newappraporsmp2025" --cek 20262
"C:\newappraporsmp2025\php\php.exe" patch-semester\bersihkan-ekskul.php "C:\newappraporsmp2025" 20262 --check
"C:\newappraporsmp2025\php\php.exe" patch-semester\rombel-ekskul\impor-ekskul.php "C:\newappraporsmp2025" 20262 --check
"C:\newappraporsmp2025\php\php.exe" patch-semester\detail-ekskul\impor-ekskul.php "C:\newappraporsmp2025" 20262 --check
~~~

### Koreksi data

- **Guru pengampu.** Masukkan nama rombel reguler dan nama mata pelajaran seperti yang tercatat di e-Rapor, lalu nama lengkap guru pengganti yang terdaftar aktif. Satu kali proses mengubah satu pembelajaran.
- **Keluarkan siswa.** Masukkan NISN dan cocokkan nama, rombel, serta jumlah nilai/deskripsi. Arsip mencakup keanggotaan, nilai akhir, dan deskripsi terkait pada semester yang dipilih. Bila ditemukan relasi lain yang perlu diperiksa, tindakan dihentikan. Biodata induk dan riwayat semester lain tetap tersimpan.
- **Pulihkan arsip.** Pilih semester dan NISN yang sama. Pratinjau menampilkan ID arsip dan nama siswa. Pemulihan berhenti jika keanggotaan atau nilai semester itu sudah dibuat kembali. Perapian tanda baca tetap berlaku pada deskripsi rapor saat disimpan.

Untuk melepas Ekskul V2, gunakan opsi `--uninstall` pada pemasang [Ekskul V2](../ekskul-v2/README.md). Untuk melepas aturan perapian titik gunakan `--lepas` pada `perbaiki-deskripsi.php`. Deskripsi yang sudah dirapikan tetap tersimpan.

Paket berisi alat yang dapat digunakan lintas semester. Koreksi per siswa, guru, dan rombel ditentukan oleh operator saat dijalankan.

### Akses lewat domain dan IP

Pilih **12. Atur URL e-Rapor untuk domain dan IP**. Masukkan URL domain HTTPS dan URL IP beserta port Apache. Contoh `https://erapor.example.com/` dan `http://192.0.2.10:8534/`.

Installer mengatur `BASE` di `app/Config/Constants.php`, mengarahkan `baseURL` di `app/Config/App.php` ke `BASE`, serta mengomentari override `app.baseURL` yang aktif di `.env`. Permintaan lewat IP dan localhost memakai alamat HTTP yang dipilih. Host lain memakai domain HTTPS. Cadangan konfigurasi yang berubah tersimpan di folder `wwwroot/writable/base-url-*` yang ditampilkan installer.

Port IP harus bisa dijangkau dari jaringan yang memakai aplikasi. Verifikasi tautan login serta unduhan melalui domain dan IP masing-masing. Gunakan HTTPS untuk login dari jaringan publik.

Jika domain diproksi Cloudflare, gunakan **Caching → Cache Rules → Bypass cache** untuk unduhan yang namanya dipakai ulang. Ganti contoh hostname di bawah dengan domain aplikasi.

```text
(http.host eq "erapor.example.com" and
 (starts_with(http.request.uri.path, "/pdf/") or
  starts_with(http.request.uri.path, "/excel/Leger/")))
```

Verifikasi bahwa domain dan IP mengirim file yang sama setelah Generate. Respons `DYNAMIC` atau `BYPASS` menunjukkan permintaan itu dilayani tanpa salinan dari cache Cloudflare. [Panduan Cache Rules](https://developers.cloudflare.com/cache/how-to/cache-rules/create-dashboard/)

### Progres dan aktivitas guru

- **Menu 13** memasang [Pantau Aktivitas Guru](pantau-aktivitas/Petunjuk.txt). Dashboard admin memperbarui data setiap 10 detik saat tab terlihat. Status offline muncul setelah 60 detik tanpa sinyal aktivitas.
- **Menu 14** memasang [Progres Nilai Mapel Agama](progres-mapel-agama/Petunjuk.txt). Nilai rapor dibaca dari database e-Rapor pada semester yang sedang dipakai guru.
