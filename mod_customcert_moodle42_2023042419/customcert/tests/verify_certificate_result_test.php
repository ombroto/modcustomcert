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
 * Tests that the verification templates put nothing on the page but the result.
 *
 * @package    mod_customcert
 * @license    http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */

namespace mod_customcert;

use advanced_testcase;

/**
 * Tests that the verification templates put nothing on the page but the result.
 *
 * @package    mod_customcert
 * @covers     \mod_customcert\output\verify_certificate_result
 * @license    http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */
final class verify_certificate_result_test extends advanced_testcase {

    /**
     * Renders one verification result and returns the html.
     *
     * @param array $extra anything to add to the context
     * @return string
     */
    protected function render_result(array $extra = []): string {
        global $PAGE;

        $PAGE->set_url('/mod/customcert/verify_certificate.php');
        $renderer = $PAGE->get_renderer('mod_customcert');

        return $renderer->render_from_template('mod_customcert/verify_certificate_result', $extra + [
            'userprofileurl' => 'https://example.com/user',
            'userfullname' => 'Mark Smith',
            'courseurl' => 'https://example.com/course',
            'coursefullname' => 'Computing 101',
            'certificatename' => 'Ability to write Hello world in Java',
        ]);
    }

    /**
     * The page shows the certificate's details and nothing from the template's own comments.
     *
     * A mustache comment ends at the first closing pair of braces. A pair written inside
     * one - which is how a comment explaining the str helper came to be written - ends the
     * comment early and prints the rest of the sentence to whoever is checking a
     * certificate. This is the test that would have caught it.
     */
    public function test_a_rendered_result_carries_none_of_the_template_comments(): void {
        $this->resetAfterTest();

        $html = $this->render_result();

        $this->assertStringContainsString('Mark Smith', $html);
        $this->assertStringNotContainsString('}}', $html);
        $this->assertStringNotContainsString('subplugin', $html);
        $this->assertStringNotContainsString('str helper', $html);
    }

    /**
     * The same holds when the certificate is fully signed and carries a link.
     */
    public function test_a_signed_result_carries_none_of_them_either(): void {
        $this->resetAfterTest();

        $html = $this->render_result([
            'signedurl' => 'https://example.com/signed.php?code=ABC123',
            'signedlabel' => 'View the signed document',
        ]);

        $this->assertStringContainsString('View the signed document', $html);
        $this->assertStringContainsString('code=ABC123', $html);
        $this->assertStringNotContainsString('}}', $html);
        $this->assertStringNotContainsString('subplugin', $html);
    }

    /**
     * No template in this plugin has a comment that closes itself early.
     *
     * Rendering catches it only in the template a test happens to render, and this plugin
     * has more of them than it has render tests. Reading them all is cheap.
     */
    public function test_no_template_comment_closes_before_its_own_end(): void {
        $offenders = [];

        foreach ($this->plugin_templates() as $file) {
            $source = str_replace("\r\n", "\n", file_get_contents($file));
            $position = 0;

            while (($open = strpos($source, '{{!', $position)) !== false) {
                $close = strpos($source, '}}', $open + 3);

                if ($close === false) {
                    $offenders[] = $file . ': a comment is never closed';
                    break;
                }

                if (strpos(substr($source, $open + 3, $close - $open - 3), '{{') !== false) {
                    $line = substr_count(substr($source, 0, $open), "\n") + 1;
                    $offenders[] = $file . ':' . $line . ': a comment contains a pair of braces,'
                        . ' so it ends there and the rest of it is printed';
                }

                $position = $close + 2;
            }
        }

        $this->assertSame([], $offenders, implode(PHP_EOL, $offenders));
    }

    /**
     * Every mustache template this plugin ships, the elements' own included.
     *
     * @return string[] absolute paths
     */
    protected function plugin_templates(): array {
        $root = realpath(__DIR__ . '/..');
        $files = [];

        $iterator = new \RecursiveIteratorIterator(new \RecursiveDirectoryIterator($root,
            \FilesystemIterator::SKIP_DOTS));

        foreach ($iterator as $file) {
            if ($file->isFile() && strtolower($file->getExtension()) === 'mustache') {
                $files[] = $file->getPathname();
            }
        }

        sort($files);

        return $files;
    }

    /**
     * The sweep is worthless if it is reading nothing, so say how many it read.
     */
    public function test_the_sweep_actually_finds_the_templates(): void {
        $templates = $this->plugin_templates();

        $this->assertGreaterThanOrEqual(5, count($templates));
        $this->assertNotEmpty(array_filter($templates, function($file) {
            return basename($file) === 'verify_certificate_result.mustache';
        }));
    }
}
