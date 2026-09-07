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
 * directly - the signing official is not a Moodle user, so the same single-use,
 * expiring, rate-limited token that gates the passphrase form is what gates this too.
 *
 * @package    customcertelement_tte
 * @license    http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */

// This file does not need require_login - see the docblock above. Skip codechecker here.
// @codingStandardsIgnoreLine
require_once(__DIR__ . '/../../../../config.php');

use customcertelement_tte\rate_limiter;
use customcertelement_tte\signer_store;

$token = required_param('token', PARAM_ALPHANUM);

$record = signer_store::get_by_token($token);

// Same one message for missing, expired and exhausted tokens as passphrase.php,
// so this endpoint never reveals which tokens exist either.
if (!$record || !signer_store::token_is_live($record)) {
    header('HTTP/1.1 404 Not Found');
    exit;
}

// Checked only once the token is known to be good, so a bad token cannot spend
// anyone's allowance and its rejection stays as cheap as it already was.
if (!rate_limiter::allow_preview($token)) {
    header('HTTP/1.1 429 Too Many Requests');
    header('Retry-After: 3600');
    header('Content-Type: text/plain; charset=utf-8');
    echo get_string('previewratelimited', 'customcertelement_tte');
    exit;
}

$element = $DB->get_record('customcert_elements', ['id' => $record->elementid], '*', MUST_EXIST);
$page = $DB->get_record('customcert_pages', ['id' => $element->pageid], '*', MUST_EXIST);
$templaterecord = $DB->get_record('customcert_templates', ['id' => $page->templateid], '*', MUST_EXIST);

$template = new \mod_customcert\template($templaterecord);

// Preview mode: every dynamic element (including this one) draws a placeholder
// instead of real data, and no signing request is sent.
$content = $template->generate_pdf(true, null, true);

\mod_customcert\certificate::send_pdf_content($content, 'preview.pdf',
    \mod_customcert\certificate::DELIVERY_OPTION_INLINE);
