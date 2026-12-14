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
 * Tests for the TTE element's privacy provider.
 *
 * @package    customcertelement_tte
 * @license    http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */

namespace customcertelement_tte;

use advanced_testcase;
use context_system;
use core_privacy\local\request\approved_contextlist;
use customcertelement_tte\privacy\provider;
use stdClass;

/**
 * Tests for the TTE element's privacy provider.
 *
 * @package    customcertelement_tte
 * @covers     \customcertelement_tte\privacy\provider
 * @license    http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */
class privacy_provider_test extends advanced_testcase {

    /**
     * Builds a template, page and TTE element, and returns the element id.
     *
     * @return int the customcert_elements id
     */
    protected function build_element(): int {
        global $DB;

        $template = new stdClass();
        $template->name = 'Template';
        $template->contextid = context_system::instance()->id;
        $template->timecreated = time();
        $template->timemodified = time();

        $page = new stdClass();
        $page->templateid = $DB->insert_record('customcert_templates', $template);
        $page->width = 297;
        $page->height = 210;
        $page->leftmargin = 0;
        $page->rightmargin = 0;
        $page->sequence = 1;
        $page->timecreated = time();
        $page->timemodified = time();

        $element = new stdClass();
        $element->pageid = $DB->insert_record('customcert_pages', $page);
        $element->name = 'TTE';
        $element->element = 'tte';
        $element->data = json_encode(['nik' => '3175000000000001', 'tampilan' => 'invisible']);
        $element->width = 30;
        $element->refpoint = 0;
        $element->posx = 10;
        $element->posy = 10;
        $element->alignment = 'L';
        $element->timecreated = time();
        $element->timemodified = time();

        return (int) $DB->insert_record('customcert_elements', $element);
    }

    /**
     * A bound account's context is found, and an unbound one's is not.
     */
    public function test_contexts_are_found_for_a_bound_account_only(): void {
        $this->resetAfterTest();

        $user = $this->getDataGenerator()->create_user();
        $stranger = $this->getDataGenerator()->create_user();
        $elementid = $this->build_element();
        signer_store::set_signer_user($elementid, (int) $user->id);

        $this->assertCount(1, provider::get_contexts_for_userid((int) $user->id)->get_contextids());
        $this->assertCount(0, provider::get_contexts_for_userid((int) $stranger->id)->get_contextids());
    }

    /**
     * Deleting a user's data releases the binding and the link that went with it.
     */
    public function test_deleting_a_user_releases_the_binding(): void {
        global $DB;

        $this->resetAfterTest();

        $user = $this->getDataGenerator()->create_user();
        $elementid = $this->build_element();
        $row = signer_store::ensure_row($elementid);
        signer_store::set_signer_user($elementid, (int) $user->id);
        signer_store::mark_verified($row->id);

        provider::delete_data_for_user(new approved_contextlist(
            $user, 'customcertelement_tte', [context_system::instance()->id]));

        $after = $DB->get_record(signer_store::TABLE, ['id' => $row->id]);
        $this->assertNull($after->userid);
        $this->assertNull($after->token);
        $this->assertEquals(signer_store::STATUS_PENDING, $after->status);
        // Declared in get_metadata() as a record of this person's own action, so an
        // erasure that left it behind would leave declared personal data in place.
        $this->assertNull($after->timeverified);
    }

    /**
     * Clearing a whole context leaves rows that name nobody exactly as they were.
     *
     * Those rows hold no personal data - they are the ones carried over from before
     * accounts were required - and wiping them would force a re-verification that has
     * nothing to do with anyone's deletion request.
     */
    public function test_clearing_a_context_spares_rows_with_no_account(): void {
        global $DB;

        $this->resetAfterTest();

        $elementid = $this->build_element();
        $row = signer_store::ensure_row($elementid);
        signer_store::mark_verified($row->id);
        $DB->set_field(signer_store::TABLE, 'userid', null, ['id' => $row->id]);

        provider::delete_data_for_all_users_in_context(context_system::instance());

        $after = $DB->get_record(signer_store::TABLE, ['id' => $row->id]);
        $this->assertEquals(signer_store::STATUS_VERIFIED, $after->status);
        $this->assertNotNull($after->timeverified);
    }

    /**
     * Clearing a whole context does release the rows that do name someone.
     */
    public function test_clearing_a_context_releases_bound_rows(): void {
        global $DB;

        $this->resetAfterTest();

        $user = $this->getDataGenerator()->create_user();
        $elementid = $this->build_element();
        $row = signer_store::ensure_row($elementid);
        signer_store::set_signer_user($elementid, (int) $user->id);
        signer_store::mark_verified($row->id);

        provider::delete_data_for_all_users_in_context(context_system::instance());

        $after = $DB->get_record(signer_store::TABLE, ['id' => $row->id]);
        $this->assertNull($after->userid);
        $this->assertNull($after->token);
        $this->assertNull($after->timeverified);
    }

    /**
     * Every column named in the metadata is a column that exists.
     */
    public function test_the_metadata_describes_real_columns(): void {
        global $DB;

        $this->resetAfterTest();

        $collection = provider::get_metadata(new \core_privacy\local\metadata\collection('customcertelement_tte'));
        $columns = $DB->get_columns(signer_store::TABLE);

        foreach ($collection->get_collection() as $item) {
            foreach (array_keys($item->get_privacy_fields()) as $field) {
                $this->assertArrayHasKey($field, $columns, $field . ' is described but does not exist');
            }
        }
    }
}
