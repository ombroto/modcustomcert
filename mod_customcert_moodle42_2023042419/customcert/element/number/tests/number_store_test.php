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
 * Tests for the certificate numbering store.
 *
 * @package    customcertelement_number
 * @license    http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */

namespace customcertelement_number;

defined('MOODLE_INTERNAL') || die();

require_once(__DIR__ . '/fixtures/locking_number_stores.php');

use advanced_testcase;

/**
 * Tests for the certificate numbering store.
 *
 * @package    customcertelement_number
 * @covers     \customcertelement_number\number_store
 * @license    http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */
class number_store_test extends advanced_testcase {

    /**
     * The first certificate out of an activity opens the series.
     */
    public function test_first_certificate_gets_the_starting_number(): void {
        $this->resetAfterTest();

        $this->assertEquals(500, number_store::get_number(1, 10, 100, 500, true));
    }

    /**
     * Each certificate after the first takes the next number up.
     */
    public function test_increment_walks_up_from_the_start(): void {
        $this->resetAfterTest();

        $this->assertEquals(1, number_store::get_number(1, 10, 100, 1, true));
        $this->assertEquals(2, number_store::get_number(1, 10, 101, 1, true));
        $this->assertEquals(3, number_store::get_number(1, 10, 102, 1, true));
    }

    /**
     * Counting down walks the other way.
     */
    public function test_decrement_walks_down_from_the_start(): void {
        $this->resetAfterTest();

        $this->assertEquals(100, number_store::get_number(1, 10, 100, 100, false));
        $this->assertEquals(99, number_store::get_number(1, 10, 101, 100, false));
        $this->assertEquals(98, number_store::get_number(1, 10, 102, 100, false));
    }

    /**
     * Asking again for a certificate already numbered gives back the same number.
     */
    public function test_a_numbered_certificate_keeps_its_number(): void {
        $this->resetAfterTest();

        $first = number_store::get_number(1, 10, 100, 1, true);
        number_store::get_number(1, 10, 101, 1, true);

        $this->assertEquals($first, number_store::get_number(1, 10, 100, 1, true));
    }

    /**
     * Deleting an issue must not hand its number to the next certificate.
     *
     * This is why the next number comes from the highest already issued rather than
     * from how many rows there are: a printed number can never be handed out twice.
     */
    public function test_a_deleted_issue_does_not_free_its_number(): void {
        global $DB;

        $this->resetAfterTest();

        number_store::get_number(1, 10, 100, 1, true);
        number_store::get_number(1, 10, 101, 1, true);
        $this->assertEquals(3, number_store::get_number(1, 10, 102, 1, true));

        // The middle certificate is deleted, but 2 is already on a piece of paper.
        $DB->delete_records(number_store::TABLE, ['elementid' => 1, 'issueid' => 101]);

        $this->assertEquals(4, number_store::get_number(1, 10, 103, 1, true));
    }

    /**
     * Two activities sharing a template each get their own series.
     */
    public function test_each_activity_numbers_independently(): void {
        $this->resetAfterTest();

        $this->assertEquals(1, number_store::get_number(1, 10, 100, 1, true));
        $this->assertEquals(2, number_store::get_number(1, 10, 101, 1, true));

        // Same element, a different activity, so the series starts again.
        $this->assertEquals(1, number_store::get_number(1, 20, 200, 1, true));
    }

    /**
     * Deleting the element forgets every number it handed out.
     */
    public function test_delete_for_element(): void {
        global $DB;

        $this->resetAfterTest();

        number_store::get_number(1, 10, 100, 1, true);
        number_store::get_number(2, 10, 100, 1, true);

        number_store::delete_for_element(1);

        $this->assertEquals(0, $DB->count_records(number_store::TABLE, ['elementid' => 1]));
        $this->assertEquals(1, $DB->count_records(number_store::TABLE, ['elementid' => 2]));
    }

    /**
     * A series may open at zero, which is a number like any other.
     *
     * Zero is also the one value that is false when a number is read back, so a store that
     * tested the number rather than whether there was one would go looking for a second.
     */
    public function test_a_series_can_open_at_zero(): void {
        global $DB;

        $this->resetAfterTest();

        $this->assertSame(0, number_store::get_number(1, 10, 100, 0, true));
        $this->assertSame(0, number_store::get_number(1, 10, 100, 0, true));
        $this->assertSame(1, $DB->count_records(number_store::TABLE, ['elementid' => 1]));
    }

