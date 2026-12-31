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
 * The module's Indonesian strings that the language pack does not carry.
 *
 * Deliberately short. Almost all of this module's Indonesian comes from the installed
 * language pack, which takes precedence over this file, so a string belongs here only
 * while the pack leaves it in English. These three sit on the public certificate
 * verification page - the one page this module shows to people who are not logged in -
 * where an untranslated word is read by an employer or an auditor rather than by staff.
 *
 * Check with:
 *   get_string_manager()->get_string($key, 'customcert', null, 'id')
 * and drop anything the pack has caught up with.
 *
 * @package    mod_customcert
 * @license    http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */

// Not on the public page, and not a string the pack will ever carry: it is this
// plugin's own. It is what an administrator is told when the bin icon is withheld from a
// signed certificate, and English there is read by staff who work in Indonesian.
$string['cannoteditsignedchain'] = 'Templat sertifikat ini sudah memiliki sertifikat yang ditandatangani, sehingga pejabat penanda tangan dan urutan penandatanganannya tidak dapat diubah lagi. Dokumen yang sudah ditandatangani merekam urutan itu dan tidak bisa disesuaikan dengan urutan lain. Buat templat baru untuk susunan yang baru; sertifikat yang sudah ditandatangani tidak akan terganggu.';
$string['cannotloadoversignedchain'] = 'Templat sertifikat ini sudah memiliki sertifikat yang ditandatangani, sehingga templat lain tidak dapat dimuat ke atasnya. Memuat templat akan menambahkan pejabat penanda tangan pada rantai yang sudah ditutup. Buat templat baru saja.';
$string['deleteissuesigned'] = 'Sertifikat ini sudah ditandatangani secara elektronik dan tidak dapat dihapus lagi. Dokumen yang sudah ditandatangani tidak bisa dibuat ulang.';

$string['verified'] = 'Terverifikasi';
$string['verify'] = 'Verifikasi';
$string['verifycertificate'] = 'Verifikasi sertifikat';
