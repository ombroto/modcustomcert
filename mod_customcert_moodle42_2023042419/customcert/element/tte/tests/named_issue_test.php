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
 * Tests that a signature is stamped for the issue the caller named.
 *
 * @package    customcertelement_tte
 * @license    http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */

namespace customcertelement_tte;

defined('MOODLE_INTERNAL') || die();

use advanced_testcase;
use stdClass;

require_once(__DIR__ . '/fixtures/builds_issued_certificates.php');
require_once(__DIR__ . '/fixtures/capturing_signing_session.php');

/**
 * Tests that a signature is stamped for the issue the caller named.
 *
 * customcert_issues has no unique index on (userid, customcertid) and the issuing task
 * can run twice, so a learner can hold two issues of the same certificate. The QR code the
 * service stamps into a signed document carries a verification code, and a code naming the
 * other issue sends every reader of that certificate to a page about a different document.
 * Printed into a signed PDF, it cannot be corrected: the service will not sign again what
 * it has signed.
 *
 * This site has no duplicate issues today. These hold the behaviour so that it stays true
 * when it has one.
 *
 * @package    customcertelement_tte
 * @covers     \customcertelement_tte\element
 * @license    http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */
final class named_issue_test extends advanced_testcase {

    use builds_issued_certificates;

    /**
     * Gives the learner a second issue of the same certificate.
     *
     * @param stdClass $fixture the certificate built by the shared builder
     * @return int the new customcert_issues id
     */
    protected function duplicate_the_issue(stdClass $fixture): int {
        global $DB;

        return (int) $DB->insert_record('customcert_issues', (object) [
            'customcertid' => $fixture->customcertid,
            'userid' => $fixture->learnerid,
            'code' => \mod_customcert\certificate::generate_code(),
            'emailed' => 0,
            'timecreated' => time() + 1,
        ]);
    }

    /**
     * Loads the signing element of the fixture.
     *
     * @param stdClass $fixture the certificate built by the shared builder
     * @return element
     */
    protected function load_element(stdClass $fixture): element {
        global $DB;

        return new element($DB->get_record('customcert_elements',
            ['id' => $fixture->elementids[0]], '*', MUST_EXIST));
    }

    /**
     * The QR target names the issue the caller asked about.
     */
    public function test_the_qr_target_names_the_issue_it_was_asked_about(): void {
        global $DB;

        $fixture = $this->build_issued_certificate(1);
        $second = $this->duplicate_the_issue($fixture);

        $learner = \core_user::get_user($fixture->learnerid, '*', MUST_EXIST);
        $element = $this->load_element($fixture);

        $first = $DB->get_field('customcert_issues', 'code', ['id' => $fixture->issueid], MUST_EXIST);
        $other = $DB->get_field('customcert_issues', 'code', ['id' => $second], MUST_EXIST);

        $this->assertStringContainsString($first,
            $element->get_verification_url($learner, $fixture->issueid));
        $this->assertStringContainsString($other,
            $element->get_verification_url($learner, $second));
    }

    /**
     * Asked about nothing in particular, it answers for the learner's newest issue.
     *
     * The learner's own download has nothing else to go on, and an arbitrary one of the
     * two is what it used to answer with.
     */
    public function test_without_an_issue_it_answers_for_the_newest(): void {
        global $DB;

        $fixture = $this->build_issued_certificate(1);
        $second = $this->duplicate_the_issue($fixture);

        $learner = \core_user::get_user($fixture->learnerid, '*', MUST_EXIST);
        $newest = $DB->get_field('customcert_issues', 'code', ['id' => $second], MUST_EXIST);

        $this->assertStringContainsString($newest,
            $this->load_element($fixture)->get_verification_url($learner));
    }

    /**
     * An issue that belongs to someone else is not answered for.
     */
    public function test_another_learners_issue_is_not_answered_for(): void {
        global $DB;

        $fixture = $this->build_issued_certificate(1);
        $stranger = $this->getDataGenerator()->create_user();
        $theirs = (int) $DB->insert_record('customcert_issues', (object) [
            'customcertid' => $fixture->customcertid,
            'userid' => $stranger->id,
            'code' => \mod_customcert\certificate::generate_code(),
            'emailed' => 0,
            'timecreated' => time(),
        ]);
        $theircode = $DB->get_field('customcert_issues', 'code', ['id' => $theirs], MUST_EXIST);

        $learner = \core_user::get_user($fixture->learnerid, '*', MUST_EXIST);
        $url = $this->load_element($fixture)->get_verification_url($learner, $theirs);

        $this->assertStringNotContainsString($theircode, $url);
    }

    /**
     * The signing session names the issue it is signing.
     *
     * The whole point of the plumbing: the session knows which issue it has validated,
     * and what it validated has to be what the service stamps.
     */
    public function test_the_signing_session_names_the_issue_it_signs(): void {
        global $DB;

        $fixture = $this->build_issued_certificate(1);
        $second = $this->duplicate_the_issue($fixture);
        $othercode = $DB->get_field('customcert_issues', 'code', ['id' => $second], MUST_EXIST);
        $ourcode = $DB->get_field('customcert_issues', 'code', ['id' => $fixture->issueid], MUST_EXIST);

        $result = capturing_signing_session::sign_one($fixture->officials[0], $fixture->issueid,
            $fixture->elementids[0], 'passphrase-not-stored');
        $this->assertTrue($result->signed);

        $linkqr = capturing_signing_session::$calls[0]['signerinfo']['linkqr'];
        $this->assertStringContainsString($ourcode, $linkqr);
        $this->assertStringNotContainsString($othercode, $linkqr);
    }

}