    /**
     * Numbering takes the series lock, keyed by the element and the activity together.
     */
    public function test_numbering_takes_the_series_lock_and_gives_it_back(): void {
        $this->resetAfterTest();
        counting_lock_number_store::reset_locks();

        counting_lock_number_store::get_number(1, 10, 100, 1, true);
        counting_lock_number_store::get_number(1, 20, 200, 1, true);

        $this->assertSame(2, counting_lock_number_store::$taken);
        $this->assertSame(2, counting_lock_number_store::$released);
        $this->assertSame(['1_10', '1_20'], counting_lock_number_store::$keys);
    }

    /**
     * A certificate that already has its number never waits for the lock.
     *
     * Every download after the first reads the number it was given, and a series being
     * numbered for a class of fifty must not have those reads queueing behind it.
     */
    public function test_a_numbered_certificate_does_not_ask_for_the_lock(): void {
        $this->resetAfterTest();

        counting_lock_number_store::get_number(1, 10, 100, 1, true);
        counting_lock_number_store::reset_locks();

        counting_lock_number_store::get_number(1, 10, 100, 1, true);

        $this->assertSame(0, counting_lock_number_store::$taken);
    }

    /**
     * The lock goes back even when the number could not be settled on.
     */
    public function test_the_lock_is_given_back_when_numbering_fails(): void {
        $this->resetAfterTest();
        counting_lock_number_store::reset_locks();

        try {
            failing_number_store::get_number(1, 10, 100, 1, true);
            $this->fail('Expected the allocation to fail');
        } catch (\moodle_exception $e) {
            $this->assertStringContainsString('number', $e->errorcode);
        }

        $this->assertSame(1, counting_lock_number_store::$taken);
        $this->assertSame(1, counting_lock_number_store::$released);
    }

    /**
     * A certificate is still numbered when the wait for the lock runs out.
     *
     * Refusing the certificate is the one outcome that is never acceptable: the unique
     * index is still there and still makes two identical numbers impossible, so the worst
     * a lost lock costs is the retrying the lock was added to avoid.
     */
    public function test_a_number_is_still_handed_out_without_the_lock(): void {
        $this->resetAfterTest();

        $this->assertSame(1, lockless_number_store::get_number(1, 10, 100, 1, true));
        $this->assertSame(2, lockless_number_store::get_number(1, 10, 101, 1, true));
    }

    /**
     * Burning a number dates the row and leaves the number out of circulation.
     */
    public function test_voiding_dates_the_row_and_keeps_the_number_spent(): void {
        global $DB;

        $this->resetAfterTest();

        number_store::get_number(1, 10, 100, 1, true);
        number_store::get_number(1, 10, 101, 1, true);

        number_store::void_for_issues([101]);

        $row = $DB->get_record(number_store::TABLE, ['elementid' => 1, 'issueid' => 101], '*', MUST_EXIST);
        $this->assertGreaterThan(0, $row->timevoided);
        $this->assertSame(2, (int) $row->number);

        // 2 is on a piece of paper somewhere, so the next certificate gets 3.
        $this->assertSame(3, number_store::get_number(1, 10, 102, 1, true));
    }

    /**
     * Burning one certificate's number leaves every other certificate alone.
     */
    public function test_voiding_touches_only_the_issues_named(): void {
        global $DB;

        $this->resetAfterTest();

        number_store::get_number(1, 10, 100, 1, true);
        number_store::get_number(1, 10, 101, 1, true);

        number_store::void_for_issues([101]);

        $this->assertSame(0, (int) $DB->get_field(number_store::TABLE, 'timevoided',
            ['elementid' => 1, 'issueid' => 100]));
        $this->assertSame(1, $DB->count_records_select(number_store::TABLE, 'timevoided > 0'));
    }

    /**
     * A burnt number comes back to the certificate it was printed for, never to another.
     *
     * Issue ids are handed out again when a site is restored from backup. The certificate
     * that carries this number is the one with this id, so it keeps it; what voiding
     * forbids is the series stepping back and giving it to somebody else.
     */
    public function test_a_voided_number_returns_to_its_own_certificate(): void {
        global $DB;

        $this->resetAfterTest();

        $number = number_store::get_number(1, 10, 100, 1, true);
        number_store::void_for_issues([100]);

        $this->assertSame($number, number_store::get_number(1, 10, 100, 1, true));
        $this->assertSame(0, (int) $DB->get_field(number_store::TABLE, 'timevoided',
            ['elementid' => 1, 'issueid' => 100]));
        $this->assertSame(1, $DB->count_records(number_store::TABLE, ['elementid' => 1]));
    }

    /**
     * Being asked to burn nothing writes nothing.
     */
    public function test_voiding_no_issues_changes_nothing(): void {
        global $DB;

        $this->resetAfterTest();

        number_store::get_number(1, 10, 100, 1, true);

        number_store::void_for_issues([]);

        $this->assertSame(0, $DB->count_records_select(number_store::TABLE, 'timevoided > 0'));
    }
}
