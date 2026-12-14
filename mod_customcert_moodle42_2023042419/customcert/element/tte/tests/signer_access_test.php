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
 * Tests for who may open a TTE passphrase link.
 *
 * @package    customcertelement_tte
 * @license    http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */

namespace customcertelement_tte;

use advanced_testcase;

/**
 * Tests for who may open a TTE passphrase link.
 *
 * passphrase.php and preview.php are both scripts rather than classes, so what is
 * exercised here is the decision both of them ask for - signer_store::user_may_open()
 * - plus a structural check that neither script can be reached without a login.
 *
 * @package    customcertelement_tte
 * @covers     \customcertelement_tte\signer_store
 * @license    http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */
class signer_access_test extends advanced_testcase {

    /**
     * The official the link was issued to may open it.
     */
    public function test_the_named_signer_may_open_the_link(): void {
        $this->resetAfterTest();

        $user = $this->getDataGenerator()->create_user();
        signer_store::ensure_row(42);
        signer_store::set_signer_user(42, (int) $user->id);

        $record = signer_store::get_by_element(42);

        $this->assertTrue(signer_store::user_may_open($record, (int) $user->id));
    }

    /**
     * Anyone else is turned away, however valid the token in their hands is.
     */
    public function test_another_account_may_not_open_the_link(): void {
        $this->resetAfterTest();

        $signer = $this->getDataGenerator()->create_user();
        $other = $this->getDataGenerator()->create_user();
        signer_store::ensure_row(42);
        signer_store::set_signer_user(42, (int) $signer->id);

        $record = signer_store::get_by_element(42);

        $this->assertTrue(signer_store::token_is_live($record), 'the token is still good');
        $this->assertFalse(signer_store::user_may_open($record, (int) $other->id));
    }

    /**
     * A row from before accounts were required opens for nobody: no account is not any account.
     */
    public function test_a_row_with_no_account_opens_for_nobody(): void {
        $this->resetAfterTest();

        $user = $this->getDataGenerator()->create_user();
        signer_store::ensure_row(42);

        $record = signer_store::get_by_element(42);

        $this->assertFalse(signer_store::has_signer_user($record));
        $this->assertFalse(signer_store::user_may_open($record, (int) $user->id));
    }

    /**
     * A passphrase verified before accounts were required keeps working.
     *
     * This is the grandfathering rule: certificates already relying on such a row must
     * not stop being signable, and nothing here asks for the account that row never had.
     */
    public function test_a_legacy_verified_row_still_signs(): void {
        global $DB;

        $this->resetAfterTest();

        $record = signer_store::ensure_row(42);
        signer_store::store_verified_passphrase($record->id, 'rahasia123');
        $DB->set_field(signer_store::TABLE, 'userid', null, ['id' => $record->id]);

        $after = signer_store::get_by_element(42);

        $this->assertFalse(signer_store::has_signer_user($after));
        $this->assertEquals(signer_store::STATUS_VERIFIED, $after->status);
        $this->assertEquals('rahasia123', signer_store::get_passphrase(42));
    }

    /**
     * Being turned away costs the official nothing.
     *
     * The five tries exist for passphrases the signing service refused. If a wrong
     * account spent them, anyone holding a forwarded link could lock the official out
     * of their own link without ever knowing a passphrase.
     */
    public function test_a_refused_account_does_not_spend_an_attempt(): void {
        $this->resetAfterTest();

        $signer = $this->getDataGenerator()->create_user();
        $other = $this->getDataGenerator()->create_user();
        $row = signer_store::ensure_row(42);
        signer_store::set_signer_user(42, (int) $signer->id);

        $before = signer_store::attempts_left($row->id);
        $record = signer_store::get_by_element(42);
        signer_store::user_may_open($record, (int) $other->id);

        $this->assertEquals($before, signer_store::attempts_left($row->id));
        $this->assertEquals(signer_store::MAX_ATTEMPTS, signer_store::attempts_left($row->id));
        $this->assertTrue(signer_store::token_is_live(signer_store::get_by_element(42)));
    }

    /**
     * Binding an account reports what was there before, so a change can be logged.
     */
    public function test_setting_the_account_reports_the_previous_one(): void {
        $this->resetAfterTest();

        $first = $this->getDataGenerator()->create_user();
        $second = $this->getDataGenerator()->create_user();

        $this->assertNull(signer_store::set_signer_user(42, (int) $first->id));
        $this->assertEquals((int) $first->id, signer_store::set_signer_user(42, (int) $second->id));
        $this->assertEquals((int) $second->id, signer_store::get_signer_userid(42));
    }

    /**
     * Neither page can be reached without logging in first.
     *
     * A structural check: both endpoints are plain scripts, so there is no object to
     * ask. What it guards against is the require_login() call being dropped during a
     * later edit, which would silently reopen both pages to anyone holding a link.
     */
    public function test_both_endpoints_require_a_login(): void {
        foreach (['passphrase.php', 'preview.php'] as $script) {
            $source = file_get_contents(__DIR__ . '/../' . $script);

            $this->assertStringContainsString('require_login()', $source,
                $script . ' must require a login');
            $this->assertStringContainsString('user_may_open', $source,
                $script . ' must check the signing account');
            $this->assertStringNotContainsString('@codingStandardsIgnoreLine', $source,
                $script . ' no longer has a reason to skip the login check');
        }
    }
}
