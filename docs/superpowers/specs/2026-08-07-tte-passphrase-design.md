# Desain: Passphrase TTE diisi pimpinan lewat link tanpa login

Tanggal: 2026-08-07
Komponen: `customcertelement_tte` (Moodle 4.2, mod_customcert)

## Masalah

Elemen TTE sekarang meminta perancang template mengetik passphrase penandatangan
langsung di form elemen. Ada tiga persoalan:

1. Passphrase milik pimpinan, tapi yang mengetiknya perancang template. Rahasia
   pimpinan harus melewati orang lain.
2. Passphrase tersimpan sebagai teks polos di `customcert_elements.data` (JSON).
   Kolom itu disalin apa adanya oleh `load_template.php`, jadi passphrase ikut
   tercopy ke template lain tanpa sepengetahuan siapa pun.
3. Passphrase salah baru ketahuan saat peserta pertama mengunduh sertifikat dan
   proses penandatanganan gagal.

Selain itu, penanda posisi TTE di designer masih berupa teks panjang, padahal
tanda tangan yang tampil di PDF berbentuk kotak QR.

## Keputusan

| Keputusan | Pilihan | Alasan |
|---|---|---|
| Cakupan passphrase | Per elemen, tabel terpisah | Keluar dari kolom `data` sehingga tidak ikut tercopy `load_template`; pimpinan menyetujui tiap template secara eksplisit |
| Arti "verified" | Uji tanda tangan PDF dummy ke `/api/sign/pdf` | Tidak butuh endpoint baru dari pihak TTE; kredensial salah ketahuan saat itu juga |
| Model link | Token acak, kedaluwarsa, sekali pakai | Link yang bocor punya masa hidup terbatas dan mati setelah dipakai |
| Posisi QR | Layanan TTE yang menentukan | Belum ada kepastian API menerima koordinat; kotak di designer jadi penanda visual |
| Tempat mengisi | Halaman sendiri di perangkat pimpinan | Passphrase tidak pernah melewati komputer perancang template |
| Tempat indikator | Form elemen TTE saja | Nol tambalan core baru; core `mod_customcert` sudah ditambal di `template.php` dan tiap tambalan harus dijahit ulang saat upgrade |

## Model data

NIK, `tampilan`, `width`, `height` tetap di `customcert_elements.data` — itu
wewenang perancang template. Hanya passphrase yang pindah.

Tabel baru `customcert_tte_signer`, satu baris per elemen TTE:

| Kolom | Tipe | Keterangan |
|---|---|---|
| `id` | int(10), sequence | PK |
| `elementid` | int(10), not null | menunjuk `customcert_elements.id` |
| `passphrase` | text, null | terenkripsi `\core\encryption::encrypt()`; null selama belum terverifikasi |
| `status` | char(20), not null, default `pending` | `pending` atau `verified` |
| `token` | char(64), null | 64 karakter heksadesimal dari `random_bytes(32)`; dinolkan setelah verifikasi berhasil |
| `tokenexpiry` | int(10), null | epoch batas berlaku token |
| `attempts` | int(4), not null, default 0 | jumlah percobaan passphrase yang gagal |
| `timeverified` | int(10), null | epoch saat verifikasi berhasil |
| `timecreated` | int(10), not null | |
| `timemodified` | int(10), not null | |

Indeks: unique pada `elementid`, unique pada `token`, foreign key
`elementid` → `customcert_elements.id`.

Batas percobaan gagal: 5, sebagai konstanta kelas `signer_store::MAX_ATTEMPTS`.
Tidak dijadikan setting — belum ada kebutuhan mengubahnya.

## Alur

1. Perancang menyimpan elemen TTE. Plugin membuat baris `customcert_tte_signer`
   berstatus `pending` dengan token baru dan `tokenexpiry = time() + (hari dari
   settings × 86400)`.
2. Perancang menyalin link dari panel status, mengirimkannya ke pimpinan lewat
   jalur di luar sistem (WhatsApp, email). Pengiriman tidak diotomatiskan.
3. Pimpinan membuka `element/tte/passphrase.php?token=…` tanpa login.
4. Pimpinan mengisi passphrase dan menekan *Verifikasi & Simpan*. Plugin:
   a. Membuat PDF dummy satu halaman lewat `\pdf` (`$CFG->libdir/pdflib.php`).
   b. Memanggil `api_client::sign_pdf()` dengan NIK elemen, passphrase yang
      baru diisi, dan `tampilan = invisible`.
   c. Berhasil (PDF tertandatangani kembali tanpa lempar exception) →
      passphrase dienkripsi dan disimpan, `status = verified`,
      `timeverified = time()`, `token = null`. Link mati.
   d. Gagal → tidak ada yang disimpan, `attempts++`, pimpinan boleh mencoba
      lagi selama `attempts < MAX_ATTEMPTS` dan token belum kedaluwarsa.
5. Saat sertifikat digenerate, `element::get_signer_info()` membaca NIK dan
   `tampilan` dari `data`, lalu mendekripsi passphrase dari tabel.

