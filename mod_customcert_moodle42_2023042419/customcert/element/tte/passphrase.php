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
 * The signing session for the one element a token link names.
 *
 * The token in the link says which element is being signed. It does not say who may
 * sign it: that is the Moodle account bound to the element, and the official has to
 * be logged in as that account before this page shows them anything.
 *
 * This is the single-element sibling of sign.php, and it works the same way. It used
 * to collect a passphrase, check it and keep it; it now collects nothing. It renders
 * an empty password field beside a preview of what is about to be signed, and the
 * browser does the rest: it reads the field, has the service check what is in it, and
 * then sends it back one certificate at a time. The passphrase therefore only ever
 * travels from the browser to the server - no response this file sends contains it, so
 * there is nothing to find in the page source, in a proxy's copy of it, or in anything
 * with access to the DOM. Nothing on this page writes it anywhere either, because
 * nothing on this page ever holds it.
 *
 * @package    customcertelement_tte
 * @license    http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */

require_once(__DIR__ . '/../../../../config.php');

use customcertelement_tte\event\signer_access_denied;
use customcertelement_tte\rate_limiter;
use customcertelement_tte\signer_store;
use customcertelement_tte\signing_loop;
use customcertelement_tte\signing_queue;
use customcertelement_tte\signing_session;

$token = required_param('token', PARAM_ALPHANUM);
$logout = optional_param('logout', 0, PARAM_BOOL);

$pageurl = new moodle_url('/mod/customcert/element/tte/passphrase.php', ['token' => $token]);
$PAGE->set_url($pageurl);
$PAGE->set_context(context_system::instance());
// The ordinary page layout, the same one sign.php uses, so this page carries the site's
// own header and footer. It was 'popup', which on most themes drops both and leaves the
// official looking at a bare white page with Moodle's two standard links at the bottom -
// no way back to the site, and nothing saying which institution asked for their
// signature. This page is not a popup: an official reaches it from a link in an email and
// reads it like any other page, and it is where they type the passphrase of their
// electronic certificate, which is exactly the moment a page should look like the site
// they trust rather than like a frame that lost its surroundings.
$PAGE->set_pagelayout('standard');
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

// Refused outright, before the field that would collect a passphrase is even built:
// every request the loop makes carries it in the body, and on plain HTTP that is in
// the clear. The same question sign.php and the endpoint ask, through the same method,
// so the three ways into the signing path cannot drift apart. A developer debugging a
// local site is the one exception.
if (!signing_session::transport_is_secure()) {
    echo $OUTPUT->header();
    echo $OUTPUT->notification(get_string('signinghttpsrequired', 'customcertelement_tte'), 'error');
    echo $OUTPUT->footer();
    exit;
}

$record = signer_store::get_by_token($token);

// One identical message for missing, expired and exhausted tokens, so this page
// never reveals which tokens exist. This page is reached by token, so a message that
// told a missing token from an expired one from somebody else's would answer, for
// anyone who cared to ask it repeatedly, which tokens this site has.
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

// This link's queue, and only this link's: the official may hold several elements, and
// the one the token names is the one they came here to sign. The filter is applied to
// what the queue returned rather than asked of the database, because every gate the
// queue applies - the account binding, the signing order, a deleted learner - has to
// run first and the element id must not become a way around any of them. The central
// page is where the rest of their work is, and it is linked from the status panel.
$items = [];
foreach (signing_queue::items_for_user((int) $USER->id) as $item) {
    if ((int) $item->elementid === (int) $record->elementid) {
        $items[] = $item;
    }
}

$mform = new \customcertelement_tte\form\signing_form($pageurl);
$mform->set_data(['customcertid' => 0]);

// Nothing posted to this page is read by this file. That is not on its own enough to
// say no response can contain a passphrase: $mform->display() below builds part of this
// response too, and moodleform repopulates its elements from $_POST, which would render
// a posted passphrase straight back into the field's value attribute. What stops that is
// the setConstant('passphrase', '') in signing_form, which wins over a submitted value;
// the disabled submit control means a genuine post should never happen in the first
// place. Both are needed, and neither is a substitute for the other.
if ($items) {
    $PAGE->requires->js_call_amd('customcertelement_tte/signing_session', 'init',
        [signing_loop::config($items, null, (int) $record->elementid)]);
}

echo $OUTPUT->header();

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

// Given an id because this number goes out of date the moment signing starts. The
// endpoint answers every signature with what is still waiting in this page's scope, and
// the module writes that here - otherwise the official reads "waiting: 40" at the top of
// a page whose own progress line says all forty are done.
echo html_writer::tag('p', html_writer::tag('strong',
    get_string('signingtotal', 'customcertelement_tte', count($items)),
    ['id' => 'tte-signing-remaining']));

echo html_writer::tag('h6', get_string('certificatepreview', 'customcertelement_tte'));
$previewurl = new moodle_url('/mod/customcert/element/tte/preview.php', ['token' => $token]);
echo html_writer::tag('iframe', '', [
    'src' => $previewurl->out(false),
    'title' => get_string('previewcertificatealt', 'customcertelement_tte'),
    'style' => 'width: 100%; height: 400px; border: 1px solid #ccc;',
]);

if (!$items) {
    // Nothing is waiting on this element, which is not a refusal and not an error: the
    // official has either finished it or has not been reached yet by the signatures
    // that come before theirs. The link stays open so they can come back to it.
    echo $OUTPUT->notification(get_string('signingnothingtosign', 'customcertelement_tte'), 'info');
    echo html_writer::end_div();
    echo html_writer::end_div();
    echo $OUTPUT->footer();
    exit;
}

// Said before anything starts, not after: a tab closed halfway leaves the signed ones
// signed and the rest in the queue, and the official has to know that is the deal.
//
// Wrapped in something the module can find, because the moment signing finishes this
// warning stops being true: an instruction to keep waiting, sitting above a line saying
// the work is done, is read as the work not being done. The module takes it away.
echo html_writer::div(
    $OUTPUT->notification(get_string('signingkeeptabopen', 'customcertelement_tte'), 'warning'),
    '', ['id' => 'tte-signing-keepopen']);

// Said where the official will look for the button that does not work. The form's
// submit control ships disabled and only the module enables it, so without JavaScript
// nothing can be posted from here at all - which is deliberate, because a passphrase
// in a request body this page has no use for is a secret in a place a web server's
// log, a proxy or a crash handler can keep outside Moodle's reach.
echo html_writer::tag('noscript',
    html_writer::div(get_string('signingneedsjs', 'customcertelement_tte'), 'alert alert-warning'));

// The field is rendered empty, and it is emptied again by the module the moment it has
// read it. It is never given a value by this file.
$mform->display();

echo html_writer::div(
    html_writer::tag('strong', '', ['id' => 'tte-signing-progress']) . ' ' .
    html_writer::tag('span', '', ['id' => 'tte-signing-status']),
    'alert alert-info', ['id' => 'tte-signing-panel', 'role' => 'status', 'aria-live' => 'polite']);
echo html_writer::tag('ul', '', ['id' => 'tte-signing-results', 'class' => 'list-unstyled']);

// Deliberately no link onward to sign.php. An official who signs for several diklat gets
// one link per element from the operator, and that is the whole route in: the central
// queue page is left unadvertised so nobody arrives there by accident and signs work the
// operator has not released yet.

echo html_writer::end_div();
echo html_writer::end_div();
echo $OUTPUT->footer();
