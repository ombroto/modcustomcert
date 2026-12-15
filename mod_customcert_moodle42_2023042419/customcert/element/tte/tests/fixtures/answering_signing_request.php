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
 * A verification that answers for the TTE service instead of calling it.
 *
 * @package    customcertelement_tte
 * @license    http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */

namespace customcertelement_tte;

defined('MOODLE_INTERNAL') || die();

/**
 * A verification that answers for the TTE service instead of calling it.
 *
 * The only seam the tests need. Everything that decides anything - the binding check,
 * which rows are marked verified, whether an attempt is spent and what is recorded
 * against it - is the real class's, so a test that drives this still tests that.
 *
 * @package    customcertelement_tte
 * @license    http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */
class answering_signing_request extends signing_request {

    /** @var array one entry per call: nik and passphrase. */
    public static $calls = [];

    /** @var \Throwable|null thrown instead of accepting, when set. */
    public static $throw = null;

    /**
     * Resets the seam between tests.
     */
    public static function reset(): void {
        self::$calls = [];
        self::$throw = null;
    }

    /**
     * Records the question and answers it the way the test asked for.
     *
     * @param string $nik the signer's NIK
     * @param string $passphrase the passphrase the official just typed
     */
    protected static function check_with_service(string $nik, string $passphrase): void {
        self::$calls[] = ['nik' => $nik, 'passphrase' => $passphrase];

        if (self::$throw) {
            throw self::$throw;
        }
    }
}
