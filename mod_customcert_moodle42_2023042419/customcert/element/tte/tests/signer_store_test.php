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
 * Tests for the TTE signer store.
 *
 * @package    customcertelement_tte
 * @license    http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */

namespace customcertelement_tte;

use advanced_testcase;

/**
 * Tests for the TTE signer store.
 *
 * @package    customcertelement_tte
 * @covers     \customcertelement_tte\signer_store
 * @license    http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */
class signer_store_test extends advanced_testcase {

    /**
     * A new row starts pending, with a live token and no passphrase.
     */
    public function test_ensure_row_starts_pending(): void {
        $this->resetAfterTest();

        $record = signer_store::ensure_row(42);

        $this->assertEquals(signer_store::STATUS_PENDING, $record->status);
        $this->assertNull($record->passphrase);
        $this->assertEquals(64, strlen($record->token));
        $this->assertTrue(signer_store::token_is_live($record));
    }

    /**
     * Calling ensure_row twice reuses the same row rather than issuing a second token.
     */
    public function test_ensure_row_is_idempotent(): void {
        $this->resetAfterTest();

        $first = signer_store::ensure_row(42);
        $second = signer_store::ensure_row(42);

        $this->assertEquals($first->id, $second->id);
        $this->assertEquals($first->token, $second->token);
    }

    /**
     * Storing a verified passphrase encrypts it and kills the token.
     */
    public function test_store_verified_passphrase_encrypts_and_kills_token(): void {
        global $DB;
        $this->resetAfterTest();

        $record = signer_store::ensure_row(42);
        signer_store::store_verified_passphrase($record->id, 'rahasia123');

        $stored = $DB->get_record(signer_store::TABLE, ['id' => $record->id]);
        $this->assertEquals(signer_store::STATUS_VERIFIED, $stored->status);
        $this->assertNull($stored->token);
        $this->assertNotEquals('rahasia123', $stored->passphrase);
        $this->assertEquals('rahasia123', signer_store::get_passphrase(42));
    }

    /**
     * A token that has expired is no longer live.
     */
    public function test_expired_token_is_not_live(): void {
        global $DB;
        $this->resetAfterTest();

        $record = signer_store::ensure_row(42);
        $DB->set_field(signer_store::TABLE, 'tokenexpiry', time() - 1, ['id' => $record->id]);
        $record = signer_store::get_by_element(42);

        $this->assertFalse(signer_store::token_is_live($record));
    }

    /**
     * A token dies once the attempt budget is spent.
     */
    public function test_token_dies_after_max_attempts(): void {
        $this->resetAfterTest();

        $record = signer_store::ensure_row(42);
        for ($i = 0; $i < signer_store::MAX_ATTEMPTS; $i++) {
            signer_store::record_failed_attempt($record->id);
        }

        $this->assertFalse(signer_store::token_is_live(signer_store::get_by_element(42)));
    }

    /**
     * Asking for a passphrase that was never verified throws rather than returning empty.
     */
    public function test_get_passphrase_throws_when_pending(): void {
        $this->resetAfterTest();

        signer_store::ensure_row(42);

        $this->expectException(\moodle_exception::class);
        signer_store::get_passphrase(42);
    }

    /**
     * Invalidating drops the passphrase and issues a fresh token.
     */
    public function test_invalidate_clears_passphrase(): void {
        $this->resetAfterTest();

        $record = signer_store::ensure_row(42);
        signer_store::store_verified_passphrase($record->id, 'rahasia123');
        signer_store::invalidate(42);

        $after = signer_store::get_by_element(42);
        $this->assertEquals(signer_store::STATUS_PENDING, $after->status);
        $this->assertNull($after->passphrase);
        $this->assertTrue(signer_store::token_is_live($after));
    }

    /**
     * Regenerating issues a new token but keeps a passphrase that already works.
     */
    public function test_regenerate_token_keeps_verified_passphrase(): void {
        $this->resetAfterTest();

        $record = signer_store::ensure_row(42);
        signer_store::store_verified_passphrase($record->id, 'rahasia123');
        $after = signer_store::regenerate_token(42);

        $this->assertEquals(signer_store::STATUS_VERIFIED, $after->status);
        $this->assertTrue(signer_store::token_is_live($after));
        $this->assertEquals('rahasia123', signer_store::get_passphrase(42));
    }

    /**
     * Deleting removes the row entirely.
     */
    public function test_delete_for_element(): void {
        $this->resetAfterTest();

        signer_store::ensure_row(42);
        signer_store::delete_for_element(42);

        $this->assertNull(signer_store::get_by_element(42));
    }
}
