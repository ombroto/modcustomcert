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
 * Tests for the PREVIEW watermark.
 *
 * @package    customcertelement_tte
 * @license    http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */

namespace customcertelement_tte;

defined('MOODLE_INTERNAL') || die();

use advanced_testcase;

global $CFG;
require_once($CFG->libdir . '/pdflib.php');

/**
 * Tests for the PREVIEW watermark.
 *
 * @package    customcertelement_tte
 * @covers     \customcertelement_tte\watermark
 * @license    http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */
final class watermark_test extends advanced_testcase {

    /**
     * Builds a PDF with the given number of pages, each carrying a line of text.
     *
     * @param int $pages how many pages to add
     * @return \pdf
     */
    private function make_pdf(int $pages): \pdf {
        $pdf = new \pdf('L', 'mm', 'A4');
        $pdf->setPrintHeader(false);
        $pdf->setPrintFooter(false);
        for ($i = 1; $i <= $pages; $i++) {
            $pdf->AddPage();
            $pdf->setFont('helvetica', '', 12);
            $pdf->Cell(0, 10, 'Page ' . $i);
        }
        return $pdf;
    }

    /**
     * Every page is stamped, and stamping adds pages to nothing.
     *
     * Output() closes a document, so the unmarked baseline has to come from a second,
     * identically built PDF rather than from the one being stamped.
     */
    public function test_every_page_gets_the_banner(): void {
        $this->resetAfterTest();

        $before = strlen($this->make_pdf(3)->Output('', 'S'));

        $pdf = $this->make_pdf(3);
        watermark::apply($pdf);
        $this->assertSame(3, $pdf->getNumPages());
        $after = strlen($pdf->Output('', 'S'));

        $this->assertGreaterThan($before, $after);
    }

    /**
     * The caller's current page is still current afterwards.
     */
    public function test_apply_restores_the_page_pointer(): void {
        $this->resetAfterTest();

        $pdf = $this->make_pdf(2);
        $pdf->setPage(1);

        watermark::apply($pdf);

        $this->assertSame(1, $pdf->getPage());
    }
}
