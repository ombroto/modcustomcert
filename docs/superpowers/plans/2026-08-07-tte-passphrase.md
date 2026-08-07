# TTE Signer Passphrase Implementation Plan

> **For agentic workers:** REQUIRED SUB-SKILL: Use superpowers:subagent-driven-development (recommended) or superpowers:executing-plans to implement this plan task-by-task. Steps use checkbox (`- [ ]`) syntax for tracking.

**Goal:** Pindahkan passphrase penandatangan TTE dari form perancang template ke halaman tanpa login milik pimpinan, simpan terenkripsi di tabel sendiri, verifikasi ke layanan TTE saat diisi, dan ganti penanda teks di designer dengan kotak QR.

**Architecture:** Passphrase keluar dari `customcert_elements.data` ke tabel baru `customcert_tte_signer` (satu baris per elemen). Perancang hanya mengisi NIK, tampilan, dan ukuran kotak; plugin membuatkan token sekali-pakai berbatas waktu, dan pimpinan mengisi passphrase lewat `element/tte/passphrase.php?token=…` tanpa login. Passphrase baru disimpan setelah lolos uji tanda tangan PDF dummy ke `/api/sign/pdf`. Semua perubahan di dalam plugin — tidak ada tambalan core baru.

**Tech Stack:** Moodle 4.2.2+ (PHP 8.3, PostgreSQL), mod_customcert element plugin API, XMLDB, `\core\encryption` (sodium), `\curl`, TCPDF via `\pdf`.

**Spec:** `docs/superpowers/specs/2026-08-07-tte-passphrase-design.md`

## Global Constraints

- **Dua salinan plugin.** Kode dikerjakan di instalasi hidup `c:\laragon\www\moodle_limas\mod\customcert\element\tte\` (di situ Moodle berjalan), lalu disalin ke repo `c:\laragon\www\moodlePlugin\mod_customcert_moodle42_2023042419\customcert\element\tte\` sebelum commit. Keduanya salinan terpisah, bukan symlink.
- **Perintah sinkronisasi** yang dipakai di setiap langkah commit:
  ```bash
  cp -r "/c/laragon/www/moodle_limas/mod/customcert/element/tte/." \
        "/c/laragon/www/moodlePlugin/mod_customcert_moodle42_2023042419/customcert/element/tte/"
  ```
- **Git hanya di repo.** `cd /c/laragon/www/moodlePlugin` sebelum `git add`/`git commit`. Instalasi `moodle_limas` bukan repo git.
- **Verifikasi manual lewat browser** di Moodle lokal. PHPUnit belum disiapkan di instalasi ini, jadi berkas tes tetap ditulis sesuai spesifikasi (Task 9) supaya siap dijalankan nanti, tapi tidak dieksekusi sebagai bagian dari plan ini.
- **Prefix tabel** `mdl_`. Nama tabel di kode Moodle ditulis tanpa prefix: `customcert_tte_signer`.
- **PHP untuk skrip CLI:** `/c/laragon/bin/php/php-8.3.28-Win32-vs16-x64/php.exe` — ini satu-satunya PHP di mesin ini yang punya ekstensi pgsql aktif.
- **Nomor versi plugin:** `2026061800` → `2026080700` di `version.php`. Setiap kali skema berubah, naikkan dan jalankan Site admin → Notifications.
- **Bahasa string:** semua string UI ditambahkan ke `lang/en/customcertelement_tte.php` dalam bahasa Inggris, mengikuti berkas yang ada.
- **Gaya kode:** ikuti Moodle coding style seperti berkas plugin yang sudah ada — docblock di tiap kelas dan metode, `defined('MOODLE_INTERNAL') || die();` di berkas non-kelas.

## File Structure

| Berkas | Tanggung jawab |
|---|---|
| `db/install.xml` | Definisi tabel `customcert_tte_signer` |
| `db/upgrade.php` | Pembuatan tabel + migrasi passphrase lama keluar dari JSON |
| `classes/signer_store.php` | Satu-satunya pintu ke tabel: token, enkripsi, status. Tidak tahu apa-apa soal form atau HTTP |
| `classes/transport_exception.php` | Penanda kegagalan jaringan, supaya beda dari kredensial ditolak |
| `classes/api_client.php` | Bicara HTTP ke layanan TTE. Ditambah `verify_passphrase()` |
| `classes/element.php` | Form elemen, panel status, render kotak QR, ambil kredensial saat generate |
| `classes/form/passphrase_form.php` | Form yang dilihat pimpinan |
| `passphrase.php` | Halaman tanpa login untuk pimpinan |
| `regenerate.php` | Aksi "Buat ulang link", butuh login + kapabilitas kelola template |
| `settings.php` | Tambah masa berlaku token |
| `tests/*.php` | Tes PHPUnit, ditulis untuk dijalankan nanti |

---

### Task 1: Tabel database, `signer_store`, dan setting masa berlaku

**Files:**
- Create: `moodle_limas/mod/customcert/element/tte/db/install.xml`
- Create: `moodle_limas/mod/customcert/element/tte/db/upgrade.php`
- Create: `moodle_limas/mod/customcert/element/tte/classes/signer_store.php`
- Modify: `moodle_limas/mod/customcert/element/tte/version.php`
- Modify: `moodle_limas/mod/customcert/element/tte/settings.php`
- Modify: `moodle_limas/mod/customcert/element/tte/lang/en/customcertelement_tte.php`

**Interfaces:**
- Produces: kelas `\customcertelement_tte\signer_store` dengan konstanta `TABLE`, `STATUS_PENDING`, `STATUS_VERIFIED`, `MAX_ATTEMPTS` dan metode statis:
  - `get_by_element(int $elementid): ?\stdClass`
  - `get_by_token(string $token): ?\stdClass`
  - `ensure_row(int $elementid): \stdClass`
  - `regenerate_token(int $elementid): \stdClass`
  - `token_is_live(\stdClass $row): bool`
  - `record_failed_attempt(int $rowid): void`
  - `store_verified_passphrase(int $rowid, string $passphrase): void`
  - `get_passphrase(int $elementid): string`
  - `invalidate(int $elementid): void`
  - `delete_for_element(int $elementid): void`
  - `get_link(\stdClass $row): \moodle_url`

- [ ] **Step 1: Buat `db/install.xml`**

```xml
<?xml version="1.0" encoding="UTF-8" ?>
<XMLDB PATH="mod/customcert/element/tte/db" VERSION="20260807" COMMENT="XMLDB file for the TTE customcert element">
  <TABLES>
    <TABLE NAME="customcert_tte_signer" COMMENT="Stores the verified signing passphrase for each TTE element">
      <FIELDS>
        <FIELD NAME="id" TYPE="int" LENGTH="10" NOTNULL="true" SEQUENCE="true"/>
        <FIELD NAME="elementid" TYPE="int" LENGTH="10" NOTNULL="true" SEQUENCE="false"/>
        <FIELD NAME="passphrase" TYPE="text" NOTNULL="false" SEQUENCE="false" COMMENT="Encrypted with core encryption, null until verified"/>
        <FIELD NAME="status" TYPE="char" LENGTH="20" NOTNULL="true" DEFAULT="pending" SEQUENCE="false"/>
        <FIELD NAME="token" TYPE="char" LENGTH="64" NOTNULL="false" SEQUENCE="false"/>
        <FIELD NAME="tokenexpiry" TYPE="int" LENGTH="10" NOTNULL="false" SEQUENCE="false"/>
        <FIELD NAME="attempts" TYPE="int" LENGTH="4" NOTNULL="true" DEFAULT="0" SEQUENCE="false"/>
        <FIELD NAME="timeverified" TYPE="int" LENGTH="10" NOTNULL="false" SEQUENCE="false"/>
        <FIELD NAME="timecreated" TYPE="int" LENGTH="10" NOTNULL="true" DEFAULT="0" SEQUENCE="false"/>
        <FIELD NAME="timemodified" TYPE="int" LENGTH="10" NOTNULL="true" DEFAULT="0" SEQUENCE="false"/>
      </FIELDS>
      <KEYS>
        <KEY NAME="primary" TYPE="primary" FIELDS="id"/>
        <KEY NAME="elementid" TYPE="foreign-unique" FIELDS="elementid" REFTABLE="customcert_elements" REFFIELDS="id"/>
      </KEYS>
      <INDEXES>
        <INDEX NAME="token" UNIQUE="true" FIELDS="token"/>
      </INDEXES>
    </TABLE>
  </TABLES>
</XMLDB>
```

- [ ] **Step 2: Buat `classes/signer_store.php`**

```php
<?php
// This file is part of the customcert module for Moodle - http://moodle.org/
// ... (salin blok lisensi GPL 15 baris dari classes/api_client.php).

/**
 * Storage for TTE signing passphrases.
 *
 * @package    customcertelement_tte
 * @license    http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */

namespace customcertelement_tte;

/**
 * Storage for TTE signing passphrases.
 *
 * The passphrase belongs to the signing official, not to the person designing
 * the certificate, so it is kept out of customcert_elements.data - that column
 * is copied verbatim by load_template.php and would leak the passphrase into
 * every template that loads this one.
 *
 * @package    customcertelement_tte
 * @license    http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */
class signer_store {

    /** @var string the table holding one row per TTE element. */
    const TABLE = 'customcert_tte_signer';

    /** @var string no passphrase has been verified yet. */
    const STATUS_PENDING = 'pending';

    /** @var string a passphrase has been accepted by the TTE service. */
    const STATUS_VERIFIED = 'verified';

    /** @var int failed passphrase attempts allowed before the token dies. */
    const MAX_ATTEMPTS = 5;

    /**
     * Returns the row for an element, or null if there is none yet.
     *
     * @param int $elementid the customcert_elements id
     * @return \stdClass|null
     */
    public static function get_by_element(int $elementid): ?\stdClass {
        global $DB;
        $record = $DB->get_record(self::TABLE, ['elementid' => $elementid]);
        return $record ?: null;
    }

