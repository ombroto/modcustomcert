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
 * Frees the signing account on a TTE element, so an operator can change it.
 *
 * The bound account is frozen from the moment a passphrase has been accepted, because
 * an element re-pointed at somebody else after the official approved it would record
 * the wrong person as having signed. That lock needs a way out, and since the
 * passphrase is no longer stored there is nothing left to expire: what used to be
 * expire.php was deleted with the column it emptied.
 *
 * This is the replacement. It restores the per-element escape the operator used to
 * have - and it is needed more now than it was, because a passphrase accepted for one
 * element is accepted for every element of that official's carrying the same NIK, so
 * an element can be frozen by a sibling rather than by anything done to it.
 *
 * It stores nothing and reveals nothing. All it does is forget that a passphrase was
 * accepted here and issue a fresh link, so whoever signs next supplies their own.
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

// The same gate regenerate.php uses: whoever may manage this template may do this, and
// nobody else. The signing official themselves has no business here - this is the
// operator's undo, not theirs.
$template->require_manage();

// Keeps the account bound and only unfreezes the field, so an element whose official
// has gone is repairable rather than anonymous: clearing the binding here would turn
// "the wrong person" into "nobody", and nobody is the one state no link opens for.
\customcertelement_tte\signer_store::invalidate($elementid);

$returnurl = new moodle_url('/mod/customcert/edit_element.php', [
    'tid' => $template->get_id(),
    'id' => $elementid,
    'action' => 'edit',
]);

redirect($returnurl, get_string('signeruserreleased', 'customcertelement_tte'));
