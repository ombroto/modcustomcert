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
 * The form the signing official fills in to supply their passphrase.
 *
 * @package    customcertelement_tte
 * @license    http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */

namespace customcertelement_tte\form;

defined('MOODLE_INTERNAL') || die();

global $CFG;
require_once($CFG->libdir . '/formslib.php');

/**
 * The form the signing official fills in to supply their passphrase.
 *
 * @package    customcertelement_tte
 * @license    http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */
class passphrase_form extends \moodleform {

    /**
     * Form definition.
     */
    public function definition() {
        $mform = $this->_form;

        // The passphrase belongs to the signing official's electronic certificate and has
        // no business being kept by a browser. This is the only autocomplete setting the
        // form itself controls: core rewrites 'off' to 'new-password' on the field below
        // (see MoodleQuickForm_password::__construct), but leaves the form element alone.
        $mform->updateAttributes(['autocomplete' => 'off']);

        $mform->addElement('hidden', 'token');
        $mform->setType('token', PARAM_ALPHANUM);

        // Stated here rather than left to the default so the intent is on the record.
        // Core normalises it to autocomplete="new-password", which is what actually
        // reaches the markup - 'off' is ignored by every current browser.
        $mform->addElement('passwordunmask', 'passphrase',
            get_string('passphrase', 'customcertelement_tte'),
            ['autocomplete' => 'off']);
        $mform->setType('passphrase', PARAM_RAW);
        $mform->addRule('passphrase', get_string('required'), 'required', null, 'client');

        $this->add_action_buttons(false, get_string('passphrasesubmit', 'customcertelement_tte'));
    }
}
