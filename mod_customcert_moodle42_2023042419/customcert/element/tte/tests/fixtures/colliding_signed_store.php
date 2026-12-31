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
 * A signed store whose write of the new document always fails.
 *
 * @package    customcertelement_tte
 * @license    http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */

namespace customcertelement_tte;

defined('MOODLE_INTERNAL') || die();

/**
 * A signed store whose write of the new document always fails.
 *
 * There is no way to make a disk fill up from a test, so the failure is staged where it
 * can be: the incoming file is written under a name that is already taken, which is what
 * the file store refuses. What is being tested is not the collision - it is what is left
 * behind when the write of the replacement throws, which is the same either way.
 *
 * @package    customcertelement_tte
 * @license    http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */
class colliding_signed_store extends signed_store {

    /** @var string the name the incoming file is written under. */
    public static $filename = 'certificate.pdf';

    /**
     * Returns a name that is already in use, so the write fails.
     *
     * @return string
     */
    protected static function incoming_filename(): string {
        return self::$filename;
    }
}
