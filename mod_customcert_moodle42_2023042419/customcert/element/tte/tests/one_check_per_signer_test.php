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
 * Tests that one passphrase check answers for every element of the same signer.
 *
 * @package    customcertelement_tte
 * @license    http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */

namespace customcertelement_tte;

defined('MOODLE_INTERNAL') || die();

use advanced_testcase;
use stdClass;

require_once(__DIR__ . '/fixtures/answering_signing_request.php');

/**
 * Tests that one passphrase check answers for every element of the same signer.
 *
 * An official can be named on several certificate templates by the same NIK, and the
 * service answers about a NIK: one answer settles every element registered to it. The
 * browser asked element by element, so five elements meant five requests, five charged
 * attempts and five of the hour's checks for a single typo - and past fifteen elements
 * the hourly ceiling shut the official out of a queue they had not begun.
 *
 * The answer now names the elements it speaks for, by id. The NIK itself is never sent to
 * a browser, which no_passphrase_storage_test holds separately.
 *
 * @package    customcertelement_tte
 * @covers     \customcertelement_tte\signing_request
 * @license    http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */
final class one_check_per_signer_test extends advanced_testcase {

    /** @var string the NIK both of this official's elements sign for. */
    const NIK = '3175000000000001';

    /**
     * Builds one official bound to several queued elements under one NIK.
     *
     * @param int $elements how many elements the official is named on
     * @param string $nik the NIK to register them all under
     * @return stdClass official, elementids, signerids and issueids
     */
    protected function build_official_on(int $elements, string $nik = self::NIK): stdClass {
        global $DB;

        $this->resetAfterTest();
        answering_signing_request::reset();

        $official = $this->getDataGenerator()->create_user();
        $course = $this->getDataGenerator()->create_course();

        $elementids = [];
        $signerids = [];
        $issueids = [];

        for ($index = 0; $index < $elements; $index++) {
            $cm = $this->getDataGenerator()->create_module('customcert',
                ['course' => $course->id, 'name' => 'Certificate ' . $index]);
            $templateid = (int) $DB->get_field('customcert', 'templateid', ['id' => $cm->id], MUST_EXIST);

            $pageid = $DB->insert_record('customcert_pages', (object) [
                'templateid' => $templateid,
                'width' => 210, 'height' => 297, 'leftmargin' => 0, 'rightmargin' => 0,
                'sequence' => 1, 'timecreated' => time(), 'timemodified' => time(),
            ]);
            $elementid = (int) $DB->insert_record('customcert_elements', (object) [
                'pageid' => $pageid,
                'name' => 'TTE',
                'element' => 'tte',
                'data' => json_encode(['nik' => $nik, 'tampilan' => 'visible', 'height' => 30]),
                'posx' => 0, 'posy' => 0, 'width' => 30, 'refpoint' => 0, 'alignment' => 'L',
                'sequence' => 1, 'timecreated' => time(), 'timemodified' => time(),
            ]);

            signer_store::ensure_row($elementid);
            signer_store::set_signer_user($elementid, (int) $official->id);

            $learner = $this->getDataGenerator()->create_and_enrol($course, 'student');
            $issueids[] = (int) $DB->insert_record('customcert_issues', (object) [
                'customcertid' => $cm->id,
                'userid' => $learner->id,
                'code' => \mod_customcert\certificate::generate_code(),
                'emailed' => 0,
                'timecreated' => time(),
            ]);

            $elementids[] = $elementid;
            $signerids[] = (int) signer_store::get_by_element($elementid)->id;
        }

        return (object) [
            'official' => (int) $official->id,
            'elementids' => $elementids,
            'signerids' => $signerids,
            'issueids' => $issueids,
        ];
    }

    /**
     * Stages a refusal the service blamed on the passphrase.
     */
    protected function service_will_refuse_the_passphrase(): void {
        answering_signing_request::$throw = new passphrase_rejected_exception(
            api_error::from_response(400, json_encode(['status_code' => '2003', 'message' => 'salah'])));
    }

    /**
     * An acceptance names every element of the same signer.
     */
    public function test_an_acceptance_names_every_element_of_the_signer(): void {
        $fixture = $this->build_official_on(3);

        $answer = answering_signing_request::verify($fixture->official,
            $fixture->elementids[0], 'RAHASIA123');

        $this->assertTrue($answer['verified']);
        sort($answer['covered']);
        $expected = $fixture->elementids;
        sort($expected);
        $this->assertSame($expected, array_map('intval', $answer['covered']));
    }

    /**
     * A refusal names them too, so the browser does not ask about them one by one.
     */
    public function test_a_refusal_names_every_element_of_the_signer(): void {
        $fixture = $this->build_official_on(3);
        $this->service_will_refuse_the_passphrase();

        $answer = answering_signing_request::verify($fixture->official,
            $fixture->elementids[0], 'SALAH');

        $this->assertFalse($answer['verified']);
        $this->assertCount(3, $answer['covered']);
        $this->assertContains($fixture->elementids[1], array_map('intval', $answer['covered']));
    }

    /**
     * An element registered to a different NIK is not covered by the answer.
     *
     * The case the per-element loop existed for: one typo in one element's NIK, and the
     * service's answer about the other is not an answer about this one.
     */
    public function test_an_element_with_another_nik_is_not_covered(): void {
        global $DB;

        $fixture = $this->build_official_on(2);
        $DB->set_field('customcert_elements', 'data',
            json_encode(['nik' => '3175000000009999', 'tampilan' => 'visible', 'height' => 30]),
            ['id' => $fixture->elementids[1]]);

        $answer = answering_signing_request::verify($fixture->official,
            $fixture->elementids[0], 'RAHASIA123');

        $this->assertTrue($answer['verified']);
        $this->assertSame([$fixture->elementids[0]], array_map('intval', $answer['covered']));
    }

    /**
     * One refusal is charged to the signer once, not once per element.
     */
    public function test_one_refusal_costs_one_attempt(): void {
        global $DB;

        $fixture = $this->build_official_on(3);
        $this->service_will_refuse_the_passphrase();

        answering_signing_request::verify($fixture->official, $fixture->elementids[0], 'SALAH');

        $this->assertCount(1, answering_signing_request::$calls, 'the service was asked once');

        foreach ($fixture->signerids as $signerid) {
            $this->assertSame(1, (int) $DB->get_field(signer_store::TABLE, 'attempts',
                ['id' => $signerid]), 'the attempt was charged more than once');
        }
    }

    /**
     * The answer carries element ids and never the NIK they share.
     */
    public function test_the_answer_never_carries_the_nik(): void {
        $fixture = $this->build_official_on(2);

        foreach ([true, false] as $refuse) {
            answering_signing_request::reset();
            if ($refuse) {
                $this->service_will_refuse_the_passphrase();
            }

            $answer = answering_signing_request::verify($fixture->official,
                $fixture->elementids[0], 'RAHASIA123');

            $this->assertStringNotContainsString(self::NIK, json_encode($answer));
        }
    }

}
