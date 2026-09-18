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
 * Tests for the mirror element.
 *
 * @package    customcertelement_mirror
 * @license    http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */

namespace customcertelement_mirror;

use advanced_testcase;
use stdClass;

/**
 * Opens up the parts of the element a test needs to look at.
 *
 * @package    customcertelement_mirror
 * @license    http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */
class testable_element extends element {

    /**
     * Returns the elements that may be mirrored.
     *
     * @return array
     */
    public function source_options(): array {
        return $this->get_source_options();
    }

    /**
     * Returns the source element placed where this element sits.
     *
     * @return \mod_customcert\element|null
     */
    public function placed_source(): ?\mod_customcert\element {
        $source = $this->get_source_record();

        return $source ? $this->instantiate_source($source) : null;
    }
}

/**
 * Tests for the mirror element.
 *
 * @package    customcertelement_mirror
 * @covers     \customcertelement_mirror\element
 * @license    http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */
class element_test extends advanced_testcase {

    /** @var int the template every fixture element belongs to. */
    protected $templateid;

    /** @var array page sequence => page id. */
    protected $pages = [];

    /**
     * Creates a template with two pages to hang elements on.
     */
    protected function setUp(): void {
        parent::setUp();

        global $DB;

        $this->resetAfterTest();

        $this->templateid = $DB->insert_record('customcert_templates', (object) [
            'name' => 'Test template',
            'contextid' => \context_system::instance()->id,
            'timecreated' => time(),
            'timemodified' => time(),
        ]);

        foreach ([1, 2] as $sequence) {
            $this->pages[$sequence] = $DB->insert_record('customcert_pages', (object) [
                'templateid' => $this->templateid,
                'width' => 297,
                'height' => 210,
                'leftmargin' => 0,
                'rightmargin' => 0,
                'sequence' => $sequence,
                'timecreated' => time(),
                'timemodified' => time(),
            ]);
        }
    }

    /**
     * Adds an element to one of the fixture pages.
     *
     * @param string $type the element plugin name
     * @param string $name the element name
     * @param int $page which fixture page it sits on
     * @param string $data the element data column
     * @param int $sequence its order within the page
     * @return stdClass the inserted record
     */
    protected function add_element(string $type, string $name, int $page, string $data = '',
            int $sequence = 1): stdClass {
        global $DB;

        $record = (object) [
            'pageid' => $this->pages[$page],
            'name' => $name,
            'element' => $type,
            'data' => $data,
            'font' => 'times',
            'fontsize' => 12,
            'colour' => '#000000',
            'posx' => 10,
            'posy' => 20,
            'width' => 50,
            'refpoint' => 0,
            'alignment' => 'L',
            'sequence' => $sequence,
            'timecreated' => time(),
            'timemodified' => time(),
        ];
        $record->id = $DB->insert_record('customcert_elements', $record);

        return $record;
    }

    /**
     * The list offers every other element, in the order they appear in the certificate.
     */
    public function test_source_options_are_in_certificate_order(): void {
        $first = $this->add_element('text', 'Body text', 1, 'hello', 1);
        $second = $this->add_element('studentname', 'Learner', 1, '', 2);
        $third = $this->add_element('date', 'Awarded on', 2, '', 1);

        $mirror = $this->add_element('mirror', 'Repeat', 2, json_encode(['sourceid' => 0]), 2);
        $element = new testable_element($mirror);

        $this->assertEquals([$first->id, $second->id, $third->id], array_keys($element->source_options()));
    }

    /**
     * The list is populated while the element is still being added.
     *
     * At that point edit_element.php has built a bare object with no page and no id,
     * so the template has to be recovered from the URL. Getting this wrong showed an
     * empty list on the very screen where somebody is choosing from it.
     */
    public function test_sources_are_listed_while_the_element_is_being_added(): void {
        $text = $this->add_element('text', 'Body text', 1, 'hello', 1);

        $bare = (object) [
            'id' => null,
            'pageid' => null,
            'name' => '',
            'element' => 'mirror',
            'data' => '',
            'font' => null,
            'fontsize' => null,
            'colour' => null,
            'posx' => null,
            'posy' => null,
            'width' => null,
            'refpoint' => null,
            'alignment' => 'L',
        ];

        $_GET['pageid'] = $this->pages[2];

        try {
            $this->assertEquals([$text->id], array_keys((new testable_element($bare))->source_options()));
        } finally {
            unset($_GET['pageid']);
        }
    }

    /**
     * A mirror never offers itself, nor any other mirror.
     */
    public function test_source_options_leave_out_every_mirror(): void {
        $text = $this->add_element('text', 'Body text', 1, 'hello', 1);
        $this->add_element('mirror', 'Another repeat', 1, json_encode(['sourceid' => $text->id]), 2);

        $mirror = $this->add_element('mirror', 'Repeat', 2, json_encode(['sourceid' => 0]), 1);
        $element = new testable_element($mirror);

        $this->assertEquals([$text->id], array_keys($element->source_options()));
    }

    /**
     * The source is drawn where the mirror sits, not where the source sits.
     */
    public function test_the_source_takes_this_elements_placement(): void {
        $source = $this->add_element('text', 'Body text', 1, 'hello', 1);

        $mirror = $this->add_element('mirror', 'Repeat', 2, json_encode(['sourceid' => $source->id]), 1);
        $mirror->posx = 150;
        $mirror->posy = 175;
        $mirror->width = 80;

        $placed = (new testable_element($mirror))->placed_source();

        $this->assertNotNull($placed);
        $this->assertEquals(150, $placed->get_posx());
        $this->assertEquals(175, $placed->get_posy());
        $this->assertEquals(80, $placed->get_width());
    }

    /**
     * A mirror whose source has been deleted says so rather than failing quietly.
     */
    public function test_a_deleted_source_is_reported(): void {
        global $DB;

        $source = $this->add_element('text', 'Body text', 1, 'hello', 1);
        $mirror = $this->add_element('mirror', 'Repeat', 2, json_encode(['sourceid' => $source->id]), 1);

        $DB->delete_records('customcert_elements', ['id' => $source->id]);

        $html = (new testable_element($mirror))->render_html();

        $this->assertStringContainsString(
            get_string('sourcemissing', 'customcertelement_mirror'), $html);
        $this->assertNull((new testable_element($mirror))->placed_source());
    }

    /**
     * Pointing at an element on a different certificate counts as pointing at nothing.
     */
    public function test_a_source_on_another_template_does_not_count(): void {
        global $DB;

        $otherpage = $DB->insert_record('customcert_pages', (object) [
            'templateid' => $this->templateid + 1,
            'width' => 297,
            'height' => 210,
            'leftmargin' => 0,
            'rightmargin' => 0,
            'sequence' => 1,
            'timecreated' => time(),
            'timemodified' => time(),
        ]);

        $stranger = (object) [
            'pageid' => $otherpage,
            'name' => 'Elsewhere',
            'element' => 'text',
            'data' => 'hello',
            'font' => 'times',
            'fontsize' => 12,
            'colour' => '#000000',
            'posx' => 10,
            'posy' => 20,
            'width' => 50,
            'refpoint' => 0,
            'alignment' => 'L',
            'sequence' => 1,
            'timecreated' => time(),
            'timemodified' => time(),
        ];
        $stranger->id = $DB->insert_record('customcert_elements', $stranger);

        $mirror = $this->add_element('mirror', 'Repeat', 1, json_encode(['sourceid' => $stranger->id]), 1);

        $this->assertNull((new testable_element($mirror))->placed_source());
        $this->assertEmpty((new testable_element($mirror))->source_options());
    }
}
