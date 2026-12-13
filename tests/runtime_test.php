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
 * Tests of the configuration checks: services that are not set up, dependent plugins, web analytics settings.
 *
 * @package    local_privacyscanner
 * @category   test
 * @author     Andreas Koch (info@andreas-koch.de)
 * @copyright  2026 Andreas Koch (info@andreas-koch.de)
 * @license    https://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 * @covers     \local_privacyscanner\runtime
 * @covers     \local_privacyscanner\scanner::propagate
 * @covers     \local_privacyscanner\course_scanner::transfer_status
 */
final class runtime_test extends \advanced_testcase {
    /**
     * Details with one data flow to an address.
     *
     * @param string $cat Recipient category.
     * @param string $use Usage.
     * @return array
     */
    protected function details(string $cat = 'unknown', string $use = 'server'): array {
        return ['findings' => [
            ['c' => 'domain_unknown', 's' => status::WARN, 'a' => 'flow',
                'p' => ['domain' => 'api.example-vendor.com', 'cat' => $cat, 'use' => $use, 'count' => 1]],
            ['c' => 'undeclared_tables', 's' => status::WARN, 'a' => 'privacy'],
        ], 'settings' => []];
    }

    /**
     * Component info.
     *
     * @param string $component
     * @param string $source
     * @return array
     */
    protected function c(string $component, string $source = 'addon'): array {
        [$type, $name] = \core_component::normalize_component($component);
        return ['component' => $component, 'type' => $type, 'name' => $name, 'source' => $source, 'enabled' => 1,
            'dir' => null];
    }

    /**
     * The AI manager with a tenant restriction that admits nobody is not in operation.
     */
    public function test_ai_manager_tenants(): void {
        $this->resetAfterTest();
        $d = $this->details();
        set_config('restricttenants', 1, 'local_ai_manager');
        set_config('allowedtenants', '', 'local_ai_manager');
        runtime::apply($this->c('local_ai_manager'), $d, []);
        $this->assertSame('inactive', $d['runtime']['state']);
        $this->assertSame('aitenants', $d['runtime']['reason']);
        $this->assertSame(1, $d['findings'][0]['x']);
        // Documentation findings remain.
        $this->assertArrayNotHasKey('x', $d['findings'][1]);
        $this->assertSame(['privacystatus' => status::WARN, 'flowstatus' => status::OK], scanner::statuses($d));

        // One allowed tenant: the AI tools can be used.
        set_config('allowedtenants', "school1\n", 'local_ai_manager');
        $d = $this->details();
        runtime::apply($this->c('local_ai_manager'), $d, []);
        $this->assertNotSame('inactive', $d['runtime']['state']);
        $this->assertArrayNotHasKey('x', $d['findings'][0]);
    }

    /**
     * Subplugins and plugins that require a plugin which is not in operation inherit its state.
     */
    public function test_propagate(): void {
        $this->resetAfterTest();
        $parent = $this->details();
        runtime::rule_out($parent, 'disabled');
        $parent['runtime'] = ['state' => 'inactive', 'reason' => 'disabled'];
        $parent['reach'] = ['reach' => 1.0, 'basis' => 'active', 'count' => 0, 'total' => 0];
        $child = $this->details();
        $child['runtime'] = ['state' => 'unknown', 'reason' => ''];
        $child['reach'] = ['reach' => 1.0, 'basis' => 'active', 'count' => 0, 'total' => 0];
        $items = [
            'mod_assign' => ['c' => $this->c('mod_assign', 'standard'), 'res' => [], 'd' => $parent],
            'assignsubmission_file' => ['c' => $this->c('assignsubmission_file', 'standard'), 'res' => [], 'd' => $child],
        ];
        scanner::propagate($items);
        $d = $items['assignsubmission_file']['d'];
        $this->assertSame('inactive', $d['runtime']['state']);
        $this->assertSame('mod_assign', $d['runtime']['component']);
        $this->assertSame(1, $d['findings'][0]['x']);
        $info = array_values(array_filter($d['findings'], fn($f) => $f['c'] === 'runtime_inactive'));
        $this->assertSame(['reason' => 'parentinactive', 'a' => 'mod_assign'], $info[0]['p']);
        $this->assertSame(status::OK, $items['assignsubmission_file']['res']['flowstatus']);
        // The text names the parent plugin.
        $this->assertStringContainsString('mod_assign', report::finding_text($info[0]));
    }

