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
 * Tests of the check of the website configuration.
 *
 * @package    local_privacyscanner
 * @category   test
 * @author     Andreas Koch (info@andreas-koch.de)
 * @copyright  2026 Andreas Koch (info@andreas-koch.de)
 * @license    https://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 * @covers     \local_privacyscanner\config_scanner
 */
#[\PHPUnit\Framework\Attributes\CoversClass(\local_privacyscanner\config_scanner::class)]
final class config_scanner_test extends \advanced_testcase {
    /**
     * Reset static caches that outlive the test.
     */
    protected function tearDown(): void {
        rules::reset_caches();
        parent::tearDown();
    }

    /**
     * Address findings by domain.
     *
     * @return array
     */
    protected function domains(): array {
        $out = [];
        foreach ((new config_scanner())->analyse()['details']['findings'] as $f) {
            if (isset($f['p']['domain'])) {
                $out[$f['p']['domain']] = $f;
            }
        }
        return $out;
    }

    /**
     * A clean site has no findings.
     */
    public function test_clean_site(): void {
        $this->resetAfterTest();
        set_config('enablegravatar', 0);
        $result = (new config_scanner())->analyse();
        $this->assertSame(status::OK, $result['flowstatus']);
        $this->assertNotEmpty($result['details']['checked']);
    }

    /**
     * External scripts, fonts and menu links in the configuration.
     */
    public function test_additionalhtml_theme_menu(): void {
        $this->resetAfterTest();
        set_config('additionalhtmlhead', '<script async src="https://www.googletagmanager.com/gtag/js?id=G-X"></script>');
        set_config('additionalhtmlfooter', '<img src="https://pixel.stats-vendor.com/p.gif" alt="">');
        set_config('custommenuitems', "Videos|https://vimeo.com/channels");
        set_config('scss', "@import url('https://fonts.googleapis.com/css2?family=Roboto');", 'theme_boost');
        set_config('enablegravatar', 1);
        $domains = $this->domains();
        $this->assertSame('script', $domains['googletagmanager.com']['p']['use']);
        $this->assertSame(status::CRIT, $domains['googletagmanager.com']['s']);
        $this->assertSame('embed', $domains['pixel.stats-vendor.com']['p']['use']);
        $this->assertSame('link', $domains['vimeo.com']['p']['use']);
        $this->assertSame(status::OK, $domains['vimeo.com']['s']);
        $this->assertArrayHasKey('fonts.googleapis.com', $domains);
        $this->assertSame('config_gravatar', $domains['gravatar.com']['c']);
        // Location is stored as string id and link to the setting.
        $this->assertSame('config_setting', $domains['googletagmanager.com']['l'][0][0]);
    }

    /**
     * Allowed domains in the configuration.
     */
    public function test_allowed(): void {
        $this->resetAfterTest();
        set_config('enablegravatar', 0);
        set_config('ignoredomains', 'googletagmanager.com', 'local_privacyscanner');
        rules::reset_caches();
        set_config('additionalhtmlhead', '<script src="https://www.googletagmanager.com/gtag/js"></script>');
        $result = (new config_scanner())->analyse();
        $this->assertSame(status::OK, $result['flowstatus']);
        $this->assertArrayHasKey('googletagmanager.com', $result['details']['allowed']);
    }
}
