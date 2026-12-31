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
$string['apifailaccount'] = 'Layanan penandatanganan menolak permintaan ini sebelum sampai ke passphrase Anda. Biasanya ini berarti akun API situs perlu diperiksa, tetapi jawaban yang sama juga bisa berarti hal lain, jadi mohon laporkan saja dan jangan mengetik ulang passphrase Anda. ({$a})';
$string['apifailrefused'] = 'Layanan penandatanganan menolak permintaan ini karena sebab yang bukan passphrase Anda. Mohon laporkan kepada administrator situs. ({$a})';
$string['apifailservice'] = 'Layanan penandatanganan tidak dapat menyelesaikan permintaan ini. Masalahnya ada di layanan tersebut, bukan pada passphrase Anda - silakan coba lagi nanti. ({$a})';
$string['apifailunknown'] = 'Layanan penandatanganan menolak permintaan ini tanpa menyebutkan alasannya. Jika passphrase Anda sudah benar, mohon laporkan hal ini alih-alih mencoba berulang kali. ({$a})';
$string['apifailwrongpassphrase'] = 'Layanan penandatanganan tidak menerima passphrase tersebut. ({$a})';
$string['apipassword'] = 'Kata sandi API';
$string['apipassword_desc'] = 'Kata sandi Basic Auth untuk akun layanan penandatanganan TTE.';
$string['apisettingsheading'] = 'Koneksi layanan penandatanganan TTE';
$string['apisettingsheading_desc'] = 'Pengaturan ini dipakai bersama oleh setiap elemen TTE pada semua templat sertifikat di situs ini.';
$string['apiurl'] = 'URL dasar API';
$string['apiurl_desc'] = 'URL dasar layanan penandatanganan TTE, misalnya http://10.118.0.37';
$string['apiusername'] = 'Nama pengguna API';
$string['apiusername_desc'] = 'Nama pengguna Basic Auth untuk akun layanan penandatanganan TTE.';
$string['eventcertificatesigned'] = 'Sertifikat TTE ditandatangani';
$string['eventcertificatesignfailed'] = 'Penandatanganan sertifikat TTE gagal';
$string['eventpassphrasecheckfailed'] = 'Passphrase TTE tidak dapat diperiksa';
$string['eventpassphraserejected'] = 'Passphrase TTE ditolak';
$string['eventpassphraseverified'] = 'Passphrase TTE diterima';
$string['eventsigneraccessdenied'] = 'Tautan passphrase TTE dibuka oleh akun yang salah';
$string['eventsigneruserset'] = 'Akun penanda tangan TTE ditetapkan';
$string['signednotfound'] = 'Sertifikat tidak ditemukan atau sudah tidak berlaku';
$string['signeruser'] = 'Akun penanda tangan (email atau nama pengguna)';
$string['signeruser_help'] = 'Akun Moodle yang akan dipakai pejabat penanda tangan untuk masuk. Ketik alamat email atau nama penggunanya, lalu tekan tombol periksa untuk memastikan orangnya benar. Tautan hanya berfungsi untuk akun ini; yang disimpan adalah akunnya, bukan teks yang Anda ketik, sehingga ikatannya tetap utuh walau alamat emailnya berubah kemudian.';
$string['signeruserambiguous'] = 'Lebih dari satu akun cocok dengan isian itu. Gunakan nama pengguna, bukan alamat email.';
$string['signeruserbound'] = 'Tautan passphrase diperuntukkan bagi: {$a}';
$string['signerusercannotlogin'] = 'Akun tersebut sama sekali tidak dapat masuk, sehingga tidak dapat menandatangani. Mintalah administrator situs memeriksa metode autentikasinya.';
$string['signerusercheck'] = 'Periksa akun';
$string['signeruserdeleted'] = 'Akun tersebut telah dihapus dan tidak dapat lagi menandatangani.';
$string['signeruserfound'] = 'Akun ditemukan: {$a}';
$string['signeruserguest'] = 'Akun tamu tidak dapat menjadi pejabat penanda tangan.';
$string['signeruserlocked'] = 'Akun penanda tangan tidak dapat diubah karena sebuah passphrase sudah diterima untuk akun ini: {$a}. Apabila pejabat lain yang harus menandatangani, gunakan \'Lepaskan akun penanda tangan\' pada panel status passphrase di bawah - setelah itu akunnya dapat diubah, dan pejabat berikutnya membuktikan passphrase-nya sendiri.';
$string['signeruserrelease'] = 'Lepaskan akun penanda tangan';
$string['signeruserreleaseconfirm'] = 'Lepaskan akun penanda tangan pada elemen ini? Catatan bahwa sebuah passphrase pernah diterima untuk elemen ini akan dibuang dan tautan baru diterbitkan, sehingga pejabat harus memasukkan passphrase-nya lagi. Sesi penandatanganan yang sedang berjalan akan berhenti menandatangani elemen ini. Sertifikat yang sudah tertandatangani tidak terpengaruh.';
$string['signeruserreleased'] = 'Akun penanda tangan telah dilepaskan. Akunnya dapat diubah sekarang, dan tautan baru telah diterbitkan; pejabat berikutnya harus memasukkan passphrase-nya sendiri.';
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
$string['privacy:metadata:signer:lastfailurehttp'] = 'Kode status HTTP yang dijawab layanan penandatanganan untuk percobaan tersebut.';
$string['privacy:metadata:signer:lastfailurecode'] = 'Kode angka milik layanan penandatanganan untuk percobaan tersebut.';
$string['privacy:metadata:signer:lastfailure'] = 'Kode galat dari percobaan passphrase terakhir yang ditolak.';
$string['privacy:metadata:signer:status'] ='Apakah sebuah passphrase sudah dimasukkan dan diterima untuk elemen ini.';
$string['privacy:metadata:signer:timemodified'] = 'Waktu catatan penandatanganan ini terakhir diubah.';
$string['privacy:metadata:signer:timeverified'] = 'Waktu passphrase diterima oleh layanan penandatanganan.';
$string['privacy:metadata:signer:userid'] = 'Akun yang boleh membuka tautan passphrase untuk elemen ini dan menandatangani dengannya.';
$string['privacy:metadata:issuestate'] = 'Satu baris untuk tiap sertifikat terbit yang rantai tanda tangannya sudah tutup, disimpan agar sertifikat yang sudah diserahkan kepada peserta tetap sah betapapun templatenya disunting kemudian.';
$string['privacy:metadata:issuestate:issueid'] = 'Sertifikat terbit yang dimaksud, yang menunjukkan peserta pemiliknya.';
$string['privacy:metadata:issuestate:completed'] = 'Apakah seluruh pejabat yang disebut template sudah menandatanganinya.';
$string['privacy:metadata:issuestate:legacy'] = 'Apakah rantainya tutup sebelum tanda tangan dicatat, sehingga dokumennya adalah satu-satunya bukti.';
$string['privacy:metadata:issuestate:completedtime'] = 'Kapan pejabat terakhir menandatangani, sejauh dapat diketahui.';
$string['privacy:metadata:signature'] = 'Satu baris untuk setiap percobaan penandatanganan pada sertifikat terbit, disimpan sebagai catatan siapa yang menandatangani dan dalam urutan ke berapa. Baris-baris inilah yang menentukan apakah sebuah sertifikat terhitung sudah ditandatangani lengkap, sehingga tidak dihapus ketika data seorang pengguna dihapus.';
$string['privacy:metadata:signature:documentid'] = 'Id dokumen yang dilaporkan layanan penandatanganan, bila ada.';
$string['privacy:metadata:signature:elementid'] = 'Elemen sertifikat yang ditandatangani, yang menunjukkan pejabat penanda tangannya.';
$string['privacy:metadata:signature:issueid'] = 'Sertifikat terbit yang ditandatangani, yang menunjukkan peserta pemiliknya.';
$string['privacy:metadata:signature:nik'] = 'NIK pejabat penanda tangan, sebagaimana tercantum pada elemen sertifikat saat penandatanganan.';
$string['privacy:metadata:signature:httpcode'] = 'Kode status HTTP yang dijawab layanan penandatanganan untuk percobaan yang gagal.';
$string['privacy:metadata:signature:apicode'] = 'Kode angka milik layanan penandatanganan untuk percobaan yang gagal.';
$string['privacy:metadata:signature:userid'] = 'Akun Moodle yang menandatangani sertifikat atau mencobanya.';
$string['privacy:metadata:signature:reason'] = 'Kode galat yang dicatat ketika penandatanganan tidak terjadi.';
$string['privacy:metadata:signature:signorder'] = 'Posisi tanda tangan ini dalam rantai penandatanganan, dihitung mulai dari satu.';
$string['privacy:metadata:signature:status'] = 'Apakah tanda tangan ini berhasil diterapkan atau ditolak.';
$string['privacy:metadata:signature:tampilan'] = 'Apakah tanda tangan dibubuhkan secara tampak pada sertifikat atau diterapkan tanpa tampilan.';
$string['privacy:metadata:signature:timecreated'] = 'Waktu tanda tangan ini dicoba.';
$string['privacy:metadata:core_files'] = 'Sertifikat sejauh yang sudah ditandatangani, disimpan untuk setiap sertifikat terbit agar penandatangan berikutnya melanjutkan hasil kerja penandatangan sebelumnya, bukan menggantinya. Disimpan baik rantai tanda tangannya baru sebagian maupun sudah lengkap.';
$string['privacy:metadata:core_message'] = 'Pesan yang memberi tahu pejabat penanda tangan berapa sertifikat yang menunggu tanda tangannya, dan di kegiatan mana saja.';
$string['privacy:metadata:preference:signernotice'] = 'Kapan pejabat penanda tangan ini terakhir diberi tahu tentang sertifikat yang menunggunya, dan berapa jumlah yang disebut pesan itu, supaya dia tidak diberi tahu hal yang sama setiap hari.';
$string['privacy:path:signedcertificate'] = 'Sertifikat tertandatangani';
$string['insecuretransport'] = 'Layanan penandatanganan dikonfigurasi melalui HTTP biasa. Setiap permintaan penandatanganan membawa kata sandi Basic Auth dan passphrase pejabat penanda tangan dalam bentuk terbaca, sehingga siapa pun yang dapat menyadap segmen jaringan ini bisa mengumpulkannya. Gunakan alamat HTTPS untuk endpoint ini.';
$string['nik'] = 'NIK penanda tangan';
$string['nikinvalid'] = 'NIK harus terdiri atas tepat 16 digit angka, tanpa spasi atau karakter lain.';
$string['niklocked'] = 'NIK tidak dapat diubah karena tautan passphrase untuk penanda tangan ini sudah diterbitkan. Apabila pejabat lain yang harus menandatangani, tambahkan elemen TTE baru untuk pejabat tersebut dan jangan mengubah elemen ini, agar catatan siapa yang menandatangani tetap akurat.';
$string['nik_help'] = 'NIK (Nomor Induk Kependudukan) pejabat yang sertifikat elektronik terdaftarnya akan dipakai untuk menandatangani sertifikat ini.';
$string['passphrase'] = 'Passphrase penanda tangan';
$string['passphrase_help'] = 'Passphrase sertifikat elektronik milik penanda tangan, sebagaimana terdaftar pada layanan penandatanganan TTE.';
$string['passphraseintro'] = 'Masukkan passphrase sertifikat elektronik Anda. Passphrase diperiksa ke layanan penandatanganan TTE, lalu peramban Anda memakainya untuk menandatangani sertifikat yang menunggu pada elemen ini, satu per satu. Passphrase tidak pernah disimpan: halaman ini tidak menyimpan salinannya, dan Anda mengetiknya lagi pada sesi penandatanganan berikutnya. Tautan ini tetap berfungsi, karena tautan inilah jalan Anda kembali ke antrean ini.';
$string['passphraselinkinvalid'] = 'Tautan ini sudah tidak dapat dipakai. Mintalah tautan baru kepada pengirimnya.';
$string['passphraselinkregenerated'] = 'Tautan passphrase baru telah dibuat. Tautan sebelumnya tidak berfungsi lagi.';
$string['passphraselinkvalidupto'] = 'Tautan untuk pejabat penanda tangan, berlaku sampai {$a}:';
$string['passphrasenotverified'] = 'Passphrase penanda tangan TTE belum diverifikasi. Mintalah pejabat penanda tangan membuka tautan passphrase sebelum sertifikat diterbitkan.';
$string['passphrasenotverifiedyet'] = 'Belum diverifikasi';
$string['passphrasepagetitle'] = 'Tandatangani sertifikat yang menunggu Anda';
$string['passphraseregenerate'] = 'Buat tautan baru';
$string['passphrasesaveelementfirst'] = 'Simpan dahulu elemen ini - tautan passphrase muncul setelah elemen tersimpan.';
$string['passphrasetoomanychecks'] = 'Anda terlalu sering memeriksa passphrase dalam satu jam terakhir. Setiap pemeriksaan adalah permintaan nyata ke layanan penandatanganan, sehingga jumlahnya dibatasi. Mohon tunggu dan coba lagi nanti.';
$string['passphraseattemptsleft'] = 'Anda memiliki {$a} kesempatan lagi sebelum tautan ini berhenti berfungsi.';
$string['passphraselastfailurecode'] = 'kode layanan {$a}';
$string['passphraselastfailure'] = 'Percobaan terakhir gagal pada {$a->when} ({$a->reason}).';
$string['passphraserejected'] = 'Layanan penandatanganan tidak menerima passphrase tersebut. Pastikan passphrase itu memang milik NIK yang terdaftar, lalu coba lagi.';
$string['passphrasestatus'] = 'Status passphrase';
$string['passphrasestatus_help'] = 'Pejabat penanda tangan memasukkan sendiri passphrase-nya melalui tautan yang ditampilkan di sini, sehingga passphrase tidak pernah melewati perancang sertifikat ini. Passphrase tidak pernah disimpan: passphrase diperiksa ke layanan penandatanganan lalu dibuang, dan pejabat memasukkannya kembali setiap kali menandatangani. Tautan tersebut punya masa berlaku, tetapi tetap berfungsi setelah sebuah passphrase diterima, karena tautan itu juga jalan pejabat menuju antrean penandatanganannya.';
$string['passphrasetemplate'] = 'Templat sertifikat:';
$string['passphraseverifiedon'] = 'Terverifikasi - {$a}';
$string['cannotaddsignedchain'] = 'Templat ini sudah memiliki sertifikat yang ditandatangani, sehingga pejabat penanda tangan lain tidak dapat ditambahkan. Menambahkan pejabat akan membuka kembali setiap sertifikat yang sudah ditandatangani dan meminta tanda tangan pada dokumen yang sudah dipegang peserta. Buat templat baru untuk rantai yang baru.';
$string['certificatepreview'] = 'Pratinjau sertifikat';
$string['pluginname'] = 'TTE (tanda tangan elektronik)';
$string['previewcertificatealt'] = 'Pratinjau sertifikat';
$string['previewratelimited'] = 'Pratinjau ini terlalu sering dibuka dalam satu jam terakhir. Mohon tunggu sebentar lalu coba lagi.';
$string['previewplaceholder'] = 'TTE';
$string['reason_awaitingdownload'] = 'Layanan sudah menandatangani sertifikat ini dan dokumen bertanda tangannya belum sampai ke situs ini. Tidak ada tanda tangan ganda dan tidak ada lagi yang perlu Anda lakukan: percobaan berikutnya hanya meminta dokumennya, bukan tanda tangan baru. Bila besok masih ada di sini, beri tahu administrator situs.';
$string['reason_alreadysigned'] = 'Tanda tangan Anda sudah ada pada sertifikat ini. Tidak ada lagi yang perlu Anda lakukan untuknya.';
$string['reason_issuenotsignable'] = 'Sertifikat ini tidak dapat lagi ditandatangani dengan tanda tangan ini. Mintalah penyusun sertifikat memeriksa templat-nya.';
$string['reason_nopartialdocument'] = 'Dokumen yang ditandatangani pejabat sebelumnya tidak ditemukan, sehingga tidak ada berkas yang bisa dibubuhi tanda tangan Anda. Mintalah administrator situs mencarinya sebelum Anda mencoba lagi.';
$string['reason_passphraserejected'] = 'Layanan penandatanganan tidak menerima passphrase Anda pada sertifikat ini. Periksa bahwa itu passphrase milik NIK Anda yang terdaftar. Mengulang dengan passphrase yang sama tidak akan menolong.';
$string['reason_predecessorunsigned'] = 'Pejabat yang berada lebih dahulu dalam urutan penandatanganan belum menandatangani sertifikat ini. Sertifikat ini akan kembali ke antrean Anda begitu beliau menandatanganinya, jadi biarkan dulu.';
$string['reason_signauthfailed'] = 'Layanan penandatanganan menolak permintaan ini sebelum sampai ke passphrase Anda, jadi tidak ada yang ditandatangani dan tidak ada yang keliru dengan yang Anda ketik. Ini soal pengaturan situs, bukan sesuatu yang bisa Anda perbaiki - mintalah administrator situs memeriksa pengaturan layanan TTE.';
$string['reason_signernotbound'] = 'Sertifikat ini bukan bagian Anda untuk ditandatangani. Pastikan Anda masuk dengan akun yang menerima tautan penandatanganan.';
$string['reason_unknown'] = 'Sertifikat ini tidak dapat ditandatangani, dan layanan penandatanganan memberi alasan yang tidak dikenali situs ini. Silakan laporkan kepada administrator situs, yang dapat melihat rinciannya di log penandatanganan.';
$string['reason_signernotverified'] = 'Layanan penandatanganan belum menerima passphrase Anda. Ketik ulang pada halaman ini, dan mintalah tautan baru kepada administrator situs bila terus ditolak.';
$string['reason_signfailed'] = 'Penandatanganan sertifikat ini gagal di layanan penandatanganan. Tidak ada yang keliru dengan passphrase Anda. Layak dicoba lagi beberapa menit lagi, dan layak dilaporkan kepada administrator situs bila terus berulang.';
$string['reason_signinginprogress'] = 'Sertifikat ini sedang ditandatangani. Tunggu sebentar lalu coba lagi.';
$string['reason_signrefusedunknown'] = 'Layanan penandatanganan menolak sertifikat ini tanpa menyebut alasan. Gangguan semacam ini sering hilang sendiri, jadi sudah dicoba ulang; bila masih tersisa di sini, laporkan kepada administrator situs.';
$string['reason_signrequestrefused'] = 'Layanan penandatanganan menolak sertifikat ini, dengan alasan yang bukan passphrase Anda. Mengulang kemungkinan besar tidak menolong - silakan laporkan kepada administrator situs.';
$string['reason_signservicefailed'] = 'Layanan penandatanganan tidak dapat menyelesaikan sertifikat ini. Gangguan ada di layanan, bukan pada passphrase Anda, jadi sudah dicoba ulang; bila masih tersisa di sini, tinggalkan dulu dan kembali nanti.';
$string['reason_signtransportfailed'] = 'Situs ini tidak dapat menghubungi layanan penandatanganan untuk sertifikat ini. Tidak ada yang ditandatangani dan tidak ada kuota yang terpakai, jadi sudah dicoba ulang; bila masih tersisa di sini, layanannya kemungkinan sedang mati.';
$string['reason_toomanyfailures'] = 'Terlalu banyak upaya penandatanganan gagal pada tanda tangan ini dalam satu jam terakhir, sehingga penandatanganan dengannya dijeda sampai jam tersebut berakhir. Hal ini tidak menyatakan apa pun tentang passphrase Anda. Tunggu sampai satu jam itu berakhir lalu buka lagi halaman ini; yang sudah ditandatangani tidak terpengaruh.';
$string['redaksi'] = 'Redaksi';
$string['redaksi_help'] = 'Pesan pengantar yang ditampilkan kepada pejabat penanda tangan pada halaman passphrase, yang menjelaskan apa yang diminta untuk ditandatangani. Kosongkan bila tidak ingin menampilkan pesan apa pun.';
$string['taskunboundbacklog'] = '{$a->certificates} sertifikat menunggu di belakang {$a->elements} elemen penandatanganan yang belum memiliki akun penanda tangan. Tidak ada yang dapat menandatanganinya dan tidak ada pejabat penanda tangan yang dikabari sampai sebuah akun ditetapkan pada tiap elemen tersebut.';
$string['reminderdays'] = 'Jarak hari antar pengingat untuk pejabat penanda tangan';
$string['reminderdays_desc'] = 'Pejabat penanda tangan dikabari segera setelah antreannya berisi lebih banyak sertifikat daripada yang tercatat di pesan terakhir. Jika tidak ada yang baru, mereka hanya diingatkan lagi setelah sekian hari ini, selama masih ada sertifikat yang menunggu. Nilai di bawah 1 diabaikan dan 7 dipakai sebagai gantinya. Jam pengiriman pesan diatur pada tugas terjadwal "Kabari pejabat penanda tangan tentang sertifikat yang menunggu".';
$string['messageprovider:signerqueue'] = 'Sertifikat menunggu tanda tangan Anda';
$string['privacy:metadata'] = 'Plugin TTE mencatat akun Moodle mana yang menandatangani setiap elemen sertifikat, apakah akun tersebut pernah memiliki passphrase yang diterima layanan penandatanganan, dan tautan yang dipakai akun itu untuk menuju antrean penandatanganannya. Plugin ini juga menyimpan setiap sertifikat terbit sejauh yang sudah ditandatangani, serta memberi tahu pejabat penanda tangan berapa yang menunggunya. Passphrase-nya sendiri tidak pernah disimpan, baik di basis data, sesi, maupun di tempat lain.';
$string['signtext'] = 'Teks tanda tangan';
$string['signtext_help'] = 'Baris keterangan yang dicetak layanan penandatanganan bersama tanda tangan yang terlihat, misalnya nama dan jabatan pejabat penanda tangan. Kosongkan agar layanan yang menentukan apa yang ditampilkan.';
$string['signtimeout'] = 'Batas waktu penandatanganan (detik)';
$string['signtimeout_desc'] = 'Berapa lama menunggu layanan penandatanganan sebelum menyerah. Permintaan yang masih berjalan setelah batas ini dibatalkan, sehingga penanda tangan menerima pesan galat alih-alih halaman yang tidak pernah selesai dimuat.'
    . ' Nilai ini harus lebih kecil daripada batas tunggu proxy atau load balancer di depan situs ini - lazimnya 60 detik. Yang menyerah lebih dulu itulah yang terdengar oleh pejabat, dan proxy menjawab dengan halaman galat, bukan dengan alasan yang bisa dijelaskan plugin ini.'
    . ' Nilai di bawah 5 diabaikan dan 50 yang dipakai.';
