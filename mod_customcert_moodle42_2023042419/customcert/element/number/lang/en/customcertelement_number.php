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
 * Strings for the number element.
 *
 * @package    customcertelement_number
 * @license    http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */

$string['couldnotallocatenumber'] = 'Could not settle on a certificate number: too many certificates were numbered at the same moment. Please try again.';
$string['digits'] = 'Digits';
$string['digits_help'] = 'The smallest number of digits to print. With 3 digits the number 1 is printed as 001. Numbers that outgrow this are printed in full rather than cut short, so 1000 stays 1000.';
$string['direction'] = 'Direction';
$string['direction_help'] = 'Whether each certificate takes the next number up from the one before it, or the next number down.';
$string['directiondecrement'] = 'Decrement';
$string['directionincrement'] = 'Increment';
$string['invaliddigits'] = 'The number of digits must be between 0 and 18.';
$string['pluginname'] = 'Number';
$string['privacy:metadata'] = 'The number element records which number each issued certificate was printed with. The record is keyed to the certificate issue rather than to a user, and is removed together with the element.';
$string['startfrom'] = 'Start from';
$string['startfrom_help'] = 'The number given to the first certificate issued from this activity. Later certificates count up or down from it, depending on the direction.';
