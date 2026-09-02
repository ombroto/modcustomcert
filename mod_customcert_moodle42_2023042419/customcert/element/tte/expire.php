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
 * Expires the stored passphrase for a TTE element on request.
 *
 * Deliberately does not issue a new link: expiring a passphrase and asking the
 * official for another one are separate decisions.
 *
 * @package    customcertelement_tte
 * @license    http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */

require_once(__DIR__ . '/../../../../config.php');

$elementid = required_param('elementid', PARAM_INT);

require_login();
require_sesskey();

$element = $DB->get_record('customcert_elements', ['id' => $elementid, 'element' => 'tte'], '*', MUST_EXIST);
$page = $DB->get_record('customcert_pages', ['id' => $element->pageid], '*', MUST_EXIST);
$templaterecord = $DB->get_record('customcert_templates', ['id' => $page->templateid], '*', MUST_EXIST);

$template = new \mod_customcert\template($templaterecord);
$template->require_manage();

\customcertelement_tte\signer_store::expire($elementid);

$returnurl = new moodle_url('/mod/customcert/edit_element.php', [
    'tid' => $template->get_id(),
    'id' => $elementid,
    'action' => 'edit',
]);

redirect($returnurl, get_string('passphraseexpirednow', 'customcertelement_tte'));
