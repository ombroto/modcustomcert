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
 * Lets the signing official named on a TTE element supply their passphrase.
 *
 * The token in the link says which element is being signed. It does not say who may
 * sign it: that is the Moodle account bound to the element, and the official has to
 * be logged in as that account before this page shows them anything.
 *
 * @package    customcertelement_tte
 * @license    http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */

require_once(__DIR__ . '/../../../../config.php');

use customcertelement_tte\api_client;
use customcertelement_tte\event\signer_access_denied;
use customcertelement_tte\passphrase_rejected_exception;
use customcertelement_tte\rate_limiter;
use customcertelement_tte\service_auth_exception;
use customcertelement_tte\signer_store;
use customcertelement_tte\transport_exception;

$token = required_param('token', PARAM_ALPHANUM);
$logout = optional_param('logout', 0, PARAM_BOOL);

$pageurl = new moodle_url('/mod/customcert/element/tte/passphrase.php', ['token' => $token]);
$PAGE->set_url($pageurl);
$PAGE->set_context(context_system::instance());
$PAGE->set_pagelayout('popup');
$PAGE->set_title(get_string('passphrasepagetitle', 'customcertelement_tte'));
$PAGE->set_heading(get_string('passphrasepagetitle', 'customcertelement_tte'));

// Offered to someone who arrived logged in as the wrong account. The session is ended
// here rather than at /login/logout.php so the official can be sent straight back to
// this link - they are returned to it as an anonymous visitor, and the require_login()
// below is then what records where they were going. Setting $SESSION->wantsurl here
// instead would not survive: require_logout() closes the session for writing on its
// way out, so the assignment would be made to an array nobody writes to disk.
if ($logout) {
    require_sesskey();
    require_logout();

    redirect($pageurl);
}

// Checked before the token is even looked at, so an anonymous visitor learns nothing
// about which tokens exist - not even whether this one does.
require_login();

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

// The token answers "which element"; the account answers "who". A row carried over
// from before accounts were required names nobody, and nobody is not everybody - that
// link stays shut until an operator says whose it is.
if (!signer_store::user_may_open($record, (int) $USER->id)) {
    $expected = signer_store::has_signer_user($record) ? (int) $record->userid : null;

    // Logged for the administrator, who is the only one who can tell a forwarded link
    // from an official with two accounts. Deliberately not counted as a failed
    // attempt: the five tries belong to passphrases the service turned down, and if
    // wrong-account visits spent them, anyone holding the link could lock the official
    // out of it. The logging, unlike the refusal, is rationed - a few lines say
    // everything a thousand identical ones would.
    if (rate_limiter::allow_denial_log($token, (int) $USER->id)) {
        signer_access_denied::create_for_element((int) $element->id,
            (int) $templaterecord->contextid, $expected, 'passphrase')->trigger();
    }

    echo $OUTPUT->header();

    // Says that this is not your link, and nothing about whose it is. The identity of
    // the signing official is one of the things being protected here.
    echo $OUTPUT->notification(get_string(
        $expected !== null ? 'signerwrongaccount' : 'signernoaccountset',
        'customcertelement_tte'), 'error');

    if ($expected !== null) {
        echo html_writer::div(html_writer::link(
            new moodle_url($pageurl, ['logout' => 1, 'sesskey' => sesskey()]),
            get_string('signerwrongaccountlogout', 'customcertelement_tte'),
            ['class' => 'btn btn-primary']), 'mt-3');
    }

    echo $OUTPUT->footer();
    exit;
}

$elementdata = json_decode((string) $element->data);
$nik = $elementdata->nik ?? '';
$maskednik = strlen($nik) > 8
    ? substr($nik, 0, 4) . str_repeat('*', strlen($nik) - 8) . substr($nik, -4)
    : $nik;
$redaksi = $elementdata->redaksi ?? '';

// A module-context template belongs to exactly one course; a template that has
// never been attached to an activity yet (system context) has none to show.
$templatecontext = context::instance_by_id($templaterecord->contextid);
$course = null;
if ($templatecontext->contextlevel == CONTEXT_MODULE) {
    $templatecm = get_coursemodule_from_id('customcert', $templatecontext->instanceid, 0, false, MUST_EXIST);
    $course = $DB->get_record('course', ['id' => $templatecm->course], '*', MUST_EXIST);
}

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
    } catch (service_auth_exception $e) {
        // This site's own API account was refused, so the service never even looked at
        // the passphrase. Burning an attempt here would lock the official out of a link
        // that could not have worked until an administrator fixes the settings.
        $error = $e->getMessage();
    } catch (passphrase_rejected_exception $e) {
        // The one failure the official can do something about. Say so plainly, and say
        // how many tries are left, so they know when to stop and ask for a new link
        // instead of spending the last one guessing.
        signer_store::record_failed_attempt($record->id, $e->get_underlying_code());
        $error = $e->getMessage() . ' ' . get_string('passphraseattemptsleft',
            'customcertelement_tte', signer_store::attempts_left($record->id));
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

echo html_writer::start_div('card mx-auto', ['style' => 'max-width: 95%;']);
echo html_writer::start_div('card-body');
echo html_writer::tag('p', get_string('passphraseintro', 'customcertelement_tte'));

$infolines = [];
if ($course !== null) {
    $coursecontext = \context_course::instance($course->id);
    $infolines[] = html_writer::tag('strong', get_string('course')) . ' ' .
        format_string($course->fullname, true, ['context' => $coursecontext]);
}
$infolines[] = html_writer::tag('strong', get_string('passphrasetemplate', 'customcertelement_tte')) . ' ' .
    format_string($templaterecord->name);
$infolines[] = html_writer::tag('strong', get_string('nik', 'customcertelement_tte')) . ' ' . $maskednik;
echo html_writer::tag('p', implode(html_writer::empty_tag('br'), $infolines));

if ($redaksi !== '') {
    echo html_writer::div(nl2br(s($redaksi)), 'alert alert-info');
}

echo html_writer::tag('h6', get_string('certificatepreview', 'customcertelement_tte'));
$previewurl = new moodle_url('/mod/customcert/element/tte/preview.php', ['token' => $token]);
echo html_writer::tag('iframe', '', [
    'src' => $previewurl->out(false),
    'title' => get_string('previewcertificatealt', 'customcertelement_tte'),
    'style' => 'width: 100%; height: 400px; border: 1px solid #ccc;',
]);

if ($error !== null) {
    echo $OUTPUT->notification($error, 'error');
}

$mform->display();

echo html_writer::end_div();
echo html_writer::end_div();
echo $OUTPUT->footer();
