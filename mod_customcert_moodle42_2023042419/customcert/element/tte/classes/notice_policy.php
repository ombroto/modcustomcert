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
 * Decides whether a signing official is told, again, about the certificates waiting for them.
 *
 * @package    customcertelement_tte
 * @license    http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */

namespace customcertelement_tte;

/**
 * Decides whether a signing official is told, again, about the certificates waiting for them.
 *
 * A message every day until someone acts is a message that gets filtered within a week,
 * and then it protects nobody. So an official is told as soon as their queue holds more
 * than the last message said, and otherwise reminded once per interval, not once per run.
 * The only thing remembered between runs is when the last message went and how many
 * certificates it counted. Nothing here ever sees, or could hold, a passphrase.
 *
 * @package    customcertelement_tte
 * @license    http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */
class notice_policy {

    /** @var int days between reminders when the site has not configured one. */
    const DEFAULT_REMIND_DAYS = 7;

    /** @var int seconds a reminder may be early by, so a task that drifts a few seconds is not a day late. */
    const GRACE = 3600;

    /**
     * Turns the configured number of days into seconds, ignoring a value that makes no sense.
     *
     * @param int $days the configured days between reminders
     * @return int seconds
     */
    public static function remind_after_seconds(int $days): int {
        if ($days < 1) {
            $days = self::DEFAULT_REMIND_DAYS;
        }

        return $days * 86400;
    }

    /**
     * Reads what the last message recorded.
     *
     * @param string|null $stored the saved value, or null when nothing was saved
     * @return int[]|null the time sent and the count it reported, or null when unreadable
     */
    public static function parse(?string $stored): ?array {
        if ($stored === null || preg_match('/^(\d+):(\d+)$/', $stored, $m) !== 1) {
            return null;
        }

        return ['time' => (int) $m[1], 'count' => (int) $m[2]];
    }

    /**
     * Writes what to remember about a message.
     *
     * @param int[] $state the time sent and the count it reported
     * @return string
     */
    public static function format(array $state): string {
        return $state['time'] . ':' . $state['count'];
    }

    /**
     * Decides whether to send now, and what to remember afterwards.
     *
     * @param int $count certificates waiting for the official now
     * @param int[]|null $last what the last message recorded, from parse()
     * @param int $now the current time
     * @param int $remindafter seconds between reminders
     * @return array 'send' whether to send, and 'state' what to remember: null to forget everything
     */
    public static function decide(int $count, ?array $last, int $now, int $remindafter): array {
        // Nothing waiting: say nothing, and forget, so the next arrival is news again.
        if ($count <= 0) {
            return ['send' => false, 'state' => null];
        }

        $fresh = ['time' => $now, 'count' => $count];
        if ($last === null || $count > $last['count']) {
            return ['send' => true, 'state' => $fresh];
        }

        if ($now - $last['time'] >= $remindafter - self::GRACE) {
            return ['send' => true, 'state' => $fresh];
        }

        // Quiet, but follow the queue down: if the official signs some, a later rise
        // above the lower figure is new work and deserves a message.
        return ['send' => false, 'state' => ['time' => $last['time'], 'count' => min($last['count'], $count)]];
    }
}
