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
 * Cache definitions for the TTE element.
 *
 * @package    customcertelement_tte
 * @license    http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */

defined('MOODLE_INTERNAL') || die();

$definitions = [
    // Counts how often each passphrase token has asked for a preview. Application
    // scoped because the caller is never logged in, so there is no session to hang
    // this on, and every web node has to see the same count.
    'previewrate' => [
        'mode' => cache_store::MODE_APPLICATION,
        'simplekeys' => true,
        'simpledata' => true,
        'ttl' => 3600,
    ],
    // Counts how often each operator has asked whether an address has an account on
    // this site. Keyed by the operator's user id rather than scoped to their session,
    // so logging out and back in does not hand out a fresh allowance.
    // Counts how often each account has already been refused on each token, so a
    // forwarded link being reloaded cannot bury the site's log under one incident.
    'denialrate' => [
        'mode' => cache_store::MODE_APPLICATION,
        'simplekeys' => true,
        'simpledata' => true,
        'ttl' => 3600,
    ],
    'lookuprate' => [
        'mode' => cache_store::MODE_APPLICATION,
        'simplekeys' => true,
        'simpledata' => true,
        'ttl' => 3600,
    ],
    // Counts how many signing attempts have failed on each element this hour, so a
    // channel that keeps answering "no" cannot be walked through a few hundred paid
    // signing operations. Keyed by element id and holding a count: nothing about the
    // passphrase, the reason or the official is in here, and it clears itself.
    'signfailurerate' => [
        'mode' => cache_store::MODE_APPLICATION,
        'simplekeys' => true,
        'simpledata' => true,
        'ttl' => 3600,
    ],
    // Counts how many passphrase checks each account has asked for this hour. The five
    // permanent attempts only cover checks the service blamed on the passphrase; a check
    // that failed for any other reason costs nothing, and without this there would be no
    // ceiling at all on how many of those an account could ask for. Keyed by user id
    // rather than hung on the session, so signing out does not hand out a fresh
    // allowance. Holds a count and nothing else.
    'verifyrate' => [
        'mode' => cache_store::MODE_APPLICATION,
        'simplekeys' => true,
        'simpledata' => true,
        'ttl' => 3600,
    ],
];
