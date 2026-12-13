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
 * Test fixture: plugin code with typical external data flows (never executed, only scanned).
 *
 * @package    local_privacyscanner
 * @author     Andreas Koch (info@andreas-koch.de)
 * @copyright  2026 Andreas Koch (info@andreas-koch.de)
 * @license    https://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */

/**
 * Sends user data to an external service.
 */
function fixture_send_user() {
    global $USER;
    $c = new curl();
    $c->post('https://collect.tracking-vendor.com/v1', ['email' => $USER->email]);
}

/**
 * Fetches a feed without user data.
 */
function fixture_fetch_feed() {
    return download_file_content('https://feeds.newsvendor.com/rss.xml');
}

/**
 * Plain link.
 *
 * @return string
 */
function fixture_link() {
    return html_writer::link('https://www.vimeo.com/channels', 'Videos');
}