## Aturan pembatalan

- **NIK diubah.** `save_unique_data()` membandingkan NIK baru dengan yang
  tersimpan. Kalau berbeda, passphrase dihapus, `status` kembali `pending`,
  token baru dibuat. Passphrase lama milik NIK lama, jadi tidak boleh dipakai.
- **Elemen dihapus.** Override `element::delete()` untuk menghapus baris
  `customcert_tte_signer` yang bersangkutan, supaya tidak ada passphrase yatim.
- **Buat ulang link.** Perancang menekan tombol *Buat ulang link*: token baru
  dibuat, `attempts` direset, token lama langsung tidak berlaku. Passphrase yang
  sudah terverifikasi tidak dihapus sampai pimpinan benar-benar mengirim yang
  baru — sertifikat tetap bisa terbit selama masa transisi.

## Keamanan halaman tanpa login

`element/tte/passphrase.php` mengikuti pola `mod/customcert/verify_certificate.php`:
tidak memanggil `require_login()`, memasang konteks sistem, dan diberi komentar
pengecualian codechecker.

- Token dicari dengan `$DB->get_record('customcert_tte_signer', ['token' => $token])`.
- Token tidak ada, kedaluwarsa, atau `attempts >= MAX_ATTEMPTS` → satu pesan
  generik yang identik untuk ketiganya, supaya tidak terungkap token mana yang
  pernah ada.
- NIK ditampilkan tersamar (empat digit awal dan akhir saja) sebagai konfirmasi
  bagi pimpinan bahwa dia membuka elemen yang benar.
- Form memakai `moodleform` sehingga dapat sesskey dan proteksi CSRF standar.
- Passphrase tidak pernah ditulis ke log, tidak pernah dikembalikan ke halaman,
  dan tidak pernah masuk ke `customcert_elements.data`.

## Antarmuka

### Form elemen TTE (`edit_element.php`)

Field `passphrase` dihapus dari form. Field yang tersisa: `nik`, `tampilan`,
`width`, `height`, ditambah posisi bawaan. Di bawahnya panel status statis:

Saat `pending`:

```
Status passphrase
● Belum diverifikasi
Link untuk pimpinan (berlaku s.d. 14 Agustus 2026):
https://…/mod/customcert/element/tte/passphrase.php?token=a3f9…   [Salin]
[ Buat ulang link ]
```

Saat `verified`:

```
Status passphrase
✔ Terverifikasi — 7 Agustus 2026, 14:20
[ Buat ulang link ]
```

Link muncul setiap kali ada token yang masih hidup — yaitu `token` tidak null,
belum kedaluwarsa, dan `attempts < MAX_ATTEMPTS` — tanpa memandang `status`.
Jadi setelah perancang menekan *Buat ulang link* pada elemen yang sudah
`verified`, panel menampilkan badge terverifikasi **dan** link baru sekaligus,
sampai pimpinan mengirim passphrase penggantinya.

Elemen yang belum tersimpan (masih baru) belum punya baris di tabel, jadi panel
menampilkan keterangan bahwa link muncul setelah elemen disimpan.

### Halaman pimpinan (`passphrase.php`)

Kartu tunggal berisi: nama template, nama kursus, NIK tersamar, satu kolom
passphrase (`passwordunmask`), tombol *Verifikasi & Simpan*. Setelah berhasil,
halaman diganti pesan sukses tanpa form — token sudah mati.

### Kotak QR

Elemen mendapat setting lebar dan tinggi lewat
`element_helper::render_form_element_width()` dan `render_form_element_height()`,
divalidasi dengan `validate_form_element_width/height()`, default 30 mm × 30 mm.
Keduanya ikut disimpan di `data` JSON.

- `render()` saat preview: `$pdf->Rect()` bergaris putus-putus seukuran
  width × height, dengan label `TTE` di tengah. Menggantikan teks
  `previewplaceholder` yang sekarang.
- `render()` saat bukan preview: tetap tidak menggambar apa pun — penandatanganan
  dilakukan sekali untuk seluruh dokumen di `template::generate_pdf()`.
- `render_html()`: div persegi bergaris putus-putus lewat
  `element_helper::render_html_content()`, supaya kotaknya ikut terlihat di
  antarmuka drag-and-drop `rearrange.php`.

Kotak ini penanda visual bagi perancang. Posisi QR yang sebenarnya ditentukan
layanan TTE karena `/api/sign/pdf` belum diketahui menerima koordinat.
`api_client::sign_pdf()` diberi komentar penanda di tempat parameter posisi
nantinya ditambahkan.

## Penanganan galat

| Keadaan | Perilaku |
|---|---|
| `status != verified` saat generate sertifikat | Lempar `moodle_exception` dengan pesan "Passphrase penandatangan TTE belum diverifikasi", tanpa memanggil API |
| Token tidak ada / kedaluwarsa / percobaan habis | Halaman pesan generik, tanpa form |
| Passphrase salah saat verifikasi | Pesan galat dari layanan TTE ditampilkan apa adanya, form tetap terbuka, `attempts++` |
| Layanan TTE tidak terjangkau saat verifikasi | Pesan galat koneksi ditampilkan; `attempts` **tidak** dinaikkan, karena bukan kesalahan pimpinan |

