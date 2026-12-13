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
 * Tests of the automation API, the CLI-independent report generation and the web service functions.
 *
 * @package    local_privacyscanner
 * @category   test
 * @author     Andreas Koch (info@andreas-koch.de)
 * @copyright  2026 Andreas Koch (info@andreas-koch.de)
 * @license    https://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 * @covers     \local_privacyscanner\api
 * @covers     \local_privacyscanner\exporter
 * @covers     \local_privacyscanner\external\get_scans
 * @covers     \local_privacyscanner\external\get_report
 * @covers     \local_privacyscanner\external\start_scan
 */
#[\PHPUnit\Framework\Attributes\CoversClass(\local_privacyscanner\api::class)]
#[\PHPUnit\Framework\Attributes\CoversClass(\local_privacyscanner\exporter::class)]
#[\PHPUnit\Framework\Attributes\CoversClass(\local_privacyscanner\external\get_scans::class)]
#[\PHPUnit\Framework\Attributes\CoversClass(\local_privacyscanner\external\get_report::class)]
#[\PHPUnit\Framework\Attributes\CoversClass(\local_privacyscanner\external\start_scan::class)]
final class api_test extends \advanced_testcase {
    /**
     * Run one scan.
     *
     * @return int
     */
    protected function scan(): int {
        $this->resetAfterTest();
        $this->setAdminUser();
        return api::run_scan('system', 2);
    }

    /**
     * Scan list and JSON report.
     */
    public function test_list_and_json_report(): void {
        $scanid = $this->scan();
        $this->assertSame($scanid, api::latest_scan('system'));
        $list = api::list_scans('system');
        $this->assertSame($scanid, $list[0]['id']);
        $this->assertGreaterThan(0, $list[0]['entries']);
        $this->assertGreaterThanOrEqual(0, $list[0]['score']);
        $this->assertLessThanOrEqual(100, $list[0]['score']);

        $report = api::report('system', 0, 'detailed', 'json');
        $this->assertSame($scanid, $report['scanid']);
        $data = json_decode($report['content'], true);
        $this->assertSame('local_privacyscanner_report', $data['schema']);
        $this->assertSame(report_base::SCHEMAVERSION, $data['schemaversion']);
        $this->assertSame('system', $data['kind']);
        $this->assertSame(get_site_identifier(), $data['siteidentifier']);
        $this->assertSame($scanid, $data['scan']['id']);
        $this->assertNotEmpty($data['components']);
    }

    /**
     * All formats of the API can be generated.
     */
    public function test_formats(): void {
        $this->scan();
        foreach (exporter::APIFORMATS as $format) {
            $report = api::report('system', 0, 'compact', $format, ['addonsonly' => true]);
            $this->assertNotEmpty($report['content'], $format);
            $this->assertStringEndsWith('.' . $format, $report['filename']);
        }
        $this->assertStringStartsWith('%PDF', api::report('system', 0, 'summary', 'pdf')['content']);
        $this->assertStringStartsWith('PK', api::report('system', 0, 'findings', 'docx')['content']);
    }

    /**
     * Invalid parameters.
     */
    public function test_invalid(): void {
        $this->scan();
        try {
            api::report('system', 0, 'compact', 'pptx');
            $this->fail('pptx accepted');
        } catch (\invalid_parameter_exception $e) {
            $this->assertStringContainsString('format', $e->getMessage());
        }
        $this->expectException(\invalid_parameter_exception::class);
        api::report('nonsense');
    }

    /**
     * No scan yet.
     */
    public function test_no_scan(): void {
        $this->resetAfterTest();
        $this->expectException(\moodle_exception::class);
        api::report('system');
    }

    /**
     * Course scans need the PRO licence.
     */
    public function test_course_requires_pro(): void {
        $this->resetAfterTest();
        license::reset_cache();
        $this->expectException(\moodle_exception::class);
        $this->expectExceptionMessage(get_string('prorequired', 'local_privacyscanner'));
        api::list_scans('course');
    }

    /**
     * Queueing creates one ad hoc task only; running it creates a scan.
     */
    public function test_queue(): void {
        $this->resetAfterTest();
        $this->setAdminUser();
        $this->assertFalse(api::is_queued('system'));
        api::queue_scan('system', 2);
        api::queue_scan('system', 2);
        $this->assertTrue(api::is_queued('system'));
        $this->assertCount(1, \core\task\manager::get_adhoc_tasks('\\local_privacyscanner\\task\\run_scan_adhoc'));
        $this->assertSame(0, api::latest_scan('system'));
        ob_start();
        $this->runAdhocTasks('\\local_privacyscanner\\task\\run_scan_adhoc');
        ob_end_clean();
        $this->assertFalse(api::is_queued('system'));
        $this->assertGreaterThan(0, api::latest_scan('system'));
    }

    /**
     * Web service functions: capability check and return values.
     */
    public function test_external(): void {
        $this->scan();
        $result = \core_external\external_api::clean_returnvalue(
            external\get_scans::execute_returns(),
            external\get_scans::execute('system', 5)
        );
        $this->assertCount(1, $result['scans']);

        $result = \core_external\external_api::clean_returnvalue(
            external\get_report::execute_returns(),
            external\get_report::execute('system', 0, 'summary', 'pdf')
        );
        $this->assertSame('base64', $result['encoding']);
        $this->assertStringStartsWith('%PDF', base64_decode($result['content']));

        $result = \core_external\external_api::clean_returnvalue(
            external\start_scan::execute_returns(),
            external\start_scan::execute('system')
        );
        $this->assertTrue($result['queued']);
        $this->assertFalse($result['alreadyqueued']);
        $result = external\start_scan::execute('system');
        $this->assertTrue($result['alreadyqueued']);

        // Users without the capability are rejected.
        $this->setUser($this->getDataGenerator()->create_user());
        $this->expectException(\required_capability_exception::class);
        external\get_scans::execute('system');
    }
}
