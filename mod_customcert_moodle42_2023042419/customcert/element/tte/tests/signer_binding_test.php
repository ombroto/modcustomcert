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
 * Tests for binding a TTE element to the account that may sign through it.
 *
 * @package    customcertelement_tte
 * @license    http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */

namespace customcertelement_tte;

use advanced_testcase;
use stdClass;

/**
 * Tests for binding a TTE element to the account that may sign through it.
 *
 * @package    customcertelement_tte
 * @covers     \customcertelement_tte\element
 * @license    http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */
class signer_binding_test extends advanced_testcase {

    /**
     * Saving and validating both look accounts up, which is counted per operator.
     */
    protected function setUp(): void {
        parent::setUp();

        $this->resetAfterTest();
        $this->setAdminUser();

        signer_lookup::clear_memo();
    }

    /**
     * Builds an element on a real template, so the event has a context to be raised in.
     *
     * @param array $data the tte data to store as json
     * @return element
     */
    protected function build_element(array $data = []): element {
        global $DB;

        $data += ['nik' => '3175000000000001', 'tampilan' => 'invisible', 'height' => 30];

        $template = new stdClass();
        $template->name = 'Template';
        $template->contextid = \context_system::instance()->id;
        $template->timecreated = time();
        $template->timemodified = time();
        $templateid = $DB->insert_record('customcert_templates', $template);

        $page = new stdClass();
        $page->templateid = $templateid;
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
        $record->width = 30;
        $record->refpoint = 0;
        $record->posx = 10;
        $record->posy = 10;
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
     * Returns form data complete enough for the parent element to save it.
     *
     * @param string $signeruser what the operator typed in the signing account field
     * @return stdClass
     */
    protected function form_data(string $signeruser): stdClass {
        $data = new stdClass();
        $data->name = 'TTE';
        $data->nik = '3175000000000001';
        $data->tampilan = 'invisible';
        $data->height = 30;
        $data->width = 30;
        $data->posx = 10;
        $data->posy = 10;
        $data->refpoint = 0;
        $data->alignment = 'L';
        $data->signeruser = $signeruser;

        return $data;
    }

    /**
     * What is kept is the account's id, never the text that was typed to find it.
     */
    public function test_the_user_id_is_stored_not_the_typed_text(): void {
        $user = $this->getDataGenerator()->create_user(['email' => 'pejabat@example.com']);
        $element = $this->build_element();

        $element->save_form_elements($this->form_data('pejabat@example.com'));

        $this->assertEquals((int) $user->id, signer_store::get_signer_userid((int) $element->get_id()));

        // And nothing resembling the typed text was written into the element's own data.
        $stored = json_decode($element->save_unique_data($this->form_data('pejabat@example.com')), true);
        $this->assertArrayNotHasKey('signeruser', $stored);
        $this->assertArrayNotHasKey('userid', $stored);
    }

    /**
     * The binding survives the official changing their email address.
     *
     * This is the whole reason the id is stored rather than the text: an address is a
     * thing people change, and a binding held as text would quietly point at nobody.
     */
    public function test_the_binding_survives_a_changed_email_address(): void {
        global $DB;

        $user = $this->getDataGenerator()->create_user(['email' => 'lama@example.com']);
        $element = $this->build_element();
        $element->save_form_elements($this->form_data('lama@example.com'));

        $DB->set_field('user', 'email', 'baru@example.com', ['id' => $user->id]);

        $this->assertEquals((int) $user->id, signer_store::get_signer_userid((int) $element->get_id()));
    }

    /**
     * An account nobody holds stops the save, whether or not the check button was pressed.
     */
    public function test_validation_refuses_an_unknown_account(): void {
        $element = $this->build_element();

        $errors = $element->validate_form_elements((array) $this->form_data('tidakada@example.com'), []);

        $this->assertArrayHasKey('signeruser', $errors);
    }

    /**
     * A real account passes validation and leaves no error behind.
     */
    public function test_validation_accepts_a_real_account(): void {
        $this->getDataGenerator()->create_user(['email' => 'pejabat@example.com']);
        $element = $this->build_element();

        $errors = $element->validate_form_elements((array) $this->form_data('pejabat@example.com'), []);

        $this->assertArrayNotHasKey('signeruser', $errors);
    }

    /**
     * A suspended account is refused by validation, not only by the check button.
     */
    public function test_validation_refuses_a_suspended_account(): void {
        $this->getDataGenerator()->create_user(['email' => 'ditangguhkan@example.com', 'suspended' => 1]);
        $element = $this->build_element();

        $errors = $element->validate_form_elements((array) $this->form_data('ditangguhkan@example.com'), []);

        $this->assertArrayHasKey('signeruser', $errors);
    }

    /**
     * Once a passphrase has been accepted the account is fixed.
     *
     * The field is frozen on the form, and validation stops asking about it - that is
     * what makes a frozen field with a deleted account still saveable, and it is why
     * the stored binding cannot be moved by a later save.
     */
    public function test_the_account_is_fixed_once_a_passphrase_is_verified(): void {
        $signer = $this->getDataGenerator()->create_user(['email' => 'pejabat@example.com']);
        $other = $this->getDataGenerator()->create_user(['email' => 'oranglain@example.com']);
        $element = $this->build_element();
        $element->save_form_elements($this->form_data('pejabat@example.com'));

        $row = signer_store::get_by_element((int) $element->get_id());
        signer_store::mark_verified($row->id);

        // Nothing is asked of the field any more.
        $errors = $element->validate_form_elements((array) $this->form_data(''), []);
        $this->assertArrayNotHasKey('signeruser', $errors);

        // And a save naming somebody else does not move the binding.
        $element->save_form_elements($this->form_data('oranglain@example.com'));

        $this->assertEquals((int) $signer->id, signer_store::get_signer_userid((int) $element->get_id()));
        $this->assertNotEquals((int) $other->id, signer_store::get_signer_userid((int) $element->get_id()));
    }

    /**
     * A verified row left over from before accounts were required is not locked.
     *
     * Locking it would leave an element nobody could ever give an account to, which is
     * the one state this feature must not be able to produce.
     */
    public function test_a_legacy_verified_row_can_still_be_given_an_account(): void {
        global $DB;

        $user = $this->getDataGenerator()->create_user(['email' => 'pejabat@example.com']);
        $element = $this->build_element();

        $row = signer_store::ensure_row((int) $element->get_id());
        signer_store::mark_verified($row->id);
        $DB->set_field(signer_store::TABLE, 'userid', null, ['id' => $row->id]);

        $element->save_form_elements($this->form_data('pejabat@example.com'));

        $this->assertEquals((int) $user->id, signer_store::get_signer_userid((int) $element->get_id()));
    }

    /**
     * The binding is stored even when the save is the last thing the allowance affords.
     *
     * edit_element.php validates on the element object the form built and then makes a
     * second one to save with, so the two halves of one save ask about the account
     * separately. If the second question could be refused for having run out, the
     * element would save with no binding at all and nobody would be told.
     */
    public function test_a_save_near_the_lookup_limit_still_binds(): void {
        global $DB;

        $user = $this->getDataGenerator()->create_user(['email' => 'pejabat@example.com']);
        $element = $this->build_element();
        $data = $this->form_data('pejabat@example.com');

        // Everything but one of the allowance is gone before the save even starts.
        for ($i = 0; $i < rate_limiter::LOOKUPS_PER_HOUR - 1; $i++) {
            signer_lookup::resolve('tidakada' . $i . '@example.com');
        }

        // The form's object validates; a second object does the saving, as the
        // controller does.
        $errors = $element->validate_form_elements((array) $data, []);
        $saver = new element($DB->get_record('customcert_elements',
            ['id' => $element->get_id()], '*', MUST_EXIST));
        $saver->save_form_elements($data);

        $this->assertArrayNotHasKey('signeruser', $errors);
        $this->assertEquals((int) $user->id, signer_store::get_signer_userid((int) $element->get_id()));
    }

    /**
     * Changing who signs leaves a line in the log naming who changed it.
     */
    public function test_setting_the_account_raises_an_event(): void {
        $user = $this->getDataGenerator()->create_user(['email' => 'pejabat@example.com']);
        $element = $this->build_element();

        $sink = $this->redirectEvents();
        $element->save_form_elements($this->form_data('pejabat@example.com'));
        $events = $sink->get_events();
        $sink->close();

        $found = null;
        foreach ($events as $event) {
            if ($event instanceof \customcertelement_tte\event\signer_user_set) {
                $found = $event;
            }
        }

        $this->assertNotNull($found, 'binding an account must be logged');
        $this->assertEquals((int) $user->id, $found->other['newuserid']);
        $this->assertNull($found->other['previoususerid']);
    }

    /**
     * Saving again with the same account does not fill the log with repeats.
     */
    public function test_saving_an_unchanged_account_raises_no_event(): void {
        $this->getDataGenerator()->create_user(['email' => 'pejabat@example.com']);
        $element = $this->build_element();
        $element->save_form_elements($this->form_data('pejabat@example.com'));

        $sink = $this->redirectEvents();
        $element->save_form_elements($this->form_data('pejabat@example.com'));
        $events = $sink->get_events();
        $sink->close();

        foreach ($events as $event) {
            $this->assertNotInstanceOf(\customcertelement_tte\event\signer_user_set::class, $event);
        }
    }
}
