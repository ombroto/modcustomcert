<?php
// This file is part of the customcert module for Moodle - http://moodle.org/
//
// Moodle is free software: you can redistribute it and/or modify
// it under the terms of the GNU General Public License as published by
// the Free Software Foundation, either version 3 of the License, or
// (at your option) any later version.
//
// Moodle is distributed in the hope that it will be useful,
// but WITHOUT ANY WARRANTY; without even the implied warranty of
// MERCHANTABILITY or FITNESS FOR A PARTICULAR PURPOSE.  See the
// GNU General Public License for more details.
//
// You should have received a copy of the GNU General Public License
// along with Moodle.  If not, see <http://www.gnu.org/licenses/>.

/**
 * Strings for component 'customcertelement_tte', language 'id'.
 *
 * Istilah yang sengaja tidak diterjemahkan: TTE, NIK, passphrase, API, Basic Auth,
 * HTTP/HTTPS, dan "Redaksi" - semuanya adalah istilah yang dipakai apa adanya pada
 * layanan penandatanganan dan pada dokumen BSrE.
 *
 * @package    customcertelement_tte
 * @license    http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */

$string['apicredentialsmissing'] = 'Nama pengguna atau kata sandi layanan TTE belum diisi oleh administrator situs.';
$string['apipassword'] = 'Kata sandi API';
$string['apipassword_desc'] = 'Kata sandi Basic Auth untuk akun layanan penandatanganan TTE.';
$string['apisettingsheading'] = 'Koneksi layanan penandatanganan TTE';
$string['apisettingsheading_desc'] = 'Pengaturan ini dipakai bersama oleh setiap elemen TTE pada semua templat sertifikat di situs ini.';
$string['apiurl'] = 'URL dasar API';
$string['apiurl_desc'] = 'URL dasar layanan penandatanganan TTE, misalnya http://10.118.0.37';
$string['apiusername'] = 'Nama pengguna API';
$string['apiusername_desc'] = 'Nama pengguna Basic Auth untuk akun layanan penandatanganan TTE.';
$string['eventsigneraccessdenied'] = 'Tautan passphrase TTE dibuka oleh akun yang salah';
$string['eventsigneruserset'] = 'Akun penanda tangan TTE ditetapkan';
$string['signeruser'] = 'Akun penanda tangan (email atau nama pengguna)';
$string['signeruser_help'] = 'Akun Moodle yang akan dipakai pejabat penanda tangan untuk masuk. Ketik alamat email atau nama penggunanya, lalu tekan tombol periksa untuk memastikan orangnya benar. Tautan hanya berfungsi untuk akun ini; yang disimpan adalah akunnya, bukan teks yang Anda ketik, sehingga ikatannya tetap utuh walau alamat emailnya berubah kemudian.';
$string['signeruserambiguous'] = 'Lebih dari satu akun cocok dengan isian itu. Gunakan nama pengguna, bukan alamat email.';
$string['signeruserbound'] = 'Tautan passphrase diperuntukkan bagi: {$a}';
$string['signerusercannotlogin'] = 'Akun tersebut sama sekali tidak dapat masuk, sehingga tidak dapat menandatangani. Mintalah administrator situs memeriksa metode autentikasinya.';
$string['signerusercheck'] = 'Periksa akun';
$string['signeruserdeleted'] = 'Akun tersebut telah dihapus dan tidak dapat lagi menandatangani.';
$string['signeruserfound'] = 'Akun ditemukan: {$a}';
$string['signeruserguest'] = 'Akun tamu tidak dapat menjadi pejabat penanda tangan.';
$string['signeruserlocked'] = 'Akun penanda tangan tidak dapat diubah karena sebuah passphrase sudah diterima untuk akun ini: {$a}. Kedaluwarsakan dahulu passphrase-nya apabila pejabat lain yang harus menandatangani.';
$string['signeruserlookupratelimited'] = 'Terlalu banyak akun yang dicari dari sini dalam satu jam terakhir. Mohon tunggu sebentar lalu coba lagi.';
$string['signerusernotset'] = 'Akun penanda tangan belum ditetapkan. Tautan passphrase tidak akan terbuka untuk siapa pun sampai akunnya ditetapkan.';
$string['signerusernotsetlink'] = 'Tautan ini belum dapat dibuka oleh siapa pun, karena akun penanda tangannya belum ditetapkan.';
$string['signerusersuspended'] = 'Akun tersebut ditangguhkan dan tidak dapat masuk untuk menandatangani.';
$string['signeruserunconfirmed'] = 'Akun tersebut belum pernah dikonfirmasi, sehingga tidak dapat masuk untuk menandatangani.';
$string['signeruserunknown'] = 'Tidak ada akun di situs ini dengan alamat email atau nama pengguna tersebut.';
$string['signernoaccountset'] = 'Belum ada akun penanda tangan yang ditetapkan untuk tautan ini, sehingga tautan tidak dapat dibuka. Mohon minta pengirimnya menetapkan akun terlebih dahulu.';
$string['signerwrongaccount'] = 'Akun yang sedang Anda gunakan bukan penandatangan untuk link ini. Keluar lalu masuk kembali dengan akun yang menjadi tujuan tautan ini.';
$string['signerwrongaccountlogout'] = 'Keluar dan kembali ke tautan ini';
$string['privacy:metadata:signer'] = 'Akun Moodle mana yang boleh memasukkan passphrase penandatanganan untuk sebuah elemen sertifikat.';
$string['privacy:metadata:signer:attempts'] = 'Berapa kali passphrase yang dimasukkan lewat tautan ini ditolak.';
$string['privacy:metadata:signer:lastfailure'] = 'Kode galat dari percobaan passphrase terakhir yang ditolak.';
$string['privacy:metadata:signer:passphrase'] = 'Passphrase penandatanganan yang dimasukkan pejabat, disimpan terenkripsi. Tidak pernah disertakan dalam ekspor data, karena ini kredensial penandatanganan, bukan catatan tentang orangnya.';
$string['privacy:metadata:signer:status'] ='Apakah sebuah passphrase sudah dimasukkan dan diterima untuk elemen ini.';
$string['privacy:metadata:signer:timemodified'] = 'Waktu catatan penandatanganan ini terakhir diubah.';
$string['privacy:metadata:signer:timeverified'] = 'Waktu passphrase diterima oleh layanan penandatanganan.';
$string['privacy:metadata:signer:userid'] = 'Akun yang boleh membuka tautan passphrase untuk elemen ini dan menandatangani dengannya.';
$string['detailswithheld'] ='Rinciannya tidak ditampilkan, karena jawaban dari layanan penandatanganan dapat memuat kembali kredensial yang dikirimkan kepadanya. Administrator situs yang mengulang pengunduhan ini akan melihat apa yang dilaporkan layanan tersebut.';
$string['insecuretransport'] = 'Layanan penandatanganan dikonfigurasi melalui HTTP biasa. Setiap permintaan penandatanganan membawa kata sandi Basic Auth dan passphrase pejabat penanda tangan dalam bentuk terbaca, sehingga siapa pun yang dapat menyadap segmen jaringan ini bisa mengumpulkannya. Gunakan alamat HTTPS untuk endpoint ini.';
$string['nik'] = 'NIK penanda tangan';
$string['niklocked'] = 'NIK tidak dapat diubah karena tautan passphrase untuk penanda tangan ini sudah diterbitkan. Kedaluwarsakan passphrase lalu buat ulang tautannya apabila pejabat lain yang harus menandatangani.';
$string['nik_help'] = 'NIK (Nomor Induk Kependudukan) pejabat yang sertifikat elektronik terdaftarnya akan dipakai untuk menandatangani sertifikat ini.';
$string['passphrase'] = 'Passphrase penanda tangan';
$string['passphraseexpired'] = 'Passphrase tersimpan untuk penanda tangan ini telah melewati masa berlakunya dan tidak dapat dipakai lagi. Mintalah passphrase baru kepada pejabat yang bersangkutan.';
$string['passphraseexpiredon'] = 'Passphrase kedaluwarsa pada {$a}';
$string['passphraseexpirenow'] = 'Kedaluwarsakan passphrase sekarang';
$string['passphraseexpirednow'] = 'Passphrase tersimpan telah dikedaluwarsakan.';
$string['passphrasevaliditydays'] = 'Masa berlaku passphrase (hari)';
$string['passphrasevaliditydays_desc'] = 'Berapa hari passphrase yang sudah terverifikasi tetap dapat dipakai sebelum kedaluwarsa dan pejabat harus memasukkannya kembali. Isi 0 agar passphrase berlaku tanpa batas waktu.';
$string['passphrasevaliduntil'] = 'Berlaku sampai {$a}';
$string['passphrase_help'] = 'Passphrase sertifikat elektronik milik penanda tangan, sebagaimana terdaftar pada layanan penandatanganan TTE.';
$string['passphraseintro'] = 'Masukkan passphrase sertifikat elektronik Anda. Passphrase langsung diperiksa ke layanan penandatanganan TTE, disimpan dalam bentuk terenkripsi, dan tautan ini berhenti berfungsi begitu passphrase diterima.';
$string['passphraselinkinvalid'] = 'Tautan ini sudah tidak dapat dipakai. Mintalah tautan baru kepada pengirimnya.';
$string['passphraselinkregenerated'] = 'Tautan passphrase baru telah dibuat. Tautan sebelumnya tidak berfungsi lagi.';
$string['passphraselinkvalidupto'] = 'Tautan untuk pejabat penanda tangan, berlaku sampai {$a}:';
$string['passphrasenotverified'] = 'Passphrase penanda tangan TTE belum diverifikasi. Mintalah pejabat penanda tangan membuka tautan passphrase sebelum sertifikat diterbitkan.';
$string['passphrasenotverifiedyet'] = 'Belum diverifikasi';
$string['passphrasepagetitle'] = 'Masukkan passphrase penandatanganan TTE Anda';
$string['passphraseregenerate'] = 'Buat tautan baru';
$string['passphrasesaveelementfirst'] = 'Simpan dahulu elemen ini - tautan passphrase muncul setelah elemen tersimpan.';
$string['passphraseattemptsleft'] = 'Anda memiliki {$a} kesempatan lagi sebelum tautan ini berhenti berfungsi.';
$string['passphraselastfailure'] = 'Percobaan terakhir gagal pada {$a->when} ({$a->reason}).';
$string['passphraserejected'] = 'Layanan penandatanganan tidak menerima passphrase tersebut. Pastikan passphrase itu memang milik NIK yang terdaftar, lalu coba lagi.';
$string['passphrasestatus'] = 'Status passphrase';
$string['passphrasestatus_help'] = 'Pejabat penanda tangan memasukkan sendiri passphrase-nya melalui tautan yang ditampilkan di sini, sehingga passphrase tidak pernah melewati perancang sertifikat ini. Tautan tersebut punya masa berlaku, dan berhenti berfungsi begitu sebuah passphrase diterima.';
$string['passphrasestored'] = 'Passphrase Anda telah diverifikasi dan disimpan. Halaman ini boleh ditutup.';
$string['passphrasesubmit'] = 'Verifikasi dan simpan';
$string['passphrasetemplate'] = 'Templat sertifikat:';
$string['passphraseunreadable'] = 'Passphrase TTE yang tersimpan tidak dapat didekripsi. Mintalah pejabat penanda tangan memasukkannya kembali.';
$string['passphraseverifiedon'] = 'Terverifikasi - {$a}';
$string['certificatepreview'] = 'Pratinjau sertifikat';
$string['pluginname'] = 'TTE (tanda tangan elektronik)';
$string['previewcertificatealt'] = 'Pratinjau sertifikat';
$string['previewratelimited'] = 'Pratinjau ini terlalu sering dibuka dalam satu jam terakhir. Mohon tunggu sebentar lalu coba lagi.';
$string['previewplaceholder'] = 'TTE';
$string['redaksi'] = 'Redaksi';
$string['redaksi_help'] = 'Pesan pengantar yang ditampilkan kepada pejabat penanda tangan pada halaman passphrase, yang menjelaskan apa yang diminta untuk ditandatangani. Kosongkan bila tidak ingin menampilkan pesan apa pun.';
$string['privacy:metadata'] = 'Plugin TTE menyimpan passphrase pejabat penanda tangan, yang bukan merupakan data pribadi milik pengguna Moodle mana pun.';
$string['signtext'] = 'Teks tanda tangan';
$string['signtext_help'] = 'Baris keterangan yang dicetak layanan penandatanganan bersama tanda tangan yang terlihat, misalnya nama dan jabatan pejabat penanda tangan. Kosongkan agar layanan yang menentukan apa yang ditampilkan.';
$string['signtimeout'] = 'Batas waktu penandatanganan (detik)';
$string['signtimeout_desc'] = 'Berapa lama menunggu layanan penandatanganan sebelum menyerah. Permintaan yang masih berjalan setelah batas ini dibatalkan, sehingga pengunduh menerima pesan galat alih-alih halaman yang tidak pernah selesai dimuat. Nilai di bawah 5 diabaikan dan 60 yang dipakai.';
$string['signauthfailed'] = 'Layanan TTE menolak akun API yang dikonfigurasi untuk situs ini, sehingga tidak ada yang dapat ditandatangani. Ini masalah konfigurasi situs, bukan masalah pada passphrase Anda - mohon minta administrator situs memeriksa nama pengguna dan kata sandi layanan TTE. Rincian: {$a}';
$string['signfailed'] = 'Penandatanganan sertifikat melalui layanan TTE gagal: {$a}';
$string['signtransportfailed'] = 'Layanan penandatanganan TTE tidak dapat dihubungi.';
$string['tampilan'] = 'Tampilan tanda tangan';
$string['tampilaninvisible'] = 'Tidak terlihat';
$string['tampilanvisible'] = 'Terlihat';
$string['tokenexpirydays'] = 'Masa berlaku tautan passphrase (hari)';
$string['tokenexpirydays_desc'] = 'Berapa hari tautan passphrase tetap berlaku setelah diterbitkan.';
$string['verifytls'] = 'Verifikasi sertifikat layanan';
$string['verifytls_desc'] = 'Ketika layanan penandatanganan dihubungi melalui HTTPS, periksa bahwa sertifikatnya benar-benar milik alamat tersebut. Mematikan opsi ini membuat koneksi tetap terenkripsi tetapi tidak terautentikasi, artinya siapa pun yang mampu menjawab atas nama alamat itu dapat mengumpulkan passphrase penandatanganan. Matikan hanya untuk layanan yang memakai sertifikat swatanda, dan lebih baik pasang sertifikat tersebut di server ini.';
$string['watermarkbanner'] = 'BELUM DITANDATANGANI SECARA ELEKTRONIK — DOKUMEN INI BUKAN SERTIFIKAT SAH';
$string['watermarkpreview'] = 'PREVIEW';
