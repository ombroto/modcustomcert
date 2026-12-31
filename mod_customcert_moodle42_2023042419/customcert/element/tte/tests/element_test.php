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
 * Tests for the TTE element.
 *
 * @package    customcertelement_tte
 * @license    http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */

namespace customcertelement_tte;

use advanced_testcase;
use stdClass;

/**
 * Tests for the TTE element.
 *
 * @package    customcertelement_tte
 * @covers     \customcertelement_tte\element
 * @license    http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */
class element_test extends advanced_testcase {

    /**
     * Builds an element instance backed by a real customcert_elements row.
     *
     * @param array $data the tte data to store as json
     * @param int $width the element width in mm
     * @param int $refpoint which corner of the box the position refers to
     * @param int $posx the element position from the left, in mm
     * @param int $posy the element position from the top, in mm
     * @return element
     */
    protected function build_element(array $data, int $width = 30, int $refpoint = 0,
            int $posx = 0, int $posy = 0): element {
        global $DB;

        // A real page row, because a visible signature reads its number and height
        // to work out where on the certificate the service should stamp it.
        $page = new stdClass();
        $page->templateid = 1;
        $page->width = 297;
        $page->height = 210;
        $page->leftmargin = 0;
        $page->rightmargin = 0;
        $page->sequence = 1;
        $page->timecreated = time();
        $page->timemodified = time();

        $record = new stdClass();
        $record->pageid = $DB->insert_record('customcert_pages', $page);
        $record->name = 'TTE';
        $record->element = 'tte';
        $record->data = json_encode($data);
        $record->width = $width;
        $record->refpoint = $refpoint;
        $record->posx = $posx;
        $record->posy = $posy;
        $record->alignment = 'L';
        $record->timecreated = time();
        $record->timemodified = time();
        $record->id = $DB->insert_record('customcert_elements', $record);

        // Read back rather than reused: the table fills in font, fontsize and colour,
        // and \mod_customcert\element::__construct() reads all three off the object it
        // is handed. Passing the record that went in gives it one with those missing,
        // which is a shape production never produces.
        return new element($DB->get_record('customcert_elements',
            ['id' => $record->id], '*', MUST_EXIST));
    }

    /**
     * The passphrase must never be written back into the element's data column.
     */
    public function test_save_unique_data_omits_passphrase(): void {
        $this->resetAfterTest();

        $element = $this->build_element(['nik' => '3175000000000001', 'tampilan' => 'invisible', 'height' => 30]);

        $formdata = new stdClass();
        $formdata->nik = '3175000000000001';
        $formdata->tampilan = 'visible';
        $formdata->height = 40;

        $json = json_decode($element->save_unique_data($formdata), true);

        $this->assertArrayNotHasKey('passphrase', $json);
        $this->assertEquals(40, $json['height']);
        $this->assertEquals('visible', $json['tampilan']);
    }

    /**
     * The redaksi text is written back into the element's data column.
     */
    public function test_save_unique_data_includes_redaksi(): void {
        $this->resetAfterTest();

        $element = $this->build_element(
            ['nik' => '3175000000000001', 'tampilan' => 'invisible', 'height' => 30, 'redaksi' => '']);

        $formdata = new stdClass();
        $formdata->nik = '3175000000000001';
        $formdata->tampilan = 'invisible';
        $formdata->height = 30;
        $formdata->redaksi = "Mohon tanda tangani sertifikat berikut.\nTerima kasih.";

        $json = json_decode($element->save_unique_data($formdata), true);

        $this->assertEquals("Mohon tanda tangani sertifikat berikut.\nTerima kasih.", $json['redaksi']);
    }

    /**
     * Submitting the form with no redaksi text stores an empty string, not a missing key.
     */
    public function test_save_unique_data_defaults_redaksi_to_empty_string(): void {
        $this->resetAfterTest();

        $element = $this->build_element(['nik' => '3175000000000001', 'tampilan' => 'invisible', 'height' => 30]);

        $formdata = new stdClass();
        $formdata->nik = '3175000000000001';
        $formdata->tampilan = 'invisible';
        $formdata->height = 30;

        $json = json_decode($element->save_unique_data($formdata), true);

        $this->assertSame('', $json['redaksi']);
    }

