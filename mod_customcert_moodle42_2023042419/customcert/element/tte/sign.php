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
 * The signing session: one official, one passphrase, their whole queue.
 *
 * One page across every activity rather than one per activity, because an official
 * signs for many courses and hunting them down one by one is what stops a signing
 * session ever happening. The passphrase is typed once, checked once against the
 * service before any certificate is sent, and then handed to the browser loop, which
 * sends it back with each single-certificate request. It is never stored: not in the
 * database, not in the session, not in a cache, not in a file and not in a log.
 *
 * @package    customcertelement_tte
 * @license    http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */

require_once(__DIR__ . '/../../../../config.php');

use customcertelement_tte\api_client;
use customcertelement_tte\passphrase_rejected_exception;
use customcertelement_tte\service_auth_exception;
use customcertelement_tte\signer_store;
use customcertelement_tte\signing_queue;
use customcertelement_tte\signing_session;
use customcertelement_tte\transport_exception;

$customcertid = optional_param('customcertid', 0, PARAM_INT);

require_login();

$userid = (int) $USER->id;
$pageurl = new moodle_url('/mod/customcert/element/tte/sign.php');
if ($customcertid > 0) {
    $pageurl->param('customcertid', $customcertid);
}

$PAGE->set_url($pageurl);
$PAGE->set_context(context_system::instance());
$PAGE->set_pagelayout('standard');
$PAGE->set_title(get_string('signingpagetitle', 'customcertelement_tte'));
$PAGE->set_heading(get_string('signingpagetitle', 'customcertelement_tte'));

// Refused outright, before the form that would collect a passphrase is even built:
// every request of the loop carries it in the body, and on plain HTTP that is in the
// clear. A developer debugging a local site is the one exception.
if (!signing_session::transport_is_secure()) {
    echo $OUTPUT->header();
    echo $OUTPUT->notification(get_string('signinghttpsrequired', 'customcertelement_tte'), 'error');
    echo $OUTPUT->footer();
    exit;
}

/**
 * Finds the signer rows this official holds for one NIK, among the queued certificates.
 *
 * @param array $items the queue, as signing_queue::items_for_user() returned it
 * @param int $userid the signing official
 * @param string $nik the NIK whose passphrase the service has just accepted
 * @return int[] signer row ids
 */
function tte_sign_rows_for_nik(array $items, int $userid, string $nik): array {
    global $DB;

    $rowids = [];
    foreach (array_unique(array_map(fn($item) => (int) $item->elementid, $items)) as $elementid) {
        $signer = signer_store::get_by_element($elementid);
        if (!$signer || !signer_store::user_may_open($signer, $userid)) {
            continue;
        }

        $elementdata = json_decode((string) $DB->get_field('customcert_elements', 'data', ['id' => $elementid]));
        if ($nik !== '' && (string) ($elementdata->nik ?? '') === $nik) {
            $rowids[] = (int) $signer->id;
        }
    }

    return $rowids;
}

/**
 * Builds what the browser loop needs to walk the queue.
 *
 * The passphrase is in here because the loop has to send it with every request, and
 * the module's init argument is the only way to it that does not survive the page:
 * a hidden field would be offered to the browser's password manager, and anything
 * stored would be the thing BSrE forbids outright.
 *
 * @param moodle_url $pageurl where the official is, so the loop can offer a reload
 * @param array $items the queue, as signing_queue::items_for_user() returned it
 * @param string $passphrase the passphrase the service has just accepted
 * @return array the module's init argument
 */
function tte_sign_loop_config(moodle_url $pageurl, array $items, string $passphrase): array {
    $reasons = [];
    foreach ([
        signing_session::REASON_NOT_BOUND,
        signing_session::REASON_ALREADY_SIGNED,
        signing_session::REASON_PREDECESSOR_UNSIGNED,
        signing_session::REASON_NOT_VERIFIED,
        signing_session::REASON_NO_PARTIAL,
        signing_session::REASON_NOT_SIGNABLE,
        signing_session::REASON_SIGNING_IN_PROGRESS,
    ] as $code) {
        $reasons[$code] = get_string('reason_' . $code, 'customcertelement_tte');
    }

    $queue = [];
    foreach ($items as $item) {
        $queue[] = [
            'issueid' => (int) $item->issueid,
            'elementid' => (int) $item->elementid,
            'learnername' => (string) $item->learnername,
        ];
    }

    return [
        'endpoint' => (new moodle_url('/mod/customcert/element/tte/sign_ajax.php'))->out(false),
        'sesskey' => sesskey(),
        'passphrase' => $passphrase,
        'items' => $queue,
        'retryreason' => signing_session::REASON_SIGNING_IN_PROGRESS,
        'reasons' => $reasons,
        'returnurl' => $pageurl->out(false),
        'strings' => [
            // The numbers are filled in by the loop, so the placeholders travel as
            // tokens rather than as values.
            'progress' => get_string('signingprogress', 'customcertelement_tte',
                (object) ['done' => '{done}', 'total' => '{total}']),
            'summary' => get_string('signingsummary', 'customcertelement_tte',
                (object) ['signed' => '{signed}', 'failed' => '{failed}', 'pending' => '{pending}']),
            'itemfailed' => get_string('signingitemfailed', 'customcertelement_tte',
                (object) ['learnername' => '{learnername}', 'reason' => '{reason}']),
            'done' => get_string('signingdone', 'customcertelement_tte'),
            'waiting' => get_string('signingwaiting', 'customcertelement_tte'),
            'networkfailed' => get_string('signingnetworkfailed', 'customcertelement_tte'),
        ],
    ];
}

