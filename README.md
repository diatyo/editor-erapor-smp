# Editor Data Siswa e-Rapor SMP

## Paket patch semester untuk Windows

Unduh [Paket Patch e-Rapor SMP Windows x64](https://github.com/diatyo/editor-erapor-smp/releases/download/paket-v1.0.0/Paket-Patch-eRapor-SMP-Windows-x64.zip). Ekstrak di mesin yang menjalankan e-Rapor, lalu jalankan **Paket Patch e-Rapor.cmd**.

| Menu | Fungsi |
| --- | --- |
| Pasang Ekskul V2 dan perbaikan titik deskripsi | Memasang halaman ekskul semua rombel untuk pembina dan admin, impor/ekspor Excel, perhitungan progres, serta perapian titik ganda pada deskripsi rapor. |
| Buka editor biodata dan nilai ekskul | Membuka editor web lokal dengan pencarian siswa, filter kelas, isian referensi, dan pengelolaan nilai ekskul. |
| Ambil rombel atau detail ekskul | Mengambil rombel dan anggota, atau mengambil bagian ekstrakurikuler dari Data Sekolah Dapodik. Tersedia pengecekan anggota per kelas reguler. |
| Bersihkan detail ekskul ganda | Menampilkan pratinjau, lalu membersihkan duplikat yang bisa dihapus dalam rombel yang sama. |
| Lindungi nama kepala sekolah | Mempertahankan nama bergelar pada referensi e-Rapor selama NIP yang sama masih menjabat. |
| Ganti guru pengampu | Mengubah satu pembelajaran utama dengan memilih semester, kelas, mapel, dan guru pengganti. |
| Keluarkan siswa atau pulihkan arsip | Mencari satu siswa dengan NISN, lalu mengarsipkan atau memulihkan data rombel dan deskripsi/nilai terkait pada semester terpilih. |

Masukkan kode semester sesuai pilihan di e-Rapor, misalnya `20262` untuk 2026/2027 Genap. Saat beralih semester, jalankan menu **1** untuk memasang atau memperbarui patch dan merapikan deskripsi terlanjur tersimpan pada semester yang dipilih. Perapian deskripsi baru berjalan saat hasil generate disimpan. Angka nilai dan Tujuan Pembelajaran tetap utuh.

Impor Dapodik, pembersihan ekskul, penguncian nama kepala sekolah, pergantian pengampu, dan pengeluaran siswa dijalankan dari menu masing-masing. Impor ekskul memakai pengaturan Web Service e-Rapor. Detail Data Sekolah membutuhkan rombel ekskul yang sudah ada. Profil ekskul nonaktif opsional mengikuti [petunjuk Ekskul V2](ekskul-v2/README.md).

Folder instalasi bawaan `C:\newappraporsmp2025`. Jika berbeda, buka Command Prompt dari folder paket dan jalankan:

~~~cmd
"Paket Patch e-Rapor.cmd" "D:\lokasi\e-Rapor"
~~~

Paket memuat `editor-erapor.exe` untuk Windows x64. Gunakan kode akses dari jendela editor. Untuk mengakses editor dari PC lain, ikuti bagian Tailscale di bawah.

Sumber patch dan opsi pratinjau tersedia di [patch-semester](patch-semester/README.md).

## Patch tambahan di kode sumber

Unduh source ZIP dari menu **Code → Download ZIP**, lalu buka **Paket Patch e-Rapor.cmd** di instalasi Windows untuk memakai menu tambahan berikut.

| Menu | Fungsi |
| --- | --- |
| 12. Atur URL e-Rapor untuk domain dan IP | Menetapkan `BASE` sesuai alamat yang dipakai agar tautan aplikasi dan unduhan menuju domain HTTPS atau IP yang dikonfigurasi. |
| 13. Pasang pemantauan aktivitas guru | Menampilkan status aktif dan halaman terakhir guru melalui **Data Pengguna → Pantau Aktivitas Guru**. |
| 14. Perbaiki progres nilai mapel agama | Menghitung penilaian berdasarkan peserta mapel yang sesuai pada rombel dan semester guru. |

[Petunjuk pengaturan BASE dan cache unduhan](patch-semester/README.md#akses-lewat-domain-dan-ip) dan [sinkronisasi kesiapan cetak ke Google Sheets](sync-vps/README.md) tersedia di repo ini.

## Editor biodata

Editor web lokal untuk e-Rapor SMP 2025.2. Daftar siswa muncul setelah kode akses dimasukkan. Pilih siswa dari daftar berhalaman atau cari berdasarkan nama, NIS, dan NISN. Nama kelas reguler ditampilkan dari semester terbaru yang memiliki data kelas dan bisa dipakai sebagai filter.

Formulir memuat 27 kolom sesuai Detail Data Siswa, mulai dari identitas dan penerimaan sekolah hingga keluarga, wali, ijazah, transkrip, dan tanggal lulus.

Agama memakai pilihan 01–07 dari [Formulir Peserta Didik](https://sman2slawi.sch.id/storage/2025/06/Rilis-PRESTASI-Pengumuman-dan-Ketentuan-Daftar-Ulang.pdf#page=7). Variasi ejaan lama seperti Buddha, Katolik, dan Konghucu ditampilkan dengan label rujukan tanpa mengubah nilai tersimpan. Status dalam keluarga serta pekerjaan ayah, ibu, dan wali menggabungkan nilai yang sudah dipakai di database e-Rapor dengan pilihan bawaan.

## Menjalankan di Windows

Unduh paket patch Windows x64 di atas. Paket ini sudah berisi editor-erapor.exe. Untuk build sendiri, gunakan arsip kode sumber dari menu Code.

1. Pastikan layanan database e-Rapor aktif di mesin yang akan diedit.
2. Ekstrak ZIP dan jalankan **Buka Editor.cmd**. Di VPS Windows, lakukan ini dari sesi Remote Desktop.
3. Buka http://127.0.0.1:8765/ di browser pada mesin yang sama. Salin kode akses dari jendela program.
4. Pilih siswa dari daftar, cocokkan NIS atau NISN, lalu simpan kolom yang perlu dikoreksi. Muat ulang **Detail Data Siswa** di e-Rapor untuk melihat hasilnya.
5. Tutup jendela program setelah selesai. Kode akses berubah setiap kali editor dijalankan.

Editor menemukan instalasi di **C:\newappraporsmp2025** secara default. Jika lokasinya berbeda, buka PowerShell di folder hasil ekstrak dan jalankan perintah berikut.

~~~powershell
.\editor-erapor.exe --install-dir 'D:\newappraporsmp2025'
~~~

Tambahkan **--check** untuk memeriksa koneksi, metadata, keunikan ID, dan hak edit tanpa menjalankan server web atau mengubah data.

Tutup editor versi sebelumnya sebelum menjalankan versi ini. Jika port 8765 dipakai program lain, jalankan **editor-erapor.exe --port 8766** dan buka alamat yang ditampilkan program.

## Penyimpanan dan Dapodik

- Perubahan berlaku pada database e-Rapor di mesin tempat editor dijalankan. Jika e-Rapor terpasang juga di PC lain, masing-masing memakai database sendiri.
- Editor hanya menyimpan kolom yang diubah. Perubahan di kedua tabel profil disimpan dalam satu transaksi. Formulir meminta data dimuat ulang jika salah satu baris profil sudah berubah sejak dibuka.
- Tarik Data Dapodik yang dilakukan kemudian masih bisa menimpa kolom profil yang ditulis ulang oleh e-Rapor. Editor menghindari kebutuhan menarik ulang data hanya untuk koreksi nama orang tua. Koreksi di editor tidak dikirim ke Dapodik.
- Secara default, editor tersedia di loopback **127.0.0.1**. Pengaturan Tailscale di bawah ini menyediakan akses HTTPS privat dari PC lain.
- Program membaca pengaturan koneksi dari konfigurasi e-Rapor melalui PHP bawaan saat mulai. Kode akses tetap di memori browser setelah dimasukkan. Data siswa dan kredensial database tidak disimpan ke file editor.

## Akses dari PC lain dengan Tailscale

1. Pastikan Windows Server dan PC pemakai terhubung ke jaringan Tailscale yang sama. Tutup editor versi sebelumnya.
2. Ekstrak ZIP ke folder baru. Dari PowerShell Administrator di Windows Server, masuk ke folder itu lalu jalankan:

~~~powershell
& '.\Buka Editor Tailscale.ps1'
~~~

Jika PowerShell memblokir skrip unduhan, periksa isi skrip dan status kebijakan Windows sebelum menjalankannya. Alternatifnya, jalankan pengaturan berikut secara langsung dari PowerShell Administrator:

~~~powershell
$ts = 'C:\Program Files\Tailscale\tailscale.exe'
$dns = ((& $ts status --json | ConvertFrom-Json).Self.DNSName).TrimEnd('.')
& $ts serve --bg --https=8765 http://127.0.0.1:8765
.\editor-erapor.exe --tailscale-host ("{0}:8765" -f $dns)
~~~

3. Jika Tailscale meminta aktivasi HTTPS, selesaikan melalui tautan yang diberikan, lalu jalankan ulang skrip. Jangan gunakan Tailscale Funnel untuk port editor.
4. Salin URL HTTPS dan kode akses yang tampil. Buka URL itu di PC lain yang terhubung ke Tailscale.
5. Sesi RDP boleh diputus dengan **Disconnect**. Biarkan editor berjalan. Jika server restart atau pengguna server keluar dengan **Sign out**, jalankan editor lagi untuk mendapatkan kode akses baru.

Editor tetap menerima koneksi HTTP backend melalui loopback. Tailscale Serve menangani HTTPS privat di port 8765. Untuk melepas konfigurasi Tailscale Serve yang dibuat khusus editor, jalankan **tailscale serve --https=8765 off**.

## Input Ekskul Semua Rombel

Tambahan untuk halaman guru e-Rapor SMP 2025.2 di Windows. Pilih satu ekskul untuk menampilkan semua rombel, mengisi nilai langsung, atau mengunduh dan mengimpor satu file Excel. Pratinjau impor bisa diperiksa sebelum menyimpan.

Unduh [paket Ekskul V2 untuk Windows](https://github.com/diatyo/editor-erapor-smp/releases/download/ekskul-v2.2.0/Input-Nilai-Ekskul-V2-Windows.zip) atau ikuti [petunjuk pemasangan dari sumber](ekskul-v2/README.md). Setelah pemasangan, pembina membuka `/input_nilai_ekskul_v2` dan admin dapat mengelola nilai ekskul lintas pembina dari `/input_nilai_ekskul_admin`.

## Membangun editor dari sumber

Gunakan Rust 1.100.1 atau yang lebih baru. Pada Windows dengan toolchain Rust MSVC, instal C++ Build Tools. Jalankan perintah berikut dari folder sumber.

~~~powershell
cargo build --release --locked
~~~

Hasil kompilasi ada di **target\release\editor-erapor.exe**.
