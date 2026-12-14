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
 * Marks a certificate as not yet legally valid.
 *
 * @package    customcertelement_tte
 * @license    http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */

namespace customcertelement_tte;

/**
 * Marks a certificate as not yet legally valid.
 *
 * Between a certificate being issued and its officials signing it, the learner can
 * still download the document. That copy carries no BSrE signature, so it must say
 * so on its face: a diagonal PREVIEW across the page, and a banner at the foot that
 * states the legal position. Deliberately no QR code is drawn - the real one is
 * stamped by BSrE during signing, and a lookalike here would be a forgery.
 *
 * @package    customcertelement_tte
 * @license    http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */
class watermark {

    /** @var float height of the foot banner, in the PDF's units (millimetres for customcert). */
    const BANNER_HEIGHT = 9;

    /** @var float the PREVIEW word's opacity, low enough to leave the text beneath it readable. */
    const PREVIEW_ALPHA = 0.20;

    /**
     * Stamps every page already in the document.
     *
     * Meant to be called on a fully rendered certificate, just before it is output.
     * Pages are measured one by one because a template may mix orientations and sizes.
     *
     * @param \pdf $pdf the rendered certificate
     */
    public static function apply(\pdf $pdf): void {
        $preview = get_string('watermarkpreview', 'customcertelement_tte');
        $banner = get_string('watermarkbanner', 'customcertelement_tte');

        $startpage = $pdf->getPage();
        $family = $pdf->getFontFamily();
        $style = $pdf->getFontStyle();
        $size = $pdf->getFontSizePt();
        $alpha = $pdf->getAlpha();
        $paddings = $pdf->getCellPaddings();

        for ($page = 1; $page <= $pdf->getNumPages(); $page++) {
            $pdf->setPage($page);
            $width = $pdf->getPageWidth();
            $height = $pdf->getPageHeight();

            // The banner sits inside the bottom margin, where a Cell would otherwise start a new page.
            $autobreak = $pdf->getAutoPageBreak();
            $breakmargin = $pdf->getBreakMargin();
            $pdf->setAutoPageBreak(false);
            $pdf->setCellPaddings(0, 0, 0, 0);

            // Sized from this page's width so the word spans a portrait page as well as a landscape one.
            $pdf->StartTransform();
            $pdf->Rotate(-32, $width / 2, $height / 2);
            $pdf->setAlpha(self::PREVIEW_ALPHA);
            $pdf->setFont('helvetica', 'B', $width * 0.4);
            $pdf->setTextColor(190, 30, 30);
            $cellheight = $pdf->getFontSize() * 1.3;
            $pdf->setXY(0, ($height - $cellheight) / 2);
            $pdf->Cell($width, $cellheight, $preview, 0, 0, 'C');
            $pdf->setAlpha($alpha['CA'], 'Normal', $alpha['ca']);
            $pdf->StopTransform();

            // Shrunk until it fits, so the full legal sentence is never clipped on a narrow page.
            $bannersize = 11;
            $pdf->setFont('helvetica', 'B', $bannersize);
            while ($bannersize > 5 && $pdf->GetStringWidth($banner) > $width - 10) {
                $bannersize -= 0.5;
                $pdf->setFont('helvetica', 'B', $bannersize);
            }
            $pdf->setFillColor(190, 30, 30);
            $pdf->setTextColor(255, 255, 255);
            $pdf->setXY(0, $height - self::BANNER_HEIGHT);
            $pdf->Cell($width, self::BANNER_HEIGHT, $banner, 0, 0, 'C', true);

            $pdf->setAutoPageBreak($autobreak, $breakmargin);
        }

        // TCPDF offers no way to read the fill and text colours back, so they are returned to
        // black - the default, and what every customcert element sets for itself before drawing.
        $pdf->setFillColor(0);
        $pdf->setTextColor(0);
        $pdf->setCellPaddings($paddings['L'], $paddings['T'], $paddings['R'], $paddings['B']);
        if ($family !== '') {
            $pdf->setFont($family, $style, $size);
        }
        $pdf->setPage($startpage);
    }
}
