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
 * Scheduled task that tells signing officials they have certificates waiting.
 *
 * @package    customcertelement_tte
 * @license    http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */

namespace customcertelement_tte\task;

use customcertelement_tte\notice_policy;
use customcertelement_tte\signing_queue;

/**
 * Scheduled task that tells signing officials they have certificates waiting.
 *
 * Signing is driven by the official, so without this nothing tells them there is
 * anything to do. It carries a count, the activities and a link to the signing page
 * and nothing else: no passphrase, nothing derived from one, and no token.
 *
 * @package    customcertelement_tte
 * @license    http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */
class notify_signers extends \core\task\scheduled_task {

    /** @var string the user preference remembering when an official was last told and how many were waiting. */
    const PREFERENCE = 'customcertelement_tte_signernotice';

    /** @var int the most activities named in one message; the rest are counted, not listed. */
    const MAX_LISTED = 10;

    /**
     * Gets a descriptive name for this task, shown to admins.
     *
     * @return string
     */
    public function get_name(): string {
        return get_string('tasknotifysigners', 'customcertelement_tte');
    }

    /**
     * Messages every official whose queue is worth a message.
     */
    public function execute() {
        $now = time();
        $remindafter = notice_policy::remind_after_seconds(
            (int) get_config('customcertelement_tte', 'reminderdays'));

        $officials = signing_queue::officials();
        $sent = 0;
        foreach ($officials as $userid) {
            // One official's failure must not leave the others unmessaged.
            try {
                if ($this->notify($userid, $now, $remindafter)) {
                    $sent++;
                }
            } catch (\Throwable $e) {
                mtrace('customcertelement_tte: could not process the queue of user ' . $userid . ': ' . $e->getMessage());
            }
        }

        // The only line that tells an admin running this by hand what happened.
        mtrace('customcertelement_tte: ' . count($officials) . ' signing official(s) considered, ' . $sent . ' message(s) sent.');

        // Outside the loop, like the line above it, because it is about elements no
        // official is reached through: an element with no account bound produces no
        // official to iterate over, which is exactly why nothing named this before.
        // Without it a template whose signing account was never set looks, from cron,
        // identical to one with nothing to do - while every learner on it waits on a
        // PREVIEW and every one of their emails is held for a signature that can never
        // arrive.
        $unbound = signing_queue::unbound_backlog();
        if ($unbound->certificates > 0) {
            mtrace('customcertelement_tte: ' . get_string('taskunboundbacklog',
                'customcertelement_tte', $unbound));
        }
    }

    /**
     * Works out whether one official is told, and tells them.
     *
     * @param int $userid the signing official's Moodle account
     * @param int $now the current time
     * @param int $remindafter seconds between reminders
     * @return bool whether a message was sent
     */
    protected function notify(int $userid, int $now, int $remindafter): bool {
        // The same path sign.php walks, so the count is what the official will find
        // there: the order gate applies, deleted learners are not counted.
        $activities = signing_queue::activities_for_user($userid);
        $count = 0;
        foreach ($activities as $activity) {
            $count += $activity->pending;
        }

        $user = \core_user::get_user($userid);
        if (!$user || $user->deleted || $user->suspended) {
            return false;
        }

        $stored = get_user_preferences(self::PREFERENCE, null, $userid);
        $stored = ($stored === null) ? null : (string) $stored;
        $decision = notice_policy::decide($count, notice_policy::parse($stored), $now, $remindafter);

        if ($decision['send'] && !message_send($this->build_message($user, $activities, $count))) {
            // Not delivered: leave the record alone so the next run tries again.
            return false;
        }

        if ($decision['state'] === null) {
            if ($stored !== null) {
                unset_user_preference(self::PREFERENCE, $userid);
            }
        } else if (notice_policy::format($decision['state']) !== $stored) {
            set_user_preference(self::PREFERENCE, notice_policy::format($decision['state']), $userid);
        }

        return $decision['send'];
    }

    /**
     * Builds the message, in the official's own language.
     *
     * @param \stdClass $user the official
     * @param \stdClass[] $activities from signing_queue::activities_for_user()
     * @param int $count certificates waiting in all of them
     * @return \core\message\message
     */
    protected function build_message(\stdClass $user, array $activities, int $count): \core\message\message {
        $say = function (string $key, $a = null) use ($user): string {
            return get_string_manager()->get_string($key, 'customcertelement_tte', $a, $user->lang ?: null);
        };

        $url = new \moodle_url('/mod/customcert/element/tte/sign.php');
        $intro = $say('signerqueuemessage', $count);
        $outro = $say('signerqueueoutro');
        $linkintro = $say('signerqueuelink');

        $plain = [];
        $html = [];
        foreach (array_slice($activities, 0, self::MAX_LISTED) as $activity) {
            $a = (object) [
                'course' => format_string($activity->coursename, true, ['escape' => false]),
                'activity' => format_string($activity->activityname, true, ['escape' => false]),
                'count' => $activity->pending,
            ];
            $line = $say('signerqueueactivity', $a);
            $plain[] = '- ' . $line;
            $html[] = '<li>' . s($line) . '</li>';
        }
        $more = count($activities) - self::MAX_LISTED;
        if ($more > 0) {
            $line = $say('signerqueuemore', $more);
            $plain[] = '- ' . $line;
            $html[] = '<li>' . s($line) . '</li>';
        }

        $message = new \core\message\message();
        $message->component = 'customcertelement_tte';
        $message->name = 'signerqueue';
        $message->userfrom = \core_user::get_noreply_user();
        $message->userto = $user;
        $message->subject = $say('signerqueuesubject', $count);
        $message->fullmessage = $intro . "\n\n" . implode("\n", $plain) . "\n\n" . $outro . "\n\n"
            . $linkintro . ' ' . $url->out(false);
        $message->fullmessageformat = FORMAT_PLAIN;
        $message->fullmessagehtml = '<p>' . s($intro) . '</p><ul>' . implode('', $html) . '</ul><p>' . s($outro)
            . '</p><p>' . s($linkintro) . ' <a href="' . s($url->out(false)) . '">' . s($url->out(false)) . '</a></p>';
        $message->smallmessage = $intro;
        $message->notification = 1;
        $message->contexturl = $url->out(false);
        $message->contexturlname = $say('signerqueuelinkname');

        return $message;
    }
}
