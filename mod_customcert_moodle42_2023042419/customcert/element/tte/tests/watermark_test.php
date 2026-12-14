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
     * Builds an uncompressed PDF with one page per orientation given, each carrying a line of text.
     *
     * Compression is off so the content streams can be read back and the banner counted.
     *
     * @param string[] $orientations 'L' or 'P' for each page, in order
     * @return \pdf
     */
    private function make_pdf(array $orientations): \pdf {
        $pdf = new \pdf('L', 'mm', 'A4');
        $pdf->setCompression(false);
        $pdf->setPrintHeader(false);
        $pdf->setPrintFooter(false);
        foreach ($orientations as $i => $orientation) {
            $pdf->AddPage($orientation, 'A4');
            $pdf->setFont('helvetica', '', 12);
            $pdf->Cell(0, 10, 'Page ' . ($i + 1));
        }
        return $pdf;
    }

    /**
     * Finds the banner's fill rectangle on each page, in page order, and returns its width in points.
     *
     * The banner is the only filled rectangle the pages carry. The back-reference also requires the
     * rectangle's height to equal its distance from the page foot, so one that does not sit on the
     * bottom edge is not matched.
     *
     * @param string $output the PDF bytes
     * @return float[] one width per banner found
     */
    private function banner_widths(string $output): array {
        preg_match_all('/^0\.000000 ([\d.]+) ([\d.]+) -\1 re f\b/m', $output, $matches);
        return array_map('floatval', $matches[2]);
    }

    /**
     * Every page is stamped, not just the first.
     *
     * One banner rectangle per page, so a page skipped by the loop leaves fewer than three.
     */
    public function test_every_page_gets_the_banner(): void {
        $this->resetAfterTest();

        $pdf = $this->make_pdf(['L', 'L', 'L']);
        watermark::apply($pdf);
        $this->assertSame(3, $pdf->getNumPages());

        $this->assertCount(3, $this->banner_widths($pdf->Output('', 'S')));
    }

    /**
     * Each banner spans the width of its own page when portrait and landscape pages are mixed.
     *
     * A banner sized once from the first page would be the wrong width on the second.
     */
    public function test_banner_follows_each_pages_own_width(): void {
        $this->resetAfterTest();

        $pdf = $this->make_pdf(['L', 'P', 'L']);
        watermark::apply($pdf);

        $widths = $this->banner_widths($pdf->Output('', 'S'));
        $this->assertCount(3, $widths);
        $this->assertEqualsWithDelta(841.89, $widths[0], 0.01);
        $this->assertEqualsWithDelta(595.276, $widths[1], 0.01);
        $this->assertEqualsWithDelta(841.89, $widths[2], 0.01);
    }

    /**
     * The caller's current page is still current afterwards.
     */
    public function test_apply_restores_the_page_pointer(): void {
        $this->resetAfterTest();

        $pdf = $this->make_pdf(['L', 'L']);
        $pdf->setPage(1);

        watermark::apply($pdf);

        $this->assertSame(1, $pdf->getPage());
    }
}