    /**
     * Changing the NIK throws away the verification, which belonged to the old one.
     */
    public function test_changing_nik_invalidates_the_verification(): void {
        $this->resetAfterTest();

        $element = $this->build_element(['nik' => '3175000000000001', 'tampilan' => 'invisible', 'height' => 30]);
        $record = signer_store::ensure_row($element->get_id());
        signer_store::mark_verified($record->id);

        $formdata = new stdClass();
        $formdata->nik = '3175000000000002';
        $formdata->tampilan = 'invisible';
        $formdata->height = 30;
        $element->save_unique_data($formdata);

        $after = signer_store::get_by_element($element->get_id());
        $this->assertEquals(signer_store::STATUS_PENDING, $after->status);
        $this->assertNull($after->timeverified);
        $this->assertTrue(signer_store::token_is_live($after));
    }

    /**
     * Keeping the same NIK leaves a verified row alone.
     */
    public function test_same_nik_keeps_the_verification(): void {
        $this->resetAfterTest();

        $element = $this->build_element(['nik' => '3175000000000001', 'tampilan' => 'invisible', 'height' => 30]);
        $record = signer_store::ensure_row($element->get_id());
        signer_store::mark_verified($record->id);

        $formdata = new stdClass();
        $formdata->nik = '3175000000000001';
        $formdata->tampilan = 'visible';
        $formdata->height = 30;
        $element->save_unique_data($formdata);

        $this->assertEquals(signer_store::STATUS_VERIFIED,
            signer_store::get_by_element($element->get_id())->status);
    }

    /**
     * The signer info carries through the passphrase its caller was given.
     */
    public function test_get_signer_info_carries_the_supplied_passphrase(): void {
        $this->resetAfterTest();

        $element = $this->build_element(['nik' => '3175000000000001', 'tampilan' => 'visible', 'height' => 30]);
        $record = signer_store::ensure_row($element->get_id());
        signer_store::mark_verified($record->id);

        $info = $element->get_signer_info($this->getDataGenerator()->create_user(), 'rahasia123');

        $this->assertEquals('3175000000000001', $info['nik']);
        $this->assertEquals('rahasia123', $info['passphrase']);
        $this->assertEquals('visible', $info['tampilan']);
        // No certificate has been issued to this user, so the link falls back to the site.
        $this->assertNotEmpty($info['linkqr']);
        // The page is 210mm tall and the element sits at its top left with a 30mm box,
        // so in PDF points the rectangle runs from (0, 510) to (85, 595).
        $this->assertEquals(1, $info['placement']['page']);
        $this->assertEquals(0, $info['placement']['xAxis']);
        $this->assertEquals(510, $info['placement']['yAxis']);
        $this->assertEquals(85, $info['placement']['width']);
        $this->assertEquals(595, $info['placement']['height']);
        // width/height are the far corner, so the stamp is 85 x 85 points - 30mm square.
        $this->assertEquals(85, $info['placement']['width'] - $info['placement']['xAxis']);
        $this->assertEquals(85, $info['placement']['height'] - $info['placement']['yAxis']);
    }

    /**
     * An invisible signature is never drawn, so it carries no QR target and no placement.
     */
    public function test_get_signer_info_omits_placement_when_invisible(): void {
        $this->resetAfterTest();

        $element = $this->build_element(['nik' => '3175000000000001', 'tampilan' => 'invisible', 'height' => 30]);
        $record = signer_store::ensure_row($element->get_id());
        signer_store::mark_verified($record->id);

        $info = $element->get_signer_info($this->getDataGenerator()->create_user(), 'rahasia123');

        $this->assertArrayNotHasKey('linkqr', $info);
        $this->assertArrayNotHasKey('placement', $info);
    }

    /**
     * A centred reference point means the stored X is the middle of the box.
     */
    public function test_placement_resolves_a_centred_reference_point(): void {
        $this->resetAfterTest();

        $element = $this->build_element(['nik' => '3175000000000001', 'tampilan' => 'visible', 'height' => 30],
            30, \mod_customcert\element_helper::CUSTOMCERT_REF_POINT_TOPCENTER, 179, 155);
        $record = signer_store::ensure_row($element->get_id());
        signer_store::mark_verified($record->id);

        $placement = $element->get_signer_info($this->getDataGenerator()->create_user(), 'rahasia123')['placement'];

        // Centred on 179mm with a 30mm box puts the left edge at 164mm, which is 465pt,
        // rather than the 507pt the raw stored position would have given.
        $this->assertEquals(465, $placement['xAxis']);
        $this->assertEquals(550, $placement['width']);
    }

