<?php
// This file is part of Moodle - https://moodle.org/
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
// along with Moodle.  If not, see <https://www.gnu.org/licenses/>.

/**
 * Admin settings and navigation for local_privacyscanner.
 *
 * @package    local_privacyscanner
 * @author     Andreas Koch (info@andreas-koch.de)
 * @copyright  2026 Andreas Koch (info@andreas-koch.de)
 * @license    https://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */

defined('MOODLE_INTERNAL') || die();

// One entry under Site administration > Plugins: the overview page. The settings are shown as the last tab there.
$ADMIN->add('localplugins', new admin_externalpage(
    'local_privacyscanner',
    new lang_string('pluginname', 'local_privacyscanner'),
    new moodle_url('/local/privacyscanner/index.php'),
    'local/privacyscanner:manage'
));

if ($hassiteconfig) {
    // Hidden page: rendered in the tab "Settings" of the overview (and still found by the admin search).
    $settings = new admin_settingpage(
        'local_privacyscanner_settings',
        new lang_string('settingspage', 'local_privacyscanner'),
        'moodle/site:config',
        true
    );

    if ($ADMIN->fulltree) {
        $settings->add(new admin_setting_heading(
            'local_privacyscanner/proheading',
            get_string('setting_pro', 'local_privacyscanner'),
            get_string('setting_pro_desc', 'local_privacyscanner')
        ));
        $settings->add(new admin_setting_configtextarea(
            'local_privacyscanner/licensekey',
            get_string('licensekey', 'local_privacyscanner'),
            get_string('licensekey_desc', 'local_privacyscanner') . '<br><strong>'
                . \local_privacyscanner\license::status_text() . '</strong>',
            '',
            PARAM_RAW_TRIMMED,
            60,
            4
        ));

        $settings->add(new admin_setting_heading('local_privacyscanner/scanheading', get_string(
            'setting_scan',
            'local_privacyscanner'
        ), ''));
        $settings->add(new admin_setting_configcheckbox(
            'local_privacyscanner/scanstandard',
            get_string('scanstandard', 'local_privacyscanner'),
            get_string('scanstandard_desc', 'local_privacyscanner'),
            1
        ));
        $settings->add(new admin_setting_configtext(
            'local_privacyscanner/maxfiles',
            get_string('maxfiles', 'local_privacyscanner'),
            get_string('maxfiles_desc', 'local_privacyscanner'),
            3000,
            PARAM_INT
        ));
        $settings->add(new admin_setting_configtext(
            'local_privacyscanner/maxfilesize',
            get_string('maxfilesize', 'local_privacyscanner'),
            get_string('maxfilesize_desc', 'local_privacyscanner'),
            1024,
            PARAM_INT
        ));
        $settings->add(new admin_setting_configtext(
            'local_privacyscanner/reachperiod',
            get_string('reachperiod', 'local_privacyscanner'),
            get_string('reachperiod_desc', 'local_privacyscanner'),
            \local_privacyscanner\reach::PERIOD,
            PARAM_INT
        ));
        $settings->add(new admin_setting_configtext(
            'local_privacyscanner/keephistory',
            get_string('keephistory', 'local_privacyscanner'),
            get_string('keephistory_desc', 'local_privacyscanner'),
            20,
            PARAM_INT
        ));

        $settings->add(new admin_setting_heading('local_privacyscanner/courseheading', get_string(
            'setting_course',
            'local_privacyscanner'
        ), ''));
        $settings->add(new admin_setting_configcheckbox(
            'local_privacyscanner/courseusercontent',
            get_string('courseusercontent', 'local_privacyscanner'),
            get_string('courseusercontent_desc', 'local_privacyscanner'),
            1
        ));

        $settings->add(new admin_setting_heading('local_privacyscanner/domainheading', get_string(
            'setting_domains',
            'local_privacyscanner'
        ), ''));
        $settings->add(new admin_setting_configtextarea(
            'local_privacyscanner/ignoredomains',
            get_string('ignoredomains', 'local_privacyscanner'),
            get_string('ignoredomains_desc', 'local_privacyscanner'),
            ''
        ));
        $settings->add(new admin_setting_configtextarea(
            'local_privacyscanner/moderatedomains',
            get_string('moderatedomains', 'local_privacyscanner'),
            get_string('moderatedomains_desc', 'local_privacyscanner'),
            ''
        ));
        $settings->add(new admin_setting_configtextarea(
            'local_privacyscanner/criticaldomains',
            get_string('criticaldomains', 'local_privacyscanner'),
            get_string('criticaldomains_desc', 'local_privacyscanner'),
            ''
        ));

        $settings->add(new admin_setting_heading('local_privacyscanner/exportheading', get_string(
            'setting_export',
            'local_privacyscanner'
        ), ''));
        $settings->add(new admin_setting_configselect(
            'local_privacyscanner/csvdelimiter',
            get_string('csvdelimiter', 'local_privacyscanner'),
            '',
            'semicolon',
            [
                'semicolon' => get_string('csvdelimiter_semicolon', 'local_privacyscanner'),
                'comma' => get_string('csvdelimiter_comma', 'local_privacyscanner'),
            ]
        ));
    }
    $ADMIN->add('localplugins', $settings);
}