$string['signauthfailed'] = 'Layanan TTE menolak permintaan ini sebelum sampai ke passphrase Anda, sehingga tidak ada yang dapat ditandatangani. Penyebab yang paling mungkin adalah akun API yang dikonfigurasi untuk situs ini, tetapi jawaban seperti ini pernah pula berarti hal lain - mohon minta administrator situs memeriksa pengaturan layanan TTE sambil menyebutkan rincian di bawah. Ini bukan masalah pada passphrase Anda. Rincian: {$a}';
$string['signfailed'] = 'Penandatanganan sertifikat melalui layanan TTE gagal: {$a}';
$string['signrefusedunknown'] = 'Layanan TTE menolak menandatangani sertifikat ini tanpa menyebutkan alasannya. Mohon laporkan rincian berikut kepada administrator situs: {$a}';
$string['signrequestrefused'] = 'Layanan TTE menolak menandatangani sertifikat ini, karena sebab yang bukan passphrase. Mohon laporkan rincian berikut kepada administrator situs: {$a}';
$string['signservicefailed'] = 'Layanan TTE tidak dapat menyelesaikan permintaan penandatanganan. Masalahnya ada di layanan tersebut, bukan pada passphrase, jadi tidak ada salahnya dicoba lagi nanti. Rincian: {$a}';
$string['signerqueueactivity'] = '{$a->course}, {$a->activity}: {$a->count}';
$string['signerqueuelink'] = 'Buka antrean penandatanganan Anda kapan pun Anda siap:';
$string['signerqueuelinkname'] = 'Buka antrean penandatanganan';
$string['signerqueuemessage'] = 'Sertifikat yang menunggu tanda tangan elektronik Anda: {$a}. Sertifikat tersebut ada di kegiatan berikut:';
$string['signerqueuemore'] = 'dan {$a} kegiatan lainnya';
$string['signerqueueoutro'] = 'Pesan ini tidak menetapkan tenggat waktu. Penandatanganan dilakukan di halaman antrean pada tautan di bawah, tempat Anda mengetik sendiri passphrase Anda setiap kali. Peserta baru akan menerima sertifikat final mereka setelah seluruh tanda tangan pada sertifikat itu lengkap.';
$string['signerqueuesubject'] = 'Sertifikat menunggu tanda tangan Anda: {$a}';
$string['signingallactivities'] = 'Semua kegiatan';
$string['signingalllink'] = 'Buka antrean lengkap pejabat penanda tangan, lintas semua kegiatan:';
$string['signingoutcomeallsigned'] = 'Berhasil. Semua sertifikat telah ditandatangani.';
$string['signingoutcomenonesigned'] = 'Tidak ada sertifikat yang ditandatangani.';
$string['signingoutcomepartial'] = 'Selesai, tetapi tidak semuanya berhasil ditandatangani.';
$string['signingfilter'] = 'Kegiatan';
$string['signinggatewaytimeout'] = 'Layanan penandatanganan terlalu lama menjawab, dan sambungan terputus selagi menunggunya. Tunggu beberapa menit lalu coba lagi.'
    . ' Tidak ada yang ditandatangani.';
