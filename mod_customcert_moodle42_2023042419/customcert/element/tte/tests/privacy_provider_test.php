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
use core_privacy\local\metadata\types\database_table;
use core_privacy\local\metadata\types\subsystem_link;
use core_privacy\local\metadata\types\user_preference;
use core_privacy\local\request\approved_contextlist;
use core_privacy\local\request\approved_userlist;
use core_privacy\local\request\writer;
use customcertelement_tte\privacy\provider;
use customcertelement_tte\task\notify_signers;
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

        $expected = [signer_store::TABLE, signature_log::TABLE, issue_state::TABLE];
        $seen = [];

        // Only the database tables: a user_preference item answers null to
        // get_privacy_fields(), so walking every item and calling array_keys() on the
        // answer is a TypeError on PHP 8 rather than an assertion.
        foreach ($this->metadata() as $item) {
            if (!$item instanceof database_table) {
                continue;
            }
            $seen[] = $item->get_name();
            $this->assertContains($item->get_name(), $expected);
            $columns = $DB->get_columns($item->get_name());
            $this->assertNotEmpty($columns, $item->get_name() . ' is described but does not exist');
            foreach (array_keys($item->get_privacy_fields()) as $field) {
                $this->assertArrayHasKey($field, $columns,
                    $item->get_name() . '.' . $field . ' is described but does not exist');
            }
        }

        sort($seen);
        sort($expected);
        $this->assertSame($expected, $seen, 'a table was declared that this test does not know about');
    }

    /**
     * The collection this provider declares.
     *
     * @return \core_privacy\local\metadata\types\type[]
     */
    protected function metadata(): array {
        return provider::get_metadata(
            new \core_privacy\local\metadata\collection('customcertelement_tte'))->get_collection();
    }

    /**
     * Returns the declared items of one type, keyed by name.
     *
     * @param string $class the type class to pick out
     * @return \core_privacy\local\metadata\types\type[]
     */
    protected function declared(string $class): array {
        $found = [];

        foreach ($this->metadata() as $item) {
            if ($item instanceof $class) {
                $found[$item->get_name()] = $item;
            }
        }

        return $found;
    }

    /**
     * No passphrase column is claimed, because none is stored.
     *
     * BSrE forbids storing the passphrase at all, so a metadata declaration naming one
     * would state in this plugin's own GDPR surface that it keeps what it must not, and
     * every deletion path would be written against a column that is not there.
     */
    public function test_the_metadata_no_longer_claims_a_passphrase_column(): void {
        $this->resetAfterTest();

        foreach ($this->declared(database_table::class) as $name => $item) {
            $this->assertArrayNotHasKey('passphrase', $item->get_privacy_fields(),
                $name . ' still declares a passphrase');
        }
    }

    /**
     * The stored certificate is declared, through the files subsystem that holds it.
     */
    public function test_the_metadata_declares_the_stored_signed_document(): void {
        $this->resetAfterTest();

        $links = $this->declared(subsystem_link::class);

        $this->assertArrayHasKey('core_files', $links);
        $this->assertSame('privacy:metadata:core_files', $links['core_files']->get_summary());
        // The summary is what a data subject actually reads, so it has to resolve.
        $this->assertStringNotContainsString('[[',
            get_string($links['core_files']->get_summary(), 'customcertelement_tte'));
    }

    /**
     * The reminder preference and the message that goes with it are declared.
     */
    public function test_the_metadata_declares_the_reminder_preference_and_the_message(): void {
        $this->resetAfterTest();

        $preferences = $this->declared(user_preference::class);
        $this->assertArrayHasKey(notify_signers::PREFERENCE, $preferences);
        $this->assertStringNotContainsString('[[',
            get_string($preferences[notify_signers::PREFERENCE]->get_summary(), 'customcertelement_tte'));

        $this->assertArrayHasKey('core_message', $this->declared(subsystem_link::class));
    }

    /**
     * Builds an activity with a TTE element and one issued certificate per learner.
     *
     * @param int $learners how many learners hold a certificate
     * @return stdClass context, elementid, learnerids and issueids (learner id => issue id)
     */
    protected function build_activity(int $learners = 2): stdClass {
        global $DB;

        $course = $this->getDataGenerator()->create_course();
        $customcert = $this->getDataGenerator()->create_module('customcert', ['course' => $course->id]);
        $context = \context_module::instance($customcert->cmid);
        $template = $DB->get_record('customcert_templates', ['contextid' => $context->id], '*', MUST_EXIST);

        $pageid = $DB->insert_record('customcert_pages', (object) [
            'templateid' => $template->id,
            'width' => 210,
            'height' => 297,
            'leftmargin' => 0,
            'rightmargin' => 0,
            'sequence' => 1,
            'timecreated' => time(),
            'timemodified' => time(),
        ]);

        $elementid = (int) $DB->insert_record('customcert_elements', (object) [
            'pageid' => $pageid,
            'name' => 'TTE',
            'element' => 'tte',
            'data' => json_encode(['nik' => '3175000000000001', 'tampilan' => 'invisible']),
            'posx' => 0,
            'posy' => 0,
            'width' => 30,
            'refpoint' => 0,
            'alignment' => 'L',
            'sequence' => 1,
            'timecreated' => time(),
            'timemodified' => time(),
        ]);

        $issues = [];
        for ($i = 0; $i < $learners; $i++) {
            $learner = $this->getDataGenerator()->create_and_enrol($course, 'student');
            $issues[(int) $learner->id] = (int) $DB->insert_record('customcert_issues', (object) [
                'customcertid' => $customcert->id,
                'userid' => $learner->id,
                'code' => \mod_customcert\certificate::generate_code(),
                'emailed' => 0,
                'timecreated' => time(),
            ]);
        }

        return (object) [
            'context' => $context,
            'elementid' => $elementid,
            'issues' => $issues,
        ];
    }

    /**
     * Stores a part-signed document for every issue of a fixture.
     *
     * @param stdClass $fixture from build_activity()
     */
    protected function store_documents(stdClass $fixture): void {
        foreach ($fixture->issues as $issueid) {
            signed_store::store($fixture->context, $issueid, 'certificate.pdf', '%PDF-1.4 partial ' . $issueid);
        }
    }

    /**
     * A learner's activity context is reported from the document kept for them.
     *
     * Nothing else would report it: this provider's other query only knows signing
     * officials, and mod_customcert's provider has no idea this file area exists.
     */
    public function test_a_learners_context_is_found_from_their_stored_document(): void {
        $this->resetAfterTest();
        $this->setAdminUser();

        $fixture = $this->build_activity(2);
        $learnerids = array_keys($fixture->issues);
        signed_store::store($fixture->context, $fixture->issues[$learnerids[0]], 'certificate.pdf', '%PDF-1.4 one');

        // assertEquals, not assertSame: contextlist_base keeps what the database handed
        // back, and Moodle's drivers hand integers back as strings.
        $this->assertEquals([$fixture->context->id],
            provider::get_contexts_for_userid($learnerids[0])->get_contextids());
        // The second learner holds an issue but no document, so there is nothing of
        // theirs here and no context to report.
        $this->assertSame([], provider::get_contexts_for_userid($learnerids[1])->get_contextids());
    }

    /**
     * Both the official and the learners are listed as holding data in the context.
     */
    public function test_users_in_context_covers_learners_with_a_document(): void {
        $this->resetAfterTest();
        $this->setAdminUser();

        $fixture = $this->build_activity(2);
        $official = $this->getDataGenerator()->create_user();
        signer_store::ensure_row($fixture->elementid);
        signer_store::set_signer_user($fixture->elementid, (int) $official->id);
        $this->store_documents($fixture);

        $userlist = new \core_privacy\local\request\userlist($fixture->context, 'customcertelement_tte');
        provider::get_users_in_context($userlist);

        $found = array_map('intval', $userlist->get_userids());
        sort($found);
        $expected = array_merge([(int) $official->id], array_keys($fixture->issues));
        sort($expected);
        $this->assertSame($expected, $found);
    }

    /**
     * Erasing a learner removes the part-signed document kept for them, and only theirs.
     */
    public function test_deleting_a_user_removes_their_partially_signed_documents(): void {
        $this->resetAfterTest();
        $this->setAdminUser();

        $fixture = $this->build_activity(2);
        $this->store_documents($fixture);
        $learnerids = array_keys($fixture->issues);

        $this->assertNotNull(signed_store::get($fixture->context, $fixture->issues[$learnerids[0]]));

        provider::delete_data_for_user(new approved_contextlist(
            \core_user::get_user($learnerids[0]), 'customcertelement_tte', [$fixture->context->id]));

        $this->assertNull(signed_store::get($fixture->context, $fixture->issues[$learnerids[0]]));
        $this->assertNotNull(signed_store::get($fixture->context, $fixture->issues[$learnerids[1]]));
    }

    /**
     * Erasing the named users in a context removes their documents and nobody else's.
     */
    public function test_deleting_named_users_removes_only_their_documents(): void {
        $this->resetAfterTest();
        $this->setAdminUser();

        $fixture = $this->build_activity(3);
        $this->store_documents($fixture);
        $learnerids = array_keys($fixture->issues);

        provider::delete_data_for_users(new approved_userlist(
            $fixture->context, 'customcertelement_tte', [$learnerids[0], $learnerids[2]]));

        $this->assertNull(signed_store::get($fixture->context, $fixture->issues[$learnerids[0]]));
        $this->assertNotNull(signed_store::get($fixture->context, $fixture->issues[$learnerids[1]]));
        $this->assertNull(signed_store::get($fixture->context, $fixture->issues[$learnerids[2]]));
    }

    /**
     * Clearing the whole context takes every stored document with it.
     */
    public function test_clearing_a_context_removes_every_stored_document(): void {
        $this->resetAfterTest();
        $this->setAdminUser();

        $fixture = $this->build_activity(3);
        $this->store_documents($fixture);

        provider::delete_data_for_all_users_in_context($fixture->context);

        foreach ($fixture->issues as $issueid) {
            $this->assertNull(signed_store::get($fixture->context, $issueid));
        }
    }

    /**
     * A learner's stored certificate is handed back in their export.
     */
    public function test_exporting_a_user_hands_back_their_stored_certificate(): void {
        $this->resetAfterTest();
        $this->setAdminUser();

        writer::reset();
        $fixture = $this->build_activity(1);
        $this->store_documents($fixture);
        $learnerid = array_key_first($fixture->issues);

        provider::export_user_data(new approved_contextlist(
            \core_user::get_user($learnerid), 'customcertelement_tte', [$fixture->context->id]));

        $this->assertTrue(writer::with_context($fixture->context)->has_any_data());
    }

    /**
     * The reminder bookkeeping is exported, and erased with the official's data.
     */
    public function test_the_reminder_preference_is_exported_and_erased(): void {
        $this->resetAfterTest();

        writer::reset();
        $user = $this->getDataGenerator()->create_user();
        $elementid = $this->build_element();
        signer_store::set_signer_user($elementid, (int) $user->id);
        set_user_preference(notify_signers::PREFERENCE, '1700000000:12', $user->id);

        provider::export_user_preferences((int) $user->id);
        $this->assertNotEmpty(writer::with_context(context_system::instance())->get_user_preferences(
            'customcertelement_tte'));

        provider::delete_data_for_user(new approved_contextlist(
            $user, 'customcertelement_tte', [context_system::instance()->id]));

        $this->assertNull(get_user_preferences(notify_signers::PREFERENCE, null, $user->id));
    }
}
