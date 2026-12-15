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

use customcertelement_tte\api_client;
use customcertelement_tte\passphrase_rejected_exception;
use customcertelement_tte\service_auth_exception;
use customcertelement_tte\signer_store;
use customcertelement_tte\signing_queue;
use customcertelement_tte\signing_session;
use customcertelement_tte\transport_exception;

require_login();

// Checked before a single parameter is read, so a passphrase in a query string is
// refused rather than used - and a request that got that far has already put it in the
// web server's access log, where nothing this plugin does can take it back out.
if (!isset($_SERVER['REQUEST_METHOD']) || strtoupper($_SERVER['REQUEST_METHOD']) !== 'POST') {
    throw new moodle_exception('signingpostrequired', 'customcertelement_tte');
}

require_sesskey();

// The same rule the page applies, through the same method: the passphrase is in the
// body of this request, and plain HTTP hands it to anyone on the way.
if (!signing_session::transport_is_secure()) {
    throw new moodle_exception('signinghttpsrequired', 'customcertelement_tte');
}

$action = optional_param('action', 'sign', PARAM_ALPHA);
$elementid = required_param('elementid', PARAM_INT);

// PARAM_RAW: a passphrase is whatever the official's certificate was registered with,
// and cleaning it would turn a correct one into a refused one. It is never printed,
// never stored and never logged, so there is nothing here for it to escape into.
$passphrase = required_param('passphrase', PARAM_RAW);

if ($action === 'verify') {
    // Checked once, before the loop starts: a passphrase the service will turn down
    // must not be tried against three hundred certificates, because each try spends one
    // of the five attempts this official's link has left.
    $answer = tte_sign_verify((int) $USER->id, $elementid, $passphrase);
} else {
    $issueid = required_param('issueid', PARAM_INT);

    // Every question about whether this request may spend a signing operation is asked
    // inside sign_one(), against the database. Nothing the browser sent is believed but
    // the two ids, and the account is this session's, not a field of the post.
    $result = signing_session::sign_one((int) $USER->id, $issueid, $elementid, $passphrase);

    // Only the code sign_one() returned. A service reply can quote the passphrase
    // straight back, so no exception message and no debugging() output goes in here.
    $answer = [
        'signed' => (bool) $result->signed,
        'complete' => (bool) $result->complete,
        'reason' => $result->reason,
    ];
}

header('Content-Type: application/json; charset=utf-8');
echo json_encode($answer);

/**
 * Has the service check one official's passphrase, once.
 *
 * @param int $userid the account asking
 * @param int $elementid the element whose NIK the passphrase belongs to
 * @param string $passphrase the passphrase the official just typed
 * @return array verified, reason, attemptsleft and a message for the official
 */
function tte_sign_verify(int $userid, int $elementid, string $passphrase): array {
    global $DB;

    $signer = signer_store::get_by_element($elementid);

    // The element id came from the browser, so it is worth exactly nothing until the
    // store says this account is the official bound to it. Without this, a logged in
    // stranger could spend another official's attempts five at a time and lock them out
    // of their own queue.
    if (!$signer || !signer_store::user_may_open($signer, $userid)) {
        return [
            'verified' => false,
            'reason' => signing_session::REASON_NOT_BOUND,
            'attemptsleft' => null,
            'message' => get_string('reason_' . signing_session::REASON_NOT_BOUND, 'customcertelement_tte'),
        ];
    }

    $elementdata = json_decode((string) $DB->get_field('customcert_elements', 'data',
        ['id' => $elementid], MUST_EXIST));
    $nik = (string) ($elementdata->nik ?? '');

    try {
        api_client::verify_passphrase($nik, $passphrase);
    } catch (transport_exception $e) {
        // The service was unreachable - not the official's fault, so it costs them
        // nothing.
        return tte_sign_verify_failed($e->errorcode, $e->getMessage());
    } catch (service_auth_exception $e) {
        // This site's own API account was refused, so the service never looked at the
        // passphrase. Burning an attempt here would lock the official out over a
        // setting only an administrator can fix.
        return tte_sign_verify_failed($e->errorcode, $e->getMessage());
    } catch (passphrase_rejected_exception $e) {
        signer_store::record_failed_attempt((int) $signer->id, $e->get_underlying_code());
        $left = signer_store::attempts_left((int) $signer->id);

        return tte_sign_verify_failed($e->errorcode, $e->getMessage() . ' ' .
            get_string('passphraseattemptsleft', 'customcertelement_tte', $left), $left);
    } catch (moodle_exception $e) {
        signer_store::record_failed_attempt((int) $signer->id);

        return tte_sign_verify_failed($e->errorcode, $e->getMessage(),
            signer_store::attempts_left((int) $signer->id));
    }

    // All this records is that a passphrase was accepted - the passphrase itself is not
    // an argument to it. Every element of this official's that signs for the same NIK is
    // the same registered certificate, so the service's answer is about all of them;
    // leaving the others pending would refuse them one by one in the loop for something
    // that has just been proved.
    foreach (tte_sign_rows_for_nik($userid, $nik) as $rowid) {
        signer_store::mark_verified($rowid);
    }

    return [
        'verified' => true,
        'reason' => null,
        'attemptsleft' => null,
        'message' => get_string('signingverified', 'customcertelement_tte'),
    ];
}

/**
 * Builds the answer for a passphrase the service did not accept.
 *
 * @param string $reason the error code, never the service's own words
 * @param string $message what to show the official
 * @param int|null $attemptsleft how many tries are left, when an attempt was spent
 * @return array
 */
function tte_sign_verify_failed(string $reason, string $message, ?int $attemptsleft = null): array {
    return [
        'verified' => false,
        'reason' => $reason,
        'attemptsleft' => $attemptsleft,
        'message' => $message,
    ];
}

/**
 * Finds the signer rows this official holds for one NIK, among their queued work.
 *
 * @param int $userid the signing official
 * @param string $nik the NIK whose passphrase the service has just accepted
 * @return int[] signer row ids
 */
function tte_sign_rows_for_nik(int $userid, string $nik): array {
    global $DB;

    if ($nik === '') {
        return [];
    }

    $rowids = [];
    $elementids = array_unique(array_map(fn($item) => (int) $item->elementid,
        signing_queue::items_for_user($userid)));

    foreach ($elementids as $elementid) {
        $signer = signer_store::get_by_element($elementid);
        if (!$signer || !signer_store::user_may_open($signer, $userid)) {
            continue;
        }

        $elementdata = json_decode((string) $DB->get_field('customcert_elements', 'data', ['id' => $elementid]));
        if ((string) ($elementdata->nik ?? '') === $nik) {
            $rowids[] = (int) $signer->id;
        }
    }

    return $rowids;
}
