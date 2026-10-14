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
 * Tests for the user picture element.
 *
 * @package    customcertelement_userpicture
 * @license    http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */

namespace customcertelement_userpicture;

use advanced_testcase;
use stdClass;

/**
 * Stands in for the pdf and remembers what the element asked it to draw.
 *
 * @package    customcertelement_userpicture
 * @license    http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */
class recording_pdf {

    /** @var array one entry per Image() call. */
    public $images = [];

    /**
     * Records a drawn image instead of writing it to a document.
     *
     * @param string $file the image on disk
     * @param float $x the x position
     * @param float $y the y position
     * @param float $w the width
     * @param float $h the height
     */
    public function Image($file, $x, $y, $w, $h) { // phpcs:ignore moodle.NamingConventions.ValidFunctionName.LowercaseMethod
        $this->images[] = $file;
    }
}

/**
 * Tests for the user picture element.
 *
 * @package    customcertelement_userpicture
 * @covers     \customcertelement_userpicture\element
 * @license    http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */
class element_test extends advanced_testcase {

    /**
     * Builds an element instance backed by a real customcert_elements row.
     *
     * @return element
     */
    protected function build_element(): element {
        global $DB;

        $record = new stdClass();
        $record->pageid = 1;
        $record->name = 'User picture';
        $record->element = 'userpicture';
        $record->data = json_encode(['width' => 20, 'height' => 20]);
        $record->font = null;
        $record->fontsize = null;
        $record->colour = null;
        $record->posx = 10;
        $record->posy = 10;
        $record->width = 0;
        $record->alignment = 'L';
        $record->timecreated = time();
        $record->timemodified = time();
        $record->id = $DB->insert_record('customcert_elements', $record);

        return new element($record);
    }

    /**
     * The signing official previewing a certificate has no Moodle account, so the
     * element is handed a user id of 0. It has to fall back to the default picture
     * rather than fail the whole preview looking that id up.
     */
    public function test_preview_without_a_logged_in_user_draws_the_default_picture(): void {
        global $CFG;

        $this->resetAfterTest();
        $this->setUser(null);

        $pdf = new recording_pdf();

        $this->build_element()->render($pdf, true, $GLOBALS['USER']);

        $this->assertSame([$CFG->dirroot . '/pix/u/f1.png'], $pdf->images);
    }

    /**
     * Outside preview mode there is nothing sensible to draw for a user who does not
     * exist, but that still must not stop the rest of the certificate rendering.
     */
    public function test_no_user_outside_preview_draws_nothing(): void {
        $this->resetAfterTest();
        $this->setUser(null);

        $pdf = new recording_pdf();

        $this->build_element()->render($pdf, false, $GLOBALS['USER']);

        $this->assertSame([], $pdf->images);
    }

    /**
     * A real user who has never uploaded a picture keeps the default that preview
     * mode has always shown.
     */
    public function test_preview_for_a_real_user_without_a_picture_draws_the_default(): void {
        global $CFG;

        $this->resetAfterTest();

        $user = $this->getDataGenerator()->create_user();
        $pdf = new recording_pdf();

        $this->build_element()->render($pdf, true, $user);

        $this->assertSame([$CFG->dirroot . '/pix/u/f1.png'], $pdf->images);
    }
}
