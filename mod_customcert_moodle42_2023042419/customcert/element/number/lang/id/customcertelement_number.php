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
 * Strings for the number element, in Indonesian.
 *
 * @package    customcertelement_number
 * @license    http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */

$string['couldnotallocatenumber'] = 'Nomor sertifikat belum dapat ditetapkan: terlalu banyak sertifikat dinomori pada saat yang sama. Silakan coba lagi.';
$string['digits'] = 'Jumlah digit';
$string['digits_help'] = 'Jumlah digit terkecil yang dicetak. Dengan 3 digit, nomor 1 dicetak sebagai 001. Nomor yang melampaui jumlah digit ini dicetak utuh, tidak dipotong, sehingga 1000 tetap 1000.';
$string['direction'] = 'Arah';
$string['direction_help'] = 'Apakah setiap sertifikat mengambil nomor berikutnya ke atas dari sertifikat sebelumnya, atau nomor berikutnya ke bawah.';
$string['directiondecrement'] = 'Menurun';
$string['directionincrement'] = 'Menaik';
$string['invaliddigits'] = 'Jumlah digit harus antara 0 dan 18.';
$string['pluginname'] = 'Nomor';
$string['privacy:metadata'] = 'Elemen nomor mencatat nomor yang dicetak pada setiap sertifikat yang diterbitkan. Catatan itu terikat pada penerbitan sertifikat, bukan pada pengguna, dan dihapus bersama elemennya.';
$string['startfrom'] = 'Mulai dari';
$string['startfrom_help'] = 'Nomor yang diberikan kepada sertifikat pertama yang diterbitkan dari aktivitas ini. Sertifikat berikutnya menghitung naik atau turun dari nomor tersebut, sesuai arah yang dipilih.';
