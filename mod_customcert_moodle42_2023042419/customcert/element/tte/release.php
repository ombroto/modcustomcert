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
 * It asks first. regenerate.php acts on a GET with a sesskey, and that is fine for
 * rotating a token, but this discards a verification: a browser prefetching the link in
 * the rendered form, or a security suite following it, would void it mid-session, and
 * every certificate left in a running signing loop would then fail with
 * 'signernotverified' - one line per learner in the official's results list, for
 * something nobody clicked.
 *
 * @package    customcertelement_tte
 * @license    http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */

require_once(__DIR__ . '/../../../../config.php');

$elementid = required_param('elementid', PARAM_INT);
$confirm = optional_param('confirm', 0, PARAM_BOOL);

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

$returnurl = new moodle_url('/mod/customcert/edit_element.php', [
    'tid' => $template->get_id(),
    'id' => $elementid,
    'action' => 'edit',
]);

// Nothing has been changed yet at this point, so a prefetch of the link in the form
// reaches this page and no further.
if (!$confirm) {
    $PAGE->set_url('/mod/customcert/element/tte/release.php', ['elementid' => $elementid]);

    // The activity, not just its context. A context on its own left $PAGE->course as the
    // site course, because require_login() above is given no course and so never touches
    // the page at all. The settings navigation that $OUTPUT->header() builds then tries to
    // complete a module context for itself, with $PAGE->set_cm($cm, $PAGE->course) - which
    // is the site course being handed to a module belonging to another one, and core
    // refuses it: "The course you passed to $PAGE->set_cm does not correspond to the $cm."
    // Nobody saw this until the confirmation screen was added, because until then this
    // page only ever redirected and no navigation was built. regenerate.php still does
    // only that, which is why it has the same shape and not the same bug.
    //
    // set_cm() is left to read the course itself rather than being passed one: it looks
    // the course up from the cm, so the two cannot disagree. It also sets the module
    // context on the way, so the context is covered here too.
    if ($cm = $template->get_cm()) {
        $PAGE->set_cm($cm);
    } else {
        // A template that lives at site level has no activity, and its context is not a
        // module context, so the navigation branch that throws is never reached.
        $PAGE->set_context($template->get_context());
    }

    $PAGE->set_title(get_string('signeruserrelease', 'customcertelement_tte'));
    $PAGE->set_heading(get_string('signeruserrelease', 'customcertelement_tte'));

    echo $OUTPUT->header();
    echo $OUTPUT->confirm(
        get_string('signeruserreleaseconfirm', 'customcertelement_tte'),
        new moodle_url('/mod/customcert/element/tte/release.php',
            ['elementid' => $elementid, 'confirm' => 1, 'sesskey' => sesskey()]),
        $returnurl);
    echo $OUTPUT->footer();
    exit;
}

// Keeps the account bound and only unfreezes the field, so an element whose official
// has gone is repairable rather than anonymous: clearing the binding here would turn
// "the wrong person" into "nobody", and nobody is the one state no link opens for.
\customcertelement_tte\signer_store::invalidate($elementid);

redirect($returnurl, get_string('signeruserreleased', 'customcertelement_tte'));