    /**
     * Returns the row carrying a token, or null if no row has it.
     *
     * @param string $token the token from the signer's link
     * @return \stdClass|null
     */
    public static function get_by_token(string $token): ?\stdClass {
        global $DB;
        if ($token === '') {
            return null;
        }
        $record = $DB->get_record(self::TABLE, ['token' => $token]);
        return $record ?: null;
    }

    /**
     * Returns the row for an element, creating a pending one with a fresh token if needed.
     *
     * @param int $elementid the customcert_elements id
     * @return \stdClass
     */
    public static function ensure_row(int $elementid): \stdClass {
        global $DB;

        if ($existing = self::get_by_element($elementid)) {
            return $existing;
        }

        $now = time();
        $record = new \stdClass();
        $record->elementid = $elementid;
        $record->passphrase = null;
        $record->status = self::STATUS_PENDING;
        $record->token = self::generate_token();
        $record->tokenexpiry = $now + self::get_token_lifetime();
        $record->attempts = 0;
        $record->timeverified = null;
        $record->timecreated = $now;
        $record->timemodified = $now;
        $record->id = $DB->insert_record(self::TABLE, $record);

        return $record;
    }

    /**
     * Issues a new token for an element, killing the previous one.
     *
     * Any already verified passphrase is left in place so certificates keep
     * working until the signer actually supplies a replacement.
     *
     * @param int $elementid the customcert_elements id
     * @return \stdClass the updated row
     */
    public static function regenerate_token(int $elementid): \stdClass {
        global $DB;

        $record = self::ensure_row($elementid);
        $record->token = self::generate_token();
        $record->tokenexpiry = time() + self::get_token_lifetime();
        $record->attempts = 0;
        $record->timemodified = time();
        $DB->update_record(self::TABLE, $record);

        return $record;
    }

    /**
     * Whether a row's token can still be used to submit a passphrase.
     *
     * @param \stdClass $record a row from this table
     * @return bool
     */
    public static function token_is_live(\stdClass $record): bool {
        return !empty($record->token)
            && !empty($record->tokenexpiry)
            && $record->tokenexpiry > time()
            && $record->attempts < self::MAX_ATTEMPTS;
    }

    /**
     * Counts a rejected passphrase against the token's attempt budget.
     *
     * @param int $rowid the id of the row in this table
     */
    public static function record_failed_attempt(int $rowid): void {
        global $DB;
        $record = $DB->get_record(self::TABLE, ['id' => $rowid], '*', MUST_EXIST);
        $record->attempts = $record->attempts + 1;
        $record->timemodified = time();
        $DB->update_record(self::TABLE, $record);
    }

    /**
     * Stores a passphrase the TTE service has accepted, and kills the token.
     *
     * @param int $rowid the id of the row in this table
     * @param string $passphrase the plain passphrase, encrypted before storing
     */
    public static function store_verified_passphrase(int $rowid, string $passphrase): void {
        global $DB;

        $now = time();
        $record = $DB->get_record(self::TABLE, ['id' => $rowid], '*', MUST_EXIST);
        $record->passphrase = \core\encryption::encrypt($passphrase);
        $record->status = self::STATUS_VERIFIED;
        $record->token = null;
        $record->tokenexpiry = null;
        $record->attempts = 0;
        $record->timeverified = $now;
        $record->timemodified = $now;
        $DB->update_record(self::TABLE, $record);
    }

    /**
     * Returns the decrypted passphrase for an element.
     *
     * @param int $elementid the customcert_elements id
     * @return string
     * @throws \moodle_exception if no verified passphrase exists or it cannot be decrypted
     */
    public static function get_passphrase(int $elementid): string {
        $record = self::get_by_element($elementid);

        if (!$record || $record->status !== self::STATUS_VERIFIED || empty($record->passphrase)) {
            throw new \moodle_exception('passphrasenotverified', 'customcertelement_tte');
        }

        try {
            return \core\encryption::decrypt($record->passphrase);
        } catch (\moodle_exception $e) {
            throw new \moodle_exception('passphraseunreadable', 'customcertelement_tte');
        }
    }

    /**
     * Drops the stored passphrase and starts over with a fresh token.
     *
     * Used when the NIK changes: the stored passphrase belongs to the old NIK.
     *
     * @param int $elementid the customcert_elements id
     */
    public static function invalidate(int $elementid): void {
        global $DB;

        $record = self::ensure_row($elementid);
        $record->passphrase = null;
        $record->status = self::STATUS_PENDING;
        $record->token = self::generate_token();
        $record->tokenexpiry = time() + self::get_token_lifetime();
        $record->attempts = 0;
        $record->timeverified = null;
        $record->timemodified = time();
        $DB->update_record(self::TABLE, $record);
    }

    /**
     * Removes the row belonging to an element.
     *
     * @param int $elementid the customcert_elements id
     */
    public static function delete_for_element(int $elementid): void {
        global $DB;
        $DB->delete_records(self::TABLE, ['elementid' => $elementid]);
    }

    /**
     * Returns the no-login URL the signer uses to supply their passphrase.
     *
     * @param \stdClass $record a row from this table
     * @return \moodle_url
     */
    public static function get_link(\stdClass $record): \moodle_url {
        return new \moodle_url('/mod/customcert/element/tte/passphrase.php', ['token' => $record->token]);
    }

    /**
     * Returns how long a new token stays valid, in seconds.
     *
     * @return int
     */
    protected static function get_token_lifetime(): int {
        $days = (int) get_config('customcertelement_tte', 'tokenexpirydays');
        if ($days <= 0) {
            $days = 7;
        }
        return $days * DAYSECS;
    }

    /**
     * Returns a fresh, unguessable token.
     *
     * @return string 64 hexadecimal characters
     */
    protected static function generate_token(): string {
        return bin2hex(random_bytes(32));
    }
}
```

- [ ] **Step 3: Buat `db/upgrade.php`**

Migrasi memindahkan passphrase teks polos yang sudah terlanjur ada di `data` JSON ke tabel baru dalam keadaan terenkripsi dan berstatus `verified`, lalu membuangnya dari JSON. Elemen tanpa passphrase mendapat baris `pending`.

```php
<?php
// ... (blok lisensi GPL).

/**
 * Upgrade code for the TTE customcert element.
 *
 * @package    customcertelement_tte
 * @license    http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */

defined('MOODLE_INTERNAL') || die();

/**
 * Upgrade the TTE element.
 *
 * @param int $oldversion the version we are upgrading from
 * @return bool
 */
function xmldb_customcertelement_tte_upgrade($oldversion) {
    global $DB;

    $dbman = $DB->get_manager();

    if ($oldversion < 2026080700) {

        $table = new xmldb_table('customcert_tte_signer');
        $table->add_field('id', XMLDB_TYPE_INTEGER, '10', null, XMLDB_NOTNULL, XMLDB_SEQUENCE, null);
        $table->add_field('elementid', XMLDB_TYPE_INTEGER, '10', null, XMLDB_NOTNULL, null, null);
        $table->add_field('passphrase', XMLDB_TYPE_TEXT, null, null, null, null, null);
        $table->add_field('status', XMLDB_TYPE_CHAR, '20', null, XMLDB_NOTNULL, null, 'pending');
        $table->add_field('token', XMLDB_TYPE_CHAR, '64', null, null, null, null);
        $table->add_field('tokenexpiry', XMLDB_TYPE_INTEGER, '10', null, null, null, null);
        $table->add_field('attempts', XMLDB_TYPE_INTEGER, '4', null, XMLDB_NOTNULL, null, '0');
        $table->add_field('timeverified', XMLDB_TYPE_INTEGER, '10', null, null, null, null);
        $table->add_field('timecreated', XMLDB_TYPE_INTEGER, '10', null, XMLDB_NOTNULL, null, '0');
        $table->add_field('timemodified', XMLDB_TYPE_INTEGER, '10', null, XMLDB_NOTNULL, null, '0');
        $table->add_key('primary', XMLDB_KEY_PRIMARY, ['id']);
        $table->add_key('elementid', XMLDB_KEY_FOREIGN_UNIQUE, ['elementid'], 'customcert_elements', ['id']);
        $table->add_index('token', XMLDB_INDEX_UNIQUE, ['token']);

        if (!$dbman->table_exists($table)) {
            $dbman->create_table($table);
        }

        // Move any passphrase that is currently sitting in plain text inside the
        // element's data column into the new table, and strip it from the JSON.
        $elements = $DB->get_records('customcert_elements', ['element' => 'tte']);
        foreach ($elements as $element) {
            $record = \customcertelement_tte\signer_store::ensure_row($element->id);

            $data = json_decode((string) $element->data, true);
            if (!is_array($data)) {
                continue;
            }

            if (!empty($data['passphrase'])) {
                \customcertelement_tte\signer_store::store_verified_passphrase($record->id, $data['passphrase']);
            }

            unset($data['passphrase']);
            $DB->set_field('customcert_elements', 'data', json_encode($data), ['id' => $element->id]);
        }

        upgrade_plugin_savepoint(true, 2026080700, 'customcertelement', 'tte');
    }

    return true;
}
```

- [ ] **Step 4: Naikkan versi di `version.php`**

Ubah baris 26 dari `$plugin->version   = 2026061800;` menjadi:

```php
$plugin->version   = 2026080700; // The current module version (Date: YYYYMMDDXX).
```

- [ ] **Step 5: Tambah setting masa berlaku token di `settings.php`**

Sisipkan setelah blok `apipassword` (baris 39-41):

```php
$settings->add(new admin_setting_configtext('customcertelement_tte/tokenexpirydays',
    get_string('tokenexpirydays', 'customcertelement_tte'),
    get_string('tokenexpirydays_desc', 'customcertelement_tte'), 7, PARAM_INT));
