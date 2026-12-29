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
 * Tests for the preview rate limiter.
 *
 * @package    customcertelement_tte
 * @license    http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */

namespace customcertelement_tte;

use advanced_testcase;

/**
 * Tests for the preview rate limiter.
 *
 * @package    customcertelement_tte
 * @covers     \customcertelement_tte\rate_limiter
 * @license    http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */
class rate_limiter_test extends advanced_testcase {

    /**
     * A token may preview up to the limit, and is turned away after it.
     */
    public function test_previews_stop_at_the_limit(): void {
        $this->resetAfterTest();

        for ($i = 0; $i < rate_limiter::PREVIEWS_PER_HOUR; $i++) {
            $this->assertTrue(rate_limiter::allow_preview('tokenaaa'), "preview $i should be allowed");
        }

        $this->assertFalse(rate_limiter::allow_preview('tokenaaa'));
    }

    /**
     * One official using up their allowance does not shut out another.
     */
    public function test_each_token_has_its_own_allowance(): void {
        $this->resetAfterTest();

        for ($i = 0; $i < rate_limiter::PREVIEWS_PER_HOUR; $i++) {
            rate_limiter::allow_preview('tokenaaa');
        }

        $this->assertFalse(rate_limiter::allow_preview('tokenaaa'));
        $this->assertTrue(rate_limiter::allow_preview('tokenbbb'));
    }

    /**
     * Failed signing on one element stops at the hourly ceiling.
     */
    public function test_sign_failures_stop_at_the_ceiling(): void {
        $this->resetAfterTest();

        $this->assertFalse(rate_limiter::sign_failures_exhausted(11));

        for ($i = 0; $i < rate_limiter::SIGN_FAILURES_PER_HOUR; $i++) {
            $this->assertTrue(rate_limiter::allow_sign_failure(11), "failure $i should still be counted");

            // Asked only while allowance is left. The last turn of this loop spends the
            // tenth of ten, and the ceiling is reached the moment it is spent - asserting
            // otherwise there was the test describing an off-by-one the limiter does not
            // have. What happens after the allowance runs out is asserted below.
            if ($i < rate_limiter::SIGN_FAILURES_PER_HOUR - 1) {
                $this->assertFalse(rate_limiter::sign_failures_exhausted(11), "the ceiling bit early at $i");
            }
        }

        $this->assertFalse(rate_limiter::allow_sign_failure(11));
        $this->assertTrue(rate_limiter::sign_failures_exhausted(11));
    }

    /**
     * The ceiling is per element, and asking about one does not spend its allowance.
     */
    public function test_each_element_has_its_own_signing_ceiling(): void {
        $this->resetAfterTest();

        for ($i = 0; $i < rate_limiter::SIGN_FAILURES_PER_HOUR; $i++) {
            rate_limiter::allow_sign_failure(11);
        }

        $this->assertTrue(rate_limiter::sign_failures_exhausted(11));

        // Read as often as you like: the question costs nothing.
        for ($i = 0; $i < 50; $i++) {
            $this->assertFalse(rate_limiter::sign_failures_exhausted(12));
        }

        $this->assertTrue(rate_limiter::allow_sign_failure(12));
    }
    /**
     * A signature in between clears the count, so what is capped is consecutive failures.
     *
     * The ceiling exists to stop a channel that answers "no" over and over from being
     * walked a few hundred times, because each of those answers can cost a real signing
     * operation. It was counting every failure in the hour instead, so a queue of several
     * hundred certificates signing perfectly well through a service that fails about one
     * request in twenty collected ten scattered failures and stopped for the rest of the
     * hour - with hundreds of certificates left and nothing wrong.
     *
     * @covers \customcertelement_tte\rate_limiter::clear_sign_failures
     */
    public function test_a_signature_in_between_clears_the_failure_count(): void {
        $this->resetAfterTest();

        for ($i = 0; $i < rate_limiter::SIGN_FAILURES_PER_HOUR; $i++) {
            $this->assertTrue(rate_limiter::allow_sign_failure(70));
            rate_limiter::clear_sign_failures(70);
        }

        // Ten failures, each followed by a signature, and the element is still signing.
        $this->assertFalse(rate_limiter::sign_failures_exhausted(70));
        $this->assertTrue(rate_limiter::allow_sign_failure(70));
    }

    /**
     * Ten failures in a row with nothing signed between them still stop the element.
     *
     * The other half of the same rule, and the half the reset must not have given away.
     *
     * @covers \customcertelement_tte\rate_limiter::allow_sign_failure
     */
    public function test_failures_in_a_row_still_stop_at_the_ceiling(): void {
        $this->resetAfterTest();

        for ($i = 0; $i < rate_limiter::SIGN_FAILURES_PER_HOUR; $i++) {
            $this->assertTrue(rate_limiter::allow_sign_failure(71));
        }

        $this->assertTrue(rate_limiter::sign_failures_exhausted(71));
        $this->assertFalse(rate_limiter::allow_sign_failure(71));
    }

    /**
     * Clearing one element's count leaves every other element's alone.
     *
     * @covers \customcertelement_tte\rate_limiter::clear_sign_failures
     */
    public function test_clearing_one_element_leaves_the_others_counted(): void {
        $this->resetAfterTest();

        rate_limiter::allow_sign_failure(72);
        rate_limiter::allow_sign_failure(73);

        rate_limiter::clear_sign_failures(72);

        $cache = \cache::make('customcertelement_tte', 'signfailurerate');
        $this->assertSame(0, (int) $cache->get('72'));
        $this->assertSame(1, (int) $cache->get('73'));
    }

}
