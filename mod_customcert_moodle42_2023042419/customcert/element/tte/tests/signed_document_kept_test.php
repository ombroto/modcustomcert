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
 * Tests that nothing but a real signature replaces a stored signed document.
 *
 * @package    customcertelement_tte
 * @license    http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */

namespace customcertelement_tte;

use advanced_testcase;

global $CFG;
require_once(__DIR__ . '/fixtures/colliding_signed_store.php');

/**
 * Tests that nothing but a real signature replaces a stored signed document.
 *
 * A signed document is the one thing here that cannot be made again: it cannot be
 * re-rendered, and BSrE will not sign the same document twice. Two ways existed to lose
 * one anyway - a write that failed after the old file had already been deleted, and an
 * answer from the service that was not a document being stored as though it were - and
 * both left a log row saying the certificate was signed.
 *
 * @package    customcertelement_tte
 * @covers     \customcertelement_tte\signed_store::store
 * @license    http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */
final class signed_document_kept_test extends advanced_testcase {

    /**
     * Builds a context to keep documents in.
     *
     * @return \context
     */
    protected function context(): \context {
        $this->resetAfterTest();
        $this->setAdminUser();

        $course = $this->getDataGenerator()->create_course();
        $customcert = $this->getDataGenerator()->create_module('customcert', ['course' => $course->id]);

        return \context_module::instance($customcert->cmid);
    }

    /**
     * Storing a new document replaces the old one and leaves one file behind.
     */
    public function test_storing_replaces_the_document(): void {
        $context = $this->context();

        signed_store::store($context, 7, 'certificate.pdf', 'first');
        signed_store::store($context, 7, 'certificate.pdf', 'second');

        $stored = signed_store::get($context, 7);
        $this->assertNotNull($stored);
        $this->assertSame('second', $stored->get_content());
        $this->assertSame('certificate.pdf', $stored->get_filename());

        $files = get_file_storage()->get_area_files($context->id, signed_store::COMPONENT,
            signed_store::FILEAREA, 7, 'id ASC', false);
        $this->assertCount(1, $files, 'the superseded document was left behind');
    }

    /**
     * A write that fails leaves the document the previous official signed untouched.
     */
    public function test_a_failed_write_keeps_the_old_document(): void {
        $context = $this->context();

        signed_store::store($context, 7, 'certificate.pdf', 'signed-by-the-first-official');

        // Caught rather than expected, because what matters is the state afterwards and
        // an expectException() would end the test at the throw. Which exception it was is
        // not the point: a full disk raises a different one and must leave the same thing
        // behind.
        $threw = false;
        try {
            colliding_signed_store::store($context, 7, 'certificate.pdf', 'the replacement that never lands');
        } catch (\Throwable $e) {
            $threw = true;
        }

        $this->assertTrue($threw, 'the staged write was supposed to fail');

        $stored = signed_store::get($context, 7);
        $this->assertNotNull($stored, 'the signed document was deleted before its replacement was written');
        $this->assertSame('signed-by-the-first-official', $stored->get_content());
    }

    /**
     * An interrupted swap serves the newer document, not the one it was replacing.
     */
    public function test_an_interrupted_swap_serves_the_newer_document(): void {
        $context = $this->context();

        signed_store::store($context, 7, 'certificate.pdf', 'one signature');

        // Exactly what store() leaves behind if it dies between writing the replacement
        // and clearing what it replaced: both files, the newer one under its working name.
        get_file_storage()->create_file_from_string([
            'contextid' => $context->id,
            'component' => signed_store::COMPONENT,
            'filearea' => signed_store::FILEAREA,
            'itemid' => 7,
            'filepath' => '/',
            'filename' => 'incoming-abcdef.pdf',
            'mimetype' => 'application/pdf',
        ], 'two signatures');

        $this->assertSame('two signatures', signed_store::get($context, 7)->get_content());
    }
}
