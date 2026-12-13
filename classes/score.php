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
 * Privacy score (0–100) of a component, a course and of the platform areas.
 *
 * Entry (component or course): the score lies in the range of its traffic light (red 0–49, orange 50–89, green 100);
 * within the range it falls with the risk load L, the sum of the risk weights (0–1) of all counting findings:
 * score = lower limit + width / (1 + L).
 *
 * Area (all components, all courses): expected protection of a person – for every person the weakest entry he or she
 * encounters counts ("weakest link"), the area score is the average over all people.
 * - Courses: exact per person, from the course accesses in the reference period (see reach).
 * - Components: from their reach r (share of people who encounter them): sorted from weakest to strongest,
 *   E = sum of q(k) × r(k) × product of (1 − r(j)) over the weaker entries j, plus the probability of encountering none
 *   of them (then 1). q = entry score / 100. Core components and standard plugins count with STANDARD_SHARE of their
 *   deficit 1 − q: what they actually transfer depends on the configuration, which is rated in the website
 *   configuration.
 * Unproblematic or unused entries therefore do not dilute a problem many people encounter, and a problem few people
 * encounter does not dominate the result. As long as a critical entry with reach exists, the area score is at most
 * 89 (not green); with orange entries at most 99.
 *
 * Not counted are information findings, green findings, findings that are inactive because of the configuration and
 * findings or entries manually rated as unproblematic.
 *
 * @package    local_privacyscanner
 * @author     Andreas Koch (info@andreas-koch.de)
 * @copyright  2026 Andreas Koch (info@andreas-koch.de)
 * @license    https://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */
class score {
    /** @var float Factor on the deficit (1 − q) of core components and standard plugins in the area score. */
    public const STANDARD_SHARE = 0.1;

    /** @var int[] Highest area score while entries of this traffic light with reach exist. */
    public const CAPS = [status::CRIT => 89, status::WARN => 99, status::OK => 100];

    /** @var int[][] Score range per traffic light: [lower limit, width]. */
    public const RANGES = [
        status::OK => [100, 0],
        status::WARN => [50, 39],
        status::CRIT => [0, 49],
    ];

    /**
     * Compute a score.
     *
     * @param int $status Effective traffic light (worst rating).
     * @param float $load Risk load (sum of the risk weights of the counting findings).
     * @return int
     */
    public static function compute(int $status, float $load): int {
        [$low, $width] = self::RANGES[status::clamp($status)];
        if ($width === 0) {
            return $low;
        }
        return (int)floor($low + $width / (1 + max(0.0, $load)));
    }

    /**
     * Calculation of a score as text, e.g. "= 50 + 39 / (1 + 0.45) = 76".
     *
     * @param int $status Traffic light.
     * @param float $load Risk load.
     * @param int $score
     * @return string
     */
    public static function formula(int $status, float $load, int $score): string {
        [$low, $width] = self::RANGES[status::clamp($status)];
        if ($width === 0) {
            return get_string('formula_none', 'local_privacyscanner');
        }
        return get_string('formula', 'local_privacyscanner', [
            'low' => $low, 'width' => $width, 'load' => risk::format($load), 'score' => $score,
        ]);
    }

    /**
     * Entry as it counts in the area score: [q, reach].
     *
     * Core components and standard plugins count with STANDARD_SHARE of their deficit (1 − q): what they actually
     * transfer depends on the configuration, which is rated in the website configuration; their code is reviewed and
     * documented by Moodle HQ.
     *
     * @param string $source core|standard|addon|config
     * @param int $score Entry score 0–100.
     * @param float $reach 0–1
     * @return float[] [q, reach]
     */
    public static function item(string $source, int $score, float $reach): array {
        $q = max(0, min(100, $score)) / 100;
        if (in_array($source, ['core', 'standard'], true)) {
            $q = 1 - self::STANDARD_SHARE * (1 - $q);
        }
        return [$q, max(0.0, min(1.0, $reach))];
    }

