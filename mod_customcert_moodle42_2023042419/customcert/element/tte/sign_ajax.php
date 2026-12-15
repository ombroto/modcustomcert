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
 * Signs one certificate for the signing official driving the loop on sign.php.
 *
 * One certificate per request, because the passphrase may not outlive the request it
 * was typed into: the browser holds it in memory and sends it again for the next one.
 * A plain endpoint rather than an external function - the only caller is this plugin's
 * own loop, and external_api would wrap a three-field POST in a services declaration
 * and a parameter-description layer without adding one check that sign_one() does not
 * already make.
 *
 * @package    customcertelement_tte
 * @license    http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */

define('AJAX_SCRIPT', true);

require_once(__DIR__ . '/../../../../config.php');

use customcertelement_tte\signing_session;

require_login();

// Checked before a single parameter is read, so a passphrase in a query string is
// refused rather than used - and a request that got that far has already put it in the
// web server's access log, where nothing this plugin does can take it back out.
if (!isset($_SERVER['REQUEST_METHOD']) || strtoupper($_SERVER['REQUEST_METHOD']) !== 'POST') {
    throw new moodle_exception('signingpostrequired', 'customcertelement_tte');
}

require_sesskey();

// The same rule the page applies: the passphrase is in the body of this request, and
// plain HTTP hands it to anyone on the way.
if (!signing_session::transport_is_secure()) {
    throw new moodle_exception('signinghttpsrequired', 'customcertelement_tte');
}

$issueid = required_param('issueid', PARAM_INT);
$elementid = required_param('elementid', PARAM_INT);

// PARAM_RAW: a passphrase is whatever the official's certificate was registered with,
// and cleaning it would turn a correct one into a refused one. It is never printed,
// never stored and never logged, so there is nothing here for it to escape into.
$passphrase = required_param('passphrase', PARAM_RAW);

// Every question about whether this request may spend a signing operation is asked
// inside sign_one(), against the database. Nothing the browser sent is believed but
// the two ids, and the account is this session's, not a field of the post.
$result = signing_session::sign_one((int) $USER->id, $issueid, $elementid, $passphrase);

// Only the code sign_one() returned. A service reply can quote the passphrase straight
// back, so no exception message and no debugging() output goes into this body.
header('Content-Type: application/json; charset=utf-8');
echo json_encode([
    'signed' => (bool) $result->signed,
    'complete' => (bool) $result->complete,
    'reason' => $result->reason,
]);
