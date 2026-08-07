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
 * This file contains the customcert element TTE's core interaction API.
 *
 * @package    customcertelement_tte
 * @license    http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */

namespace customcertelement_tte;

/**
 * The customcert element TTE's core interaction API.
 *
 * Unlike most elements, this one does not draw anything permanent onto the
 * final PDF itself. It only stores who must sign the certificate (NIK and
 * passphrase) and how (visible/invisible). The actual signing happens once
 * for the whole document in \mod_customcert\template::generate_pdf(), after
 * all pages and elements have been rendered, because the signing API needs
 * the complete PDF rather than a single page.
 *
 * @package    customcertelement_tte
 * @license    http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */
class element extends \mod_customcert\element {

    /**
     * This function renders the form elements when adding a customcert element.
     *
     * @param \MoodleQuickForm $mform the edit_form instance
     */
    public function render_form_elements($mform) {
        $mform->addElement('text', 'nik', get_string('nik', 'customcertelement_tte'));
        $mform->setType('nik', PARAM_TEXT);
        $mform->addRule('nik', get_string('required'), 'required', null, 'client');
        $mform->addHelpButton('nik', 'nik', 'customcertelement_tte');

        $tampilanoptions = [
            'invisible' => get_string('tampilaninvisible', 'customcertelement_tte'),
            'visible' => get_string('tampilanvisible', 'customcertelement_tte'),
        ];
        $mform->addElement('select', 'tampilan', get_string('tampilan', 'customcertelement_tte'), $tampilanoptions);
        $mform->setDefault('tampilan', 'invisible');

        \mod_customcert\element_helper::render_form_element_width($mform);
        \mod_customcert\element_helper::render_form_element_height($mform);
        $mform->setDefault('width', 30);
        $mform->setDefault('height', 30);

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

        $errors += \mod_customcert\element_helper::validate_form_element_width($data, false);
        $errors += \mod_customcert\element_helper::validate_form_element_height($data, false);

        return $errors;
    }

    /**
     * This will handle how form data will be saved into the data column in the
     * customcert_elements table.
     *
     * @param \stdClass $data the form data
     * @return string the json encoded array
     */
    public function save_unique_data($data) {
        // The passphrase deliberately does not appear here. It belongs to the
        // signing official and lives encrypted in customcert_tte_signer, out of
        // reach of load_template.php which copies this column verbatim.
        $existing = signer_store::get_by_element((int) $this->get_id());
        $olddata = json_decode((string) $this->get_data());
        $oldnik = $olddata->nik ?? null;

        if ($existing && $oldnik !== null && $oldnik !== $data->nik) {
            // The stored passphrase belongs to the NIK that was there before.
            signer_store::invalidate((int) $this->get_id());
        }

        return json_encode([
            'nik' => $data->nik,
            'tampilan' => $data->tampilan,
            'height' => !empty($data->height) ? (int) $data->height : 0,
        ]);
    }

    /**
     * Sets the data on the form when editing an element.
     *
     * @param \MoodleQuickForm $mform the edit_form instance
     */
    public function definition_after_data($mform) {
        if (!empty($this->get_data())) {
            $ttedata = json_decode($this->get_data());

            $element = $mform->getElement('nik');
            $element->setValue($ttedata->nik);

            $element = $mform->getElement('tampilan');
            $element->setValue($ttedata->tampilan);

            if (!empty($ttedata->height)) {
                $element = $mform->getElement('height');
                $element->setValue($ttedata->height);
            }
        }

        parent::definition_after_data($mform);
    }

    /**
     * Handles rendering the element on the pdf.
     *
     * Only draws a placeholder when previewing the template - the actual
     * signing is done once for the whole document, not per element.
     *
     * @param \pdf $pdf the pdf object
     * @param bool $preview true if it is a preview, false otherwise
     * @param \stdClass $user the user we are rendering this for
     */
    public function render($pdf, $preview, $user) {
        if ($preview) {
            \mod_customcert\element_helper::render_content($pdf, $this,
                get_string('previewplaceholder', 'customcertelement_tte'));
        }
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
        return \mod_customcert\element_helper::render_html_content($this,
            get_string('previewplaceholder', 'customcertelement_tte'));
    }

    /**
     * Removes the signer row along with the element itself.
     *
     * @return bool true if the deletion succeeded
     */
    public function delete() {
        signer_store::delete_for_element((int) $this->get_id());

        return parent::delete();
    }

    /**
     * Returns the signer information stored for this element, to be sent to the TTE API.
     *
     * @return array
     */
    public function get_signer_info(): array {
        $ttedata = json_decode($this->get_data());

        return [
            'nik' => $ttedata->nik ?? '',
            'passphrase' => $ttedata->passphrase ?? '',
            'tampilan' => $ttedata->tampilan ?? 'invisible',
        ];
    }
}
