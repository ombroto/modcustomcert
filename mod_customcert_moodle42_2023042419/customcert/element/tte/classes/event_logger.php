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
 * Triggers this plugin's events without letting the logging be what fails.
 *
 * @package    customcertelement_tte
 * @license    http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */

namespace customcertelement_tte;

/**
 * Triggers this plugin's events without letting the logging be what fails.
 *
 * Every event this plugin raises describes something that has already happened and has
 * already been written down: an attempt spent on a signer row, a passphrase marked
 * accepted, a signed document stored and its signature row inserted. By the time the
 * event is built, the thing it describes is true whether or not anybody logs it.
 *
 * Moodle's log handlers are site configuration. A log store that is full, misconfigured,
 * or pointed at an unreachable server throws out of trigger(), and that exception would
 * unwind a signing request whose certificate is already stored and already recorded -
 * telling the official their signature failed while the database says it did not, and
 * sending them round again to spend a second real signing operation on a certificate
 * that already carries their signature.
 *
 * So logging failures are caught, here, in one place. They are not hidden: each goes to
 * debugging(), where a developer sees it, with only the exception's own message - which
 * is the message of a logging failure, not of anything the signing service said, and so
 * carries nothing a passphrase could be hiding in.
 *
 * @package    customcertelement_tte
 * @license    http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */
class event_logger {

    /**
     * Builds and triggers an event, swallowing a failure to do so.
     *
     * @param callable $trigger builds the event and calls trigger() on it
     * @param string $what a short description of the event, for the debugging line
     */
    public static function safely(callable $trigger, string $what): void {
        try {
            $trigger();
        } catch (\Throwable $e) {
            debugging('customcertelement_tte could not log ' . $what . ': ' . $e->getMessage(),
                DEBUG_DEVELOPER);
        }
    }
}