```

- [ ] **Step 6: Tambah string bahasa**

Sisipkan ke `lang/en/customcertelement_tte.php`, tetap berurut abjad:

```php
$string['passphrasenotverified'] = 'The TTE signer passphrase has not been verified yet. Ask the signing official to open the passphrase link before issuing certificates.';
$string['passphraseunreadable'] = 'The stored TTE passphrase could not be decrypted. Ask the signing official to supply it again.';
$string['tokenexpirydays'] = 'Passphrase link lifetime (days)';
$string['tokenexpirydays_desc'] = 'How many days a passphrase link stays valid after it is issued.';
```

Biarkan `$string['passphrase']` dan `$string['passphrase_help']` yang sudah ada apa adanya — meskipun kolomnya hilang dari form perancang di Task 3, halaman pimpinan di Task 5 memakai `passphrase` sebagai label kolomnya.

- [ ] **Step 7: Jalankan upgrade lewat browser**

Buka `http://localhost/moodle_limas/admin/index.php` sebagai admin. Moodle mendeteksi versi baru dan menawarkan upgrade. Jalankan sampai selesai.

Expected: halaman upgrade menampilkan `customcertelement_tte` berhasil di-upgrade ke 2026080700, tanpa galat merah.

- [ ] **Step 8: Pastikan tabel terbentuk dan terisi**

```bash
export PGPASSWORD=root
/c/laragon/bin/postgresql/postgresql/bin/psql.exe -h localhost -U postgres -d moodle_lms -A -F'|' \
  -c "\d mdl_customcert_tte_signer" \
  -c "SELECT id, elementid, status, length(passphrase) AS pplen, left(token,8) AS token8, attempts FROM mdl_customcert_tte_signer;"
```

Expected: struktur tabel tampil dengan 10 kolom. Kalau sebelumnya sudah ada elemen TTE dengan passphrase `qwerty` di JSON, barisnya muncul dengan `status = verified` dan `pplen` jauh lebih besar dari 6 (karena terenkripsi), `token8` kosong.

- [ ] **Step 9: Pastikan passphrase sudah keluar dari JSON**

```bash
export PGPASSWORD=root
/c/laragon/bin/postgresql/postgresql/bin/psql.exe -h localhost -U postgres -d moodle_lms -A \
  -c "SELECT id, data FROM mdl_customcert_elements WHERE element = 'tte';"
```

Expected: JSON hanya memuat `nik` dan `tampilan`. Tidak ada kunci `passphrase`.

- [ ] **Step 10: Commit**

```bash
cp -r "/c/laragon/www/moodle_limas/mod/customcert/element/tte/." \
      "/c/laragon/www/moodlePlugin/mod_customcert_moodle42_2023042419/customcert/element/tte/"
cd /c/laragon/www/moodlePlugin
git add mod_customcert_moodle42_2023042419/customcert/element/tte
git commit -m "feat(tte): store signer passphrase in its own encrypted table

The passphrase used to live as plain text in customcert_elements.data,
which load_template.php copies wholesale into other templates. Move it to
customcert_tte_signer, encrypted with core encryption, one row per element,
and migrate any existing plaintext passphrase out of the JSON."
```

---

### Task 2: Pisahkan kegagalan jaringan dari penolakan kredensial

**Files:**
- Create: `moodle_limas/mod/customcert/element/tte/classes/transport_exception.php`
- Modify: `moodle_limas/mod/customcert/element/tte/classes/api_client.php`
- Modify: `moodle_limas/mod/customcert/element/tte/lang/en/customcertelement_tte.php`

**Interfaces:**
- Consumes: tidak ada dari task sebelumnya.
- Produces: kelas `\customcertelement_tte\transport_exception extends \moodle_exception`, dilempar `api_client::sign_pdf()` saat `$curl->get_errno()` bukan nol. Task 5 memakainya untuk memutuskan apakah `attempts` dinaikkan.

Alasan: sekarang passphrase salah dan jaringan putus sama-sama melempar `moodle_exception` bertanda `signfailed`, jadi pemanggil tidak bisa membedakannya. Halaman pimpinan harus bisa — gangguan jaringan tidak boleh memakan jatah percobaan pimpinan.

- [ ] **Step 1: Buat `classes/transport_exception.php`**

```php
<?php
// ... (blok lisensi GPL).

/**
 * Raised when the TTE service could not be reached at all.
 *
 * @package    customcertelement_tte
 * @license    http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */

namespace customcertelement_tte;

/**
 * Raised when the TTE service could not be reached at all.
 *
 * Separate from the generic signing failure so callers can tell a network
 * problem apart from the service rejecting the credentials - the two deserve
 * different messages, and only the latter should count against a signer's
 * limited passphrase attempts.
 *
 * @package    customcertelement_tte
 * @license    http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */
class transport_exception extends \moodle_exception {

    /**
     * Constructor.
     *
     * @param string $detail the cURL error text
     */
    public function __construct(string $detail) {
        parent::__construct('signtransportfailed', 'customcertelement_tte', '', $detail);
    }
}
```

- [ ] **Step 2: Lempar `transport_exception` di `api_client.php`**

Ganti blok pemeriksaan errno (baris 75-77 setelah perbaikan `ignoresecurity`) dari:

```php
        if ($curl->get_errno()) {
            throw new \moodle_exception('signfailed', 'customcertelement_tte', '', $curl->error);
        }
```

menjadi:

```php
        // A non-zero errno means the request never completed - timeout, DNS
        // failure, connection refused. That is a network problem, not the
        // service turning the credentials down, and callers treat it differently.
        if ($curl->get_errno()) {
            throw new transport_exception($curl->error);
        }
```

- [ ] **Step 3: Tambah string bahasa**

```php
$string['signtransportfailed'] = 'Could not reach the TTE signing service: {$a}';
```

- [ ] **Step 4: Buktikan lewat skrip CLI bahwa jaringan putus menghasilkan `transport_exception`**

Tulis `C:/Users/yhadi/AppData/Local/Temp/claude/c--laragon-www-moodlePlugin/927fb074-ee54-4ae5-85d3-db3825fbc47e/scratchpad/tte_exception_check.php`:

```php
<?php
define('CLI_SCRIPT', true);
require('C:/laragon/www/moodle_limas/config.php');

try {
    \customcertelement_tte\api_client::sign_pdf('%PDF-1.4 dummy', 'x.pdf',
        ['nik' => '0', 'passphrase' => '0', 'tampilan' => 'invisible']);
    echo "NO EXCEPTION\n";
} catch (\customcertelement_tte\transport_exception $e) {
    echo "transport_exception: " . $e->getMessage() . "\n";
} catch (\moodle_exception $e) {
    echo "moodle_exception: " . $e->getMessage() . "\n";
}
```

Run:
```bash
"/c/laragon/bin/php/php-8.3.28-Win32-vs16-x64/php.exe" \
  "C:/Users/yhadi/AppData/Local/Temp/claude/c--laragon-www-moodlePlugin/927fb074-ee54-4ae5-85d3-db3825fbc47e/scratchpad/tte_exception_check.php"
```

Expected: `transport_exception: Could not reach the TTE signing service: Connection timed out after …`. Host `10.118.0.37` memang tidak terjangkau dari mesin ini, jadi inilah jalur yang teruji. Kalau nanti host itu terjangkau, ganti `apiurl` sementara ke `http://10.255.255.1` untuk memaksa timeout.

- [ ] **Step 5: Commit**

```bash
cp -r "/c/laragon/www/moodle_limas/mod/customcert/element/tte/." \
      "/c/laragon/www/moodlePlugin/mod_customcert_moodle42_2023042419/customcert/element/tte/"
cd /c/laragon/www/moodlePlugin
git add mod_customcert_moodle42_2023042419/customcert/element/tte
git commit -m "feat(tte): distinguish transport failures from rejected credentials

sign_pdf raised the same signfailed exception whether the service turned the
credentials down or the request never left the machine. The signer page needs
to tell them apart so a network blip does not burn a passphrase attempt."
```

---

### Task 3: Rombak form elemen — passphrase keluar, ukuran masuk

**Files:**
- Modify: `moodle_limas/mod/customcert/element/tte/classes/element.php`
- Modify: `moodle_limas/mod/customcert/element/tte/lang/en/customcertelement_tte.php`

**Interfaces:**
- Consumes: `signer_store::ensure_row()`, `signer_store::invalidate()`, `signer_store::delete_for_element()` dari Task 1.
- Produces: `data` JSON elemen TTE sekarang berisi persis tiga kunci: `nik` (string), `tampilan` (`'visible'`|`'invisible'`), `height` (int). `width` disimpan Moodle di kolom `customcert_elements.width` lewat `save_form_data()` bawaan, bukan di JSON.

Catatan penting soal ukuran: `customcert_elements` punya kolom `width` tapi **tidak punya** kolom `height`. Jadi `width` cukup ditambahkan ke form dan base class menyimpannya sendiri, sedangkan `height` harus ikut masuk JSON — persis pola yang dipakai elemen `qrcode`.

- [ ] **Step 1: Ganti `render_form_elements()`**

Ganti seluruh metode (baris 46-65) dengan:

```php
    public function render_form_elements($mform) {
        $mform->addElement('text', 'nik', get_string('nik', 'customcertelement_tte'));
        $mform->setType('nik', PARAM_TEXT);
        $mform->addRule('nik', get_string('required'), 'required', null, 'client');
        $mform->addHelpButton('nik', 'nik', 'customcertelement_tte');

        $tampilanoptions = [
            'invisible' => get_string('tampilaninvisible', 'customcertelement_tte'),
            'visible' => get_string('tampilanvisible', 'customcertelement_tte'),
        ];
        $mform->addElement('select', 'tampilan', get_string('tampilan', 'customcertelement_tte'), $tampilanoptions);
        $mform->setDefault('tampilan', 'invisible');

        \mod_customcert\element_helper::render_form_element_width($mform);
        \mod_customcert\element_helper::render_form_element_height($mform);
        $mform->setDefault('width', 30);
        $mform->setDefault('height', 30);

        parent::render_form_elements($mform);
    }
```

