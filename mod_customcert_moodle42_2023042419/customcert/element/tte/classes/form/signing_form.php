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
 * The form that opens a signing session.
 *
 * @package    customcertelement_tte
 * @license    http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */

namespace customcertelement_tte\form;

defined('MOODLE_INTERNAL') || die();

global $CFG;
require_once($CFG->libdir . '/formslib.php');

/**
 * The form that opens a signing session.
 *
 * The official types their passphrase here once. It is posted to the page, checked
 * against the signing service, handed to the browser loop in memory and then gone:
 * nothing on this form remembers it, and nothing on the page writes it back out as a
 * value a browser would offer to save.
 *
 * @package    customcertelement_tte
 * @license    http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */
class signing_form extends \moodleform {

    /** @var string the form's id, so the module can take its submit over. */
    const FORM_ID = 'tte-signing-form';

    /** @var string the passphrase field's id, which is the only place the value lives. */
    const INPUT_ID = 'id_passphrase';

    /** @var string the submit control's id; it ships disabled and the module enables it. */
    const SUBMIT_ID = 'tte-signing-submit';

    /**
     * Form definition.
     */
    public function definition() {
        $mform = $this->_form;

        // The passphrase belongs to the official's electronic certificate and has no
        // business being kept by a browser. Core rewrites 'off' to 'new-password' on the
        // field below, but leaves the form element itself alone.
        //
        // The id is fixed because the module hangs its own submit handler on this form:
        // the value typed here is read in the browser and sent by fetch, and the normal
        // post that would carry it into a page the server then renders never happens.
        $mform->updateAttributes(['autocomplete' => 'off', 'id' => self::FORM_ID]);

        // Carried through the post so the official lands back on the activity they were
        // filtering by, rather than on the whole queue.
        $mform->addElement('hidden', 'customcertid');
        $mform->setType('customcertid', PARAM_INT);

        $mform->addElement('passwordunmask', 'passphrase',
            get_string('passphrase', 'customcertelement_tte'),
            ['autocomplete' => 'off']);
        $mform->setType('passphrase', PARAM_RAW);
        $mform->addRule('passphrase', get_string('required'), 'required', null, 'client');

        // This is what actually keeps a submitted passphrase out of the page, and it is
        // needed because moodleform repopulates its elements from $_POST: the marker
        // element added in its constructor makes _process_submission() call
        // updateSubmission(), onQuickFormEvent() then prefers the submitted value, and
        // element-passwordunmask.mustache renders it straight into value="...". A genuine
        // post of this form would therefore redisplay the passphrase in the response -
        // the reflected secret this branch exists to avoid, reached from the form's end
        // rather than the page's. A constant wins over a submitted value in
        // onQuickFormEvent(), so the field is rendered empty whatever was posted.
        $mform->setConstant('passphrase', '');

        // Shipped disabled, and enabled by the module the moment it has taken the form
        // over. A browser with JavaScript off therefore cannot submit this form at all,
        // which is the point: the module is what keeps the value in the browser, and
        // without it the field would be posted to a server that has no use for it. A
        // passphrase in a request body buys nothing here and can be picked up outside
        // Moodle's control - by an access log that was configured to keep bodies, a
        // proxy, or a crash handler. The noscript line on the page says so in words;
        // this is what makes it true.
        //
        // add_action_buttons() is not used, because it offers no way to set an
        // attribute on the button it builds.
        $mform->addElement('submit', 'submitbutton',
            get_string('signingstart', 'customcertelement_tte'),
            ['disabled' => 'disabled', 'id' => self::SUBMIT_ID]);
    }
}