$activities = signing_queue::activities_for_user($userid);

// Only an activity this official actually has work in: an id typed into the URL must
// not become a filter nobody can see the meaning of, nor a hint that it exists.
$filter = null;
foreach ($activities as $activity) {
    if ((int) $activity->customcertid === $customcertid) {
        $filter = $customcertid;
    }
}

$items = signing_queue::items_for_user($userid, $filter);

$mform = new \customcertelement_tte\form\signing_form($pageurl);
$mform->set_data(['customcertid' => $filter ?? 0]);

$error = null;
$config = null;

if ($items && ($data = $mform->get_data())) {
    // Checked once, here, before the loop starts: a passphrase the service will turn
    // down must not be tried against three hundred certificates, because each try
    // spends one of the five attempts this official's link has left.
    $first = $items[0];
    $signer = signer_store::get_by_element((int) $first->elementid);

    if (!$signer || !signer_store::user_may_open($signer, $userid)) {
        // The queue said this certificate is theirs and the signer row says it is not.
        // Nothing is spent on working out which is right: no attempt is counted against
        // a row that is not this official's, and no loop is started.
        $error = get_string('reason_' . signing_session::REASON_NOT_BOUND, 'customcertelement_tte');
    } else {
        $elementdata = json_decode((string) $DB->get_field('customcert_elements', 'data',
            ['id' => (int) $first->elementid], MUST_EXIST));
        $nik = (string) ($elementdata->nik ?? '');

        try {
            api_client::verify_passphrase($nik, $data->passphrase);

            // All this records is that a passphrase was accepted - the passphrase itself
            // is not an argument to it. Every element of this official's that signs for
            // the same NIK is the same registered certificate, so the service's answer is
            // about all of them; leaving the others pending would refuse them one by one
            // in the loop for something that has just been proved.
            foreach (tte_sign_rows_for_nik($items, $userid, $nik) as $rowid) {
                signer_store::mark_verified($rowid);
            }

            $config = tte_sign_loop_config($pageurl, $items, $data->passphrase);
        } catch (transport_exception $e) {
            // The service was unreachable - not the official's fault, so it costs them
            // nothing.
            $error = $e->getMessage();
        } catch (service_auth_exception $e) {
            // This site's own API account was refused, so the service never looked at the
            // passphrase. Burning an attempt here would lock the official out over a
            // setting only an administrator can fix.
            $error = $e->getMessage();
        } catch (passphrase_rejected_exception $e) {
            signer_store::record_failed_attempt((int) $signer->id, $e->get_underlying_code());
            $error = $e->getMessage() . ' ' . get_string('passphraseattemptsleft',
                'customcertelement_tte', signer_store::attempts_left((int) $signer->id));
        } catch (moodle_exception $e) {
            signer_store::record_failed_attempt((int) $signer->id);
            $error = $e->getMessage();
        }
    }
}

if ($config !== null) {
    $PAGE->requires->js_call_amd('customcertelement_tte/signing_session', 'init', [$config]);
}

// This response carries the accepted passphrase in the inline call that starts the
// loop, so it must not be written to a disk cache anywhere between here and the
// official's screen.
if ($config !== null && !headers_sent()) {
    header('Cache-Control: no-store, no-cache, must-revalidate, max-age=0');
}

echo $OUTPUT->header();

echo html_writer::tag('p', get_string('signingintro', 'customcertelement_tte'));
echo html_writer::tag('p', html_writer::tag('strong',
    get_string('signingtotal', 'customcertelement_tte', count($items))));

// Across every activity by default, because that is the point of this page; the filter
// is for an official who wants to finish one diklat at a time.
if (count($activities) > 1) {
    $options = [];
    foreach ($activities as $activity) {
        $options[$activity->customcertid] = format_string($activity->coursename) . ' - ' .
            format_string($activity->activityname) . ' (' . $activity->pending . ')';
    }
    $select = new single_select(new moodle_url('/mod/customcert/element/tte/sign.php'),
        'customcertid', $options, $filter ?? 0, [0 => get_string('signingallactivities', 'customcertelement_tte')]);
    $select->set_label(get_string('signingfilter', 'customcertelement_tte'));
    echo $OUTPUT->render($select);
}

if ($error !== null) {
    echo $OUTPUT->notification($error, 'error');
}

if (!$items) {
    echo $OUTPUT->notification(get_string('signingnothingtosign', 'customcertelement_tte'), 'info');
    echo $OUTPUT->footer();
    exit;
}

// Said before anything starts, not after: a tab closed halfway leaves the signed ones
// signed and the rest in the queue, and the official has to know that is the deal.
echo $OUTPUT->notification(get_string('signingkeeptabopen', 'customcertelement_tte'), 'warning');

if ($config === null) {
    $mform->display();
} else {
    // No form once the loop owns the passphrase: a second post would collect it again
    // for a session that is already running.
    echo html_writer::div(
        html_writer::tag('strong', '', ['id' => 'tte-signing-progress']) . ' ' .
        html_writer::tag('span', '', ['id' => 'tte-signing-status']),
        'alert alert-info', ['id' => 'tte-signing-panel', 'role' => 'status', 'aria-live' => 'polite']);
    echo html_writer::tag('ul', '', ['id' => 'tte-signing-results', 'class' => 'list-unstyled']);
}

echo $OUTPUT->footer();