- [ ] **Step 2: Tambah `validate_form_elements()`**

Sisipkan tepat setelah `render_form_elements()`:

```php
    /**
     * Performs validation on the element values.
     *
     * @param array $data the submitted data
     * @param array $files the submitted files
     * @return array the validation errors
     */
    public function validate_form_elements($data, $files) {
        $errors = parent::validate_form_elements($data, $files);

        $errors += \mod_customcert\element_helper::validate_form_element_width($data, false);
        $errors += \mod_customcert\element_helper::validate_form_element_height($data, false);

        return $errors;
    }
```

`false` pada argumen kedua berarti nol tidak diperbolehkan — kotak QR tanpa ukuran tidak ada gunanya.

- [ ] **Step 3: Ganti `save_unique_data()`**

```php
    public function save_unique_data($data) {
        // The passphrase deliberately does not appear here. It belongs to the
        // signing official and lives encrypted in customcert_tte_signer, out of
        // reach of load_template.php which copies this column verbatim.
        $existing = signer_store::get_by_element((int) $this->get_id());
        $olddata = json_decode((string) $this->get_data());
        $oldnik = $olddata->nik ?? null;

        if ($existing && $oldnik !== null && $oldnik !== $data->nik) {
            // The stored passphrase belongs to the NIK that was there before.
            signer_store::invalidate((int) $this->get_id());
        }

        return json_encode([
            'nik' => $data->nik,
            'tampilan' => $data->tampilan,
            'height' => !empty($data->height) ? (int) $data->height : 0,
        ]);
    }
```

- [ ] **Step 4: Ganti `definition_after_data()`**

```php
    public function definition_after_data($mform) {
        if (!empty($this->get_data())) {
            $ttedata = json_decode($this->get_data());

            $element = $mform->getElement('nik');
            $element->setValue($ttedata->nik);

            $element = $mform->getElement('tampilan');
            $element->setValue($ttedata->tampilan);

            if (!empty($ttedata->height)) {
                $element = $mform->getElement('height');
                $element->setValue($ttedata->height);
            }
        }

        parent::definition_after_data($mform);
    }
```

- [ ] **Step 5: Tambah override `delete()`**

Sisipkan sebelum `get_signer_info()`:

```php
    /**
     * Removes the signer row along with the element itself.
     *
     * @return bool true if the deletion succeeded
     */
    public function delete() {
        signer_store::delete_for_element((int) $this->get_id());

        return parent::delete();
    }
```

- [ ] **Step 6: Verifikasi di browser — form**

Buka Moodle lokal → sebuah kursus → aktivitas customcert → *Edit certificate* → buka elemen TTE yang ada (atau tambah elemen TTE baru).

Expected:
- Kolom *Signer passphrase* **tidak ada lagi**.
- Ada kolom *Width* dan *Height*, keduanya berisi 30 untuk elemen baru.
- Menyimpan dengan Width atau Height diisi 0 menolak dengan pesan galat.
- Menyimpan dengan nilai wajar berhasil.

- [ ] **Step 7: Verifikasi di browser — ganti NIK membatalkan verifikasi**

Pada elemen yang barisnya `verified` (hasil migrasi Task 1), ubah NIK jadi angka lain lalu simpan. Periksa database:

```bash
export PGPASSWORD=root
/c/laragon/bin/postgresql/postgresql/bin/psql.exe -h localhost -U postgres -d moodle_lms -A -F'|' \
  -c "SELECT elementid, status, passphrase IS NULL AS pp_null, left(token,8) AS token8 FROM mdl_customcert_tte_signer;"
```

Expected: `status = pending`, `pp_null = t`, dan `token8` terisi token baru.

- [ ] **Step 8: Verifikasi di browser — hapus elemen membersihkan baris**

Hapus elemen TTE lewat ikon tempat sampah di halaman Edit certificate, lalu jalankan lagi query di Step 7.

Expected: baris untuk `elementid` itu hilang. Setelah itu buat kembali elemen TTE untuk task berikutnya.

- [ ] **Step 9: Commit**

```bash
cp -r "/c/laragon/www/moodle_limas/mod/customcert/element/tte/." \
      "/c/laragon/www/moodlePlugin/mod_customcert_moodle42_2023042419/customcert/element/tte/"
cd /c/laragon/www/moodlePlugin
git add mod_customcert_moodle42_2023042419/customcert/element/tte
git commit -m "feat(tte): drop passphrase field from the element form, add QR box size

The designer no longer types the signing official's secret. Width and height
replace it so the QR placeholder can be sized. Changing the NIK invalidates any
stored passphrase, since it belonged to the previous NIK, and deleting the
element takes its signer row with it."
```

---

### Task 4: Panel status dan tombol buat ulang link

**Files:**
- Modify: `moodle_limas/mod/customcert/element/tte/classes/element.php`
- Create: `moodle_limas/mod/customcert/element/tte/regenerate.php`
- Modify: `moodle_limas/mod/customcert/element/tte/lang/en/customcertelement_tte.php`

**Interfaces:**
- Consumes: `signer_store::get_by_element()`, `token_is_live()`, `get_link()`, `regenerate_token()` dari Task 1.
- Produces: panel statis bernama `ttestatus` di form elemen. `regenerate.php` menerima `elementid` (PARAM_INT) dan `sesskey`, lalu kembali ke `edit_element.php`.

- [ ] **Step 1: Tambah panel status di `render_form_elements()`**

Sisipkan tepat sebelum `parent::render_form_elements($mform);`:

```php
        $mform->addElement('static', 'ttestatus',
            get_string('passphrasestatus', 'customcertelement_tte'), $this->render_status_panel());
        $mform->addHelpButton('ttestatus', 'passphrasestatus', 'customcertelement_tte');
```

- [ ] **Step 2: Tambah metode `render_status_panel()`**

Sisipkan sebagai metode protected setelah `validate_form_elements()`:

```php
    /**
     * Builds the passphrase status panel shown on the element form.
     *
     * The link appears whenever a usable token exists, regardless of status -
     * an already verified element still needs a link when the official has to
     * supply a replacement passphrase.
     *
     * @return string the html for the panel
     */
    protected function render_status_panel(): string {
        global $OUTPUT;

        $elementid = (int) $this->get_id();
        if (empty($elementid)) {
            return \html_writer::div(get_string('passphrasesaveelementfirst', 'customcertelement_tte'), 'text-muted');
        }

        $record = signer_store::ensure_row($elementid);
        $out = '';

        if ($record->status === signer_store::STATUS_VERIFIED) {
            $out .= \html_writer::div(
                $OUTPUT->pix_icon('i/checked', '') . ' ' .
                get_string('passphraseverifiedon', 'customcertelement_tte', userdate($record->timeverified)),
                'text-success font-weight-bold');
        } else {
            $out .= \html_writer::div(
                get_string('passphrasenotverifiedyet', 'customcertelement_tte'), 'text-warning font-weight-bold');
        }

        if (signer_store::token_is_live($record)) {
            $link = signer_store::get_link($record)->out(false);
            $out .= \html_writer::div(
                get_string('passphraselinkvalidupto', 'customcertelement_tte', userdate($record->tokenexpiry)),
                'mt-2');
            $out .= \html_writer::tag('input', '', [
                'type' => 'text',
                'class' => 'form-control',
                'readonly' => 'readonly',
                'onclick' => 'this.select();',
                'value' => $link,
            ]);
        }

        $regenerateurl = new \moodle_url('/mod/customcert/element/tte/regenerate.php', [
            'elementid' => $elementid,
            'sesskey' => sesskey(),
        ]);
        $out .= \html_writer::div(
            \html_writer::link($regenerateurl, get_string('passphraseregenerate', 'customcertelement_tte'),
                ['class' => 'btn btn-secondary btn-sm']),
            'mt-2');

        return \html_writer::div($out, 'border rounded p-3');
    }
```

- [ ] **Step 3: Buat `regenerate.php`**

```php
<?php
// ... (blok lisensi GPL).

/**
 * Issues a fresh passphrase link for a TTE element, killing the previous one.
 *
 * @package    customcertelement_tte
 * @license    http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */

require_once(__DIR__ . '/../../../../config.php');

$elementid = required_param('elementid', PARAM_INT);

require_login();
require_sesskey();

$element = $DB->get_record('customcert_elements', ['id' => $elementid, 'element' => 'tte'], '*', MUST_EXIST);
$page = $DB->get_record('customcert_pages', ['id' => $element->pageid], '*', MUST_EXIST);
$templaterecord = $DB->get_record('customcert_templates', ['id' => $page->templateid], '*', MUST_EXIST);

$template = new \mod_customcert\template($templaterecord);
$template->require_manage();

\customcertelement_tte\signer_store::regenerate_token($elementid);

$returnurl = new moodle_url('/mod/customcert/edit_element.php', [
    'tid' => $template->get_id(),
    'id' => $elementid,
    'action' => 'edit',
]);

redirect($returnurl, get_string('passphraselinkregenerated', 'customcertelement_tte'));
```

`require_manage()` memastikan hanya orang yang boleh mengelola template itu yang bisa menerbitkan link baru.

- [ ] **Step 4: Tambah string bahasa**

```php
$string['passphraselinkregenerated'] = 'A new passphrase link has been generated. The previous link no longer works.';
$string['passphraselinkvalidupto'] = 'Link for the signing official, valid until {$a}:';
$string['passphrasenotverifiedyet'] = 'Not verified yet';
$string['passphraseregenerate'] = 'Generate a new link';
$string['passphrasesaveelementfirst'] = 'Save this element first - the passphrase link appears once it exists.';
$string['passphrasestatus'] = 'Passphrase status';
$string['passphrasestatus_help'] = 'The signing official supplies their own passphrase through the link shown here, so it never passes through the person designing this certificate. The link expires, and stops working once a passphrase has been accepted.';
$string['passphraseverifiedon'] = 'Verified - {$a}';
```

- [ ] **Step 5: Verifikasi di browser**

