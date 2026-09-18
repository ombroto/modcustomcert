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
 * This file contains the customcert element mirror's core interaction API.
 *
 * @package    customcertelement_mirror
 * @license    http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */

namespace customcertelement_mirror;

defined('MOODLE_INTERNAL') || die();

require_once($CFG->libdir . '/tcpdf/tcpdf_barcodes_2d.php');

/**
 * The customcert element mirror's core interaction API.
 *
 * Shows an element that lives on another page of the same certificate, in this
 * element's place. The source draws itself - only where it lands and how big it is
 * come from here - so a mirrored date is still that date and a mirrored name is
 * still that learner's name.
 *
 * @package    customcertelement_mirror
 * @license    http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */
class element extends \mod_customcert\element {

    /** @var string the barcode type used when mirroring a TTE signature. */
    const BARCODETYPE = 'QRCODE';

    /**
     * This function renders the form elements when adding a customcert element.
     *
     * @param \MoodleQuickForm $mform the edit_form instance
     */
    public function render_form_elements($mform) {
        $sources = $this->get_source_options();

        if (!$sources) {
            $mform->addElement('static', 'nosources', get_string('sourceelement', 'customcertelement_mirror'),
                \html_writer::div(get_string('nosources', 'customcertelement_mirror'), 'text-warning'));
        } else {
            $mform->addElement('select', 'sourceid', get_string('sourceelement', 'customcertelement_mirror'), $sources);
            $mform->setType('sourceid', PARAM_INT);
            $mform->addHelpButton('sourceid', 'sourceelement', 'customcertelement_mirror');
        }

        $source = $this->get_source_record();

        // Said here as well as on the layout screen, because this is where somebody
        // comes to fix it once they have noticed the certificate has a blank patch.
        if ($this->get_sourceid() && !$source) {
            $mform->addElement('static', 'sourcemissing', '',
                \html_writer::div(get_string('sourcemissing', 'customcertelement_mirror'), 'text-danger'));
        }

        // Worth saying plainly at the point of choosing: what gets repeated is the
        // link, drawn as a barcode. The signature itself stays where it was made.
        if ($source && $source->element === 'tte') {
            $mform->addElement('static', 'tteqrnote', '',
                \html_writer::div(get_string('tteqrnote', 'customcertelement_mirror'), 'text-muted'));
        }

        parent::render_form_elements($mform);

        // The source brings its own font and colour with it, so offering them here
        // would promise a change that never reaches the page.
        $mform->removeElement('font');
        $mform->removeElement('fontsize');
        $mform->removeElement('colour');

        // A mirrored QR needs a height as well as a width; other elements ignore it.
        \mod_customcert\element_helper::render_form_element_height($mform);
        $height = $mform->removeElement('height', false);
        $mform->insertElementBefore($height, 'refpoint');
    }