Membedakan dua baris terakhir itu butuh perubahan kecil di `api_client`, karena
sekarang keduanya sama-sama melempar `moodle_exception` bertanda `signfailed`
sehingga pemanggil tidak bisa memisahkannya. Aturannya:

- `$curl->get_errno()` bukan nol (timeout, DNS gagal, koneksi ditolak) →
  lempar `\customcertelement_tte\transport_exception`, kelas baru turunan
  `moodle_exception`. Ini kegagalan jaringan, `attempts` tidak dinaikkan.
- Selain itu (HTTP 4xx/5xx, respons tidak dikenali) → tetap `moodle_exception`
  `signfailed` seperti sekarang. Ini penolakan dari layanan, `attempts` naik.

Pemisahan ini juga memperbaiki pesan galat yang muncul saat generate sertifikat:
gangguan jaringan tidak lagi tampil seolah-olah kredensialnya salah.
| Dekripsi passphrase gagal (kunci berubah) | Lempar `moodle_exception` dengan pesan agar passphrase diisi ulang |

## Migrasi

`db/upgrade.php` pada versi 2026080700:

1. Membuat tabel `customcert_tte_signer`.
2. Untuk setiap `customcert_elements` bertipe `tte` yang `data`-nya memuat
   `passphrase` tidak kosong: buat baris baru berisi passphrase terenkripsi
   dengan `status = verified` dan `timeverified = time()`, lalu tulis ulang
   `data` tanpa kunci `passphrase`.
3. Elemen yang `passphrase`-nya kosong mendapat baris `pending` dengan token baru.

Passphrase yang sudah terlanjur ada diperlakukan sebagai terverifikasi supaya
sertifikat yang sekarang berjalan tidak ikut mati saat upgrade.

## Settings plugin

Tambahan pada `settings.php`:

- `tokenexpirydays` — `admin_setting_configtext`, `PARAM_INT`, default `7`.
  Masa berlaku link pengisian passphrase dalam hari.

Setting `apiurl`, `apiusername`, `apipassword` tidak berubah.

## Privasi

`privacy\provider` tetap `null_provider`. Tabel baru menyimpan passphrase milik
pejabat penandatangan yang diidentifikasi lewat NIK, bukan data pemilik akun
Moodle, jadi tidak ada yang perlu diekspor atau dihapus per pengguna. Komentar
pada provider diperbarui agar menyebut tabel baru.

## Pengujian

PHPUnit, di `element/tte/tests/`:

- `signer_store_test.php` — token sekali pakai (mati setelah verifikasi),
  penolakan token kedaluwarsa, penolakan setelah `MAX_ATTEMPTS`, enkripsi
  bolak-balik passphrase, pembuatan baris saat elemen disimpan.
- `element_test.php` — NIK diubah membatalkan verifikasi; `delete()` menghapus
  baris; `get_signer_info()` melempar exception saat `status = pending`;
  `save_unique_data()` tidak pernah menulis `passphrase` ke JSON.
- `api_client_test.php` — verifikasi berhasil dan gagal memakai
  `\curl::mock_response()` bawaan Moodle, sehingga test tidak menyentuh layanan
  TTE sungguhan.

## Berkas

Semua di dalam plugin. Tidak ada tambalan core baru.

| Berkas | Status |
|---|---|
| `element/tte/db/install.xml` | baru |
| `element/tte/db/upgrade.php` | baru |
| `element/tte/passphrase.php` | baru |
| `element/tte/classes/signer_store.php` | baru |
| `element/tte/classes/form/passphrase_form.php` | baru |
| `element/tte/classes/transport_exception.php` | baru |
| `element/tte/tests/*.php` | baru |
| `element/tte/classes/element.php` | ubah |
| `element/tte/classes/api_client.php` | ubah |
| `element/tte/classes/privacy/provider.php` | ubah (komentar) |
| `element/tte/lang/en/customcertelement_tte.php` | ubah |
| `element/tte/settings.php` | ubah |
| `element/tte/version.php` | ubah — 2026061800 → 2026080700 |

Perubahan diterapkan ke dua salinan: repo `mod_customcert_moodle42_2023042419/customcert/element/tte/`
dan instalasi hidup `c:\laragon\www\moodle_limas\mod\customcert\element\tte\`.
Keduanya salinan terpisah, bukan symlink. Berkas `tte.zip` dan
`mod_customcert_moodle42_2023042419.zip` dikemas ulang setelah implementasi selesai.

## Di luar cakupan

- Mengirim link ke pimpinan secara otomatis lewat email atau WhatsApp.
- Mengirim koordinat posisi tanda tangan ke layanan TTE.
- Mendukung lebih dari satu penandatangan per template.
- Mengubah cara `template::generate_pdf()` memanggil penandatanganan.