Buka elemen TTE.

Expected:
- Panel *Passphrase status* muncul di bawah Height.
- Untuk elemen yang belum terverifikasi: badge kuning *Not verified yet*, teks masa berlaku, kolom teks berisi URL `…/element/tte/passphrase.php?token=…` yang seluruh isinya tersorot saat diklik, dan tombol *Generate a new link*.
- Menekan *Generate a new link* kembali ke form dengan notifikasi, dan tokennya berubah — bandingkan 8 karakter pertama sebelum dan sesudah lewat query di Task 3 Step 7.

- [ ] **Step 6: Verifikasi kapabilitas**

Masuk sebagai pengguna tanpa hak kelola template (misalnya student) lalu buka URL `regenerate.php?elementid=<id>&sesskey=<sesskey miliknya>` langsung.

Expected: ditolak dengan galat permission, bukan token yang ikut berubah.

- [ ] **Step 7: Commit**

```bash
cp -r "/c/laragon/www/moodle_limas/mod/customcert/element/tte/." \
      "/c/laragon/www/moodlePlugin/mod_customcert_moodle42_2023042419/customcert/element/tte/"
cd /c/laragon/www/moodlePlugin
git add mod_customcert_moodle42_2023042419/customcert/element/tte
git commit -m "feat(tte): show passphrase status and link on the element form

The designer needs to see whether the official has supplied a passphrase yet,
and needs a link to send them. Regenerating is gated behind the same manage
capability as editing the template."
```

---

### Task 5: Halaman pimpinan tanpa login

**Files:**
- Create: `moodle_limas/mod/customcert/element/tte/classes/form/passphrase_form.php`
- Create: `moodle_limas/mod/customcert/element/tte/passphrase.php`
- Modify: `moodle_limas/mod/customcert/element/tte/classes/api_client.php`
- Modify: `moodle_limas/mod/customcert/element/tte/lang/en/customcertelement_tte.php`

**Interfaces:**
- Consumes: `signer_store::get_by_token()`, `token_is_live()`, `record_failed_attempt()`, `store_verified_passphrase()` dari Task 1; `transport_exception` dari Task 2.
- Produces: `api_client::verify_passphrase(string $nik, string $passphrase): void` — sukses tanpa nilai kembali, atau melempar `transport_exception` (jaringan) atau `moodle_exception` (ditolak).

- [ ] **Step 1: Tambah `verify_passphrase()` ke `api_client.php`**

Sisipkan sebagai metode publik statis setelah `sign_pdf()`:

```php
    /**
     * Checks a NIK and passphrase by signing a throwaway one-page PDF with them.
     *
     * The TTE service has no dedicated credential-check endpoint, so a real but
     * meaningless signing request is the only way to find out whether a
     * passphrase works before certificates start depending on it.
     *
     * @param string $nik the signer's NIK
     * @param string $passphrase the passphrase to check
     * @throws transport_exception if the service could not be reached
     * @throws \moodle_exception if the service rejected the request
     */
    public static function verify_passphrase(string $nik, string $passphrase): void {
        global $CFG;

        require_once($CFG->libdir . '/pdflib.php');

        $pdf = new \pdf();
        $pdf->SetPrintHeader(false);
        $pdf->SetPrintFooter(false);
        $pdf->AddPage();
        $pdf->SetFont('helvetica', '', 12);
        $pdf->Write(0, 'TTE passphrase verification');

        self::sign_pdf($pdf->Output('', 'S'), 'verify.pdf', [
            'nik' => $nik,
            'passphrase' => $passphrase,
            'tampilan' => 'invisible',
        ]);
    }
```

- [ ] **Step 2: Buat `classes/form/passphrase_form.php`**

```php
<?php
// ... (blok lisensi GPL).

/**
 * The form the signing official fills in to supply their passphrase.
 *
 * @package    customcertelement_tte
 * @license    http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */

namespace customcertelement_tte\form;

defined('MOODLE_INTERNAL') || die();

global $CFG;
require_once($CFG->libdir . '/formslib.php');

/**
 * The form the signing official fills in to supply their passphrase.
 *
 * @package    customcertelement_tte
 * @license    http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */
class passphrase_form extends \moodleform {

    /**
     * Form definition.
     */
    public function definition() {
        $mform = $this->_form;

        $mform->addElement('hidden', 'token');
        $mform->setType('token', PARAM_ALPHANUM);

        $mform->addElement('passwordunmask', 'passphrase',
            get_string('passphrase', 'customcertelement_tte'));
        $mform->setType('passphrase', PARAM_RAW);
        $mform->addRule('passphrase', get_string('required'), 'required', null, 'client');

        $this->add_action_buttons(false, get_string('passphrasesubmit', 'customcertelement_tte'));
    }
}
```

- [ ] **Step 3: Buat `passphrase.php`**

```php
<?php
// ... (blok lisensi GPL).

/**
 * Lets a signing official supply their TTE passphrase without a Moodle account.
 *
 * @package    customcertelement_tte
 * @license    http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */

// This file does not need require_login - the signing official is not a Moodle
// user and reaches it through a single-use, expiring token. Skip codechecker here.
// @codingStandardsIgnoreLine
require_once(__DIR__ . '/../../../../config.php');

use customcertelement_tte\api_client;
use customcertelement_tte\signer_store;
use customcertelement_tte\transport_exception;

$token = required_param('token', PARAM_ALPHANUM);

$pageurl = new moodle_url('/mod/customcert/element/tte/passphrase.php', ['token' => $token]);
$PAGE->set_url($pageurl);
$PAGE->set_context(context_system::instance());
$PAGE->set_pagelayout('popup');
$PAGE->set_title(get_string('passphrasepagetitle', 'customcertelement_tte'));
$PAGE->set_heading(get_string('passphrasepagetitle', 'customcertelement_tte'));

$record = signer_store::get_by_token($token);

// One identical message for missing, expired and exhausted tokens, so this page
// never reveals which tokens exist.
if (!$record || !signer_store::token_is_live($record)) {
    echo $OUTPUT->header();
    echo $OUTPUT->notification(get_string('passphraselinkinvalid', 'customcertelement_tte'), 'error');
    echo $OUTPUT->footer();
    exit;
}

$element = $DB->get_record('customcert_elements', ['id' => $record->elementid], '*', MUST_EXIST);
$page = $DB->get_record('customcert_pages', ['id' => $element->pageid], '*', MUST_EXIST);
$templaterecord = $DB->get_record('customcert_templates', ['id' => $page->templateid], '*', MUST_EXIST);

$elementdata = json_decode((string) $element->data);
$nik = $elementdata->nik ?? '';
$maskednik = strlen($nik) > 8
    ? substr($nik, 0, 4) . str_repeat('*', strlen($nik) - 8) . substr($nik, -4)
    : $nik;

$mform = new \customcertelement_tte\form\passphrase_form($pageurl);
$mform->set_data(['token' => $token]);

$error = null;
$done = false;

if ($data = $mform->get_data()) {
    try {
        api_client::verify_passphrase($nik, $data->passphrase);
        signer_store::store_verified_passphrase($record->id, $data->passphrase);
        $done = true;
    } catch (transport_exception $e) {
        // The service was unreachable - not the signer's fault, so this does not
        // count against their attempts.
        $error = $e->getMessage();
    } catch (moodle_exception $e) {
        signer_store::record_failed_attempt($record->id);
        $error = $e->getMessage();
    }
}

echo $OUTPUT->header();

if ($done) {
    echo $OUTPUT->notification(get_string('passphrasestored', 'customcertelement_tte'), 'success');
    echo $OUTPUT->footer();
    exit;
}

echo html_writer::start_div('card mx-auto', ['style' => 'max-width: 560px;']);
echo html_writer::start_div('card-body');
echo html_writer::tag('p', get_string('passphraseintro', 'customcertelement_tte'));
echo html_writer::tag('p',
    html_writer::tag('strong', get_string('passphrasetemplate', 'customcertelement_tte')) . ' ' .
    format_string($templaterecord->name) . html_writer::empty_tag('br') .
    html_writer::tag('strong', get_string('nik', 'customcertelement_tte')) . ' ' . $maskednik);

if ($error !== null) {
    echo $OUTPUT->notification($error, 'error');
}

$mform->display();

echo html_writer::end_div();
echo html_writer::end_div();
echo $OUTPUT->footer();
```

- [ ] **Step 4: Tambah string bahasa**

```php
$string['passphraseintro'] = 'Enter the passphrase for your electronic certificate. It is checked against the TTE signing service straight away, stored encrypted, and this link stops working once it is accepted.';
$string['passphraselinkinvalid'] = 'This link is no longer usable. Ask whoever sent it to you to generate a new one.';
$string['passphrasepagetitle'] = 'Supply your TTE signing passphrase';
$string['passphrasestored'] = 'Your passphrase has been verified and stored. You can close this page.';
$string['passphrasesubmit'] = 'Verify and save';
$string['passphrasetemplate'] = 'Certificate template:';
```

- [ ] **Step 5: Verifikasi di browser — token tidak sah**

Buka `http://localhost/moodle_limas/mod/customcert/element/tte/passphrase.php?token=deadbeef` di jendela penyamaran (tanpa sesi login).

Expected: halaman termuat tanpa diminta login, menampilkan pesan *This link is no longer usable*, tanpa form.

- [ ] **Step 6: Verifikasi di browser — token sah**

Salin link asli dari panel status elemen, buka di jendela penyamaran.

Expected: kartu berisi nama template, NIK tersamar seperti `3175*******1234`, kolom passphrase, tombol *Verify and save*. Tidak diminta login.

- [ ] **Step 7: Verifikasi di browser — layanan tak terjangkau tidak memakan jatah percobaan**

Isi passphrase apa saja lalu submit. Karena `10.118.0.37` tidak terjangkau dari mesin ini, yang muncul adalah galat transport.

Expected: pesan *Could not reach the TTE signing service: Connection timed out…*, form tetap terbuka, dan `attempts` **tetap 0**:

