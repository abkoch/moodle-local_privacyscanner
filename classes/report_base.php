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

namespace local_privacyscanner;

/**
 * Common base of all exportable reports.
 *
 * @package    local_privacyscanner
 * @author     Andreas Koch (info@andreas-koch.de)
 * @copyright  2026 Andreas Koch (info@andreas-koch.de)
 * @license    https://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */
abstract class report_base {
    /** @var string[] Report types. */
    public const TYPES = ['compact', 'detailed', 'findings', 'summary'];

    /** @var \stdClass Scan record. */
    public $scan;
    /** @var \stdClass[] Result records (with decoded ->d). */
    public $results = [];
    /** @var string Report type. */
    public $type = 'compact';
    /** @var array Summary. */
    public $summary;
    /** @var bool Single item report. */
    public $single = false;

    /**
     * Title of the report.
     *
     * @return string
     */
    abstract public function title(): string;

    /**
     * Format independent document blocks.
     *
     * @return array
     */
    abstract public function blocks(): array;

    /**
     * Rows for tabular formats.
     *
     * @return array [head => string[], rows => array]
     */
    abstract public function rows(): array;

    /**
     * Structured data for JSON export.
     *
     * @return array
     */
    abstract public function data(): array;

    /** @var int Version of the JSON report format (increase on incompatible changes). */
    public const SCHEMAVERSION = 1;

    /**
     * Common metadata of machine-readable reports (JSON), so that reports of several Moodle sites can be collected and
     * processed together.
     *
     * @param string $kind system|course
     * @return array
     */
    public static function meta(string $kind): array {
        global $CFG, $SITE;
        $info = \core_plugin_manager::instance()->get_plugin_info('local_privacyscanner');
        return [
            'schema' => 'local_privacyscanner_report',
            'schemaversion' => self::SCHEMAVERSION,
            'kind' => $kind,
            'generated' => date('c'),
            'generator' => 'local_privacyscanner',
            'pluginversion' => $info ? (string)$info->versiondisk : '',
            'pluginrelease' => $info ? (string)$info->release : '',
            'site' => $CFG->wwwroot,
            'sitename' => format_string($SITE->fullname),
            'siteidentifier' => get_site_identifier(),
            'moodlerelease' => $CFG->release,
            'disclaimer' => get_string('disclaimer_overview', 'local_privacyscanner'),
        ];
    }

    /**
     * Name of the main worksheet in spreadsheet exports.
     *
     * @return string
     */
    public function sheetname(): string {
        return get_string('components', 'local_privacyscanner');
    }

    /**
     * File name without extension.
     *
     * @return string
     */
    abstract public function filename_stub(): string;
}