    /**
     * The rectangle never runs off the page, not even by a rounded fraction.
     */
    public function test_placement_stays_inside_the_page(): void {
        $this->resetAfterTest();

        // A 15mm box at the very top: rounding each edge to whole points on its own
        // would report a top edge of 596pt against a page only 595pt tall.
        $element = $this->build_element(['nik' => '3175000000000001', 'tampilan' => 'visible', 'height' => 15],
            15, \mod_customcert\element_helper::CUSTOMCERT_REF_POINT_TOPLEFT, 0, 0);
        $record = signer_store::ensure_row($element->get_id());
        signer_store::mark_verified($record->id);

        $placement = $element->get_signer_info($this->getDataGenerator()->create_user(), 'rahasia123')['placement'];

        $this->assertEquals(553, $placement['yAxis']);
        $this->assertEquals(595, $placement['height']);
        $this->assertLessThanOrEqual(595, $placement['height']);
    }

    /**
     * The drag-and-drop box takes its size from the element settings.
     */
    public function test_render_html_uses_configured_box_size(): void {
        $this->resetAfterTest();

        $element = $this->build_element(['nik' => '3175000000000001', 'tampilan' => 'visible', 'height' => 20], 55);

        $html = $element->render_html();

        $this->assertStringContainsString('width: 55mm', $html);
        $this->assertStringContainsString('height: 20mm', $html);
        $this->assertStringContainsString('dashed', $html);
    }

    /**
     * An element with no size set still gets a usable square.
     */
    public function test_render_html_falls_back_to_a_square(): void {
        $this->resetAfterTest();

        $element = $this->build_element(['nik' => '3175000000000001', 'tampilan' => 'visible'], 0);

        $html = $element->render_html();

        $this->assertStringContainsString('width: 30mm', $html);
        $this->assertStringContainsString('height: 30mm', $html);
    }

    /**
     * A NIK that is not sixteen digits is refused by the form, on the server.
     *
     * The service answers "signer not registered" to anything else, which arrives as a
     * failure the official is blamed for, long after the operator typed it, with nothing
     * to say the number was simply the wrong length. A space pasted in from a spreadsheet
     * is the usual cause, which is why the digits are not assumed.
     *
     * @dataProvider bad_niks
     * @param string $nik what was typed into the field
     */
    public function test_a_nik_that_is_not_sixteen_digits_is_refused(string $nik): void {
        $this->resetAfterTest();
        $this->setAdminUser();

        $element = $this->build_element(['nik' => '3175000000000001', 'tampilan' => 'invisible', 'height' => 30]);
        $official = $this->getDataGenerator()->create_user();

        $errors = $element->validate_form_elements(
            ['nik' => $nik, 'signeruser' => $official->email, 'width' => 30, 'height' => 30], []);

        $this->assertArrayHasKey('nik', $errors);
        $this->assertSame(get_string('nikinvalid', 'customcertelement_tte'), $errors['nik']);
    }

    /**
     * The NIKs that must be refused.
     *
     * @return array[] one NIK per case
     */
    public function bad_niks(): array {
        return [
            'too short' => ['317500000000000'],
            'too long' => ['31750000000000012'],
            'a space in it' => ['3175 00000000001'],
            'letters' => ['317500000000000X'],
            'empty' => [''],
        ];
    }

    /**
     * Whitespace pasted in around the digits is cleaned rather than refused.
     *
     * A NIK copied out of a spreadsheet arrives with a space on one end often enough that
     * refusing it would be the wrong answer; storing it with the space is worse, because
     * the service then answers that the signer is not registered.
     */
    public function test_whitespace_around_the_digits_is_cleaned(): void {
        $this->resetAfterTest();
        $this->setAdminUser();

        $element = $this->build_element(['nik' => '3175000000000001', 'tampilan' => 'invisible', 'height' => 30]);
        $official = $this->getDataGenerator()->create_user();

        $this->assertArrayNotHasKey('nik', $element->validate_form_elements(
            ['nik' => ' 3175000000000002 ', 'signeruser' => $official->email,
                'width' => 30, 'height' => 30], []));

        $stored = json_decode($element->save_unique_data((object) [
            'nik' => ' 3175000000000002 ',
            'tampilan' => 'invisible',
            'height' => 30,
        ]));

        $this->assertSame('3175000000000002', $stored->nik);
    }

    /**
     * Sixteen digits is accepted.
     */
    public function test_sixteen_digits_is_accepted(): void {
        $this->resetAfterTest();
        $this->setAdminUser();

        $element = $this->build_element(['nik' => '3175000000000001', 'tampilan' => 'invisible', 'height' => 30]);
        $official = $this->getDataGenerator()->create_user();

        $errors = $element->validate_form_elements(
            ['nik' => '3175000000000002', 'signeruser' => $official->email,
                'width' => 30, 'height' => 30], []);

        $this->assertArrayNotHasKey('nik', $errors);
    }
}