```bash
export PGPASSWORD=root
/c/laragon/bin/postgresql/postgresql/bin/psql.exe -h localhost -U postgres -d moodle_lms -A -F'|' \
  -c "SELECT elementid, status, attempts FROM mdl_customcert_tte_signer;"
```

- [ ] **Step 8: Verifikasi jalur penolakan kredensial dengan layanan tiruan**

Karena layanan TTE asli belum terjangkau, jalankan server tiruan yang selalu menolak. Buat `scratchpad/fake_tte.php`:

```php
<?php
// Fake TTE endpoint that always rejects, for testing the attempts counter.
http_response_code(401);
header('Content-Type: application/json');
echo json_encode(['message' => 'invalid passphrase']);
```

Jalankan di latar belakang:
```bash
"/c/laragon/bin/php/php-8.3.28-Win32-vs16-x64/php.exe" -S 127.0.0.1:8099 \
  "C:/Users/yhadi/AppData/Local/Temp/claude/c--laragon-www-moodlePlugin/927fb074-ee54-4ae5-85d3-db3825fbc47e/scratchpad/fake_tte.php"
```

Ubah sementara *Site admin → Plugins → Certificate elements → TTE → API base URL* menjadi `http://127.0.0.1:8099`, lalu submit passphrase lagi dari halaman pimpinan.

Expected: pesan galat `HTTP 401: …`, dan `attempts` naik jadi 1. Ulangi sampai 5 kali — pada percobaan keenam halaman berubah jadi *This link is no longer usable*.

Catatan: `127.0.0.0/8` ada di daftar blokir cURL Moodle, tapi `api_client` sudah memakai `ignoresecurity => true` sehingga tetap jalan.

- [ ] **Step 9: Verifikasi jalur sukses dengan layanan tiruan**

Ganti isi `fake_tte.php` menjadi:

```php
<?php
// Fake TTE endpoint that returns a minimal valid PDF, for testing the success path.
header('Content-Type: application/pdf');
echo "%PDF-1.4\n1 0 obj<</Type/Catalog>>endobj\ntrailer<</Root 1 0 R>>\n%%EOF";
```

Restart server tiruan, tekan *Generate a new link* di form elemen supaya token hidup lagi, buka link, isi passphrase `rahasia123`, submit.

Expected: pesan sukses hijau; di database `status = verified`, `token` NULL, `attempts = 0`, dan `passphrase` panjang (terenkripsi). Membuka link yang sama sekali lagi menampilkan *This link is no longer usable*.

Setelah selesai, hentikan server tiruan dan kembalikan *API base URL* ke `http://10.118.0.37`.

- [ ] **Step 10: Commit**

```bash
cp -r "/c/laragon/www/moodle_limas/mod/customcert/element/tte/." \
      "/c/laragon/www/moodlePlugin/mod_customcert_moodle42_2023042419/customcert/element/tte/"
cd /c/laragon/www/moodlePlugin
git add mod_customcert_moodle42_2023042419/customcert/element/tte
git commit -m "feat(tte): add the no-login page where the official supplies their passphrase

The passphrase is checked by signing a throwaway PDF before it is stored, so a
wrong one is caught at entry instead of when the first learner downloads a
certificate. Missing, expired and exhausted tokens all produce the same message
so the page never confirms which tokens exist."
```

---

### Task 6: Ambil passphrase dari tabel saat menerbitkan sertifikat

**Files:**
- Modify: `moodle_limas/mod/customcert/element/tte/classes/element.php`

**Interfaces:**
- Consumes: `signer_store::get_passphrase()` dari Task 1.
- Produces: `element::get_signer_info(): array` tetap mengembalikan `['nik' => string, 'passphrase' => string, 'tampilan' => string]`, jadi `template::generate_pdf()` di core tidak perlu diubah sama sekali.

- [ ] **Step 1: Ganti `get_signer_info()`**

```php
    public function get_signer_info(): array {
        $ttedata = json_decode($this->get_data());

        return [
            'nik' => $ttedata->nik ?? '',
            // Throws if no verified passphrase exists, which stops the certificate
            // from going to the TTE service with credentials that cannot work.
            'passphrase' => signer_store::get_passphrase((int) $this->get_id()),
            'tampilan' => $ttedata->tampilan ?? 'invisible',
        ];
    }
```

- [ ] **Step 2: Verifikasi di browser — belum terverifikasi menolak lebih awal**

Tekan *Generate a new link* pada elemen (statusnya tetap `verified` dari Task 5, jadi kosongkan dulu supaya benar-benar `pending`):

```bash
export PGPASSWORD=root
/c/laragon/bin/postgresql/postgresql/bin/psql.exe -h localhost -U postgres -d moodle_lms \
  -c "UPDATE mdl_customcert_tte_signer SET status = 'pending', passphrase = NULL;"
```

Lalu buka aktivitas customcert sebagai peserta dan tekan tombol unduh sertifikat.

Expected: galat *The TTE signer passphrase has not been verified yet…*, dan **tidak ada** jeda menunggu timeout — buktinya permintaan ke layanan TTE memang tidak pernah dikirim.

- [ ] **Step 3: Verifikasi di browser — terverifikasi meneruskan ke layanan**

Jalankan lagi server tiruan sukses dari Task 5 Step 9, arahkan *API base URL* ke `http://127.0.0.1:8099`, isi passphrase lewat link, lalu unduh sertifikat sebagai peserta.

Expected: berkas PDF terunduh, isinya PDF tiruan dari server palsu — membuktikan passphrase terdekripsi dan alur penandatanganan berjalan penuh. Kembalikan *API base URL* setelah selesai.

- [ ] **Step 4: Commit**

```bash
cp -r "/c/laragon/www/moodle_limas/mod/customcert/element/tte/." \
      "/c/laragon/www/moodlePlugin/mod_customcert_moodle42_2023042419/customcert/element/tte/"
cd /c/laragon/www/moodlePlugin
git add mod_customcert_moodle42_2023042419/customcert/element/tte
git commit -m "feat(tte): read the signing passphrase from the encrypted store

Certificates now fail with a clear message when no passphrase has been verified,
instead of sending credentials the service cannot accept and surfacing whatever
the service says in response."
```

---

### Task 7: Kotak QR menggantikan teks penanda

**Files:**
- Modify: `moodle_limas/mod/customcert/element/tte/classes/element.php`
- Modify: `moodle_limas/mod/customcert/element/tte/lang/en/customcertelement_tte.php`

**Interfaces:**
- Consumes: `height` dari `data` JSON dan `width` dari `get_width()`, keduanya ditetapkan di Task 3.
- Produces: tidak ada yang dipakai task lain.

- [ ] **Step 1: Tambah metode pembantu ukuran**

Sisipkan sebagai metode protected sebelum `render()`:

```php
    /**
     * Returns the QR placeholder box size in mm, falling back to a square default.
     *
     * @return array [width, height]
     */
    protected function get_box_size(): array {
        $ttedata = json_decode((string) $this->get_data());

        $width = (int) $this->get_width();
        $height = (int) ($ttedata->height ?? 0);

        return [$width > 0 ? $width : 30, $height > 0 ? $height : 30];
    }
```

- [ ] **Step 2: Ganti `render()`**

```php
    public function render($pdf, $preview, $user) {
        if (!$preview) {
            // Nothing is drawn on a real certificate - the TTE service places the
            // signature itself when the finished document is sent for signing.
            return;
        }

        list($width, $height) = $this->get_box_size();
        $x = $this->get_posx();
        $y = $this->get_posy();

        $pdf->SetLineStyle(['width' => 0.3, 'dash' => 2, 'color' => [128, 128, 128]]);
        $pdf->Rect($x, $y, $width, $height);

        $pdf->SetFont('helvetica', '', 8);
        $pdf->SetTextColor(128, 128, 128);
        $pdf->setCellPaddings(0, 0, 0, 0);
        $pdf->writeHTMLCell($width, 0, $x, $y + ($height / 2) - 2,
            get_string('previewplaceholder', 'customcertelement_tte'), 0, 0, false, true, 'C');
    }
```

- [ ] **Step 3: Ganti `render_html()`**

```php
    public function render_html() {
        list($width, $height) = $this->get_box_size();

        $style = 'width: ' . $width . 'mm; height: ' . $height . 'mm;'
            . ' border: 1px dashed #888; display: flex; align-items: center;'
            . ' justify-content: center; font-size: 8pt; color: #888;';

        return \html_writer::div(get_string('previewplaceholder', 'customcertelement_tte'), '', ['style' => $style]);
    }
```

`render_html()` tidak lagi lewat `element_helper::render_html_content()` karena helper itu memaksa gaya font elemen dan hanya menetapkan lebar, sedangkan kotak ini perlu tinggi dan bingkai juga.

- [ ] **Step 4: Perpendek teks penanda**

Ganti string yang ada:

```php
$string['previewplaceholder'] = 'TTE';
```

- [ ] **Step 5: Verifikasi di browser — designer**

Buka *Edit certificate* → *Rearrange elements*.

Expected: elemen TTE tampil sebagai kotak bergaris putus-putus seukuran width × height dengan tulisan `TTE` kecil di tengah, bukan teks panjang. Kotak bisa digeser seperti elemen lain.

- [ ] **Step 6: Verifikasi di browser — preview PDF**

Di halaman *Edit certificate*, tekan tombol *Preview*.

Expected: PDF preview memuat kotak bergaris putus-putus abu-abu di posisi elemen, berlabel `TTE`. Ukurannya ikut berubah kalau Width/Height diubah lalu preview diulang.

- [ ] **Step 7: Verifikasi kotak tidak muncul di sertifikat asli**

Unduh sertifikat sebagai peserta (dengan server tiruan sukses aktif, seperti Task 6 Step 3).

Expected: PDF hasil tidak memuat kotak putus-putus.

- [ ] **Step 8: Commit**

