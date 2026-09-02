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
 * Settings for the TTE (electronic signature) element, shared by every
 * TTE element on every certificate template on this site.
 *
 * @package    customcertelement_tte
 * @license    http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */

defined('MOODLE_INTERNAL') || die;

$settings->add(new admin_setting_heading('customcertelement_tte/apisettingsheading',
    get_string('apisettingsheading', 'customcertelement_tte'),
    get_string('apisettingsheading_desc', 'customcertelement_tte')));

$settings->add(new admin_setting_configtext('customcertelement_tte/apiurl',
    get_string('apiurl', 'customcertelement_tte'),
    get_string('apiurl_desc', 'customcertelement_tte'), '', PARAM_URL));

$settings->add(new admin_setting_configtext('customcertelement_tte/apiusername',
    get_string('apiusername', 'customcertelement_tte'),
    get_string('apiusername_desc', 'customcertelement_tte'), '', PARAM_TEXT));

$settings->add(new admin_setting_configpasswordunmask('customcertelement_tte/apipassword',
    get_string('apipassword', 'customcertelement_tte'),
    get_string('apipassword_desc', 'customcertelement_tte'), ''));

$settings->add(new admin_setting_configtext('customcertelement_tte/passphrasevaliditydays',
    get_string('passphrasevaliditydays', 'customcertelement_tte'),
    get_string('passphrasevaliditydays_desc', 'customcertelement_tte'), 90, PARAM_INT));

$settings->add(new admin_setting_configtext('customcertelement_tte/tokenexpirydays',
    get_string('tokenexpirydays', 'customcertelement_tte'),
    get_string('tokenexpirydays_desc', 'customcertelement_tte'), 7, PARAM_INT));
