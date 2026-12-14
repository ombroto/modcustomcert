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
 * Keeps the unauthenticated preview endpoint from being used as a workload.
 *
 * @package    customcertelement_tte
 * @license    http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */

namespace customcertelement_tte;

/**
 * Keeps the unauthenticated preview endpoint from being used as a workload.
 *
 * Rendering a certificate is expensive, and the preview is reachable by anyone
 * holding the link - which is the point, since the signing official is not a Moodle
 * user. A leaked link would otherwise be a way to make this server build PDFs on
 * demand, so each token gets a generous but finite number of renders per hour.
 *
 * The count lives in the cache rather than the database: it is throwaway, it has to
 * expire on its own, and the endpoint has no session to hang it on.
 *
 * @package    customcertelement_tte
 * @license    http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */
class rate_limiter {

    /** @var int renders allowed per token per hour, being far more than a person needs. */
    const PREVIEWS_PER_HOUR = 20;

    /** @var int account lookups allowed per operator per hour. */
    const LOOKUPS_PER_HOUR = 20;

    /** @var int refusals logged per token per hour before the log stops being written. */
    const DENIALS_LOGGED_PER_HOUR = 5;

    /**
     * Records a preview request and says whether it may go ahead.
     *
     * Called only after the token has been checked, so a bad token cannot spend
     * anyone's allowance, and the cheap rejection stays cheap.
     *
     * @param string $token the passphrase token asking for the preview
     * @return bool false when this token has had its share for now
     */
    public static function allow_preview(string $token): bool {
        $cache = \cache::make('customcertelement_tte', 'previewrate');

        $used = (int) $cache->get($token);

        if ($used >= self::PREVIEWS_PER_HOUR) {
            return false;
        }

        $cache->set($token, $used + 1);

        return true;
    }

    /**
     * Records an account lookup by one operator and says whether it may go ahead.
     *
     * The signer field answers "does this address have an account here", and the people
     * who may ask hold mod/customcert:manage - editing teachers included, who have no
     * business enumerating the user table. One operator gets enough lookups to set up
     * the certificates in front of them and not enough to walk a list of addresses.
     *
     * @param int $userid the operator doing the looking
     * @return bool false when this operator has had their share for now
     */
    public static function allow_user_lookup(int $userid): bool {
        $cache = \cache::make('customcertelement_tte', 'lookuprate');

        $key = (string) $userid;
        $used = (int) $cache->get($key);

        if ($used >= self::LOOKUPS_PER_HOUR) {
            return false;
        }

        $cache->set($key, $used + 1);

        return true;
    }

    /**
     * Says whether a refusal on a passphrase link is still worth writing to the log.
     *
     * The refusal itself never stops: whoever is holding the link is turned away every
     * time. What is rationed is the record of it. A forwarded link in the hands of
     * someone who keeps reloading would otherwise fill the site's log with thousands of
     * identical lines, and the one incident an administrator needs to notice would be
     * the hardest thing in there to see.
     *
     * @param string $token the token being refused
     * @param int $userid who is being refused
     * @return bool false when this pair has already been logged enough for now
     */
    public static function allow_denial_log(string $token, int $userid): bool {
        $cache = \cache::make('customcertelement_tte', 'denialrate');

        $key = $userid . '_' . $token;
        $used = (int) $cache->get($key);

        if ($used >= self::DENIALS_LOGGED_PER_HOUR) {
            return false;
        }

        $cache->set($key, $used + 1);

        return true;
    }
}