```bash
cp -r "/c/laragon/www/moodle_limas/mod/customcert/element/tte/." \
      "/c/laragon/www/moodlePlugin/mod_customcert_moodle42_2023042419/customcert/element/tte/"
cd /c/laragon/www/moodlePlugin
git add mod_customcert_moodle42_2023042419/customcert/element/tte
git commit -m "feat(tte): draw the placeholder as a sized QR box

A dashed square the size of the signature reads as what it stands for, and lets
the designer see how much room the QR takes. Real certificates are unaffected -
the box only exists in previews and the drag-and-drop view."
```

---

### Task 8: Perbarui komentar privasi

**Files:**
- Modify: `moodle_limas/mod/customcert/element/tte/classes/privacy/provider.php`

**Interfaces:**
- Consumes: nama tabel dari Task 1.
- Produces: tidak ada.

`null_provider` tetap benar: tabel baru menyimpan passphrase pejabat penandatangan yang dikenali lewat NIK, bukan data pemilik akun Moodle. Yang perlu diperbarui hanya penjelasannya, supaya pembaca berikutnya tidak menyangka tabel itu terlewat.

- [ ] **Step 1: Perbarui docblock kelas**

Ganti paragraf penjelasan (baris 29-31) menjadi:

```php
 * The NIK stored on the element and the passphrase stored in
 * customcert_tte_signer both belong to the certificate signer - an official
 * identified by NIK who need not have a Moodle account - rather than to the
 * certificate recipient, so there is no personal data of Moodle users to
 * export or delete here.
```

- [ ] **Step 2: Perbarui string privasi**

```php
$string['privacy:metadata'] = 'The TTE plugin stores the signing official\'s passphrase, which is not personal data belonging to any Moodle user.';
```

- [ ] **Step 3: Verifikasi**

Buka *Site admin → Users → Privacy and policies → Plugin privacy registry*, cari *TTE (electronic signature)*.

Expected: alasan baru tampil, tanpa galat.

- [ ] **Step 4: Commit**

```bash
cp -r "/c/laragon/www/moodle_limas/mod/customcert/element/tte/." \
      "/c/laragon/www/moodlePlugin/mod_customcert_moodle42_2023042419/customcert/element/tte/"
cd /c/laragon/www/moodlePlugin
git add mod_customcert_moodle42_2023042419/customcert/element/tte
git commit -m "docs(tte): explain why the new signer table holds no Moodle user data"
```

---

### Task 9: Berkas tes untuk dijalankan nanti

**Files:**
- Create: `moodle_limas/mod/customcert/element/tte/tests/signer_store_test.php`
- Create: `moodle_limas/mod/customcert/element/tte/tests/element_test.php`
- Create: `moodle_limas/mod/customcert/element/tte/tests/api_client_test.php`

PHPUnit belum disiapkan di instalasi ini, jadi tes ditulis supaya siap dijalankan begitu `composer install` dan `phpunit_dataroot` disiapkan. Jangan mencoba menjalankannya sebagai bagian dari task ini.

**Interfaces:**
- Consumes: seluruh API `signer_store` dari Task 1, `element::save_unique_data()` dan `get_signer_info()` dari Task 3 dan 6.
- Produces: tidak ada.

- [ ] **Step 1: Buat `tests/signer_store_test.php`**

```php
<?php
// ... (blok lisensi GPL).

/**
 * Tests for the TTE signer store.
 *
 * @package    customcertelement_tte
 * @license    http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */

namespace customcertelement_tte;

use advanced_testcase;

/**
 * Tests for the TTE signer store.
 *
 * @package    customcertelement_tte
 * @covers     \customcertelement_tte\signer_store
 * @license    http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */
class signer_store_test extends advanced_testcase {

    /**
     * A new row starts pending, with a live token and no passphrase.
     */
    public function test_ensure_row_starts_pending(): void {
        $this->resetAfterTest();

        $record = signer_store::ensure_row(42);

        $this->assertEquals(signer_store::STATUS_PENDING, $record->status);
        $this->assertNull($record->passphrase);
        $this->assertEquals(64, strlen($record->token));
        $this->assertTrue(signer_store::token_is_live($record));
    }

    /**
     * Calling ensure_row twice reuses the same row rather than issuing a second token.
     */
    public function test_ensure_row_is_idempotent(): void {
        $this->resetAfterTest();

        $first = signer_store::ensure_row(42);
        $second = signer_store::ensure_row(42);

        $this->assertEquals($first->id, $second->id);
        $this->assertEquals($first->token, $second->token);
    }

    /**
     * Storing a verified passphrase encrypts it and kills the token.
     */
    public function test_store_verified_passphrase_encrypts_and_kills_token(): void {
        global $DB;
        $this->resetAfterTest();

        $record = signer_store::ensure_row(42);
        signer_store::store_verified_passphrase($record->id, 'rahasia123');

        $stored = $DB->get_record(signer_store::TABLE, ['id' => $record->id]);
        $this->assertEquals(signer_store::STATUS_VERIFIED, $stored->status);
        $this->assertNull($stored->token);
        $this->assertNotEquals('rahasia123', $stored->passphrase);
        $this->assertEquals('rahasia123', signer_store::get_passphrase(42));
    }

    /**
     * A token that has expired is no longer live.
     */
    public function test_expired_token_is_not_live(): void {
        global $DB;
        $this->resetAfterTest();

        $record = signer_store::ensure_row(42);
        $DB->set_field(signer_store::TABLE, 'tokenexpiry', time() - 1, ['id' => $record->id]);
        $record = signer_store::get_by_element(42);

        $this->assertFalse(signer_store::token_is_live($record));
    }

    /**
     * A token dies once the attempt budget is spent.
     */
    public function test_token_dies_after_max_attempts(): void {
        $this->resetAfterTest();

        $record = signer_store::ensure_row(42);
        for ($i = 0; $i < signer_store::MAX_ATTEMPTS; $i++) {
            signer_store::record_failed_attempt($record->id);
        }

        $this->assertFalse(signer_store::token_is_live(signer_store::get_by_element(42)));
    }

    /**
     * Asking for a passphrase that was never verified throws rather than returning empty.
     */
    public function test_get_passphrase_throws_when_pending(): void {
        $this->resetAfterTest();

        signer_store::ensure_row(42);

        $this->expectException(\moodle_exception::class);
        signer_store::get_passphrase(42);
    }

    /**
     * Invalidating drops the passphrase and issues a fresh token.
     */
    public function test_invalidate_clears_passphrase(): void {
        $this->resetAfterTest();

        $record = signer_store::ensure_row(42);
        signer_store::store_verified_passphrase($record->id, 'rahasia123');
        signer_store::invalidate(42);

        $after = signer_store::get_by_element(42);
        $this->assertEquals(signer_store::STATUS_PENDING, $after->status);
        $this->assertNull($after->passphrase);
        $this->assertTrue(signer_store::token_is_live($after));
    }

    /**
     * Deleting removes the row entirely.
     */
    public function test_delete_for_element(): void {
        $this->resetAfterTest();

        signer_store::ensure_row(42);
        signer_store::delete_for_element(42);

        $this->assertNull(signer_store::get_by_element(42));
    }
}
```

- [ ] **Step 2: Buat `tests/element_test.php`**

```php
<?php
// ... (blok lisensi GPL).

/**
 * Tests for the TTE element.
 *
 * @package    customcertelement_tte
 * @license    http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */

namespace customcertelement_tte;

use advanced_testcase;
use stdClass;

/**
 * Tests for the TTE element.
 *
 * @package    customcertelement_tte
 * @covers     \customcertelement_tte\element
 * @license    http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */
class element_test extends advanced_testcase {

    /**
     * Builds an element instance backed by a real customcert_elements row.
     *
     * @param array $data the tte data to store as json
     * @return element
     */
    protected function build_element(array $data): element {
        global $DB;

        $record = new stdClass();
        $record->pageid = 1;
        $record->name = 'TTE';
        $record->element = 'tte';
        $record->data = json_encode($data);
        $record->width = 30;
        $record->alignment = 'L';
        $record->timecreated = time();
        $record->timemodified = time();
        $record->id = $DB->insert_record('customcert_elements', $record);

        return new element($record);
    }

    /**
     * The passphrase must never be written back into the element's data column.
     */
    public function test_save_unique_data_omits_passphrase(): void {
        $this->resetAfterTest();

        $element = $this->build_element(['nik' => '3175000000000001', 'tampilan' => 'invisible', 'height' => 30]);

        $formdata = new stdClass();
        $formdata->nik = '3175000000000001';
        $formdata->tampilan = 'visible';
        $formdata->height = 40;

        $json = $element->save_unique_data($formdata);

        $this->assertArrayNotHasKey('passphrase', json_decode($json, true));
        $this->assertEquals(40, json_decode($json, true)['height']);
    }

    /**
     * Changing the NIK throws away the passphrase, which belonged to the old one.
     */
    public function test_changing_nik_invalidates_passphrase(): void {
        $this->resetAfterTest();

        $element = $this->build_element(['nik' => '3175000000000001', 'tampilan' => 'invisible', 'height' => 30]);
        $record = signer_store::ensure_row($element->get_id());
        signer_store::store_verified_passphrase($record->id, 'rahasia123');

        $formdata = new stdClass();
        $formdata->nik = '3175000000000002';
        $formdata->tampilan = 'invisible';
        $formdata->height = 30;
        $element->save_unique_data($formdata);

        $after = signer_store::get_by_element($element->get_id());
        $this->assertEquals(signer_store::STATUS_PENDING, $after->status);
        $this->assertNull($after->passphrase);
    }

    /**
     * Keeping the same NIK leaves a verified passphrase alone.
     */
    public function test_same_nik_keeps_passphrase(): void {
        $this->resetAfterTest();

        $element = $this->build_element(['nik' => '3175000000000001', 'tampilan' => 'invisible', 'height' => 30]);
        $record = signer_store::ensure_row($element->get_id());
        signer_store::store_verified_passphrase($record->id, 'rahasia123');

        $formdata = new stdClass();
        $formdata->nik = '3175000000000001';
        $formdata->tampilan = 'visible';
        $formdata->height = 30;
        $element->save_unique_data($formdata);

        $this->assertEquals('rahasia123', signer_store::get_passphrase($element->get_id()));
    }

    /**
     * Issuing a certificate before the official has supplied a passphrase must fail loudly.
     */
    public function test_get_signer_info_throws_when_not_verified(): void {
        $this->resetAfterTest();

        $element = $this->build_element(['nik' => '3175000000000001', 'tampilan' => 'invisible', 'height' => 30]);
        signer_store::ensure_row($element->get_id());

        $this->expectException(\moodle_exception::class);
        $element->get_signer_info();
    }

    /**
     * Once verified, the signer info carries the decrypted passphrase through.
     */
    public function test_get_signer_info_returns_decrypted_passphrase(): void {
        $this->resetAfterTest();

        $element = $this->build_element(['nik' => '3175000000000001', 'tampilan' => 'visible', 'height' => 30]);
        $record = signer_store::ensure_row($element->get_id());
        signer_store::store_verified_passphrase($record->id, 'rahasia123');

        $info = $element->get_signer_info();

        $this->assertEquals('3175000000000001', $info['nik']);
        $this->assertEquals('rahasia123', $info['passphrase']);
        $this->assertEquals('visible', $info['tampilan']);
    }
}
```