$string['signinghttpsrequired'] = 'Sertifikat hanya dapat ditandatangani melalui koneksi aman (https), karena passphrase Anda ikut terkirim pada setiap permintaan penandatanganan. Situs ini diakses melalui http biasa, sehingga penandatanganan dimatikan di sini. Mintalah administrator situs memindahkan situs ini ke https.';
$string['signingintro'] = 'Sertifikat berikut menunggu tanda tangan elektronik Anda. Ketik passphrase sertifikat elektronik Anda satu kali, lalu halaman ini akan menandatanganinya satu per satu. Passphrase Anda tidak disimpan di mana pun: hanya dipegang oleh halaman ini selama halaman ini terbuka.';
$string['signingitemfailed'] = '{$a->learnername}: {$a->reason}';
$string['signinginterrupted'] = 'Sambungan terputus sebelum jawabannya datang. Sertifikat ini bisa saja tetap berhasil ditandatangani, jadi jangan menandatanganinya lagi:'
    . ' muat ulang halaman ini dan halaman akan menampilkan sisa antrean Anda.';
$string['signinginterruptedslow'] = 'Layanan penandatanganan terlalu lama menjawab, dan sambungan terputus selagi menunggunya. Sertifikat ini bisa saja tetap berhasil'
    . ' ditandatangani, jadi jangan menandatanganinya lagi: muat ulang halaman ini dan halaman akan menampilkan sisa antrean Anda.';