    /**
     * Tracking addresses of a component whose web analytics settings are empty are only potential.
     */
    public function test_tracking_off(): void {
        $this->resetAfterTest();
        $d = $this->details('tracking', 'script');
        $d['findings'][0]['c'] = 'domain_critical';
        $d['findings'][0]['s'] = status::CRIT;
        set_config('googleanalytics', '', 'theme_boost');
        runtime::apply($this->c('theme_boost', 'standard'), $d, []);
        $this->assertSame(1, $d['findings'][0]['x']);
        $this->assertContains('runtime_trackingoff', array_column($d['findings'], 'c'));

        // With an analytics ID the tracking counts.
        set_config('googleanalytics', 'G-12345', 'theme_boost');
        $d = $this->details('tracking', 'script');
        runtime::apply($this->c('theme_boost', 'standard'), $d, []);
        $this->assertArrayNotHasKey('x', $d['findings'][0]);
        // Without analytics settings nothing is ruled out.
        $d = $this->details('tracking', 'script');
        runtime::apply($this->c('local_doesnotexist'), $d, []);
        $this->assertArrayNotHasKey('x', $d['findings'][0]);
    }

    /**
     * Connections of known plugins without their own credentials are only potential.
     */
    public function test_gated_connection(): void {
        $this->resetAfterTest();
        $d = $this->details('cloud', 'personal');
        $d['findings'][0]['p']['domain'] = 'graph.microsoft.com';
        set_config('msteams_client_id', '', 'exacomp');
        runtime::apply($this->c('block_exacomp'), $d, []);
        $this->assertSame(1, $d['findings'][0]['x']);
        $gated = array_values(array_filter($d['findings'], fn($f) => $f['c'] === 'runtime_gated'));
        $this->assertSame('msteams', $gated[0]['p']);
        $this->assertStringContainsString('Microsoft Teams', report::finding_text($gated[0]));

        set_config('msteams_client_id', 'abc', 'exacomp');
        $d = $this->details('cloud', 'personal');
        $d['findings'][0]['p']['domain'] = 'graph.microsoft.com';
        runtime::apply($this->c('block_exacomp'), $d, []);
        $this->assertArrayNotHasKey('x', $d['findings'][0]);
    }

    /**
     * Requests of the server weigh less, except for recipients whose purpose is the content.
     */
    public function test_server_usage(): void {
        $this->assertEqualsWithDelta(0.45, risk::usage('server', 'unknown'), 0.001);
        $this->assertEqualsWithDelta(0.9, risk::usage('server', 'ai'), 0.001);
        $unknown = ['c' => 'domain_unknown', 's' => status::WARN, 'p' => ['cat' => 'unknown', 'use' => 'server']];
        $this->assertSame(status::WARN, risk::status(risk::parts($unknown)['raw']));
        $ai = ['c' => 'domain_critical', 's' => status::CRIT, 'p' => ['cat' => 'ai', 'use' => 'server']];
        $this->assertSame(status::CRIT, risk::status(risk::parts($ai)['raw']));
        $this->assertSame('send', risk::parts($ai)['use']);
    }

    /**
     * Only verified transfers of an additional activity are passed on to the courses using it.
     */
    public function test_transfer_status(): void {
        $reference = ['c' => 'domain_unknown', 's' => status::WARN, 'a' => 'flow',
            'p' => ['domain' => 'momentjs.com', 'cat' => 'unknown', 'use' => 'reference']];
        $outgoing = ['c' => 'p_outgoing', 's' => status::WARN, 'a' => 'flow', 'p' => []];
        $this->assertSame(status::OK, course_scanner::transfer_status([$reference, $outgoing]));
        $embed = ['c' => 'domain_moderate', 's' => status::WARN, 'a' => 'flow',
            'p' => ['domain' => 'youtube.com', 'cat' => 'video', 'use' => 'embed']];
        $this->assertSame(status::WARN, course_scanner::transfer_status([$reference, $embed]));
        $declared = ['c' => 'external_declared', 's' => status::WARN, 'a' => 'flow', 'p' => []];
        $this->assertSame(status::WARN, course_scanner::transfer_status([$declared]));
        // Ruled out by the configuration: not passed on.
        $embed['x'] = 1;
        $this->assertSame(status::OK, course_scanner::transfer_status([$embed]));
    }
}
