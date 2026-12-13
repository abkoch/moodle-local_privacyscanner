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
 * Tests of the decoder for hidden addresses.
 *
 * @package    local_privacyscanner
 * @category   test
 * @author     Andreas Koch (info@andreas-koch.de)
 * @copyright  2026 Andreas Koch (info@andreas-koch.de)
 * @license    https://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 * @covers     \local_privacyscanner\deobfuscator
 */
#[\PHPUnit\Framework\Attributes\CoversClass(\local_privacyscanner\deobfuscator::class)]
final class deobfuscator_test extends \basic_testcase {
    /**
     * Hosts found by a method.
     *
     * @param string $code
     * @return array method => hosts
     */
    protected function found(string $code): array {
        $out = [];
        deobfuscator::collect($code, 'x.php', $out);
        $result = [];
        foreach ($out as $e) {
            $result[$e['method']][] = $e['host'];
        }
        return $result;
    }

    /**
     * Data provider for {@see test_methods}.
     *
     * @return array
     */
    public static function methods_provider(): array {
        $url = 'https://hidden.example-tracker.com/t.js';
        $chr = implode('.', array_map(function ($c) {
            return 'chr(' . ord($c) . ')';
        }, str_split($url)));
        $hex = implode('', array_map(function ($c) {
            return '\\x' . bin2hex($c);
        }, str_split($url)));
        return [
            'base64' => ["<?php \$u = base64_decode('" . base64_encode($url) . "');", 'base64'],
            'atob' => ["var u = atob('" . base64_encode($url) . "');", 'base64'],
            'gzip base64' => ["<?php eval(gzinflate(base64_decode('" . base64_encode(gzdeflate($url)) . "')));", 'base64'],
            'rot13' => ["<?php \$u = str_rot13('" . str_rot13($url) . "');", 'rot13'],
            'strrev' => ["<?php \$u = strrev('" . strrev($url) . "');", 'strrev'],
            'chr' => ["<?php \$u = $chr;", 'charcode'],
            'fromCharCode' => [
                'var u = String.fromCharCode(' . implode(', ', array_map('ord', str_split($url))) . ');',
                'charcode',
            ],
            'hex' => ["<?php \$u = \"$hex\";", 'escape'],
            'concat php' => ["<?php \$u = 'https:' . '//hidden.' . 'example-tracker' . '.com/t.js';", 'concat'],
            'concat js' => ["var u = 'https://hidden.' + 'example-tracker.com';", 'concat'],
        ];
    }

    /**
     * Each method reveals the hidden host.
     *
     * @dataProvider methods_provider
     * @param string $code
     * @param string $method
     */
    #[\PHPUnit\Framework\Attributes\DataProvider('methods_provider')]
    public function test_methods(string $code, string $method): void {
        $found = $this->found($code);
        $this->assertArrayHasKey($method, $found);
        $this->assertContains('hidden.example-tracker.com', $found[$method]);
    }

    /**
     * Ordinary code produces nothing.
     */
    public function test_no_false_positives(): void {
        $code = "<?php\n\$a = 'Hello ' . 'world';\n\$u = 'https://example.org/' . \$path;\n" .
            "\$b = base64_decode(\$data);\n\$c = strrev('olleh');\n";
        $this->assertSame([], $this->found($code));
        $this->assertSame('', deobfuscator::decode('base64', 'short'));
        $this->assertSame('', deobfuscator::decode('base64', 'not base64 !!!!'));
    }

    /**
     * Host extraction.
     */
    public function test_hosts(): void {
        $this->assertSame(
            ['a.example.com', 'b.example.net'],
            deobfuscator::hosts('see https://a.example.com/x and //B.example.net and https://a.example.com')
        );
    }
}
