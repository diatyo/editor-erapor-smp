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