- [ ] **Step 3: Buat `tests/api_client_test.php`**

```php
<?php
// ... (blok lisensi GPL).

/**
 * Tests for the TTE API client.
 *
 * @package    customcertelement_tte
 * @license    http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */

namespace customcertelement_tte;

use advanced_testcase;

/**
 * Tests for the TTE API client.
 *
 * @package    customcertelement_tte
 * @covers     \customcertelement_tte\api_client
 * @license    http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */
class api_client_test extends advanced_testcase {

    /**
     * A response carrying a PDF body comes back as the signed document.
     */
    public function test_sign_pdf_returns_pdf_body(): void {
        $this->resetAfterTest();
        set_config('apiurl', 'http://tte.example.com', 'customcertelement_tte');

        \curl::mock_response("%PDF-1.4 signed");

        $result = api_client::sign_pdf('%PDF-1.4 unsigned', 'cert.pdf',
            ['nik' => '3175000000000001', 'passphrase' => 'rahasia123', 'tampilan' => 'invisible']);

        $this->assertStringStartsWith('%PDF', $result);
    }

    /**
     * A base64 PDF wrapped in json is unwrapped rather than handed back as text.
     */
    public function test_sign_pdf_unwraps_json_payload(): void {
        $this->resetAfterTest();
        set_config('apiurl', 'http://tte.example.com', 'customcertelement_tte');

        \curl::mock_response(json_encode(['data' => base64_encode('%PDF-1.4 signed')]));

        $result = api_client::sign_pdf('%PDF-1.4 unsigned', 'cert.pdf',
            ['nik' => '3175000000000001', 'passphrase' => 'rahasia123', 'tampilan' => 'invisible']);

        $this->assertEquals('%PDF-1.4 signed', $result);
    }

    /**
     * A response that is neither a PDF nor a recognised json wrapper is refused.
     */
    public function test_sign_pdf_rejects_unknown_response(): void {
        $this->resetAfterTest();
        set_config('apiurl', 'http://tte.example.com', 'customcertelement_tte');

        \curl::mock_response('something went wrong');

        $this->expectException(\moodle_exception::class);
        api_client::sign_pdf('%PDF-1.4 unsigned', 'cert.pdf',
            ['nik' => '3175000000000001', 'passphrase' => 'rahasia123', 'tampilan' => 'invisible']);
    }

    /**
     * Signing without a configured endpoint fails before any request is attempted.
     */
    public function test_sign_pdf_requires_configured_url(): void {
        $this->resetAfterTest();
        set_config('apiurl', '', 'customcertelement_tte');

        $this->expectException(\moodle_exception::class);
        api_client::sign_pdf('%PDF-1.4 unsigned', 'cert.pdf',
            ['nik' => '3175000000000001', 'passphrase' => 'rahasia123', 'tampilan' => 'invisible']);
    }
}
```

Catatan: `\curl::mock_response()` mengganti badan respons tapi tidak menyetel `http_code`, sehingga `get_info()['http_code']` tetap 0 dan pemeriksaan `$httpcode < 200` akan menolak semuanya. Kalau tes ini nanti gagal karena itu, longgarkan pemeriksaan di `api_client::sign_pdf()` menjadi `if ($httpcode !== 0 && ($httpcode < 200 || $httpcode >= 300))` — nol berarti tidak ada informasi kode status, bukan kegagalan, karena kegagalan transport yang sesungguhnya sudah tertangkap lewat errno di Task 2.

- [ ] **Step 4: Periksa sintaks tanpa menjalankan tes**

```bash
PHP="/c/laragon/bin/php/php-8.3.28-Win32-vs16-x64/php.exe"
"$PHP" -l "/c/laragon/www/moodle_limas/mod/customcert/element/tte/tests/signer_store_test.php"
"$PHP" -l "/c/laragon/www/moodle_limas/mod/customcert/element/tte/tests/element_test.php"
"$PHP" -l "/c/laragon/www/moodle_limas/mod/customcert/element/tte/tests/api_client_test.php"
```

Expected: `No syntax errors detected` untuk ketiganya.

- [ ] **Step 5: Commit**

```bash
cp -r "/c/laragon/www/moodle_limas/mod/customcert/element/tte/." \
      "/c/laragon/www/moodlePlugin/mod_customcert_moodle42_2023042419/customcert/element/tte/"
cd /c/laragon/www/moodlePlugin
git add mod_customcert_moodle42_2023042419/customcert/element/tte
git commit -m "test(tte): cover token lifecycle, encryption and NIK invalidation

PHPUnit is not initialised on this install yet, so these are written to run once
composer install and phpunit_dataroot are in place."
```

---

### Task 10: Kemas ulang zip distribusi

**Files:**
- Modify: `moodlePlugin/mod_customcert_moodle42_2023042419/customcert/element/tte.zip`
- Modify: `moodlePlugin/mod_customcert_moodle42_2023042419.zip`

Kedua zip masih memuat `api_client.php` versi lama tertanggal 2026-06-18. Kalau plugin dipasang di server LIMA dari zip ini, seluruh pekerjaan di atas tidak ikut terbawa.

- [ ] **Step 1: Kemas ulang `tte.zip`**

```bash
cd "/c/laragon/www/moodlePlugin/mod_customcert_moodle42_2023042419/customcert/element"
rm -f tte.zip
"/c/laragon/bin/php/php-8.3.28-Win32-vs16-x64/php.exe" -r '
$zip = new ZipArchive();
$zip->open("tte.zip", ZipArchive::CREATE | ZipArchive::OVERWRITE);
$base = realpath("tte");
$it = new RecursiveIteratorIterator(new RecursiveDirectoryIterator($base, FilesystemIterator::SKIP_DOTS));
foreach ($it as $file) {
    $zip->addFile($file->getPathname(), "tte/" . str_replace("\\", "/", substr($file->getPathname(), strlen($base) + 1)));
}
$zip->close();
echo "ok\n";
'
```

- [ ] **Step 2: Pastikan isinya versi baru**

```bash
cd "/c/laragon/www/moodlePlugin/mod_customcert_moodle42_2023042419/customcert/element"
unzip -l tte.zip | grep -E "signer_store|passphrase.php|install.xml|api_client"
```

Expected: `tte/classes/signer_store.php`, `tte/passphrase.php`, `tte/db/install.xml`, dan `tte/classes/api_client.php` semuanya tercantum dengan tanggal hari ini.

- [ ] **Step 3: Kemas ulang zip modul lengkap**

```bash
cd "/c/laragon/www/moodlePlugin"
rm -f mod_customcert_moodle42_2023042419.zip
"/c/laragon/bin/php/php-8.3.28-Win32-vs16-x64/php.exe" -r '
$zip = new ZipArchive();
$zip->open("mod_customcert_moodle42_2023042419.zip", ZipArchive::CREATE | ZipArchive::OVERWRITE);
$base = realpath("mod_customcert_moodle42_2023042419");
$it = new RecursiveIteratorIterator(new RecursiveDirectoryIterator($base, FilesystemIterator::SKIP_DOTS));
foreach ($it as $file) {
    $rel = str_replace("\\", "/", substr($file->getPathname(), strlen($base) + 1));
    if (str_ends_with($rel, ".zip")) {
        continue;
    }
    $zip->addFile($file->getPathname(), "mod_customcert_moodle42_2023042419/" . $rel);
}
$zip->close();
echo "ok\n";
'
```

- [ ] **Step 4: Commit**

```bash
cd /c/laragon/www/moodlePlugin
git add mod_customcert_moodle42_2023042419.zip mod_customcert_moodle42_2023042419/customcert/element/tte.zip
git commit -m "chore(tte): repackage distribution zips with the passphrase workflow"
```

---

## Catatan untuk pemasangan di server LIMA

Plan ini diverifikasi di Moodle lokal, tempat host TTE `10.118.0.37` tidak terjangkau sehingga jalur suksesnya diuji dengan server tiruan. Saat dipasang di server LIMA yang sesungguhnya:

1. Jalankan upgrade lewat Site admin → Notifications supaya tabel `customcert_tte_signer` terbentuk dan passphrase lama termigrasi.
2. Pastikan `\core\encryption` punya kunci — Moodle membuatnya sendiri di `moodledata/secret/`. Kunci ini harus ikut dicadangkan; kalau hilang, semua passphrase tersimpan tidak bisa didekripsi lagi dan harus diisi ulang oleh pimpinan.
3. Uji satu elemen TTE dari ujung ke ujung dengan layanan TTE asli sebelum menerbitkan sertifikat massal.
