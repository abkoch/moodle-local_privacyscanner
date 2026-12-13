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
 * Status constants and helpers (traffic light).
 *
 * @package    local_privacyscanner
 * @author     Andreas Koch (info@andreas-koch.de)
 * @copyright  2026 Andreas Koch (info@andreas-koch.de)
 * @license    https://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */
class status {
    /** @var int Unbedenklich / keine externen Datenflüsse. */
    public const OK = 0;
    /** @var int Potenziell kritisch / externe Datenflüsse, wohl unkritisch. */
    public const WARN = 1;
    /** @var int Kritisch. */
    public const CRIT = 2;

    /** @var string[] Colours per status (green, orange, red). */
    public const COLORS = ['#1e7e34', '#e67e00', '#c0392b'];

    /** @var string[] Light background colours per status. */
    public const LIGHT = ['#d4edda', '#ffe5c2', '#f8d7da'];

    /**
     * Normalise a status value.
     *
     * @param mixed $s
     * @return int
     */
    public static function clamp($s): int {
        return max(self::OK, min(self::CRIT, (int)$s));
    }

    /**
     * Label for the privacy status.
     *
     * @param int $s
     * @return string
     */
    public static function privacy_label(int $s): string {
        return get_string('privacy_' . self::clamp($s), 'local_privacyscanner');
    }

    /**
     * Label for the external data flow status.
     *
     * @param int $s
     * @return string
     */
    public static function flow_label(int $s): string {
        return get_string('flow_' . self::clamp($s), 'local_privacyscanner');
    }

    /**
     * Label for the overall status.
     *
     * @param int $s
     * @return string
     */
    public static function overall_label(int $s): string {
        return get_string('overall_' . self::clamp($s), 'local_privacyscanner');
    }

    /**
     * Label by kind.
     *
     * @param string $kind privacy|flow|overall
     * @param int $s
     * @return string
     */
    public static function label(string $kind, int $s): string {
        switch ($kind) {
            case 'flow':
                return self::flow_label($s);
            case 'overall':
                return self::overall_label($s);
            default:
                return self::privacy_label($s);
        }
    }

    /**
     * Colour for a status.
     *
     * @param int $s
     * @return string
     */
    public static function color(int $s): string {
        return self::COLORS[self::clamp($s)];
    }

    /**
     * Light colour for a status.
     *
     * @param int $s
     * @return string
     */
    public static function light(int $s): string {
        return self::LIGHT[self::clamp($s)];
    }

    /**
     * HTML badge for the web UI.
     *
     * @param string $kind
     * @param int $s
     * @return string
     */
    public static function badge(string $kind, int $s): string {
        $s = self::clamp($s);
        return \html_writer::span(
            s(self::label($kind, $s)),
            'local-privacyscanner-badge local-privacyscanner-status-' . $s,
            ['title' => get_string('col_' . ($kind === 'overall' ? 'overall' : $kind), 'local_privacyscanner') . ': ' .
            self::label($kind, $s)]
        );
    }
}
