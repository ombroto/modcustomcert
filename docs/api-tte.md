# API TTE yang digunakan plugin

Dokumentasi endpoint eksternal yang dipanggil oleh sub-plugin `customcertelement_tte`
(elemen Tanda Tangan Elektronik pada mod_customcert), plus endpoint lokal milik plugin
itu sendiri.

Semua pemanggilan ke layanan TTE terpusat di satu kelas:
[api_client.php](../mod_customcert_moodle42_2023042419/customcert/element/tte/classes/api_client.php).
Tidak ada file lain di plugin ini yang melakukan request HTTP ke luar.

## 1. Konfigurasi

Setting admin (`Site administration > Plugins > Certificate elements > TTE`), tersimpan
di `config_plugins` dengan plugin `customcertelement_tte`:

| Setting | Tipe | Default | Keterangan |
|---|---|---|---|
| `apiurl` | URL | — | Base URL layanan TTE. Path endpoint ditambahkan di kode, jadi isi base saja (mis. `https://tte.example.go.id`). Trailing slash dibuang otomatis. |
| `verifytls` | checkbox | `1` | `1` → `CURLOPT_SSL_VERIFYPEER=1`. Jangan dimatikan: setiap request membawa passphrase penanda tangan. |
| `apiusername` | text | — | Username akun API milik situs (bukan milik penanda tangan). |
| `apipassword` | password | — | Password akun API. |
| `signtimeout` | int (detik) | `60` | Batas waktu request penandatanganan. Nilai < 5 diabaikan, kembali ke 60. |
| `passphrasevaliditydays` | int (hari) | `90` | Masa berlaku passphrase tersimpan. |
| `tokenexpirydays` | int (hari) | `7` | Masa berlaku tautan pengisian passphrase. |

Bila `apiurl` kosong → `moodle_exception('signfailed')`. Bila username **atau** password
kosong → `service_auth_exception` dengan pesan `apicredentialsmissing` (tidak dibiarkan
menjadi 401 supaya pesannya menunjuk setting yang kurang).

## 2. Autentikasi & transport

- **HTTP Basic Auth** lewat `CURLOPT_USERPWD = username:password`.
- `CURLOPT_CONNECTTIMEOUT = 10` detik (`api_client::CONNECT_TIMEOUT`).
- `CURLOPT_TIMEOUT` = `signtimeout` untuk sign/download, `10` detik untuk cek status
  (`STATUS_TIMEOUT`, karena dijalankan saat admin menunggu di form).
- cURL dibuat dengan `new \curl(['ignoresecurity' => true])` — blocklist Moodle
  dilewati karena `apiurl` adalah setting site-admin dan layanan TTE umumnya berada
  di alamat internal.

## 3. `POST {apiurl}/api/sign/pdf` — tanda tangani PDF

Dipanggil dari `api_client::sign_pdf()`. Body `multipart/form-data`.

| Parameter | Wajib | Nilai |
|---|---|---|
| `file` | ya | PDF mentah (`CURLFile`, `application/pdf`). Nama file dibersihkan dengan `clean_filename()`; fallback `certificate.pdf`. |
| `nik` | ya | NIK penanda tangan, dari data elemen. |
| `passphrase` | ya | Passphrase terverifikasi dari `customcert_tte_signer` (terenkripsi di DB). |
| `tampilan` | ya | `invisible` (default) atau `visible`. |
| `linkQR` | hanya `visible` | URL halaman verifikasi sertifikat. Tanpa ini layanan menolak: *"Link QR harus diisi"*. |
| `text` | hanya `visible` | Teks tanda tangan; dikirim walau kosong, karena "ada tapi kosong" ≠ "tidak dikirim". |
| `page` | hanya `visible` | Nomor halaman, mulai dari **1**. |
| `xAxis`, `yAxis` | hanya `visible` | Sudut **kiri-bawah** kotak tanda tangan, dalam PDF point. |
| `width`, `height` | hanya `visible` | **Bukan ukuran** — sudut **kanan-atas** kotak, dalam PDF point. |

Tanda tangan `invisible` dikirim sebagai request minimal: `file`, `nik`, `passphrase`,
`tampilan`. Tanpa `linkQR`, tanpa penempatan, tanpa `text`.

Penempatan dihitung di `element::get_placement()`: posisi customcert (mm, refpoint
top-left/center/right) dinormalkan ke sudut kiri-atas, dijepit agar tetap di dalam
halaman, lalu dikonversi ke point (`mm * 72 / 25.4`, dibulatkan). Halaman `0` ditolak
layanan, dan kotak yang melebihi tepi halaman tidak bisa distempel — karena itu ada
pembulatan + clamping.

### Respons sukses (HTTP 2xx)

Tiga bentuk yang ditangani:

1. **PDF langsung** — body dimulai `%PDF`, atau `Content-Type: application/pdf`.
2. **Header `id_dokumen`** — file ditahan layanan; plugin lanjut ke
   `GET /api/sign/download/{id_dokumen}`.
3. **JSON** — base64 PDF pada salah satu key: `data`, `file`, `result`, `pdf`.

Bentuk lain → `moodle_exception('signfailed')` dengan detail
`Unexpected response format from TTE service`. `id_dokumen` (jika ada) selalu dicatat
ke `customcert_tte_signature`.

