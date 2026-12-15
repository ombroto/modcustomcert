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
 * Checks a passphrase, and signs one certificate at a time with it.
 *
 * Both halves of the signing session arrive here, because both carry the passphrase
 * and both therefore need the same four gates: a login, a POST, a sesskey and HTTPS.
 * Two files would have been two copies of that sequence, and the day they drift is the
 * day one of them is signing over plain HTTP.
 *
 * One certificate per request, because the passphrase may not outlive the request it
 * was typed into: the browser holds it in memory and sends it again for the next one.
 * A plain endpoint rather than an external function - the only caller is this plugin's
 * own loop, and external_api would wrap a short POST in a services declaration and a
 * parameter-description layer without adding one check that is not already made here.
 *
 * Nothing this file answers with ever contains the passphrase.
 *
 * @package    customcertelement_tte
 * @license    http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */

define('AJAX_SCRIPT', true);

require_once(__DIR__ . '/../../../../config.php');

use customcertelement_tte\signing_request;
use customcertelement_tte\signing_session;

require_login();

// Checked before a single parameter is read, so a passphrase in a query string is
// refused rather than used - and a request that got that far has already put it in the
// web server's access log, where nothing this plugin does can take it back out.
if (!isset($_SERVER['REQUEST_METHOD']) || strtoupper($_SERVER['REQUEST_METHOD']) !== 'POST') {
    throw new moodle_exception('signingpostrequired', 'customcertelement_tte');
}

// Released the moment the session has nothing left to say. Everything above needs it -
// require_login() reads it and require_sesskey() checks a key that lives in it - and
// nothing below writes to it: the verify and sign paths read the database, take a core
// lock, call the service and queue a task, and the only session-backed thing they touch
// is $USER, which stays readable after this. Without it one signing request holds the
// PHP session lock for the whole round trip to the service, which is up to the signing
// timeout (60 seconds by default). A three hundred certificate run would then freeze
// every other Moodle tab the official has open for hours - and the obvious way out of a
// frozen tab is to close it, which is the one thing the signing page tells them not to
// do.
//
// write_close() stops the session being written, not read, so a later edit that meant to
// keep something in $SESSION would lose it silently. Nothing on this path may keep
// anything there anyway: this request carries a passphrase, and $SESSION is one of the
// places BSrE forbids it to rest.
require_sesskey();
\core\session\manager::write_close();

// The same rule the page applies, through the same method: the passphrase is in the
// body of this request, and plain HTTP hands it to anyone on the way.
if (!signing_session::transport_is_secure()) {
    throw new moodle_exception('signinghttpsrequired', 'customcertelement_tte');
}

$action = optional_param('action', 'sign', PARAM_ALPHA);

// Named rather than guessed: anything that is not one of these two would otherwise
// be treated as a signature request. Nothing is unsafe either way, because every
// gate above and every check inside sign_one() still applies, but a request nobody
// meant to send should be refused rather than acted on.
if ($action !== 'sign' && $action !== 'verify') {
    throw new moodle_exception('signingunknownaction', 'customcertelement_tte');
}

$elementid = required_param('elementid', PARAM_INT);

// PARAM_RAW: a passphrase is whatever the official's certificate was registered with,
// and cleaning it would turn a correct one into a refused one. It is never printed,
// never stored and never logged, so there is nothing here for it to escape into.
$passphrase = required_param('passphrase', PARAM_RAW);

if ($action === 'verify') {
    // Checked once, before the loop starts: a passphrase the service will turn down
    // must not be tried against three hundred certificates, because each try spends one
    // of the five attempts this official's link has left.
    $answer = signing_request::verify((int) $USER->id, $elementid, $passphrase);
} else {
    $issueid = required_param('issueid', PARAM_INT);

    // Every question about whether this request may spend a signing operation is asked
    // inside sign_one(), against the database. Nothing the browser sent is believed but
    // the two ids, and the account is this session's, not a field of the post.
    $result = signing_session::sign_one((int) $USER->id, $issueid, $elementid, $passphrase);

    // What is still waiting after this one, in the scope the page the loop is running on
    // narrowed its queue to. The loop was handed its list when the page loaded, so it
    // cannot know that finishing position 1 of a chain has just made position 2 eligible
    // - those certificates were not in the list and never will be. Without this the
    // official is told "done" and leaves with work still queued.
    //
    // Counted for this account only, and the scope can only narrow it further, so a
    // number typed into either of these parameters cannot reveal anything about anyone
    // else's queue.
    $scopecustomcertid = optional_param('scopecustomcertid', 0, PARAM_INT);
    $scopeelementid = optional_param('scopeelementid', 0, PARAM_INT);

    // Only the code sign_one() returned. A service reply can quote the passphrase
    // straight back, so no exception message and no debugging() output goes in here.
    $answer = [
        'signed' => (bool) $result->signed,
        'complete' => (bool) $result->complete,
        'reason' => $result->reason,
        'remaining' => \customcertelement_tte\signing_queue::count_for_user((int) $USER->id,
            $scopecustomcertid > 0 ? $scopecustomcertid : null,
            $scopeelementid > 0 ? $scopeelementid : null),
    ];
}

header('Content-Type: application/json; charset=utf-8');
echo json_encode($answer);
