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
 * Lets a signing official supply their TTE passphrase without a Moodle account.
 *
 * @package    customcertelement_tte
 * @license    http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */

// This file does not need require_login - the signing official is not a Moodle
// user and reaches it through a single-use, expiring token. Skip codechecker here.
// @codingStandardsIgnoreLine
require_once(__DIR__ . '/../../../../config.php');

use customcertelement_tte\api_client;
use customcertelement_tte\service_auth_exception;
use customcertelement_tte\signer_store;
use customcertelement_tte\transport_exception;

$token = required_param('token', PARAM_ALPHANUM);

$pageurl = new moodle_url('/mod/customcert/element/tte/passphrase.php', ['token' => $token]);
$PAGE->set_url($pageurl);
$PAGE->set_context(context_system::instance());
$PAGE->set_pagelayout('popup');
$PAGE->set_title(get_string('passphrasepagetitle', 'customcertelement_tte'));
$PAGE->set_heading(get_string('passphrasepagetitle', 'customcertelement_tte'));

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

$elementdata = json_decode((string) $element->data);
$nik = $elementdata->nik ?? '';
$maskednik = strlen($nik) > 8
    ? substr($nik, 0, 4) . str_repeat('*', strlen($nik) - 8) . substr($nik, -4)
    : $nik;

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

echo html_writer::start_div('card mx-auto', ['style' => 'max-width: 560px;']);
echo html_writer::start_div('card-body');
echo html_writer::tag('p', get_string('passphraseintro', 'customcertelement_tte'));
echo html_writer::tag('p',
    html_writer::tag('strong', get_string('passphrasetemplate', 'customcertelement_tte')) . ' ' .
    format_string($templaterecord->name) . html_writer::empty_tag('br') .
    html_writer::tag('strong', get_string('nik', 'customcertelement_tte')) . ' ' . $maskednik);

if ($error !== null) {
    echo $OUTPUT->notification($error, 'error');
}

$mform->display();

echo html_writer::end_div();
echo html_writer::end_div();
echo $OUTPUT->footer();
