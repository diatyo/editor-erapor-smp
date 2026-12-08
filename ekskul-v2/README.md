# Input Ekskul Semua Rombel

Tambahan untuk e-Rapor SMP 2025.2 di Windows. Buka **/input_nilai_ekskul_v2** pada alamat e-Rapor yang sama dan login sebagai pembina seperti biasa. Tombol **Input Ekskul Semua Rombel** juga tersedia di halaman Input Nilai Ekskul lama.

## Memasang

1. Ekstrak ZIP pada mesin Windows yang menjalankan e-Rapor.
2. Jalankan **Pasang Ekskul V2.cmd**. Jika instalasi berada di folder lain, gunakan perintah berikut dari Command Prompt di folder paket.

~~~cmd
"Pasang Ekskul V2.cmd" "D:\lokasi\e-Rapor"
~~~

3. Jika PHP e-Rapor memakai OPcache dengan pemeriksaan perubahan file nonaktif, restart layanan web e-Rapor setelah pemasangan atau pelepasan.
4. Buka halaman **/input_nilai_ekskul_v2** dan pilih ekskul. Seluruh rombel yang dikembalikan e-Rapor dimuat dalam satu tabel.

## Unduh dan impor nilai

1. Setelah memilih ekskul, klik **Unduh format impor**. Satu file `.xlsx` memuat anggota dari seluruh rombel, termasuk nilai yang sudah tersimpan.
2. Isi kolom **Predikat** dan **Deskripsi**. Pilihan predikat mengikuti e-Rapor. Pertahankan susunan kolom dan ID di file.
3. Pada ekskul dan semester yang sama, klik **Impor nilai** lalu pilih file hasil edit. Baris yang diperbarui ditandai pada tabel. Jika ada kesalahan, perbaiki baris yang disebutkan dan unggah ulang.
4. Periksa tabel lalu klik **Simpan perubahan**. Baris nilai yang dikosongkan dilewati. Jika nilai sudah berubah sejak format diunduh, gunakan format baru untuk menghindari tertimpa.

Predikat dan deskripsi juga dapat diedit langsung di tabel.

## Input sebagai admin

Login sebagai Admin e-Rapor pada sekolah dan semester yang dituju. Klik **Input Nilai Ekskul · Admin** di Dashboard, atau buka `/input_nilai_ekskul_admin`. Pilih ekskul untuk melihat anggota lintas rombel, mengisi nilai langsung, atau meninjau hasil impor Excel sebelum menyimpan.

Rombel nonaktif tersedia untuk diperiksa. Halaman menampilkan keterangan jika detail rombel belum lengkap. Penyimpanan admin dibatalkan untuk seluruh perubahan dalam satu permintaan jika anggota atau nilai terkait sudah berubah.

## Menyembunyikan pilihan rombel ekskul

Jika diperlukan, buat `wwwroot/writable/ekskul-v2-nonaktif.json` di server e-Rapor. Masukkan nama semester seperti yang tampil di halaman guru dan ID rombel ekskul yang sudah diverifikasi. Gunakan pengaturan ini untuk menyembunyikan rombel dari dropdown halaman per rombel dan Semua Rombel pada semester tersebut.

```json
{
  "semester": "2026/2027 Ganjil",
  "nonaktif": ["11111111-1111-4111-8111-111111111111"]
}
```

UUID di atas adalah contoh. Data rombel, anggota, dan nilai tetap tersimpan di e-Rapor. Untuk menampilkan seluruh pilihan lagi, ubah nama file konfigurasi menjadi `ekskul-v2-nonaktif.json.off` dan muat ulang halaman.

Jika profil terpasang, dashboard guru menghitung progres dari peserta ekskul aktif dan menampilkan jumlah peserta yang sudah diberi predikat. Penyimpanan guru memakai formulir dan sesi e-Rapor bawaan. Jika simpan terhenti, halaman melaporkan jumlah perubahan yang sudah dikonfirmasi dan pesan dari e-Rapor jika tersedia.

Pemasang menyimpan salinan **public/index.php** dan **app/Config/Events.php** di **writable**, lalu menambahkan pemanggil dan event untuk halaman ekskul. Untuk melepas integrasi, jalankan:

~~~cmd
"Pasang Ekskul V2.cmd" "C:\newappraporsmp2025" --uninstall
~~~
