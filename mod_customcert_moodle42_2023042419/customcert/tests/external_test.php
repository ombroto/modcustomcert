<?php
// This file is part of Moodle - http://moodle.org/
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
 * File contains the unit tests for the webservices.
 *
 * @package    mod_customcert
 * @category   test
 * @copyright  2018 Mark Nelson <markn@moodle.com>
 * @license    http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */

namespace mod_customcert;

use advanced_testcase;

/**
 * Unit tests for the webservices.
 *
 * @package    mod_customcert
 * @category   test
 * @copyright  2018 Mark Nelson <markn@moodle.com>
 * @license    http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */
class external_test extends advanced_testcase {

    /**
     * Test set up.
     */
    public function setUp(): void {
        $this->resetAfterTest();

        parent::setUp();
    }

    /**
     * Test the delete_issue web service.
     *
     * @covers \external::delete_issue
     */
    public function test_delete_issue() {
        global $DB;

        $this->setAdminUser();

        // Create a course.
        $course = $this->getDataGenerator()->create_course();

        // Create a custom certificate in the course.
        $customcert = $this->getDataGenerator()->create_module('customcert', ['course' => $course->id]);

        // Create two users.
        $student1 = $this->getDataGenerator()->create_user();
        $student2 = $this->getDataGenerator()->create_user();

        // Enrol them into the course.
        $this->getDataGenerator()->enrol_user($student1->id, $course->id);
        $this->getDataGenerator()->enrol_user($student2->id, $course->id);

        // Issue them both certificates.
        $i1 = certificate::issue_certificate($customcert->id, $student1->id);
        $i2 = certificate::issue_certificate($customcert->id, $student2->id);

        $this->assertEquals(2, $DB->count_records('customcert_issues'));

        $result = external::delete_issue($customcert->id, $i2);

        // We need to execute the return values cleaning process to simulate the web service server.
        // Called through the plugin class, which inherits it, so this test does not
        // have to care which namespace the external API lives in on this Moodle.
        external::clean_returnvalue(external::delete_issue_returns(), $result);

        $issues = $DB->get_records('customcert_issues');
        $this->assertCount(1, $issues);

        $issue = reset($issues);
        $this->assertEquals($student1->id, $issue->userid);
    }

    /**
     * Test the delete_issue web service.
     *
     * @covers \external::delete_issue
     */
    public function test_delete_issue_no_login() {
        global $DB;

        // Create a course.
        $course = $this->getDataGenerator()->create_course();

        // Create a custom certificate in the course.
        $customcert = $this->getDataGenerator()->create_module('customcert', ['course' => $course->id]);

        // Create two users.
        $student1 = $this->getDataGenerator()->create_user();
        $student2 = $this->getDataGenerator()->create_user();

        // Enrol them into the course.
        $this->getDataGenerator()->enrol_user($student1->id, $course->id);
        $this->getDataGenerator()->enrol_user($student2->id, $course->id);

        // Issue them both certificates.
        $i1 = certificate::issue_certificate($customcert->id, $student1->id);
        $i2 = certificate::issue_certificate($customcert->id, $student2->id);

        $this->assertEquals(2, $DB->count_records('customcert_issues'));

        // Try and delete without logging in.
        $this->expectException('require_login_exception');
        external::delete_issue($customcert->id, $i2);
    }

    /**
     * Test the delete_issue web service.
     *
     * @covers \external::delete_issue
     */
    public function test_delete_issue_no_capability() {
        global $DB;

        // Create a course.
        $course = $this->getDataGenerator()->create_course();

        // Create a custom certificate in the course.
        $customcert = $this->getDataGenerator()->create_module('customcert', ['course' => $course->id]);

        // Create two users.
        $student1 = $this->getDataGenerator()->create_user();
        $student2 = $this->getDataGenerator()->create_user();

        $this->setUser($student1);

        // Enrol them into the course.
        $this->getDataGenerator()->enrol_user($student1->id, $course->id);
        $this->getDataGenerator()->enrol_user($student2->id, $course->id);

        // Issue them both certificates.
        $i1 = certificate::issue_certificate($customcert->id, $student1->id);
        $i2 = certificate::issue_certificate($customcert->id, $student2->id);

        $this->assertEquals(2, $DB->count_records('customcert_issues'));

        // Try and delete without the required capability.
        $this->expectException('required_capability_exception');
        external::delete_issue($customcert->id, $i2);
    }

    /**
     * Deleting an issue must not fatal on a site without the TTE subplugin.
     *
     * This copy of mod_customcert reaches into customcertelement_tte, and mod_customcert
     * ships without that subplugin nearly everywhere, so an unguarded call there turns the
     * ordinary act of deleting an issue from the report into a fatal error.
     *
     * Every delete path now goes through \mod_customcert\certificate::delete_issues(), so
     * the guard only has to exist in one place - and that is the thing worth asserting:
     * the guard is in certificate.php, and this file no longer reaches into the subplugin
     * at all. See DEPLOY-TTE.md.
     *
     * Asserted on the source, because the subplugin cannot be made absent inside a run of
     * this suite - it is installed, so class_exists() answers true whatever the test would
     * prefer. What can be checked is that the guard is there and that both calls are
     * behind it.
     *
     * @covers \mod_customcert\certificate::delete_issues
     */
    public function test_deleting_an_issue_guards_its_call_into_the_tte_subplugin() {
        $shared = file_get_contents(__DIR__ . '/../classes/certificate.php');

        $guard = strpos($shared, "class_exists('\\customcertelement_tte\\signed_store')");
        $store = strpos($shared, '\customcertelement_tte\signed_store::delete');
        $log = strpos($shared, '\customcertelement_tte\signature_log::delete_for_issue');

        $this->assertNotFalse($guard, 'the call into the subplugin must be guarded');
        $this->assertNotFalse($store);
        $this->assertNotFalse($log);
        $this->assertLessThan($store, $guard, 'the stored document call is behind the guard');
        $this->assertLessThan($log, $guard, 'and so is the signature row call');

        // This file must not have a second, unguarded copy of that reach. It calls the
        // shared method and nothing else.
        $source = file_get_contents(__DIR__ . '/../classes/external.php');
        $this->assertStringNotContainsString('\customcertelement_tte\signed_store::', $source);
        $this->assertStringNotContainsString('\customcertelement_tte\signature_log::', $source);
        $this->assertStringContainsString('certificate::delete_issues(', $source);

        // The deploy note exists to name the files that are not stock, so it has to name
        // these - a note that is wrong about its own scope is worse than no note.
        $deploy = file_get_contents(__DIR__ . '/../DEPLOY-TTE.md');
        foreach (['classes/certificate.php', 'classes/external.php', 'view.php', 'lib.php',
                'classes/privacy/provider.php', 'verify_certificate.php',
                'classes/output/verify_certificate_results.php',
                'templates/verify_certificate_results.mustache', 'classes/template.php',
                'element/number/classes/number_store.php'] as $file) {
            $this->assertStringContainsString($file, $deploy, $file . ' is missing from DEPLOY-TTE.md');
        }

        // The note used to count the files in its own heading, and the count went stale
        // twice. It does not any more, and it must not start again.
        foreach (['## The three files', '## The four files', '## The seven files'] as $heading) {
            $this->assertStringNotContainsString($heading, $deploy);
        }
    }
}
