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
 * Tests for resolving typed text to a signing account.
 *
 * @package    customcertelement_tte
 * @license    http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */

namespace customcertelement_tte;

use advanced_testcase;

/**
 * Tests for resolving typed text to a signing account.
 *
 * @package    customcertelement_tte
 * @covers     \customcertelement_tte\signer_lookup
 * @license    http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */
class signer_lookup_test extends advanced_testcase {

    /**
     * Every test here looks accounts up as an operator, which is what the allowance
     * is counted against.
     */
    protected function setUp(): void {
        parent::setUp();

        $this->resetAfterTest();
        $this->setAdminUser();

        // The memo is a per-request thing, and a test run is one long process.
        signer_lookup::clear_memo();
    }

    /**
     * An email address finds the account it belongs to.
     */
    public function test_an_email_address_finds_the_account(): void {
        $user = $this->getDataGenerator()->create_user(['email' => 'pejabat@example.com']);

        $result = signer_lookup::resolve('pejabat@example.com');

        $this->assertNull($result->reason);
        $this->assertEquals($user->id, $result->user->id);
    }

    /**
     * A username finds the account too, so an official without a known address still works.
     */
    public function test_a_username_finds_the_account(): void {
        $user = $this->getDataGenerator()->create_user(['username' => 'pejabat1']);

        $result = signer_lookup::resolve('pejabat1');

        $this->assertNull($result->reason);
        $this->assertEquals($user->id, $result->user->id);
    }

    /**
     * Case and surrounding spaces are what people type, not what they mean.
     */
    public function test_case_and_spaces_do_not_matter(): void {
        $user = $this->getDataGenerator()->create_user(['email' => 'pejabat@example.com']);

        $result = signer_lookup::resolve('  Pejabat@Example.COM  ');

        $this->assertEquals($user->id, $result->user->id);
    }

    /**
     * An address nobody holds is refused rather than silently ignored.
     */
    public function test_an_unknown_address_is_refused(): void {
        $result = signer_lookup::resolve('tidakada@example.com');

        $this->assertNull($result->user);
        $this->assertEquals(signer_lookup::REASON_UNKNOWN, $result->reason);
    }

    /**
     * An empty field is refused without being sent to the database.
     */
    public function test_empty_text_is_refused(): void {
        $result = signer_lookup::resolve('   ');

        $this->assertNull($result->user);
        $this->assertEquals(signer_lookup::REASON_UNKNOWN, $result->reason);
    }

    /**
     * A suspended account cannot log in, so it cannot be the signer.
     */
    public function test_a_suspended_account_is_refused(): void {
        $this->getDataGenerator()->create_user(['email' => 'ditangguhkan@example.com', 'suspended' => 1]);

        $result = signer_lookup::resolve('ditangguhkan@example.com');

        $this->assertNull($result->user);
        $this->assertEquals(signer_lookup::REASON_SUSPENDED, $result->reason);
    }

    /**
     * A deleted account is refused, and named as deleted rather than as never existing.
     */
    public function test_a_deleted_account_is_refused(): void {
        global $DB;

        $user = $this->getDataGenerator()->create_user(['email' => 'terhapus@example.com']);
        // Flagged directly rather than through delete_user(), which mangles the username
        // and email on the way out and would leave nothing to search for at all.
        $DB->set_field('user', 'deleted', 1, ['id' => $user->id]);

        $result = signer_lookup::resolve('terhapus@example.com');

        $this->assertNull($result->user);
        $this->assertEquals(signer_lookup::REASON_DELETED, $result->reason);
    }

    /**
     * Nobody signs as guest.
     */
    public function test_the_guest_account_is_refused(): void {
        $guest = guest_user();

        $result = signer_lookup::resolve($guest->username);

        $this->assertNull($result->user);
        $this->assertEquals(signer_lookup::REASON_GUEST, $result->reason);
    }

    /**
     * An unconfirmed account cannot log in, so binding a link to it would make a dead link.
     */
    public function test_an_unconfirmed_account_is_refused(): void {
        $this->getDataGenerator()->create_user(['email' => 'belum@example.com', 'confirmed' => 0]);

        $result = signer_lookup::resolve('belum@example.com');

        $this->assertNull($result->user);
        $this->assertEquals(signer_lookup::REASON_UNCONFIRMED, $result->reason);
    }

