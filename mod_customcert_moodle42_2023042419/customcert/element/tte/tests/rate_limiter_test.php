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
}
