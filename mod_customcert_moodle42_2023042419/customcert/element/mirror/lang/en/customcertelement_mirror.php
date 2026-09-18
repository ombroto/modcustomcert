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
 * Strings for the mirror element.
 *
 * @package    customcertelement_mirror
 * @license    http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */

$string['nosources'] = 'There is nothing to mirror yet. Add the element you want to repeat first, then come back and choose it here.';
$string['pluginname'] = 'Repeat another element';
$string['privacy:metadata'] = 'The mirror element stores only which element it repeats. It holds no personal data of its own, and the element it repeats answers for whatever it shows.';
$string['sourceelement'] = 'Element to repeat';
$string['sourceelement_help'] = 'The element from this certificate to show again here. It keeps its own font, colour and content, and takes only its position and size from this element. Mirrors are not listed, so one cannot repeat another.';
$string['sourcelabel'] = 'Page {$a->page} - {$a->name}';
$string['sourcemissing'] = 'The element this was repeating no longer exists on this certificate, so nothing will be printed here. Choose another element, or delete this one.';
$string['tteqrnote'] = 'A repeated electronic signature is printed as a QR code leading to the same verification page. It is a picture of that link, not a second signature.';