$string['signingkeeptabopen'] = 'Biarkan tab ini tetap terbuka sampai penandatanganan selesai. Bila ditutup atau Anda meninggalkan halaman ini, sertifikat yang sudah ditandatangani tetap tersimpan dan sisanya kembali masuk antrean Anda untuk lain waktu.';
$string['signingnetworkfailed'] = 'Situs ini tidak dapat dihubungi, sehingga sertifikat ini belum ditandatangani. Sertifikat ini tetap berada di antrean Anda.';
$string['signingneedsjs'] = 'Penandatanganan memerlukan JavaScript, yang sedang dimatikan di peramban ini. Tombol mulai tetap nonaktif sampai JavaScript dinyalakan, supaya passphrase Anda tidak pernah terkirim ke tempat yang tidak memakainya. Nyalakan JavaScript untuk situs ini lalu muat ulang halaman.';
$string['signingmorequeued'] = 'Ada sertifikat lain yang menjadi siap untuk Anda selagi Anda menandatangani: {$a->count}. Muat ulang halaman ini untuk menandatanganinya.';
$string['signingnothingtosign'] = 'Tidak ada sertifikat yang menunggu tanda tangan Anda saat ini.';
$string['signingpagetitle'] = 'Tanda tangani sertifikat';
$string['signingpostrequired'] = 'Permintaan penandatanganan harus dikirim sebagai POST.';
$string['signingprogress'] = '{$a->done} dari {$a->total}';
$string['signingretrying'] = 'Layanan penandatanganan gagal pada sebagian sertifikat. Sebentar lagi dicoba ulang: {$a->count}.';
$string['signingstart'] = 'Mulai menandatangani';
$string['signingsummaryuncertain'] = 'Belum pasti: {$a->count}. Permintaan itu terputus sebelum jawabannya kembali, jadi bisa jadi sudah ditandatangani, bisa jadi belum - muat ulang halaman ini untuk melihat mana yang masih menunggu.';
$string['signingsummary'] = 'Ditandatangani: {$a->signed}. Belum ditandatangani: {$a->failed}. Masih menunggu: {$a->pending}.';
$string['signingtotal'] = 'Sertifikat yang menunggu tanda tangan Anda: {$a}';
$string['signingunknownaction'] = 'Itu bukan tindakan yang dikenali oleh sesi penandatanganan.';
$string['signingverified'] = 'Passphrase Anda diterima. Penandatanganan dimulai - biarkan tab ini tetap terbuka.';
$string['signingverifying'] = 'Memeriksa passphrase Anda pada layanan penandatanganan...';
$string['signingwaiting'] = 'Menunggu permintaan penandatanganan lain pada sertifikat ini selesai.';
$string['signtransportfailed'] = 'Layanan penandatanganan TTE tidak dapat dihubungi.';
$string['statusheading'] = 'Tanda tangan';
$string['statuspartial'] = 'Ditandatangani {$a->signed} dari {$a->total}';
$string['statuspreview'] = 'Pratinjau - belum ditandatangani';
$string['statussigned'] = 'Sudah ditandatangani';
$string['tampilan'] = 'Tampilan tanda tangan';
$string['tampilaninvisible'] = 'Tidak terlihat';
$string['tampilanvisible'] = 'Terlihat';
$string['tasknotifysigners'] = 'Kabari pejabat penanda tangan tentang sertifikat yang menunggu';
$string['tokenexpirydays'] = 'Masa berlaku tautan passphrase (hari)';
$string['tokenexpirydays_desc'] = 'Berapa hari tautan passphrase tetap berlaku setelah diterbitkan.';
$string['verifynotsigned'] = 'Terdaftar, belum ditandatangani secara elektronik - belum sah';
$string['verifynotsigned_help'] = 'Kode ini milik sertifikat yang benar-benar diterbitkan, tetapi para pejabat yang namanya tercantum belum semuanya menandatanganinya. Selama belum, tidak ada dokumen yang sah secara hukum di balik kode ini.';
$string['verifysigneddocument'] = 'Lihat dokumen bertanda tangan';
$string['verifytls'] = 'Verifikasi sertifikat layanan';
$string['verifytls_desc'] = 'Ketika layanan penandatanganan dihubungi melalui HTTPS, periksa bahwa sertifikatnya benar-benar milik alamat tersebut. Mematikan opsi ini membuat koneksi tetap terenkripsi tetapi tidak terautentikasi, artinya siapa pun yang mampu menjawab atas nama alamat itu dapat mengumpulkan passphrase penandatanganan. Matikan hanya untuk layanan yang memakai sertifikat swatanda, dan lebih baik pasang sertifikat tersebut di server ini.';
$string['watermarkbanner'] = 'BELUM DITANDATANGANI SECARA ELEKTRONIK — DOKUMEN INI BUKAN SERTIFIKAT SAH';
$string['watermarkpreview'] = 'PREVIEW';
