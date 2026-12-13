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
 * Tests of the code scanner: usage detection and rating of a fixture plugin.
 *
 * @package    local_privacyscanner
 * @category   test
 * @author     Andreas Koch (info@andreas-koch.de)
 * @copyright  2026 Andreas Koch (info@andreas-koch.de)
 * @license    https://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 * @covers     \local_privacyscanner\scanner
 */
#[\PHPUnit\Framework\Attributes\CoversClass(\local_privacyscanner\scanner::class)]
final class scanner_test extends \advanced_testcase {
    /**
     * Reset static caches that outlive the test.
     */
    protected function tearDown(): void {
        rules::reset_caches();
        parent::tearDown();
    }

    /**
     * Usage of an address in a piece of code.
     *
     * @param string $code Code with the marker HOST where the host name stands.
     * @param string $kind php|js|css|markup
     * @return string
     */
    protected function usage(string $code, string $kind): string {
        $code = str_replace('HOST', 'example-vendor.com', $code);
        $offset = strpos($code, 'example-vendor.com');
        $context = ['lines' => explode("\n", $code), 'ranges' => $kind === 'php' ? scanner::php_function_ranges($code) : []];
        return scanner::usage_at($code, $offset, $kind, $context);
    }

    /**
     * Data provider for {@see test_usage_at}.
     *
     * @return array
     */
    public static function usage_provider(): array {
        return [
            'link' => ['<a href="https://HOST/x">x</a>', 'markup', 'link'],
            'html_writer link' => ["<?php\necho html_writer::link('https://HOST/', 'x');", 'php', 'link'],
            'script tag' => ['<script src="https://HOST/a.js"></script>', 'markup', 'script'],
            'image' => ['<img src="https://HOST/a.png">', 'markup', 'embed'],
            'tracking pixel with user id' => ['<img src="https://HOST/p.gif?uid={{userid}}">', 'markup', 'personal'],
            'pixel with php user' => ["<?php\necho '<img src=\"https://HOST/p.gif?u=' . \$USER->id . '\">';", 'php', 'personal'],
            'pixel with site data' => ['<img src="https://HOST/p.gif?page={{pageurl}}&ref=x">', 'markup', 'send'],
            'form' => ['<form action="https://HOST/submit"></form>', 'markup', 'send'],
            'css' => ['body { background: url(https://HOST/bg.png); }', 'css', 'embed'],
            'php request' => ["<?php\nfunction f() {\n  return download_file_content('https://HOST/feed');\n}", 'php', 'server'],
            'php post without user data' => ["<?php\nfunction f() {\n  \$c = new curl();\n  \$c->post('https://HOST/search', " .
                "['q' => 'x']);\n}", 'php', 'server'],
            'language string: plain address' => ["\$string['x'] = 'Mail us or send the file via https://HOST/upload " .
                "including your e-mail address';", 'lang', 'link'],
            'language string: image' => ["\$string['x'] = '<img src=\"https://HOST/p.png\">';", 'lang', 'embed'],
            'minified: address far from the network call' => ["!function(){var l='https://HOST/license';" .
                str_repeat('var a=1;', 400) . "fetch(u);}();", 'js', 'reference'],
            'minified: address next to the network call' => ["!function(){" . str_repeat('var a=1;', 400) .
                "fetch('https://HOST/api');}();", 'js', 'request'],
            'php personal' => ["<?php\nfunction f() {\n  global \$USER;\n  \$c = new curl();\n" .
                "  \$c->post('https://HOST/', ['e' => \$USER->email]);\n}", 'php', 'personal'],
            'php other function' => ["<?php\nfunction a() {\n  return 'https://HOST/';\n}\nfunction b() {\n" .
                "  global \$USER;\n  \$c = new curl();\n  \$c->post('https://other.org/', ['e' => \$USER->email]);\n}",
                'php', 'reference'],
            'plain reference' => ["<?php\n\$url = 'https://HOST/';", 'php', 'reference'],
            'js fetch' => ["fetch('https://HOST/api');", 'js', 'request'],
            'js dynamic script' => ["var s = document.createElement('script');\ns.async = true;\nvar u = 'https://HOST/t.js';\n" .
                "document.head.appendChild(s);", 'js', 'script'],
            'inline script in markup' => ["<script>\nfetch('https://HOST/api');\n</script>", 'markup', 'request'],
        ];
    }

    /**
     * Usage detection.
     *
     * @dataProvider usage_provider
     * @param string $code
     * @param string $kind
     * @param string $expected
     */
    #[\PHPUnit\Framework\Attributes\DataProvider('usage_provider')]
    public function test_usage_at(string $code, string $kind, string $expected): void {
        $this->assertSame($expected, $this->usage($code, $kind));
    }

    /**
     * Line ranges of PHP functions; closures belong to their function.
     */
    public function test_php_function_ranges(): void {
        $code = "<?php\nfunction a() {\n  \$f = function () {\n    return 1;\n  };\n}\n\nclass x {\n" .
            "  abstract public function y();\n  public function z() {\n    return \"{\$a}\";\n  }\n}\n";
        $this->assertSame([[2, 6], [10, 12]], scanner::php_function_ranges($code));
    }

    /**
     * Texts in language files are blanked, line numbers stay the same.
     */
    public function test_blank_php_strings(): void {
        $code = "<?php\n\$string['x'] = 'Uses eval() and\nhttps://example.org';\neval(\$y);\n";
        $blank = scanner::blank_php_strings($code);
        $this->assertSame(substr_count($code, "\n"), substr_count($blank, "\n"));
        $this->assertStringNotContainsString('example.org', $blank);
        $this->assertSame(1, preg_match_all('~eval\(~', $blank));
    }

