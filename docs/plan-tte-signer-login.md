# Rencana: wajibkan penandatangan TTE login dengan akun yang ditentukan

Spesifikasi ini diberikan oleh pemilik produk pada 2026-12-14 dan menjadi
otoritas yang mengikat. Rencana di bawah hanya memecahnya menjadi tugas.

## Latar belakang

`element/tte/passphrase.php` saat ini sengaja tanpa login: penandatangan bukan
pengguna Moodle dan mencapainya lewat token sekali pakai yang kedaluwarsa
(default 7 hari, setelan `tokenexpirydays`, maksimal 5 percobaan).

Peraturan keamanan data BSrE mewajibkan penandatangan masuk ke akun lebih
dulu. Login kini wajib, dan akun yang berhak ditentukan per element: token
menjawab "element mana", akun menjawab "siapa". Link tetap dibagikan manual
oleh operator.

Akun penandatangan dibuat manual oleh admin. Fitur ini tidak dikaitkan dengan
custom profile field `NIK_NIP` — sudah dipertimbangkan dan ditolak.

## Batasan global

- Jangan ubah setelan global `showuseridentity`.
- Jangan sentuh alur passphrase ke BSrE; login adalah lapisan tambahan.
- Jangan ubah cara link dibagikan.
- Pertahankan penyamaran pesan error untuk token tidak valid
  (`passphrase.php` baris 46-53).
- Target Moodle 4.2; `$plugin->requires` tetap 2022112800.
- Isi string di `lang/en/` dan `lang/id/`.
- Jangan edit `C:\laragon\www\limasdiklat\mod\customcert` — itu hasil deploy.

## Tugas

### Tugas 1 — skema
Tambah kolom `userid` (int, 10, NOTNULL=false) ke `customcert_tte_signer` di
`db/install.xml`, langkah di `db/upgrade.php`, naikkan `$plugin->version`.
Nullable wajib: baris lama di produksi tidak punya akun.

### Tugas 2 — pencarian akun
`classes/signer_lookup.php`: cari akun dari email atau username, tolak dengan
alasan jelas untuk tidak ditemukan / suspended / terhapus / guest. Batasi laju
lewat `classes/rate_limiter.php` yang sudah ada.

### Tugas 3 — form element
`classes/element.php`: field teks + tombol `registerNoSubmitButton`, tanpa JS.
Yang disimpan `userid`, bukan teks. Gerbang sebenarnya di
`validate_form_elements()`. Kunci field setelah `status = 'verified'` dengan
`hardFreeze` + `setConstant`. Catat perubahan sebagai event Moodle.

### Tugas 4 — passphrase.php
`require_login()` + pemeriksaan `$USER->id` terhadap `userid`. Akun lain:
pesan tegas tanpa menyebut siapa penandatangannya, tidak mengurangi
`attempts`, tombol keluar yang kembali ke link ini. Catat sebagai event.

### Tugas 5 — preview.php
`require_login()` + pemeriksaan `userid` yang sama. Pertahankan 404 dan 429
serta `rate_limiter::allow_preview()`.

### Tugas 6 — privasi
`classes/privacy/provider.php`: plugin kini menyimpan `userid`.

### Tugas 7 — tes
Cakupan: validasi akun (ketemu, tidak ketemu, suspended, terhapus, guest);
yang tersimpan `userid`; akun penandatangan diterima dan akun lain ditolak;
akun lain tidak mengurangi `attempts`; baris lama `userid` NULL + verified
tetap sah; `preview.php` menolak akun salah; field terkunci setelah verifikasi.

### Tugas 8 — build
`tools/package-plugins.ps1` → zip ke `dist/`.