    /**
     * Performs validation on the element values.
     *
     * @param array $data the submitted data
     * @param array $files the submitted files
     * @return array the validation errors
     */
    public function validate_form_elements($data, $files) {
        // Not delegating to the parent: it always validates a colour, and this form
        // does not have that field.
        $errors = [];

        if ($this->showposxy) {
            $errors += \mod_customcert\element_helper::validate_form_element_position($data);
        }

        $errors += \mod_customcert\element_helper::validate_form_element_width($data);
        $errors += \mod_customcert\element_helper::validate_form_element_height($data);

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
        return json_encode([
            'sourceid' => (int) ($data->sourceid ?? 0),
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
            $mirrordata = json_decode($this->get_data());

            if ($mform->elementExists('sourceid')) {
                $element = $mform->getElement('sourceid');
                $element->setValue($mirrordata->sourceid ?? 0);
            }

            if (!empty($mirrordata->height) && $mform->elementExists('height')) {
                $element = $mform->getElement('height');
                $element->setValue($mirrordata->height);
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
        $source = $this->get_source_record();

        // Nothing to show. The designer is told on the form and on the layout screen;
        // here the certificate simply goes out with that space empty.
        if (!$source) {
            return;
        }

        // A TTE element draws nothing itself - its QR is stamped onto one page by the
        // signing service - so there is nothing to hand this position to. What can be
        // repeated is where that QR leads, drawn here as a plain barcode.
        if ($source->element === 'tte') {
            $this->render_signature_qr($pdf, $preview, $user, $source);
            return;
        }

        if ($mirrored = $this->instantiate_source($source)) {
            $mirrored->render($pdf, $preview, $user);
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
        $source = $this->get_source_record();

        if (!$source) {
            return \html_writer::div(get_string('sourcemissing', 'customcertelement_mirror'), 'text-danger');
        }

        if ($source->element === 'tte') {
            $barcode = new \TCPDF2DBarcode((new \moodle_url('/'))->out(false), self::BARCODETYPE);

            return $barcode->getBarcodeHTML($this->get_box_width() / 10, $this->get_box_height() / 10);
        }

        if ($mirrored = $this->instantiate_source($source)) {
            return $mirrored->render_html();
        }

        return '';
    }

    /**
     * Draws a QR code leading where the mirrored signature leads.
     *
     * @param \pdf $pdf the pdf object
     * @param bool $preview true if it is a preview, false otherwise
     * @param \stdClass $user the user we are rendering this for
     * @param \stdClass $source the tte element record being mirrored
     */
    protected function render_signature_qr($pdf, $preview, $user, \stdClass $source): void {
        $signer = \mod_customcert\element_factory::get_element_instance($source);

        if (!$signer instanceof \customcertelement_tte\element) {
            return;
        }

        // A preview has no issued certificate to point at, so it shows the shape of the
        // thing rather than a link that would go nowhere.
        $target = $preview ? (new \moodle_url('/'))->out(false) : $signer->get_verification_url($user);

        $width = $this->get_box_width();
        $height = $this->get_box_height();

        $barcode = new \TCPDF2DBarcode($target, self::BARCODETYPE);
        $location = make_request_directory() . '/mirroredqr';
        file_put_contents($location, $barcode->getBarcodePngData($width, $height));

        $pdf->Image($location, $this->get_posx(), $this->get_posy(), $width, $height);
    }

    /**
     * Builds the source element, placed where this element sits.
     *
     * The source keeps its own id, so whatever else belongs to it - an image file, a
     * signer row - is still found. Only the placement is taken from here.
     *
     * @param \stdClass $source the element record being mirrored
     * @return \mod_customcert\element|null
     */
    protected function instantiate_source(\stdClass $source): ?\mod_customcert\element {
        $placed = clone $source;
        $placed->posx = $this->get_posx();
        $placed->posy = $this->get_posy();
        $placed->width = $this->get_width();
        $placed->refpoint = $this->get_refpoint();
        $placed->alignment = $this->get_alignment();

        return \mod_customcert\element_factory::get_element_instance($placed) ?: null;
    }

    /**
     * Returns the element record being mirrored, or null when it is no longer there.
     *
     * @return \stdClass|null
     */
    protected function get_source_record(): ?\stdClass {
        global $DB;

        $sourceid = $this->get_sourceid();

        if (empty($sourceid)) {
            return null;
        }

        // Joined through the pages so an element that has moved to another template
        // counts as gone, the same as one that was deleted.
        $sql = "SELECT ce.*
                  FROM {customcert_elements} ce
                  JOIN {customcert_pages} cp
                    ON ce.pageid = cp.id
                 WHERE ce.id = :sourceid
                   AND cp.templateid = :templateid";

        $source = $DB->get_record_sql($sql, [
            'sourceid' => $sourceid,
            'templateid' => $this->get_templateid(),
        ]);

        return $source ?: null;
    }

    /**
     * Returns every element of this template that may be mirrored.
     *
     * Mirrors are left out, which keeps one from pointing at another and keeps this
     * from ever having to follow a chain.
     *
     * @return array element id => label, in the order they appear in the certificate
     */
    protected function get_source_options(): array {
        global $DB;

        $sql = "SELECT ce.id, ce.name, ce.element, cp.sequence AS pagenumber
                  FROM {customcert_elements} ce
                  JOIN {customcert_pages} cp
                    ON ce.pageid = cp.id
                 WHERE cp.templateid = :templateid
                   AND ce.element <> :mirror
                   AND ce.id <> :self
              ORDER BY cp.sequence ASC, ce.sequence ASC";

        $records = $DB->get_records_sql($sql, [
            'templateid' => $this->get_templateid(),
            'mirror' => 'mirror',
            'self' => (int) $this->get_id(),
        ]);

        $options = [];
        foreach ($records as $record) {
            $options[$record->id] = get_string('sourcelabel', 'customcertelement_mirror', (object) [
                'page' => $record->pagenumber,
                'name' => format_string($record->name),
            ]);
        }

        return $options;
    }

    /**
     * Returns the template this element belongs to.
     *
     * An element being added has no row yet: edit_element.php builds a bare object
     * carrying only the element type, so it knows neither its page nor its template.
     * Both are in the URL that led to the form, which is the only place left to ask -
     * and without asking, the list of elements to repeat would come back empty on the
     * one screen where somebody is trying to choose from it.
     *
     * @return int
     */
    protected function get_templateid(): int {
        global $DB;

        $pageid = (int) $this->get_pageid();

        if (empty($pageid)) {
            $pageid = optional_param('pageid', 0, PARAM_INT);
        }

        if ($pageid) {
            return (int) $DB->get_field('customcert_pages', 'templateid', ['id' => $pageid]);
        }

        return optional_param('tid', 0, PARAM_INT);
    }

    /**
     * Returns the id of the element being mirrored.
     *
     * @return int
     */
    protected function get_sourceid(): int {
        $mirrordata = json_decode((string) $this->get_data());

        return (int) ($mirrordata->sourceid ?? 0);
    }

    /**
     * Returns the width to draw a mirrored QR at, in mm.
     *
     * @return int
     */
    protected function get_box_width(): int {
        $width = (int) $this->get_width();

        return $width > 0 ? $width : 30;
    }

    /**
     * Returns the height to draw a mirrored QR at, in mm.
     *
     * @return int
     */
    protected function get_box_height(): int {
        $mirrordata = json_decode((string) $this->get_data());
        $height = (int) ($mirrordata->height ?? 0);

        return $height > 0 ? $height : $this->get_box_width();
    }
}