    /**
     * Expected value of the weakest entry a person encounters.
     *
     * @param array $items List of [q (0–1), reach (0–1)].
     * @return float 0–1
     */
    public static function expected_weakest(array $items): float {
        usort($items, function ($a, $b) {
            return $a[0] <=> $b[0];
        });
        $none = 1.0;
        $sum = 0.0;
        foreach ($items as [$q, $r]) {
            if ($r <= 0) {
                continue;
            }
            $sum += $q * $r * $none;
            $none *= (1 - $r);
        }
        return $sum + $none;
    }

    /**
     * Area score from the expected protection and the worst traffic light of the entries with reach.
     *
     * @param float $expected 0–1
     * @param int $worst
     * @return array ['score' => int, 'raw' => float (0–100, one decimal), 'cap' => int|null, 'status' => int]
     */
    public static function area(float $expected, int $worst): array {
        $raw = round(max(0.0, min(1.0, $expected)) * 100, 1);
        $score = (int)floor($raw + 1e-9);
        $cap = self::CAPS[status::clamp($worst)];
        $capped = $score > $cap;
        $score = min($score, $cap);
        return ['score' => $score, 'raw' => $raw, 'cap' => $capped ? $cap : null, 'status' => self::status($score)];
    }

    /**
     * Calculation of an area score as text.
     *
     * @param array $sum System or course summary.
     * @param string $kind system|course
     * @return string
     */
    public static function area_formula(array $sum, string $kind): string {
        $area = $sum['area'];
        $a = (object)[
            'raw' => format_float((float)$area['raw'], 1),
            'score' => (int)$area['score'],
            'days' => reach::period_days(),
            'persons' => (int)($kind === 'course' ? ($sum['people']['total'] ?? 0) : ($sum['persons'] ?? 0)),
            'share' => format_float(self::STANDARD_SHARE, 1),
        ];
        if ($kind === 'course') {
            $text = get_string(($sum['people']['basis'] ?? 'courses') === 'courses' ? 'areaformula_coursesfallback' :
                'areaformula_course_' . $sum['people']['basis'], 'local_privacyscanner', $a);
        } else {
            $text = get_string('areaformula_system', 'local_privacyscanner', $a);
        }
        if (!empty($area['cap'])) {
            $text .= ' ' . get_string('areaformula_cap', 'local_privacyscanner', (object)['cap' => $area['cap']]);
        }
        return $text;
    }

    /**
     * Status (traffic light) of a score.
     *
     * @param int $score
     * @return int
     */
    public static function status(int $score): int {
        if ($score < 50) {
            return status::CRIT;
        }
        return $score < 90 ? status::WARN : status::OK;
    }

    /**
     * HTML badge of a score.
     *
     * @param int $score
     * @return string
     */
    public static function badge(int $score): string {
        return \html_writer::span(
            (string)$score,
            'local-privacyscanner-score-badge local-privacyscanner-status-' . self::status($score),
            ['title' => get_string('col_score', 'local_privacyscanner') . ': ' . $score]
        );
    }

    /**
     * Recompute the stored risk loads, finding counts and scores of all system and course scan results
     * (after an update of the rating rules).
     */
    public static function recompute_all(): void {
        global $DB;
        \core_php_time_limit::raise();
        $tables = [
            'local_privacyscanner_result' => 'id, privacystatus, flowstatus, details',
            'local_privacyscanner_cresult' => 'id, privacystatus, flowstatus, details',
        ];
        foreach ($tables as $table => $fields) {
            $rs = $DB->get_recordset($table, null, '', $fields);
            foreach ($rs as $rec) {
                $details = json_decode((string)$rec->details, true) ?: [];
                $findings = $details['findings'] ?? [];
                $load = risk::load($findings);
                $DB->update_record($table, (object)[
                    'id' => $rec->id,
                    'risk' => $load,
                    'findingscount' => risk::count($findings),
                    'score' => self::compute(max((int)($rec->privacystatus ?? 0), (int)$rec->flowstatus), $load),
                ]);
            }
            $rs->close();
        }
    }
}
