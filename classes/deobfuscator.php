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
 * Deep scan: decodes hidden strings in source code and reports the external addresses they contain.
 *
 * Only literal values are decoded (nothing is executed): base64_decode()/atob(), gzinflate(base64_decode()),
 * str_rot13(), strrev(), hex/octal escape sequences, chr()/String.fromCharCode() chains and string literals that are
 * concatenated so that an address only appears after joining them.
 *
 * @package    local_privacyscanner
 * @author     Andreas Koch (info@andreas-koch.de)
 * @copyright  2026 Andreas Koch (info@andreas-koch.de)
 * @license    https://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */
class deobfuscator {
    /** @var int Max. decoded entries per component. */
    public const MAXENTRIES = 50;

    /**
     * Collect external addresses hidden in a source file.
     *
     * @param string $code Raw source.
     * @param string $rel Relative file name.
     * @param array $out Results by reference: list of ['host', 'method', 'file', 'line', 'excerpt'].
     */
    public static function collect(string $code, string $rel, array &$out): void {
        foreach (self::decode_all($code) as [$method, $offset, $text]) {
            if (count($out) >= self::MAXENTRIES) {
                return;
            }
            foreach (self::hosts($text) as $host) {
                $out[] = [
                    'host' => $host,
                    'method' => $method,
                    'file' => $rel,
                    'line' => substr_count($code, "\n", 0, $offset) + 1,
                    'excerpt' => \core_text::substr(preg_replace('/\s+/', ' ', $text), 0, 120),
                ];
            }
        }
    }

    /**
     * Decode all hidden strings of a source.
     *
     * @param string $code
     * @return array of [method, offset, decoded text]
     */
    public static function decode_all(string $code): array {
        $found = [];
        $lit = '(?:\'([^\'\\\\]*(?:\\\\.[^\'\\\\]*)*)\'|"([^"\\\\]*(?:\\\\.[^"\\\\]*)*)")';
        $calls = [
            'base64' => '~\b(?:base64_decode|atob)\s*\(\s*' . $lit . '~',
            'rot13' => '~\bstr_rot13\s*\(\s*' . $lit . '~',
            'strrev' => '~\bstrrev\s*\(\s*' . $lit . '~',
        ];
        foreach ($calls as $method => $regex) {
            if (!preg_match_all($regex, $code, $m, PREG_SET_ORDER | PREG_OFFSET_CAPTURE)) {
                continue;
            }
            foreach ($m as $hit) {
                $value = ($hit[1][0] ?? '') !== '' ? $hit[1][0] : ($hit[2][0] ?? '');
                $decoded = self::decode($method, $value);
                if ($decoded !== '') {
                    $found[] = [$method, $hit[0][1], $decoded];
                }
            }
        }
        // Hex and octal escape sequences, e.g. "\x68\x74\x74\x70".
        if (preg_match_all('~(?:\\\\x[0-9a-fA-F]{2}|\\\\[0-7]{3}){6,}~', $code, $m, PREG_OFFSET_CAPTURE)) {
            foreach ($m[0] as [$seq, $offset]) {
                $found[] = ['escape', $offset, stripcslashes($seq)];
            }
        }
        // Character codes: chr(104).chr(116)… or String.fromCharCode(104, 116, …).
        if (preg_match_all('~(?:\bchr\s*\(\s*\d{2,3}\s*\)\s*\.?\s*){6,}~i', $code, $m, PREG_OFFSET_CAPTURE)) {
            foreach ($m[0] as [$seq, $offset]) {
                preg_match_all('~\d{2,3}~', $seq, $nums);
                $found[] = ['charcode', $offset, implode('', array_map('chr', array_map('intval', $nums[0])))];
            }
        }
        if (preg_match_all('~String\.fromCharCode\s*\(([\d\s,]{12,})\)~', $code, $m, PREG_SET_ORDER | PREG_OFFSET_CAPTURE)) {
            foreach ($m as $hit) {
                preg_match_all('~\d+~', $hit[1][0], $nums);
                $found[] = ['charcode', $hit[0][1], implode('', array_map(function ($n) {
                    return chr((int)$n % 256);
                }, $nums[0]))];
            }
        }
        // Concatenated literals: 'https:' . '//' . 'example' . '.com' (PHP) or '…' + '…' (JavaScript).
        $part = '(?:\'[^\'\\\\\n]{0,200}\'|"[^"\\\\\n]{0,200}")';
        if (preg_match_all('~' . $part . '(?:\s*[.+]\s*' . $part . ')+~', $code, $m, PREG_OFFSET_CAPTURE)) {
            foreach ($m[0] as [$expr, $offset]) {
                preg_match_all('~' . $part . '~', $expr, $parts);
                $pieces = array_map(function ($p) {
                    return substr($p, 1, -1);
                }, $parts[0]);
                $joined = implode('', $pieces);
                // Only relevant if no single piece already contains the address.
                $whole = self::hosts($joined);
                $single = [];
                foreach ($pieces as $piece) {
                    $single = array_merge($single, self::hosts($piece));
                }
                if (array_diff($whole, $single)) {
                    $found[] = ['concat', $offset, $joined];
                }
            }
        }
        return $found;
    }

    /**
     * Decode one literal.
     *
     * @param string $method base64|rot13|strrev
     * @param string $value
     * @return string Decoded text or '' if not decodable.
     */
    public static function decode(string $method, string $value): string {
        switch ($method) {
            case 'base64':
                if (strlen($value) < 12 || !preg_match('~^[A-Za-z0-9+/=_-]+$~', $value)) {
                    return '';
                }
                $text = base64_decode(strtr($value, '-_', '+/'), true);
                if ($text === false) {
                    return '';
                }
                $inflated = @gzinflate($text);
                if ($inflated !== false) {
                    $text = $inflated;
                }
                return $text;
            case 'rot13':
                return str_rot13($value);
            case 'strrev':
                return strrev($value);
        }
        return '';
    }

    /**
     * External host names in a text (with scheme or protocol-relative).
     *
     * @param string $text
     * @return string[]
     */
    public static function hosts(string $text): array {
        if (!preg_match_all('~(?:(?:https?|wss?|ftps?):)?//([a-z0-9][a-z0-9.-]*\.[a-z]{2,24})(?![a-z0-9.-])~i', $text, $m)) {
            return [];
        }
        $hosts = [];
        foreach ($m[1] as $host) {
            $host = strtolower($host);
            if (rules::plausible_host($host)) {
                $hosts[$host] = true;
            }
        }
        return array_keys($hosts);
    }
}
