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
 * Serves the signed certificate a QR code was printed with.
 *
 * This is what the QR stamped into a TTE-signed certificate leads to, so it has to
 * work for whoever is holding the paper - which is why there is no require_login at
 * the top. Access follows the same rule the verification page already applies: an
 * activity that allows anyone to verify serves the file to anyone, and one that does
 * not still demands a login and the capability.
 *
 * @package    customcertelement_tte
 * @license    http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */

// This file does not need require_login because certificates can be verifiable by
// guests, skip codechecker here.
// @codingStandardsIgnoreLine
require_once(__DIR__ . '/../../../../config.php');
require_once($CFG->libdir . '/filelib.php');

$code = required_param('code', PARAM_ALPHANUM);

$sql = "SELECT ci.id, c.verifyany, ct.contextid
          FROM {customcert_issues} ci
          JOIN {customcert} c
            ON ci.customcertid = c.id
          JOIN {customcert_templates} ct
            ON c.templateid = ct.id
         WHERE ci.code = :code";

$issue = $DB->get_record_sql($sql, ['code' => $code]);

$verifyurl = new moodle_url('/mod/customcert/verify_certificate.php', ['code' => $code]);

if (!$issue) {
    redirect($verifyurl);
}

$context = context::instance_by_id($issue->contextid, MUST_EXIST);
$cm = get_coursemodule_from_id('customcert', $context->instanceid, 0, false, MUST_EXIST);
$course = $DB->get_record('course', ['id' => $cm->course], '*', MUST_EXIST);

if (!$issue->verifyany) {
    require_login($course, false, $cm);
    require_capability('mod/customcert:verifycertificate', $context);
}

$file = \customcertelement_tte\signed_store::get($context, (int) $issue->id);

if (!$file) {
    // Issued before certificates were kept, or issued without a TTE element. The
    // verification page can still say something truthful about the code.
    $verifyurl->param('contextid', $issue->contextid);
    redirect($verifyurl);
}

// Sent inline so a phone opens it in its PDF viewer instead of downloading a file
// the person then has to go and find.
send_stored_file($file, 0, 0, false);
