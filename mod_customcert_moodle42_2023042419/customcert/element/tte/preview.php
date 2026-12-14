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
 * Shows the signing official a preview of the certificate they are being asked to sign.
 *
 * Reuses the passphrase link's token rather than accepting a template or context id
 * directly, and is gated exactly as passphrase.php is: the same expiring, rate-limited
 * token, and the same Moodle account. This page is what fills the iframe on the
 * passphrase form, so a check that lived only there would be no check at all - the
 * wrong account could simply open this URL on its own and read the certificate.
 *
 * @package    customcertelement_tte
 * @license    http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */

require_once(__DIR__ . '/../../../../config.php');

use customcertelement_tte\event\signer_access_denied;
use customcertelement_tte\rate_limiter;
use customcertelement_tte\signer_store;

$token = required_param('token', PARAM_ALPHANUM);

// The iframe carries the same session as the page around it, so the official who has
// already logged in sees the preview without being asked anything twice.
require_login();

$record = signer_store::get_by_token($token);

// Same one message for missing, expired and exhausted tokens as passphrase.php,
// so this endpoint never reveals which tokens exist either.
if (!$record || !signer_store::token_is_live($record)) {
    header('HTTP/1.1 404 Not Found');
    exit;
}

$element = $DB->get_record('customcert_elements', ['id' => $record->elementid], '*', MUST_EXIST);
$page = $DB->get_record('customcert_pages', ['id' => $element->pageid], '*', MUST_EXIST);
$templaterecord = $DB->get_record('customcert_templates', ['id' => $page->templateid], '*', MUST_EXIST);

// The same account check as passphrase.php. Answered with 403 rather than the 404 a
// bad token gets, because the two are different facts and the person on the other end
// can already tell them apart from the page that sent them here.
if (!signer_store::user_may_open($record, (int) $USER->id)) {
    // Rationed for the same reason as on the passphrase page: the refusal is free to
    // repeat, the log line is not.
    if (rate_limiter::allow_denial_log($token, (int) $USER->id)) {
        signer_access_denied::create_for_element((int) $element->id, (int) $templaterecord->contextid,
            signer_store::has_signer_user($record) ? (int) $record->userid : null, 'preview')->trigger();
    }

    header('HTTP/1.1 403 Forbidden');
    exit;
}

// Checked last of the three, so neither a bad token nor the wrong account can spend
// the official's allowance - only the person the preview is actually for can. The
// rejections above stay as cheap as they already were.
if (!rate_limiter::allow_preview($token)) {
    header('HTTP/1.1 429 Too Many Requests');
    header('Retry-After: 3600');
    header('Content-Type: text/plain; charset=utf-8');
    echo get_string('previewratelimited', 'customcertelement_tte');
    exit;
}

$template = new \mod_customcert\template($templaterecord);

// Preview mode: every dynamic element (including this one) draws a placeholder
// instead of real data, and no signing request is sent.
$content = $template->generate_pdf(true, null, true);

\mod_customcert\certificate::send_pdf_content($content, 'preview.pdf',
    \mod_customcert\certificate::DELIVERY_OPTION_INLINE);
