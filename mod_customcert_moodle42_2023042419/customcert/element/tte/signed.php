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

$sql = "SELECT ci.id, c.verifyany, ct.contextid, ct.id AS templateid
          FROM {customcert_issues} ci
          JOIN {customcert} c
            ON ci.customcertid = c.id
          JOIN {customcert_templates} ct
            ON c.templateid = ct.id
         WHERE ci.code = :code";

$issue = $DB->get_record_sql($sql, ['code' => $code]);

$verifyurl = new moodle_url('/mod/customcert/verify_certificate.php', ['code' => $code]);

if (!$issue) {
    // Said here rather than by sending the reader on to the verification page. That page
    // defaults to the system context when it is not told one, and there is no context to
    // tell it - the code matched nothing, so there is no activity behind it. At system
    // context the page demands either the site setting or the capability to verify any
    // certificate, so somebody holding a printout with a mistyped or revoked code was
    // answered "you do not have permission", which is not what happened and tells them
    // nothing about the document in their hand.
    $PAGE->set_context(context_system::instance());
    $PAGE->set_url(new moodle_url('/mod/customcert/element/tte/signed.php', ['code' => $code]));
    // The full page, not 'popup': whoever is reading this typed or scanned a code that
    // matched nothing, and the site's own footer is where the link to the certificate
    // validation page and the institution's contact details are. A bare page tells them
    // their document is unknown and then offers them nowhere to go.
    $PAGE->set_pagelayout('standard');
    $PAGE->set_title(get_string('signednotfound', 'customcertelement_tte'));
    $PAGE->set_heading(get_string('signednotfound', 'customcertelement_tte'));

    echo $OUTPUT->header();
    echo $OUTPUT->notification(get_string('signednotfound', 'customcertelement_tte'), 'error');
    echo $OUTPUT->footer();
    exit;
}

$context = context::instance_by_id($issue->contextid, MUST_EXIST);
$cm = get_coursemodule_from_id('customcert', $context->instanceid, 0, false, MUST_EXIST);
$course = $DB->get_record('course', ['id' => $cm->course], '*', MUST_EXIST);

if (!$issue->verifyany) {
    require_login($course, false, $cm);
    require_capability('mod/customcert:verifycertificate', $context);
}

// The finished document only, read through the one rule every reader of it shares - not
// whatever is in the store. Since signing became the officials' own work, a document is
// kept after each signature so the next official has something to sign, so the store holds
// partially signed certificates as a matter of course: two of three officials, unmarked and
// perfectly real. This is the public verification route, and with verifyany it answers
// without a login at all, so serving one of those would tell a prospective employer or an
// auditor that an unfinished certificate is authentic - through the one endpoint whose
// whole purpose is attesting that it is. The spec's rule is exactly this: the signature
// rows decide, never the presence of a file.
$file = \customcertelement_tte\signing_progress::completed_document($context,
    (int) $issue->templateid, (int) $issue->id);

if (!$file) {
    // Three cases, and the honest answer to all three is not a PDF: issued before
    // certificates were kept, issued without a TTE element, or a chain that has not
    // finished. The verification page can still say something truthful about the code.
    $verifyurl->param('contextid', $issue->contextid);
    redirect($verifyurl);
}

// Sent inline so a phone opens it in its PDF viewer instead of downloading a file
// the person then has to go and find.
send_stored_file($file, 0, 0, false);