    /**
     * Data appended to embedded addresses.
     */
    public function test_appended_data(): void {
        $code = '<img src="https://pixel.example-vendor.com/p.gif?x=1"> <a href="?uid={{userid}}">';
        $this->assertSame('embed', scanner::appended_data($code, strpos($code, 'pixel'), 'embed'));
        $code = "\$this->page->requires->js('https://cdn.example-vendor.com/a.js');";
        $this->assertSame('script', scanner::appended_data($code, strpos($code, 'cdn.'), 'script'));
    }

    /**
     * Fixture component entry.
     *
     * @param string $source addon|standard
     * @return array
     */
    protected function fixture(string $source = 'addon'): array {
        global $CFG;
        return [
            'component' => 'local_privacyscannerfixture',
            'type' => 'local',
            'name' => 'privacyscannerfixture',
            'displayname' => 'Fixture',
            'dir' => $CFG->dirroot . '/local/privacyscanner/tests/fixtures/trackerplugin',
            'source' => $source,
            'enabled' => 1,
            'version' => null,
            'release' => null,
        ];
    }

    /**
     * Address findings of a result, by domain.
     *
     * @param array $result
     * @return array domain => finding
     */
    protected function domains(array $result): array {
        $out = [];
        foreach ($result['details']['findings'] as $f) {
            if (isset($f['p']['domain']) && risk::is_address($f)) {
                $out[$f['p']['domain']] = $f;
            }
        }
        return $out;
    }

    /**
     * Rating of a plugin with typical external data flows.
     */
    public function test_analyse_fixture(): void {
        $this->resetAfterTest();
        $result = (new scanner())->analyse($this->fixture());
        $domains = $this->domains($result);

        $expected = [
            'collect.tracking-vendor.com' => 'personal',
            'feeds.newsvendor.com' => 'server',
            'vimeo.com' => 'link',
            'fonts.googleapis.com' => 'embed',
            'googletagmanager.com' => 'script',
            'pixel.stats-vendor.com' => 'personal',
            'cdn.jsdelivr.net' => 'script',
        ];
        foreach ($expected as $domain => $use) {
            $this->assertArrayHasKey($domain, $domains, $domain);
            $this->assertSame($use, $domains[$domain]['p']['use'], $domain);
        }
        // Tracking script (1.0 × 0.7) and personal data to unknown recipients (0.6 × 1.0) are critical.
        $this->assertSame(status::CRIT, $domains['googletagmanager.com']['s']);
        $this->assertSame(status::CRIT, $domains['collect.tracking-vendor.com']['s']);
        // A link to a video service (0.7 × 0.05) is harmless.
        $this->assertSame(status::OK, $domains['vimeo.com']['s']);
        $this->assertSame(status::CRIT, $result['flowstatus']);
        // Locations point to the right lines.
        $this->assertContains(['templates/widget.mustache', 5], $domains['googletagmanager.com']['l']);
    }

    /**
     * Standard plugins are rated one level milder.
     */
    public function test_analyse_standard_is_milder(): void {
        $this->resetAfterTest();
        $scanner = new scanner();
        $scanner->set_deep(true);
        $domains = $this->domains($scanner->analyse($this->fixture('standard')));
        $this->assertSame(status::WARN, $domains['googletagmanager.com']['s']);
    }

    /**
     * Allowed domains count as safe.
     */
    public function test_allowed_domains(): void {
        $this->resetAfterTest();
        set_config('ignoredomains', "googletagmanager.com\ntracking-vendor.com", 'local_privacyscanner');
        rules::reset_caches();
        $result = (new scanner())->analyse($this->fixture());
        $domains = $this->domains($result);
        $this->assertSame('domain_allowed', $domains['googletagmanager.com']['c']);
        $this->assertSame(status::OK, $domains['googletagmanager.com']['s']);
        $this->assertEqualsWithDelta(0.0, risk::weight($domains['googletagmanager.com']), 0.001);
        $this->assertArrayNotHasKey('googletagmanager.com', $result['details']['domains']);
        $this->assertArrayHasKey('googletagmanager.com', $result['details']['allowed']);
        $this->assertArrayHasKey('collect.tracking-vendor.com', $result['details']['allowed']);
        // Still critical because of the tracking pixel with user id.
        $this->assertSame(status::CRIT, $domains['pixel.stats-vendor.com']['s']);
    }

    /**
     * The plugin itself is rated harmless with a score of 100 in a full scan, and the website configuration is part of it.
     */
    public function test_full_run(): void {
        global $DB;
        $this->resetAfterTest();
        $this->setAdminUser();
        $scanid = (new scanner())->run(null, 2);
        $scan = $DB->get_record('local_privacyscanner_scan', ['id' => $scanid], '*', MUST_EXIST);
        $this->assertGreaterThan(0, $scan->timefinished);
        $own = $DB->get_record(
            'local_privacyscanner_result',
            ['scanid' => $scanid, 'component' => 'local_privacyscanner'],
            '*',
            MUST_EXIST
        );
        $this->assertEquals(status::OK, $own->privacystatus);
        $this->assertEquals(status::OK, $own->flowstatus);
        $this->assertEquals(100, $own->score);
        $this->assertTrue($DB->record_exists('local_privacyscanner_result', ['scanid' => $scanid,
            'component' => config_scanner::COMPONENT]));
        // A summary can be built from it.
        $summary = summary::from_scan($scan);
        $this->assertGreaterThan(0, $summary['total']['count'] ?? count($summary));
    }
}
