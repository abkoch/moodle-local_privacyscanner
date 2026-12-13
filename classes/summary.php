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
 * Aggregation of scan results into a platform summary.
 *
 * @package    local_privacyscanner
 * @author     Andreas Koch (info@andreas-koch.de)
 * @copyright  2026 Andreas Koch (info@andreas-koch.de)
 * @license    https://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */
class summary {
    /**
     * Empty counter bucket.
     *
     * @return array
     */
    protected static function bucket(): array {
        return ['count' => 0, 'privacy' => [0, 0, 0], 'flow' => [0, 0, 0], 'overall' => [0, 0, 0],
            'privacymax' => 0, 'flowmax' => 0, 'risk' => 0.0, 'riskaddon' => 0.0, 'riskstandard' => 0.0, 'findings' => 0];
    }

    /**
     * Empty summary.
     *
     * @return array
     */
    public static function empty(): array {
        return [
            'all' => self::bucket(),
            'active' => self::bucket(),
            'addon' => self::bucket(),
            'addonactive' => self::bucket(),
            'bysource' => ['core' => 0, 'standard' => 0, 'addon' => 0, 'config' => 0],
            'critical' => [],
            'disabledcritical' => 0,
            'potential' => [0, 0, 0],
            'score' => 100,
            'area' => ['score' => 100, 'raw' => 100.0, 'cap' => null, 'status' => status::OK],
            'exposure' => [status::WARN => 0.0, status::CRIT => 0.0],
            'items' => [],
            'reachbasis' => '',
            'persons' => 0,
            'period' => 0,
        ];
    }

    /**
     * Add a result record.
     *
     * @param array $s
     * @param \stdClass $rec
     */
    public static function add(array &$s, \stdClass $rec): void {
        $p = status::clamp($rec->privacystatus);
        $fl = status::clamp($rec->flowstatus);
        $o = max($p, $fl);
        // In effect: reaches people (see reach). Older scans without reach: enabled.
        $enabled = $rec->enabled === null || (int)$rec->enabled === 1;
        $reach = isset($rec->reach) && $rec->reach !== null ? (float)$rec->reach : ($enabled ? 1.0 : 0.0);
        $active = $reach > 0;
        $buckets = ['all'];
        if ($active) {
            $buckets[] = 'active';
        }
        if ($rec->source === 'addon') {
            $buckets[] = 'addon';
            if ($active) {
                $buckets[] = 'addonactive';
            }
        }
        foreach ($buckets as $b) {
            $s[$b]['count']++;
            if ($rec->source === 'addon' || $rec->source === 'config') {
                // Additional plugins and the website configuration are specific to the platform: counted in full.
                $s[$b]['riskaddon'] = round($s[$b]['riskaddon'] + (float)($rec->risk ?? 0), 2);
            } else {
                $s[$b]['riskstandard'] = round($s[$b]['riskstandard'] + (float)($rec->risk ?? 0), 2);
            }
            $s[$b]['risk'] = round($s[$b]['riskaddon'] + score::STANDARD_SHARE * $s[$b]['riskstandard'], 2);
            $s[$b]['findings'] += (int)($rec->findingscount ?? 0);
            $s[$b]['privacy'][$p]++;
            $s[$b]['flow'][$fl]++;
            $s[$b]['overall'][$o]++;
            $s[$b]['privacymax'] = max($s[$b]['privacymax'], $p);
            $s[$b]['flowmax'] = max($s[$b]['flowmax'], $fl);
        }
        $s['bysource'][$rec->source] = ($s['bysource'][$rec->source] ?? 0) + 1;
        [$q, $r] = score::item((string)$rec->source, (int)($rec->score ?? 100), $reach);
        $s['items'][] = [$q, $r, $o, (string)$rec->source];
        if ($o === status::CRIT) {
            if ($active) {
                $s['critical'][] = $rec->component;
            } else {
                $s['disabledcritical']++;
            }
        }
        if (!$active && $o > status::OK) {
            // Only potential: installed, but not in effect at the moment.
            $s['potential'][$o]++;
        }
    }

    /**
     * Finish: compute the score of the platform (expected protection of a person, see score).
     *
     * Also estimates the share of people who encounter at least one potentially critical or critical additional plugin
     * or setting: 1 − product of (1 − reach) over these entries.
     *
     * @param array $s
     */
    public static function finish(array &$s): void {
        $worst = status::OK;
        $none = [status::WARN => 1.0, status::CRIT => 1.0];
        foreach ($s['items'] as [$q, $r, $st, $source]) {
            if ($r > 0) {
                $worst = max($worst, $st);
                // Share of people who encounter such additional plugins or settings (core and standard plugins
                // are rated by their configuration, see the website configuration).
                if (in_array($source, ['core', 'standard'], true)) {
                    continue;
                }
                foreach ([status::WARN, status::CRIT] as $level) {
                    if ($st >= $level) {
                        $none[$level] *= (1 - $r);
                    }
                }
            }
        }
        $s['exposure'] = [status::WARN => round(1 - $none[status::WARN], 4), status::CRIT => round(1 - $none[status::CRIT], 4)];
        $s['area'] = score::area(score::expected_weakest($s['items']), $worst);
        $s['score'] = $s['area']['score'];
        unset($s['items']);
    }

    /** @var array Cache of live summaries. */
    protected static $live = [];

    /**
     * Summary of a scan with the current manual ratings applied.
     *
     * Adds the keys privacy, flow and overall (worst effective status of active components).
     *
     * @param \stdClass $scan
     * @return array
     */
    public static function live(\stdClass $scan): array {
        global $DB;
        if (isset(self::$live[$scan->id])) {
            return self::$live[$scan->id];
        }
        $s = self::empty();
        $rs = $DB->get_recordset(
            'local_privacyscanner_result',
            ['scanid' => $scan->id],
            '',
            'id, component, source, enabled, reach, privacystatus, flowstatus, risk, findingscount, score'
        );
        $stored = self::from_scan($scan);
        foreach (['reachbasis', 'persons', 'period'] as $key) {
            $s[$key] = $stored[$key];
        }
        foreach ($rs as $rec) {
            overrides::apply('system', $rec);
            unset($rec->d);
            self::add($s, $rec);
        }
        $rs->close();
        self::finish($s);
        $s['privacy'] = $s['active']['privacymax'];
        $s['flow'] = $s['active']['flowmax'];
        // The overall status follows the score (relation of the problems to the people who encounter them).
        $s['overall'] = $s['area']['status'];
        self::$live[$scan->id] = $s;
        return $s;
    }

    /**
     * Reset the cache of live summaries.
     */
    public static function reset_cache(): void {
        self::$live = [];
    }

    /**
     * Decode the summary of a scan record.
     *
     * @param \stdClass $scan
     * @return array
     */
    public static function from_scan(\stdClass $scan): array {
        $s = json_decode((string)$scan->summary, true);
        return is_array($s) ? array_replace_recursive(self::empty(), $s) : self::empty();
    }
}
