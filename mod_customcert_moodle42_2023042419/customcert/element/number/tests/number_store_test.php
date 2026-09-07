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
 * Tests for the certificate numbering store.
 *
 * @package    customcertelement_number
 * @license    http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */

namespace customcertelement_number;

use advanced_testcase;

/**
 * Tests for the certificate numbering store.
 *
 * @package    customcertelement_number
 * @covers     \customcertelement_number\number_store
 * @license    http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */
class number_store_test extends advanced_testcase {

    /**
     * The first certificate out of an activity opens the series.
     */
    public function test_first_certificate_gets_the_starting_number(): void {
        $this->resetAfterTest();

        $this->assertEquals(500, number_store::get_number(1, 10, 100, 500, true));
    }

    /**
     * Each certificate after the first takes the next number up.
     */
    public function test_increment_walks_up_from_the_start(): void {
        $this->resetAfterTest();

        $this->assertEquals(1, number_store::get_number(1, 10, 100, 1, true));
        $this->assertEquals(2, number_store::get_number(1, 10, 101, 1, true));
        $this->assertEquals(3, number_store::get_number(1, 10, 102, 1, true));
    }

    /**
     * Counting down walks the other way.
     */
    public function test_decrement_walks_down_from_the_start(): void {
        $this->resetAfterTest();

        $this->assertEquals(100, number_store::get_number(1, 10, 100, 100, false));
        $this->assertEquals(99, number_store::get_number(1, 10, 101, 100, false));
        $this->assertEquals(98, number_store::get_number(1, 10, 102, 100, false));
    }

    /**
     * Asking again for a certificate already numbered gives back the same number.
     */
    public function test_a_numbered_certificate_keeps_its_number(): void {
        $this->resetAfterTest();

        $first = number_store::get_number(1, 10, 100, 1, true);
        number_store::get_number(1, 10, 101, 1, true);

        $this->assertEquals($first, number_store::get_number(1, 10, 100, 1, true));
    }

    /**
     * Deleting an issue must not hand its number to the next certificate.
     *
     * This is why the next number comes from the highest already issued rather than
     * from how many rows there are: a printed number can never be handed out twice.
     */
    public function test_a_deleted_issue_does_not_free_its_number(): void {
        global $DB;

        $this->resetAfterTest();

        number_store::get_number(1, 10, 100, 1, true);
        number_store::get_number(1, 10, 101, 1, true);
        $this->assertEquals(3, number_store::get_number(1, 10, 102, 1, true));

        // The middle certificate is deleted, but 2 is already on a piece of paper.
        $DB->delete_records(number_store::TABLE, ['elementid' => 1, 'issueid' => 101]);

        $this->assertEquals(4, number_store::get_number(1, 10, 103, 1, true));
    }

    /**
     * Two activities sharing a template each get their own series.
     */
    public function test_each_activity_numbers_independently(): void {
        $this->resetAfterTest();

        $this->assertEquals(1, number_store::get_number(1, 10, 100, 1, true));
        $this->assertEquals(2, number_store::get_number(1, 10, 101, 1, true));

        // Same element, a different activity, so the series starts again.
        $this->assertEquals(1, number_store::get_number(1, 20, 200, 1, true));
    }

    /**
     * Deleting the element forgets every number it handed out.
     */
    public function test_delete_for_element(): void {
        global $DB;

        $this->resetAfterTest();

        number_store::get_number(1, 10, 100, 1, true);
        number_store::get_number(2, 10, 100, 1, true);

        number_store::delete_for_element(1);

        $this->assertEquals(0, $DB->count_records(number_store::TABLE, ['elementid' => 1]));
        $this->assertEquals(1, $DB->count_records(number_store::TABLE, ['elementid' => 2]));
    }
}