    /**
     * When one person's username is another's email address, neither is picked silently.
     */
    public function test_two_accounts_answering_to_one_text_are_refused(): void {
        $this->getDataGenerator()->create_user(['email' => 'rangkap@example.com']);
        $this->getDataGenerator()->create_user(['username' => 'rangkap@example.com']);

        $result = signer_lookup::resolve('rangkap@example.com');

        $this->assertNull($result->user);
        $this->assertEquals(signer_lookup::REASON_AMBIGUOUS, $result->reason);
    }

    /**
     * An account whose authentication method forbids logging in cannot be the signer.
     */
    public function test_an_account_that_cannot_log_in_is_refused(): void {
        $this->getDataGenerator()->create_user(['email' => 'pensiun@example.com', 'auth' => 'nologin']);

        $result = signer_lookup::resolve('pensiun@example.com');

        $this->assertNull($result->user);
        $this->assertEquals(signer_lookup::REASON_CANNOTLOGIN, $result->reason);
    }

    /**
     * One request asks the database once, however many callers want the answer.
     *
     * Validation and saving both ask, from two different element objects, and every
     * question is charged to the operator. Without this they would be charged twice.
     */
    public function test_the_same_question_is_answered_once(): void {
        $user = $this->getDataGenerator()->create_user(['email' => 'pejabat@example.com']);

        $first = signer_lookup::resolve('pejabat@example.com');
        $second = signer_lookup::resolve('pejabat@example.com');

        $this->assertEquals($user->id, $first->user->id);
        $this->assertEquals($user->id, $second->user->id);

        // Only one of the allowance was spent, so the rest is still there.
        for ($i = 0; $i < rate_limiter::LOOKUPS_PER_HOUR - 1; $i++) {
            $this->assertNotEquals(signer_lookup::REASON_RATELIMITED,
                signer_lookup::resolve('tidakada' . $i . '@example.com')->reason);
        }
    }

    /**
     * Running out stops new questions, not ones already answered.
     */
    public function test_an_answered_question_survives_running_out(): void {
        $user = $this->getDataGenerator()->create_user(['email' => 'pejabat@example.com']);
        signer_lookup::resolve('pejabat@example.com');

        for ($i = 0; $i < rate_limiter::LOOKUPS_PER_HOUR; $i++) {
            signer_lookup::resolve('tidakada' . $i . '@example.com');
        }

        $this->assertEquals(signer_lookup::REASON_RATELIMITED,
            signer_lookup::resolve('belumpernah@example.com')->reason);
        $this->assertEquals($user->id, signer_lookup::resolve('pejabat@example.com')->user->id);
    }

    /**
     * The field is a way of asking whether an address has an account, so it is rationed.
     */
    public function test_lookups_run_out(): void {
        for ($i = 0; $i < rate_limiter::LOOKUPS_PER_HOUR; $i++) {
            signer_lookup::resolve('tidakada' . $i . '@example.com');
        }

        $result = signer_lookup::resolve('tidakada@example.com');

        $this->assertNull($result->user);
        $this->assertEquals(signer_lookup::REASON_RATELIMITED, $result->reason);
    }

    /**
     * One operator spending their allowance does not spend another's.
     */
    public function test_the_allowance_is_per_operator(): void {
        $other = $this->getDataGenerator()->create_user();
        $signer = $this->getDataGenerator()->create_user(['email' => 'pejabat@example.com']);

        for ($i = 0; $i < rate_limiter::LOOKUPS_PER_HOUR; $i++) {
            signer_lookup::resolve('tidakada' . $i . '@example.com');
        }

        $this->setUser($other);
        $result = signer_lookup::resolve('pejabat@example.com');

        $this->assertEquals($signer->id, $result->user->id);
    }

    /**
     * The bound account is returned for display, and nothing is returned for an empty binding.
     */
    public function test_get_bound_user(): void {
        $user = $this->getDataGenerator()->create_user();

        $this->assertEquals($user->id, signer_lookup::get_bound_user($user->id)->id);
        $this->assertNull(signer_lookup::get_bound_user(null));
        $this->assertNull(signer_lookup::get_bound_user(0));
    }
}
