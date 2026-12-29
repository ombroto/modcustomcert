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

    /** @var int failed signing outcomes allowed per element per hour before signing stops. */
    const SIGN_FAILURES_PER_HOUR = 10;

    /** @var int passphrase checks allowed per account per hour, whatever their outcome. */
    const VERIFIES_PER_HOUR = 15;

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
     * Says whether an element has already had its share of failed signing for this hour.
     *
     * Read before a signing operation is spent, so a request arriving after the ceiling
     * has been reached is refused for free rather than refused by the service. It only
     * reads; the counting is allow_sign_failure()'s job, so asking this question never
     * costs an element part of its own allowance.
     *
     * @param int $elementid the TTE element being signed as
     * @return bool true when nothing more may be signed on this element until the hour rolls
     */
    public static function sign_failures_exhausted(int $elementid): bool {
        $cache = \cache::make('customcertelement_tte', 'signfailurerate');

        return (int) $cache->get((string) $elementid) >= self::SIGN_FAILURES_PER_HOUR;
    }

    /**
     * Records one failed signing outcome on an element and says whether signing may go on.
     *
     * This meters the channel instead of judging the cause, and that is deliberate. The
     * codes the service returns cannot tell a wrong passphrase from a service that is
     * down, so counting a failure against the official's permanent attempts budget would
     * lock honest officials out of their own queue for the length of a service outage.
     * This ceiling is a different thing: it is per element, it is hourly, it clears
     * itself, and it touches nobody's attempts. What it stops is a channel that answers
     * "no" over and over from being walked a few hundred times, because every one of
     * those answers can cost the service a real signing operation.
     *
     * Every failed outcome counts, whatever the reason code said - reading the code is the
     * thing that cannot be done safely here.
     *
     * @param int $elementid the TTE element being signed as
     * @return bool false when this element has now had its share for the hour
     */
    public static function allow_sign_failure(int $elementid): bool {
        $cache = \cache::make('customcertelement_tte', 'signfailurerate');

        $key = (string) $elementid;
        $used = (int) $cache->get($key);

        if ($used >= self::SIGN_FAILURES_PER_HOUR) {
            return false;
        }

        $cache->set($key, $used + 1);

        return true;
    }

    /**
     * Forgets an element's failed signing attempts, because one has just succeeded.
     *
     * What the ceiling is for is a channel that answers "no" over and over: every one of
     * those answers can cost the service a real signing operation, so a few hundred of them
     * must not be walkable. A channel that answers "yes" in between is not that channel.
     * Counting without this reset made the ceiling a cap on failures per hour rather than
     * on consecutive failures, and a queue of several hundred certificates signing
     * perfectly well through an unreliable service - about one request in twenty failed
     * under test - hit ten scattered failures and stopped for the rest of the hour.
     *
     * Called only after a signature is recorded, which is the only evidence that the
     * channel is working. Nothing else may call it: a reset on any other outcome would
     * hand back exactly the budget the ceiling is there to withhold.
     *
     * @param int $elementid the TTE element that has just signed something
     */
    public static function clear_sign_failures(int $elementid): void {
        \cache::make('customcertelement_tte', 'signfailurerate')->delete((string) $elementid);
    }

    /**
     * Records one passphrase check by an account and says whether it may go ahead.
     *
     * The five attempts a signer row holds are a budget for being wrong about the
     * passphrase, and only a refusal the service blamed on the passphrase spends one of
     * them. That is the right rule - an outage must not lock an official out of their own
     * queue - but on its own it leaves a door open: every check that fails for any other
     * reason costs the person asking nothing at all, and a check is a real signing request
     * at the far end. This is the ceiling on the door. It counts every check, whatever it
     * returned, so there is no outcome an account can aim for to keep checking for free.
     *
     * Keyed by account, hourly, and self-clearing. Fifteen is far more than an official
     * signing their queue will ever use, since the page checks once and then signs; it is
     * nowhere near enough to walk a passphrase space.
     *
     * @param int $userid the account asking for the check
     * @return bool false when this account has had its share for now
     */
    public static function allow_verify(int $userid): bool {
        $cache = \cache::make('customcertelement_tte', 'verifyrate');

        $key = (string) $userid;
        $used = (int) $cache->get($key);

        if ($used >= self::VERIFIES_PER_HOUR) {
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
