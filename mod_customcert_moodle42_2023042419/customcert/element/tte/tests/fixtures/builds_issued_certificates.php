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
 * Builds an issued certificate with a chain of signing officials behind it.
 *
 * @package    customcertelement_tte
 * @license    http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */

namespace customcertelement_tte;

use stdClass;

defined('MOODLE_INTERNAL') || die();

/**
 * Builds an issued certificate with a chain of signing officials behind it.
 *
 * Shared because more than one test class signs for real against the session's seam, and
 * a second copy of this setup is a second place for the chain, the signer rows and the
 * issue to drift out of step with what the code expects.
 *
 * @package    customcertelement_tte
 * @license    http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */
trait builds_issued_certificates {

    /**
     * Builds an issued certificate whose template carries one TTE element per signer.
     *
     * @param int $signers how many officials sign in the chain
     * @return stdClass template, context, issueid, learnerid, elementids and officials
     */
    protected function build_issued_certificate(int $signers = 2): stdClass {
        global $DB;

        $this->resetAfterTest();
        $this->setAdminUser();
        capturing_signing_session::reset();

        $course = $this->getDataGenerator()->create_course();
        $learner = $this->getDataGenerator()->create_and_enrol($course, 'student');
        $customcert = $this->getDataGenerator()->create_module('customcert', ['course' => $course->id]);
        $context = \context_module::instance($customcert->cmid);
        $record = $DB->get_record('customcert_templates', ['contextid' => $context->id], '*', MUST_EXIST);

        $pageid = $DB->insert_record('customcert_pages', (object) [
            'templateid' => $record->id,
            'width' => 210,
            'height' => 297,
            'leftmargin' => 0,
            'rightmargin' => 0,
            'sequence' => 1,
            'timecreated' => time(),
            'timemodified' => time(),
        ]);

        $elementids = [];
        $officials = [];
        for ($sequence = 1; $sequence <= $signers; $sequence++) {
            $elementid = (int) $DB->insert_record('customcert_elements', (object) [
                'pageid' => $pageid,
                'name' => 'TTE ' . $sequence,
                'element' => 'tte',
                'data' => json_encode(['nik' => '317500000000000' . $sequence, 'tampilan' => 'visible', 'height' => 30]),
                'font' => null,
                'fontsize' => null,
                'colour' => null,
                'posx' => 0,
                'posy' => 0,
                'width' => 30,
                'refpoint' => 0,
                'alignment' => 'L',
                'sequence' => $sequence,
                'timecreated' => time(),
                'timemodified' => time(),
            ]);

            $official = $this->getDataGenerator()->create_user();
            signer_store::ensure_row($elementid);
            signer_store::set_signer_user($elementid, (int) $official->id);
            signer_store::mark_verified((int) signer_store::get_by_element($elementid)->id);

            $elementids[] = $elementid;
            $officials[] = (int) $official->id;
        }

        $issueid = (int) $DB->insert_record('customcert_issues', (object) [
            'customcertid' => $customcert->id,
            'userid' => $learner->id,
            'code' => \mod_customcert\certificate::generate_code(),
            'emailed' => 0,
            'timecreated' => time(),
        ]);

        return (object) [
            'template' => new \mod_customcert\template($record),
            'context' => $context,
            'customcertid' => (int) $customcert->id,
            'courseid' => (int) $course->id,
            'issueid' => $issueid,
            'learnerid' => (int) $learner->id,
            'elementids' => $elementids,
            'officials' => $officials,
        ];
    }

    /**
     * Notes a signature as already landed, without going near the service.
     *
     * @param stdClass $fixture the certificate built by build_issued_certificate()
     * @param int $position the chain position that signed, counting from zero
     */
    protected function record_signed(stdClass $fixture, int $position): void {
        global $DB;

        $elementid = $fixture->elementids[$position];
        $element = new element($DB->get_record('customcert_elements', ['id' => $elementid], '*', MUST_EXIST));
        signature_log::record_signed($fixture->issueid, $element, $position + 1, 'DOCOLD' . $elementid);
    }

}
