# Spec: hentikan penyimpanan passphrase, pindahkan penandatanganan ke penandatangan

> Ditulis oleh pemilik produk, 2026-12-15. Ini dokumen otoritas; rencana di
> `superpowers/plans/2026-12-15-tte-signer-driven-signing.md` berargumen dari sini.

## Tempat kerja

Repo: `C:\laragon\www\moodlePlugin`. Sumber: `mod_customcert_moodle42_2023042419\customcert\`.
JANGAN edit `C:\laragon\www\limasdiklat\mod\customcert` — itu hasil deploy.
Build dengan `tools/package-plugins.ps1` → zip ke `dist/`.
Moodle 4.2, batas bawah `requires` tetap 4.1. Isi string di `lang/en/` DAN `lang/id/`.

Pekerjaan sebelumnya (ikatan akun penandatangan + wajib login) SUDAH selesai dan
masih terpakai — jangan dibongkar. Lihat `docs/plan-tte-signer-login.md`.

## Ketentuan yang harus dipenuhi

BSrE melarang "mengaplikasikan/menerapkan mekanisme penyimpanan passphrase pada
aplikasi/database/session"

Artinya passphrase hanya boleh hidup di memori, di dalam request yang dipicu oleh
orang yang mengetiknya. Tidak di database, tidak di `$SESSION`, tidak di MUC/cache,
tidak di file, tidak di log.

## Kenapa ini membalik arsitektur

Sekarang penandatanganan dipicu **oleh peserta**: saat peserta membuka
sertifikatnya, `classes/template.php:383` memanggil `get_signed_certificate()`
(baris 490), yang mengambil passphrase tersimpan lewat
`signer_store::get_passphrase()` (dipakai di `element/tte/classes/element.php:651`)
lalu mengirim PDF ke BSrE.

Tanpa passphrase tersimpan, peserta tidak bisa lagi memicu penandatanganan.
**Penandatanganan harus dipicu oleh penandatangan.**

## Yang harus dibangun

### 1. Buang seluruh penyimpanan passphrase

- Hapus kolom `passphrase` dari `customcert_tte_signer` (`db/install.xml` +
  langkah `db/upgrade.php` + naikkan `version.php`).
- Hapus dari `classes/signer_store.php`: `store_verified_passphrase()`,
  `get_passphrase()`, `passphrase_expiry()`, `has_expired()`, `expire()`, dan
  konstanta/status `STATUS_EXPIRED` beserta setelan masa berlaku passphrase.
- Hapus `expire.php` dan tautannya di panel status form element.
- Hapus langkah migrasi passphrase di `db/upgrade.php:70`.
- Periksa `db/caches.php`: saat ini hanya berisi penghitung laju (`previewrate`,
  `lookuprate`) — itu aman, biarkan. Pastikan tidak ada cache baru yang menyentuh
  passphrase.

Baris signer tetap ada; yang tersisa hanya ikatan akun (`userid`), NIK, token,
dan jejak percobaan.

### 2. Peserta: sertifikat ber-watermark sampai ditandatangani

Ubah `get_signed_certificate()` di `classes/template.php` sehingga **tidak pernah
lagi memanggil BSrE**. Logika barunya:

- Kalau ada file tertandatangani **lengkap** di `signed_store` → sajikan itu.
- Kalau belum → sajikan PDF hasil render + watermark. Tanpa panggilan API,
  tanpa `signature_log::record_failed()`.

Ini penting: kalau panggilan API dibiarkan, setiap peserta yang membuka
sertifikatnya akan menghasilkan satu baris gagal di `signature_log` — log akan
banjir.

**Watermark (pilihan C):** `\pdf extends TCPDF`, dan `StartTransform()`,
`Rotate()`, `setAlpha()`, `StopTransform()` tersedia. Pada setiap halaman:

- Teks "PREVIEW" besar melintang diagonal (sekitar -32 derajat), abu/merah
  transparan (alpha +-0.20), di tengah halaman.
- Pita penuh di tepi bawah halaman, latar merah teks putih:
  **"BELUM DITANDATANGANI SECARA ELEKTRONIK — DOKUMEN INI BUKAN SERTIFIKAT SAH"**

Watermark berlaku juga untuk dokumen yang **baru ditandatangani sebagian** —
belum lengkap berarti belum sah.

Catatan: versi PREVIEW tidak punya QR code sama sekali, karena QR distempel oleh
BSrE. Itu disengaja; jangan menggambar QR tiruan.

Pastikan semua jalur unduh peserta ikut terpengaruh, termasuk
`download_all_certificates.php`, `my_certificates.php`, dan `view.php`.
Pratinjau template oleh perancang (`$preview = true`) tetap seperti sekarang.

### 3. Halaman sesi penandatanganan (inti pekerjaan ini)

**[KEPUTUSAN SAYA]** Satu halaman terpusat, lintas kegiatan, bukan per kegiatan.
Alasan: seorang pejabat menandatangani untuk banyak diklat; memaksanya berburu
satu per satu adalah hal yang membuat sesi penandatanganan tidak pernah terjadi.
Sediakan penyaring per kegiatan di halaman itu.

Alur:

1. Penandatangan login (ikatan akun sudah ada dari pekerjaan sebelumnya).
2. Buka halaman sesi. Lihat daftar sertifikat yang menunggu tanda tangannya,
   dengan jumlah dan penyaring per kegiatan.
3. Ketik passphrase **satu kali**.
4. Verifikasi dulu dengan `api_client::verify_passphrase($nik, $passphrase)` yang
   sudah ada, SEBELUM loop dimulai — supaya passphrase salah tidak menghanguskan
   seluruh antrian. Passphrase yang ditolak tetap menghitung jatah
   `signer_store::MAX_ATTEMPTS`.
5. **Loop dikemudikan browser:** passphrase disimpan di memori JavaScript,
   lalu untuk setiap sertifikat dikirim satu request AJAX yang membawa passphrase
   itu. Server menandatangani satu sertifikat, menyimpan hasilnya, lalu lupa.
   Tampilkan kemajuan (misal "47 dari 312").
6. Selesai → hapus passphrase dari memori JS, tampilkan ringkasan berhasil/gagal.

**[KEPUTUSAN SAYA]** Satu sertifikat per request, bukan satu request panjang untuk
semua. Alasan: batch 300 sertifikat x satu panggilan API akan menabrak batas waktu
PHP/web server, dan memecahnya lintas request mengharuskan passphrase bertahan
antar-request — persis yang dilarang. Loop di browser menyelesaikan keduanya.

Konsekuensi yang harus dijelaskan di antarmuka: **tab harus tetap terbuka** sampai
selesai. Kalau tertutup di tengah jalan, yang sudah ditandatangani tetap tersimpan
dan sisanya kembali masuk antrian.

Aturan keamanan di jalur ini:

- Wajib HTTPS. Tolak jika `$CFG->wwwroot` bukan https pada site produksi.
- Passphrase TIDAK BOLEH masuk ke log Moodle, pesan exception, `debugging()`,
  atau kolom `lastfailure` (kolom itu sudah benar: hanya menyimpan kode galat).
- Request penandatanganan hanya boleh diterima dari akun yang terikat pada
  element itu, lewat `signer_store::user_may_open()` yang sudah ada. Sertakan
  `sesskey`.

### 4. Antrian: siapa menandatangani apa

Antrian seorang penandatangan = baris `customcert_issues` pada kegiatan yang
template-nya memuat element TTE yang terikat ke akunnya, DAN yang belum ada baris
`customcert_tte_signature` berstatus tertandatangani untuk element itu.

**Urutan wajib dipatuhi.** Tanda tangan bertumpuk — penandatangan kedua
menandatangani dokumen hasil penandatangan pertama. Jadi sebuah sertifikat baru
masuk antrian penandatangan ke-N kalau semua `signorder` sebelumnya sudah
tertandatangani. Tabel `customcert_tte_signature` sudah menyimpan `issueid`,
`elementid`, `signorder`, dan `status`, jadi kemajuan sudah bisa dilacak dari sana.

### 5. Simpan dokumen yang baru tertandatangani sebagian

Ini konsekuensi paksa, bukan pilihan desain. Sekarang `template.php:533` sengaja
menolak menyimpan dokumen yang belum lengkap ("Only a fully signed certificate is
kept"). Dengan penandatanganan yang digerakkan pejabat, penandatangan pertama bisa
bekerja hari ini dan yang kedua besok — dokumen antara HARUS bertahan.

Ubah `signed_store` supaya bisa menyimpan dokumen setengah jalan, dan bedakan
dengan jelas antara **tertandatangani sebagian** dan **lengkap**. Hanya yang
lengkap yang disajikan tanpa watermark ke peserta. Jangan pakai keberadaan file
sebagai penanda "sudah sah" lagi — sandarkan pada baris `customcert_tte_signature`.

Untuk penandatangan pertama, dokumen dirender segar dengan
`generate_pdf(false, $userid, true)` yang sudah mengembalikan bytes
(`classes/template.php:273`). Untuk penandatangan berikutnya, ambil dokumen
sebagian dari `signed_store`, jangan render ulang — merender ulang akan membuang
tanda tangan sebelumnya.

### 6. Link/token: pertahankan, ubah fungsinya

**[KEPUTUSAN SAYA]** Tujuan asli token adalah mengumpulkan passphrase di muka,
dan tujuan itu sudah tidak ada. Tapi link tetap diminta dipertahankan, jadi
ubah perannya: link menjadi **pintu masuk ke antrian** untuk element tertentu —
bukan lagi halaman pengumpul passphrase.

`passphrase.php` tetap ada sebagai halaman sesi untuk satu element, dengan
`require_login()` dan pemeriksaan akun yang sudah terpasang. Yang berubah: setelah
passphrase diverifikasi, dia TIDAK disimpan — langsung masuk loop penandatanganan.

`preview.php` tetap seperti sekarang; justru makin berguna, karena penandatangan
perlu melihat apa yang akan dia tandatangani. Pertahankan 404, 429, dan
`rate_limiter::allow_preview()`.

### 7. Notifikasi

**[KEPUTUSAN SAYA]** Tanpa ini, jeda PREVIEW bisa berlangsung tanpa batas karena
pejabat tidak tahu ada yang menunggu.

Tambahkan scheduled task yang mengirim pesan Moodle (message API, bukan `mail()`)
ke setiap penandatangan yang punya antrian, berisi jumlah dan tautan ke halaman
sesi. Default sekali sehari, bisa diatur. Jangan kirim kalau antriannya kosong.

### 8. Privasi

Perbarui `classes/privacy/provider.php`: kolom `passphrase` hilang, dan ada
dokumen tertandatangani sebagian yang kini tersimpan.

### 9. Tes

Sudah ada: `signer_store_test.php`, `element_test.php`, `api_client_test.php`,
`rate_limiter_test.php`, `signature_log_test.php`, `signer_access_test.php`,
`signer_binding_test.php`, `signer_lookup_test.php`.

Tambahkan cakupan untuk:

- passphrase tidak pernah tertulis ke DB, session, atau cache — uji eksplisit
- peserta membuka sertifikat belum lengkap → dapat PDF ber-watermark, dan
  TIDAK ada panggilan API serta tidak ada baris gagal di `signature_log`
- peserta membuka sertifikat lengkap → dapat file BSrE tanpa watermark
- antrian hanya memuat sertifikat yang `signorder` sebelumnya sudah selesai
- penandatangan kedua menandatangani dokumen sebagian, bukan hasil render ulang
- passphrase salah menghitung jatah percobaan dan menghentikan sesi sebelum loop
- akun yang tidak terikat tidak bisa memicu request penandatanganan
- tab tertutup di tengah: yang sudah ditandatangani tetap tersimpan, sisanya
  kembali ke antrian

### 10. Tunda email sampai sertifikat sah

Masalahnya: `classes/task/email_certificate_task.php:121` memanggil
`generate_pdf(false, $user->id, true)` lalu melampirkan hasilnya. Dengan alur baru,
saat email itu terkirim belum ada tanda tangan sama sekali — jadi peserta akan
menerima PDF ber-watermark PREVIEW lewat email dan tidak pernah menerima versi
sahnya secara otomatis.

Di produksi ini mesinnya aktif: 243 dari 269 aktivitas punya `emailstudents = 1`,
dan sudah ada 19.205 baris `customcert_issues` dengan `emailed = 1`.

Perhatikan juga `issue_certificates_task.php:199-203`: karena
`customcert/useadhoc = 0` di site ini, email dijalankan **inline** dengan
`$task->execute()` di dalam cron, bukan sebagai adhoc task.

Yang harus dikerjakan:

- **Tahan email untuk sertifikat yang memuat element TTE.** Jangan kirim saat
  issue dibuat. Kirim setelah sertifikat selesai ditandatangani **lengkap**,
  dipicu dari sesi penandatanganan (antrikan `email_certificate_task` sebagai
  adhoc task untuk issue itu).
- **Jaga di dalam `email_certificate_task` juga**, bukan hanya di pemanggilnya:
  kalau sertifikat punya element TTE dan belum tertandatangani lengkap, task itu
  harus menolak mengirim dan tidak menandai `emailed`. Ini pertahanan berlapis,
  karena cron masih bisa memanggilnya.
- **JANGAN ubah perilaku untuk sertifikat tanpa element TTE.** Mayoritas aktivitas
  di site ini tidak memakai TTE; kalau penahanan diterapkan menyeluruh, email
  mereka akan berhenti selamanya. Penahanan hanya berlaku bila template-nya memuat
  element TTE.
- **Jangan kirim ulang tumpukan lama.** Baris yang sudah `emailed = 1` tidak boleh
  dikirimi lagi oleh perubahan ini.
- Aturan yang sama berlaku untuk email ke pengajar dan `emailothers` — mereka juga
  tidak boleh menerima PREVIEW.
- Peserta tetap bisa mengunduh PREVIEW sendiri dari halaman aktivitas kapan saja.
  Yang ditunda hanya email, bukan aksesnya.

## Batasan

- Jangan menambah cara apa pun untuk menyimpan atau menitipkan passphrase,
  termasuk "sementara", terenkripsi, atau dengan masa berlaku pendek. Ini inti
  ketentuannya.
- Jangan mengaitkan apa pun ke custom profile field `NIK_NIP`.
- Jangan ubah alur permintaan ke BSrE (`api_client::sign_pdf`) itu sendiri.
- Pertahankan pesan galat seragam untuk token tidak valid.
