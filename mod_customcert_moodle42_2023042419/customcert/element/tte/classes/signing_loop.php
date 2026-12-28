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
 * Builds what the browser loop needs to walk a signing queue.
 *
 * @package    customcertelement_tte
 * @license    http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */

namespace customcertelement_tte;

/**
 * Builds what the browser loop needs to walk a signing queue.
 *
 * Two pages start the same loop - the central signing session across every activity,
 * and the token link into one element's queue - so the argument that loop is given is
 * built in one place. Two copies of it would be two chances for one page to hand the
 * module something the other does not, and the first thing either copy would drift on
 * is the list of refusal codes that have messages.
 *
 * There is deliberately no passphrase in what this returns. The module reads that from
 * the field the official typed it into; a server that put it in here would be echoing a
 * secret back out in a response body, where the page source, an extension with DOM
 * access and any proxied copy of the response can all read it. Nothing on this class
 * takes a passphrase as an argument, which is what makes that impossible rather than
 * merely absent.
 *
 * @package    customcertelement_tte
 * @license    http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */
class signing_loop {

    /**
     * Builds the module's init argument for a queue.
     *
     * The scope is what the page narrowed its queue to, and it travels with the loop so
     * that the endpoint can count what is still waiting in exactly the same scope. Without
     * it the loop can only report what it was handed, and an official who holds two
     * consecutive positions in one chain is told "done" while the certificates their own
     * first signature just made eligible sit in a queue nobody mentions.
     *
     * @param array $items the queue, as signing_queue::items_for_user() returned it
     * @param int|null $customcertid the activity the page narrowed to, or null for all of them
     * @param int|null $elementid the element the page narrowed to, or null for all of them
     * @return array the module's init argument
     */
    public static function config(array $items, ?int $customcertid = null,
            ?int $elementid = null): array {
        $reasons = [];
        foreach ([
            signing_session::REASON_NOT_BOUND,
            signing_session::REASON_ALREADY_SIGNED,
            signing_session::REASON_PREDECESSOR_UNSIGNED,
            signing_session::REASON_NOT_VERIFIED,
            signing_session::REASON_NO_PARTIAL,
            signing_session::REASON_NOT_SIGNABLE,
            signing_session::REASON_SIGNING_IN_PROGRESS,
            signing_session::REASON_TOO_MANY_FAILURES,
        ] as $code) {
            $reasons[$code] = get_string('reason_' . $code, 'customcertelement_tte');
        }

        $queue = [];
        foreach ($items as $item) {
            $queue[] = [
                'issueid' => (int) $item->issueid,
                'elementid' => (int) $item->elementid,
                'learnername' => (string) $item->learnername,
            ];
        }

        return [
            'endpoint' => (new \moodle_url('/mod/customcert/element/tte/sign_ajax.php'))->out(false),
            'sesskey' => sesskey(),
            'items' => $queue,
            'scopecustomcertid' => (int) $customcertid,
            'scopeelementid' => (int) $elementid,
            'formid' => form\signing_form::FORM_ID,
            'inputid' => form\signing_form::INPUT_ID,
            'submitid' => form\signing_form::SUBMIT_ID,
            'retryreason' => signing_session::REASON_SIGNING_IN_PROGRESS,
            'reasons' => $reasons,
            'strings' => [
                // The numbers are filled in by the loop, so the placeholders travel as
                // tokens rather than as values.
                'progress' => get_string('signingprogress', 'customcertelement_tte',
                    (object) ['done' => '{done}', 'total' => '{total}']),
                'summary' => get_string('signingsummary', 'customcertelement_tte',
                    (object) ['signed' => '{signed}', 'failed' => '{failed}', 'pending' => '{pending}']),
                'itemfailed' => get_string('signingitemfailed', 'customcertelement_tte',
                    (object) ['learnername' => '{learnername}', 'reason' => '{reason}']),
                // Three verdicts rather than one "finished". A tally on its own makes
                // the official do the arithmetic to find out whether anything went
                // wrong, and the one thing they came here to learn is whether it worked.
                'outcomeallsigned' => get_string('signingoutcomeallsigned', 'customcertelement_tte'),
                'outcomepartial' => get_string('signingoutcomepartial', 'customcertelement_tte'),
                'outcomenonesigned' => get_string('signingoutcomenonesigned', 'customcertelement_tte'),
                // The same sentence the page printed the count in, with the number left
                // as a token so the module can rewrite it from the server's answer.
                'total' => get_string('signingtotal', 'customcertelement_tte', '{count}'),
                'waiting' => get_string('signingwaiting', 'customcertelement_tte'),
                'networkfailed' => get_string('signingnetworkfailed', 'customcertelement_tte'),
                // What a gateway in front of this site says when the signing service did
                // not answer it in time. Kept apart from networkfailed because the site
                // was reachable - it is the thing that answered - and because a signing
                // request that was cut off may have been carried out all the same, which
                // is the one case where telling the official nothing happened would be
                // both wrong and expensive.
                'gatewaytimeout' => get_string('signinggatewaytimeout', 'customcertelement_tte'),
                'signinterrupted' => get_string('signinginterrupted', 'customcertelement_tte'),
                'signinterruptedslow' => get_string('signinginterruptedslow', 'customcertelement_tte'),
                'verifying' => get_string('signingverifying', 'customcertelement_tte'),
                'verified' => get_string('signingverified', 'customcertelement_tte'),
                'morequeued' => get_string('signingmorequeued', 'customcertelement_tte',
                    (object) ['count' => '{count}']),
            ],
        ];
    }
}
