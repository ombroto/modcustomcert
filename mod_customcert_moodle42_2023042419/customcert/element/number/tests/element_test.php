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
 * Tests for the number element.
 *
 * @package    customcertelement_number
 * @license    http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */

namespace customcertelement_number;

use advanced_testcase;
use stdClass;

/**
 * Tests for the number element.
 *
 * @package    customcertelement_number
 * @covers     \customcertelement_number\element
 * @license    http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */
class element_test extends advanced_testcase {

    /**
     * Builds an element instance backed by a real customcert_elements row.
     *
     * @param array $settings the number settings to store as json
     * @return element
     */
    protected function build_element(array $settings): element {
        global $DB;

        $record = new stdClass();
        $record->pageid = 1;
        $record->name = 'Number';
        $record->element = 'number';
        $record->data = json_encode($settings);
        $record->font = 'times';
        $record->fontsize = 12;
        $record->colour = '#000000';
        $record->posx = 0;
        $record->posy = 0;
        $record->width = 0;
        $record->refpoint = 0;
        $record->sequence = 1;
        $record->alignment = 'L';
        $record->timecreated = time();
        $record->timemodified = time();
        $record->id = $DB->insert_record('customcert_elements', $record);

        return new element($record);
    }

    /**
     * The drag and drop preview shows the number the series opens with, padded.
     */
    public function test_preview_pads_the_starting_number(): void {
        $this->resetAfterTest();

        $element = $this->build_element(['startfrom' => 1, 'digits' => 3, 'direction' => 'increment']);

        $this->assertStringContainsString('001', $element->render_html());
    }

    /**
     * Asking for no digits prints the number as it is.
     */
    public function test_zero_digits_means_no_padding(): void {
        $this->resetAfterTest();

        $element = $this->build_element(['startfrom' => 7, 'digits' => 0, 'direction' => 'increment']);

        $html = $element->render_html();

        $this->assertStringContainsString('>7<', $html);
    }

    /**
     * A number wider than the padding is printed in full, never cut short.
     */
    public function test_a_number_wider_than_the_padding_is_not_truncated(): void {
        $this->resetAfterTest();

        $element = $this->build_element(['startfrom' => 1000, 'digits' => 3, 'direction' => 'increment']);

        $this->assertStringContainsString('1000', $element->render_html());
    }

    /**
     * A negative number keeps its sign in front of the padding.
     */
    public function test_a_negative_number_keeps_its_sign(): void {
        $this->resetAfterTest();

        $element = $this->build_element(['startfrom' => -5, 'digits' => 3, 'direction' => 'decrement']);

        $this->assertStringContainsString('-005', $element->render_html());
    }

    /**
     * An element saved before any settings existed still renders something sensible.
     */
    public function test_missing_settings_fall_back_to_the_defaults(): void {
        $this->resetAfterTest();

        $element = $this->build_element([]);

        $this->assertStringContainsString('001', $element->render_html());
    }

    /**
     * The form data is stored as the three settings, and nothing else.
     */
    public function test_save_unique_data_keeps_only_the_settings(): void {
        $this->resetAfterTest();

        $element = $this->build_element(['startfrom' => 1, 'digits' => 3, 'direction' => 'increment']);

        $formdata = new stdClass();
        $formdata->startfrom = '25';
        $formdata->digits = '4';
        $formdata->direction = 'decrement';

        $json = json_decode($element->save_unique_data($formdata), true);

        $this->assertSame(['startfrom' => 25, 'digits' => 4, 'direction' => 'decrement'], $json);
    }
}
