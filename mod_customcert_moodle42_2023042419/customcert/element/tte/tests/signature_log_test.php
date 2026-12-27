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
 * Tests for the signature log.
 *
 * @package    customcertelement_tte
 * @license    http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */

namespace customcertelement_tte;

use advanced_testcase;
use stdClass;

/**
 * Tests for the signature log.
 *
 * @package    customcertelement_tte
 * @covers     \customcertelement_tte\signature_log
 * @license    http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */
class signature_log_test extends advanced_testcase {

    /**
     * Builds a TTE element naming a given official.
     *
     * @param string $nik the signing official
     * @param string $tampilan visible or invisible
     * @return element
     */
    protected function build_signer(string $nik, string $tampilan = 'visible'): element {
        global $DB;

        $record = new stdClass();
        $record->pageid = 1;
        $record->name = 'TTE';
        $record->element = 'tte';
        $record->data = json_encode(['nik' => $nik, 'tampilan' => $tampilan, 'height' => 30]);
        $record->width = 30;
        $record->refpoint = 0;
        $record->posx = 0;
        $record->posy = 0;
        $record->alignment = 'L';
        $record->timecreated = time();
        $record->timemodified = time();
        $record->id = $DB->insert_record('customcert_elements', $record);

        // Read back rather than reused: the table fills in font, fontsize and colour,
        // and \mod_customcert\element::__construct() reads all three off the object it
        // is handed. Passing the record that went in gives it one with those missing,
        // which is a shape production never produces.
        return new element($DB->get_record('customcert_elements',
            ['id' => $record->id], '*', MUST_EXIST));
    }

    /**
     * A signature is recorded with the official, the mode and its place in the chain.
     */
    public function test_a_signature_is_recorded(): void {
        $this->resetAfterTest();

        signature_log::record_signed(7, $this->build_signer('3175000000000001'), 1, 'DOC-123');

        $rows = array_values(signature_log::get_for_issue(7));

        $this->assertCount(1, $rows);
        $this->assertEquals('3175000000000001', $rows[0]->nik);
        $this->assertEquals('visible', $rows[0]->tampilan);
        $this->assertEquals(1, $rows[0]->signorder);
        $this->assertEquals('DOC-123', $rows[0]->documentid);
        $this->assertEquals(signature_log::STATUS_SIGNED, $rows[0]->status);
    }

    /**
     * Several officials on one certificate come back in signing order.
     */
    public function test_signatures_come_back_in_order(): void {
        $this->resetAfterTest();

        signature_log::record_signed(7, $this->build_signer('3175000000000002', 'invisible'), 2, null);
        signature_log::record_signed(7, $this->build_signer('3175000000000001'), 1, null);

        $rows = array_values(signature_log::get_for_issue(7));

        $this->assertCount(2, $rows);
        $this->assertEquals('3175000000000001', $rows[0]->nik);
        $this->assertEquals('3175000000000002', $rows[1]->nik);
        $this->assertEquals('invisible', $rows[1]->tampilan);
    }

    /**
     * A signature that did not happen is recorded too, with why.
     *
     * The reason is the error code rather than the message: a message can repeat back
     * whatever the signing service said, and this row outlives the request.
     */
    public function test_a_failure_is_recorded_with_its_code(): void {
        $this->resetAfterTest();

        $error = new \moodle_exception('passphrasenotverified', 'customcertelement_tte');
        signature_log::record_failed(7, $this->build_signer('3175000000000003'), 2, $error);

        $rows = array_values(signature_log::get_for_issue(7));

        $this->assertEquals(signature_log::STATUS_FAILED, $rows[0]->status);
        $this->assertEquals('passphrasenotverified', $rows[0]->reason);
        $this->assertNull($rows[0]->documentid);
    }

    /**
     * Deleting an issued certificate takes its signature history with it.
     */
    public function test_delete_for_issue(): void {
        $this->resetAfterTest();

        signature_log::record_signed(7, $this->build_signer('3175000000000001'), 1, null);
        signature_log::record_signed(8, $this->build_signer('3175000000000002'), 1, null);

        signature_log::delete_for_issue(7);

        $this->assertCount(0, signature_log::get_for_issue(7));
        $this->assertCount(1, signature_log::get_for_issue(8));
    }
}