### Respons gagal

| Kondisi | Exception | Catatan |
|---|---|---|
| `curl errno` ≠ 0 (timeout, DNS, connection refused) | `transport_exception` | Masalah jaringan, **bukan** passphrase salah. |
| `401` / `403` | `service_auth_exception` | Akun API situs ditolak; diputuskan sebelum layanan membaca passphrase, jadi tidak boleh dihitung sebagai percobaan passphrase gagal. |
| non-2xx lainnya | `moodle_exception('signfailed')` | Pesan berisi `HTTP <kode>` + body. |

Body respons bisa memantulkan kembali apa yang dikirim (termasuk passphrase), jadi:
body mentah hanya ditampilkan ke pemegang `moodle/site:config`, dan `nik`/`passphrase`
(≥ 4 karakter) tetap diganti `[redacted]`. Pengguna lain hanya melihat
`HTTP <kode>` + string `detailswithheld`. Nilai penempatan yang dikirim ikut
dilampirkan (`[sent: tampilan=…, page=…, xAxis=…]`) karena layanan menolak penempatan
tanpa menyebut angka yang diterimanya.

### Contoh

```bash
# invisible
curl -u "$USER:$PASS" \
  -F "file=@certificate.pdf;type=application/pdf" \
  --form-string "nik=3201234567890001" \
  --form-string "passphrase=…" \
  --form-string "tampilan=invisible" \
  "$APIURL/api/sign/pdf" --output signed.pdf

# visible
curl -u "$USER:$PASS" \
  -F "file=@certificate.pdf;type=application/pdf" \
  --form-string "nik=3201234567890001" \
  --form-string "passphrase=…" \
  --form-string "tampilan=visible" \
  --form-string "linkQR=https://moodle.example/mod/customcert/verify_certificate.php?code=abc123" \
  --form-string "text=Kepala Pusat" \
  --form-string "page=1" \
  --form-string "xAxis=340" --form-string "yAxis=90" \
  --form-string "width=480" --form-string "height=160" \
  "$APIURL/api/sign/pdf" --output signed.pdf
```

## 4. `GET {apiurl}/api/sign/download/{id_dokumen}`

Dipanggil hanya bila respons sign membawa header `id_dokumen` dan body-nya bukan PDF.
`id_dokumen` di-`rawurlencode`. Timeout = `signtimeout`. Penanganan respons identik
dengan §3 (PDF mentah atau JSON base64); non-2xx → `signfailed` dengan suffix
`(document <id>)`.

## 5. `GET {apiurl}/api/user/status/{nik}`

Dipanggil dari `api_client::user_is_registered()` untuk mengecek apakah NIK punya
sertifikat elektronik aktif. NIK di-`rawurlencode`, timeout 10 detik.

| Hasil | Arti |
|---|---|
| `2xx` → `true` | NIK terdaftar. |
| `404` → `false` | Layanan menyatakan NIK tidak dikenal. |
| kode lain, `curl errno`, atau kredensial belum diisi → `null` | **Tidak diketahui.** Jangan ditampilkan sebagai "tidak terdaftar". |

## 6. Verifikasi passphrase (tidak ada endpoint khusus)

Layanan tidak menyediakan endpoint cek kredensial. `api_client::verify_passphrase()`
karena itu membuat PDF satu halaman berisi teks *"TTE passphrase verification"* lalu
mengirimnya ke `/api/sign/pdf` dengan `tampilan=invisible`. Pemetaan hasilnya:

- `transport_exception` / `service_auth_exception` → diteruskan apa adanya (jaringan /
  akun situs, bukan urusan penanda tangan).
- `moodle_exception` lain → `passphrase_rejected_exception`.

Batasan di sisi plugin: `signer_store::MAX_ATTEMPTS = 5` percobaan passphrase per
elemen, dan `rate_limiter::PREVIEWS_PER_HOUR = 20` preview per token.

## 7. Endpoint lokal plugin (bukan API eksternal)

Halaman HTTP milik sub-plugin TTE, di
`/mod/customcert/element/tte/`:

| Path | Parameter | Akses |
|---|---|---|
| `passphrase.php` | `token` (alfanumerik) | Tanpa login — penanda tangan belum tentu punya akun Moodle; token berlaku `tokenexpirydays` hari. |
| `preview.php` | `token` | Tanpa login, dibatasi rate limiter. |
| `signed.php` | `code` (alfanumerik) | Tanpa login bila sertifikat memang dapat diverifikasi publik; selain itu `require_login` + kapabilitas `mod/customcert:verifycertificate`. |
| `expire.php` | `elementid`, `sesskey` | `require_login` + `require_sesskey`. |
| `regenerate.php` | `elementid`, `sesskey` | `require_login` + `require_sesskey`. |

## 8. Tabel terkait

- `customcert_tte_signer` — satu baris per elemen TTE: NIK, passphrase terenkripsi,
  status (`pending`/`verified`/`expired`), token, hitungan percobaan gagal.
- `customcert_tte_signature` — log per penandatanganan: `issueid`, urutan penanda
  tangan, status (`signed`/`failed`), `id_dokumen` dari layanan.
