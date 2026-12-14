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
 * Proves the passphrase is never kept anywhere.
 *
 * @package    customcertelement_tte
 * @license    http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */

namespace customcertelement_tte;

use advanced_testcase;
use cache;

/**
 * Proves the passphrase is never kept anywhere.
 *
 * BSrE forbids "applying any mechanism for storing the passphrase in the
 * application, database or session". These tests guard the structural half of that
 * rule: they assert absence, so re-adding the column or an accessor breaks them even
 * if the new code works perfectly. They do not, and cannot yet, guard the session or
 * the cache - that needs a request carrying a real passphrase, which is the signing
 * page Task 8 builds.
 *
 * @package    customcertelement_tte
 * @covers     \customcertelement_tte\signer_store
 * @license    http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */
class no_passphrase_storage_test extends advanced_testcase {

    /** @var string the secret the assertions look for; no test here feeds it in yet. */
    const SECRET = 'RAHASIA123';

    /**
     * The signer table has no column that could hold a passphrase.
     */
    public function test_the_signer_table_has_no_passphrase_column(): void {
        global $DB;

        $this->resetAfterTest();

        $this->assertFalse($DB->get_manager()->field_exists(signer_store::TABLE, 'passphrase'));
    }

    /**
     * Nothing on the store offers to hand a passphrase back.
     */
    public function test_signer_store_exposes_no_passphrase_accessor(): void {
        $gone = [
            'store_verified_passphrase',
            'get_passphrase',
            'expire',
            'has_expired',
            'passphrase_expiry',
            'get_passphrase_lifetime',
        ];

        foreach ($gone as $method) {
            $this->assertFalse(method_exists(signer_store::class, $method), $method);
        }

        // 'expired' only ever meant "the stored passphrase aged out", so with nothing
        // stored the status itself has no meaning left.
        $this->assertFalse(defined(signer_store::class . '::STATUS_EXPIRED'));
    }

    /**
     * Verifying writes a status and a timestamp, and has no passphrase to write.
     *
     * This checks the shape of what verifying leaves behind; it is NOT a guard on the
     * session or the cache. No passphrase passes through this test, so a code path
     * that stashed one in $SESSION or in MUC would not be caught here. Catching that
     * needs a request that actually carries a passphrase, which is the signing page
     * Task 8 builds - the end-to-end test belongs there, and is required of it.
     */
    public function test_verifying_leaves_behind_only_a_status_and_a_timestamp(): void {
        global $DB, $SESSION;

        $this->resetAfterTest();

        $record = signer_store::ensure_row(42);

        // mark_verified() is given no passphrase, because there is no parameter to give
        // one to. That absent parameter is the point: it is what makes storing one
        // impossible rather than merely absent from this call.
        signer_store::mark_verified($record->id);

        $reloaded = $DB->get_record(signer_store::TABLE, ['id' => $record->id]);
        foreach ((array) $reloaded as $field => $value) {
            $this->assertStringNotContainsString(self::SECRET, (string) $value, $field);
        }

        // Tripwires, not guards: nothing here puts a passphrase into the session or the
        // cache, so these pass vacuously today. They are kept because they start working
        // the moment Task 8's test drives a real passphrase through this process.
        foreach ((array) $SESSION as $property => $value) {
            $this->assertStringNotContainsString(self::SECRET, json_encode($value), $property);
        }

        foreach (['previewrate', 'lookuprate'] as $cachename) {
            $cache = cache::make('customcertelement_tte', $cachename);
            $this->assertStringNotContainsString(self::SECRET, json_encode($cache->get($record->id)), $cachename);
            $this->assertStringNotContainsString(self::SECRET, json_encode($cache->get((string) $record->id)), $cachename);
        }
    }

    /**
     * Verifying leaves the link usable.
     *
     * The link is now how an official reaches their signing queue, so killing it the
     * moment they first prove the passphrase would lock them out of the very thing
     * verifying was for.
     */
    public function test_mark_verified_keeps_the_token_live(): void {
        $this->resetAfterTest();

        $record = signer_store::ensure_row(42);
        $token = $record->token;

        signer_store::mark_verified($record->id);

        $reloaded = signer_store::get_by_element(42);
        $this->assertEquals(signer_store::STATUS_VERIFIED, $reloaded->status);
        $this->assertEquals($token, $reloaded->token);
        $this->assertTrue(signer_store::token_is_live($reloaded));
    }
}
