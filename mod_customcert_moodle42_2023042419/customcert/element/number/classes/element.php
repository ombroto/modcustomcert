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
 * This file contains the customcert element number's core interaction API.
 *
 * @package    customcertelement_number
 * @license    http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */

namespace customcertelement_number;

/**
 * The customcert element number's core interaction API.
 *
 * Prints a running number on each certificate: the first one issued from an activity
 * gets the starting number, and every certificate after it takes the next number up
 * or down. A number belongs to the certificate it was printed on for good, so it is
 * written down when first handed out and read back from there ever after.
 *
 * @package    customcertelement_number
 * @license    http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */
class element extends \mod_customcert\element {

    /** @var string each certificate takes the next number up. */
    const DIRECTION_INCREMENT = 'increment';

    /** @var string each certificate takes the next number down. */
    const DIRECTION_DECREMENT = 'decrement';

    /** @var int the widest padding worth offering, being what an integer column holds. */
    const MAX_DIGITS = 18;

    /**
     * This function renders the form elements when adding a customcert element.
     *
     * @param \MoodleQuickForm $mform the edit_form instance
     */
    public function render_form_elements($mform) {
        $mform->addElement('text', 'startfrom', get_string('startfrom', 'customcertelement_number'), ['size' => 10]);
        $mform->setType('startfrom', PARAM_INT);
        $mform->setDefault('startfrom', 1);
        $mform->addHelpButton('startfrom', 'startfrom', 'customcertelement_number');

        $mform->addElement('text', 'digits', get_string('digits', 'customcertelement_number'), ['size' => 10]);
        $mform->setType('digits', PARAM_INT);
        $mform->setDefault('digits', 3);
        $mform->addHelpButton('digits', 'digits', 'customcertelement_number');

        $mform->addElement('select', 'direction', get_string('direction', 'customcertelement_number'), [
            self::DIRECTION_INCREMENT => get_string('directionincrement', 'customcertelement_number'),
            self::DIRECTION_DECREMENT => get_string('directiondecrement', 'customcertelement_number'),
        ]);
        $mform->setDefault('direction', self::DIRECTION_INCREMENT);
        $mform->addHelpButton('direction', 'direction', 'customcertelement_number');

        parent::render_form_elements($mform);
    }

    /**
     * Performs validation on the element values.
     *
     * @param array $data the submitted data
     * @param array $files the submitted files
     * @return array the validation errors
     */
    public function validate_form_elements($data, $files) {
        $errors = parent::validate_form_elements($data, $files);

        $digits = (int) ($data['digits'] ?? 0);
        if ($digits < 0 || $digits > self::MAX_DIGITS) {
            $errors['digits'] = get_string('invaliddigits', 'customcertelement_number');
        }

        return $errors;
    }

    /**
     * This will handle how form data will be saved into the data column in the
     * customcert_elements table.
     *
     * @param \stdClass $data the form data
     * @return string the json encoded settings
     */
    public function save_unique_data($data) {
        return json_encode([
            'startfrom' => (int) $data->startfrom,
            'digits' => (int) $data->digits,
            'direction' => $data->direction === self::DIRECTION_DECREMENT
                ? self::DIRECTION_DECREMENT : self::DIRECTION_INCREMENT,
        ]);
    }

    /**
     * Sets the data on the form when editing an element.
     *
     * @param \MoodleQuickForm $mform the edit_form instance
     */
    public function definition_after_data($mform) {
        if (!empty($this->get_data())) {
            $settings = $this->get_settings();

            foreach (['startfrom', 'digits', 'direction'] as $name) {
                $element = $mform->getElement($name);
                $element->setValue($settings[$name]);
            }
        }

        parent::definition_after_data($mform);
    }

    /**
     * Handles rendering the element on the pdf.
     *
     * @param \pdf $pdf the pdf object
     * @param bool $preview true if it is a preview, false otherwise
     * @param \stdClass $user the user we are rendering this for
     */
    public function render($pdf, $preview, $user) {
        \mod_customcert\element_helper::render_content($pdf, $this, $this->get_number($preview, $user));
    }

    /**
     * Render the element in html.
     *
     * This function is used to render the element when we are using the
     * drag and drop interface to position it.
     *
     * @return string the html
     */
    public function render_html() {
        return \mod_customcert\element_helper::render_html_content($this, $this->get_number(true, null));
    }

    /**
     * Forgets the numbers this element handed out, along with the element itself.
     *
     * @return bool true if the deletion succeeded
     */
    public function delete() {
        number_store::delete_for_element((int) $this->get_id());

        return parent::delete();
    }

    /**
     * Returns the number to print, as it should appear on the certificate.
     *
     * @param bool $preview true when nothing real is being issued
     * @param \stdClass|null $user the user the certificate is for
     * @return string
     */
    protected function get_number(bool $preview, ?\stdClass $user): string {
        global $DB;

        $settings = $this->get_settings();

        // A preview shows what the series opens with, and takes no number out of it.
        if ($preview || $user === null) {
            return $this->format($settings['startfrom'], $settings['digits']);
        }

        $page = $DB->get_record('customcert_pages', ['id' => $this->get_pageid()], '*', MUST_EXIST);
        $customcert = $DB->get_record('customcert', ['templateid' => $page->templateid], '*', MUST_EXIST);
        $issue = $DB->get_record('customcert_issues',
            ['userid' => $user->id, 'customcertid' => $customcert->id], '*', IGNORE_MULTIPLE);

        if (!$issue) {
            // Nothing has been issued to this user, so there is nothing to number.
            return $this->format($settings['startfrom'], $settings['digits']);
        }

        $number = number_store::get_number((int) $this->get_id(), (int) $customcert->id, (int) $issue->id,
            $settings['startfrom'], $settings['direction'] === self::DIRECTION_INCREMENT);

        return $this->format($number, $settings['digits']);
    }

    /**
     * Returns the element settings, with sensible values for anything not stored.
     *
     * @return array ['startfrom' => int, 'digits' => int, 'direction' => string]
     */
    protected function get_settings(): array {
        $data = json_decode((string) $this->get_data());

        return [
            'startfrom' => (int) ($data->startfrom ?? 1),
            'digits' => (int) ($data->digits ?? 3),
            'direction' => ($data->direction ?? self::DIRECTION_INCREMENT) === self::DIRECTION_DECREMENT
                ? self::DIRECTION_DECREMENT : self::DIRECTION_INCREMENT,
        ];
    }

    /**
     * Pads a number out to the configured width.
     *
     * The width is a floor, never a ceiling: a number that outgrows it is printed in
     * full, because a certificate number cut short is a certificate number that
     * repeats. A negative number keeps its sign in front of the padding.
     *
     * @param int $number the number as issued
     * @param int $digits the smallest number of digits to print
     * @return string
     */
    protected function format(int $number, int $digits): string {
        $digits = max(0, min(self::MAX_DIGITS, $digits));
        $sign = $number < 0 ? '-' : '';

        return $sign . str_pad((string) abs($number), $digits, '0', STR_PAD_LEFT);
    }
}
