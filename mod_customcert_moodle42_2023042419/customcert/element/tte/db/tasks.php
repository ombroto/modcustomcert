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
 * Scheduled tasks of the TTE (electronic signature) element.
 *
 * @package    customcertelement_tte
 * @category   task
 * @license    http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */

defined('MOODLE_INTERNAL') || die();

$tasks = [
    [
        'classname' => 'customcertelement_tte\task\notify_signers',
        'blocking' => 0,
        'minute' => '0',
        'hour' => '7',
        'day' => '*',
        'month' => '*',
        'dayofweek' => '*',

        // Off by default. Officials are given their signing link by hand, by the operator
        // who knows the certificates are ready to be signed - and that timing is the point:
        // between a certificate being issued and its official signing it, the learner can
        // download the PREVIEW and check their own name, title and dates. This task fired
        // every morning at seven and told the official the moment anything entered their
        // queue, which left no room for that check at all.
        //
        // The task itself is kept, schedule and all, so a site that wants the daily sweep
        // back only has to enable it in Site administration. Nothing else reads this flag:
        // the queue, the signing page and the endpoint are untouched by it.
        'disabled' => 1,
    ],
];
