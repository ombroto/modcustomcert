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
 * The signing session: one official, one passphrase, their whole queue.
 *
 * One page across every activity rather than one per activity, because an official
 * signs for many courses and hunting them down one by one is what stops a signing
 * session ever happening.
 *
 * This file never sees the passphrase. It renders an empty password field and the
 * queue, and the browser does the rest: it reads the field, has the service check it,
 * and then sends it back one certificate at a time. The passphrase therefore only ever
 * travels from the browser to the server - no response this plugin sends ever contains
 * it, so there is nothing to find in the page source, in a proxy's copy of it, or in
 * anything with access to the DOM.
 *
 * @package    customcertelement_tte
 * @license    http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */

require_once(__DIR__ . '/../../../../config.php');

use customcertelement_tte\signing_loop;
use customcertelement_tte\signing_queue;
use customcertelement_tte\signing_session;

$customcertid = optional_param('customcertid', 0, PARAM_INT);

require_login();

$userid = (int) $USER->id;
$pageurl = new moodle_url('/mod/customcert/element/tte/sign.php');
if ($customcertid > 0) {
    $pageurl->param('customcertid', $customcertid);
}

$PAGE->set_url($pageurl);
$PAGE->set_context(context_system::instance());
$PAGE->set_pagelayout('standard');
$PAGE->set_title(get_string('signingpagetitle', 'customcertelement_tte'));
$PAGE->set_heading(get_string('signingpagetitle', 'customcertelement_tte'));

// Refused outright, before the field that would collect a passphrase is even built:
// every request the loop makes carries it in the body, and on plain HTTP that is in
// the clear. A developer debugging a local site is the one exception.
if (!signing_session::transport_is_secure()) {
    echo $OUTPUT->header();
    echo $OUTPUT->notification(get_string('signinghttpsrequired', 'customcertelement_tte'), 'error');
    echo $OUTPUT->footer();
    exit;
}

$activities = signing_queue::activities_for_user($userid);

// Only an activity this official actually has work in: an id typed into the URL must
// not become a filter nobody can see the meaning of, nor a hint that it exists.
$filter = null;
foreach ($activities as $activity) {
    if ((int) $activity->customcertid === $customcertid) {
        $filter = $customcertid;
    }
}

$items = signing_queue::items_for_user($userid, $filter);

$mform = new \customcertelement_tte\form\signing_form($pageurl);
$mform->set_data(['customcertid' => $filter ?? 0]);

// Nothing posted to this page is read by this file. That is not on its own enough to
// say no response can contain a passphrase: $mform->display() below builds part of this
// response too, and moodleform repopulates its elements from $_POST, which would render
// a posted passphrase straight back into the field's value attribute. What stops that is
// the setConstant('passphrase', '') in signing_form, which wins over a submitted value;
// the disabled submit control means a genuine post should never happen in the first
// place. Both are needed, and neither is a substitute for the other.
if ($items) {
    $PAGE->requires->js_call_amd('customcertelement_tte/signing_session', 'init',
        [signing_loop::config($items, $filter)]);
}

echo $OUTPUT->header();

echo html_writer::tag('p', get_string('signingintro', 'customcertelement_tte'));
// Given an id because this number goes out of date the moment signing starts. The
// endpoint answers every signature with what is still waiting in this page's scope, and
// the module writes that here - otherwise the official reads "waiting: 40" at the top of
// a page whose own progress line says all forty are done.
echo html_writer::tag('p', html_writer::tag('strong',
    get_string('signingtotal', 'customcertelement_tte', count($items)),
    ['id' => 'tte-signing-remaining']));

// Across every activity by default, because that is the point of this page; the filter
// is for an official who wants to finish one diklat at a time.
if (count($activities) > 1) {
    $options = [];
    foreach ($activities as $activity) {
        $options[$activity->customcertid] = format_string($activity->coursename) . ' - ' .
            format_string($activity->activityname) . ' (' . $activity->pending . ')';
    }
    $select = new single_select(new moodle_url('/mod/customcert/element/tte/sign.php'),
        'customcertid', $options, $filter ?? 0, [0 => get_string('signingallactivities', 'customcertelement_tte')]);
    $select->set_label(get_string('signingfilter', 'customcertelement_tte'));
    echo $OUTPUT->render($select);
}

if (!$items) {
    echo $OUTPUT->notification(get_string('signingnothingtosign', 'customcertelement_tte'), 'info');
    echo $OUTPUT->footer();
    exit;
}

// Said before anything starts, not after: a tab closed halfway leaves the signed ones
// signed and the rest in the queue, and the official has to know that is the deal.
echo $OUTPUT->notification(get_string('signingkeeptabopen', 'customcertelement_tte'), 'warning');

// Said where the official will look for the button that does not work. The form's
// submit control ships disabled and only the module enables it, so without JavaScript
// nothing can be posted from here at all - which is deliberate, because a passphrase
// in a request body this page has no use for is a secret in a place a web server's
// log, a proxy or a crash handler can keep outside Moodle's reach.
echo html_writer::tag('noscript',
    html_writer::div(get_string('signingneedsjs', 'customcertelement_tte'), 'alert alert-warning'));

// The field is rendered empty, and it is emptied again by the module the moment it has
// read it. It is never given a value by this file.
$mform->display();

echo html_writer::div(
    html_writer::tag('strong', '', ['id' => 'tte-signing-progress']) . ' ' .
    html_writer::tag('span', '', ['id' => 'tte-signing-status']),
    'alert alert-info', ['id' => 'tte-signing-panel', 'role' => 'status', 'aria-live' => 'polite']);
echo html_writer::tag('ul', '', ['id' => 'tte-signing-results', 'class' => 'list-unstyled']);

echo $OUTPUT->footer();
