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
 * Aggregation of course scan results.
 *
 * The score of all courses is the expected protection of a person (see score): for every person who used at least one
 * course in the reference period, the weakest of these courses counts; the score is the average over these people.
 * Courses nobody used in the period (old or hidden courses) do not change it. Without person data (no course accesses
 * and no active enrolments) the average over the visible courses is used.
 *
 * @package    local_privacyscanner
 * @author     Andreas Koch (info@andreas-koch.de)
 * @copyright  2026 Andreas Koch (info@andreas-koch.de)
 * @license    https://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */
class course_summary {
    /**
     * Empty counter bucket.
     *
     * @return array
     */
    protected static function bucket(): array {
        return ['count' => 0, 'flow' => [0, 0, 0], 'access' => [0, 0, 0], 'overall' => [0, 0, 0], 'flowmax' => 0,
            'accessmax' => 0, 'overallmax' => 0, 'participants' => [0, 0, 0], 'persons' => [0, 0, 0], 'risk' => 0.0,
            'findings' => 0];
    }

    /**
     * Empty summary.
     *
     * @return array
     */
    public static function empty(): array {
        return [
            'all' => self::bucket(),
            'visible' => self::bucket(),
            'used' => self::bucket(),
            'critical' => [],
            'hiddencritical' => 0,
            'unusedcritical' => 0,
            'hassystemscan' => false,
            'personbasis' => 'none',
            'score' => 100,
            'area' => ['score' => 100, 'raw' => 100.0, 'cap' => null, 'status' => status::OK],
            'people' => ['total' => 0, 'exposed' => [0, 0, 0], 'basis' => 'courses'],
            'items' => [],
        ];
    }

    /**
     * Add a result record.
     *
     * @param array $s
     * @param \stdClass $rec
     */
    public static function add(array &$s, \stdClass $rec): void {
        $f = status::clamp($rec->flowstatus);
        $a = status::clamp($rec->privacystatus ?? 0);
        $o = max($f, $a);
        $visible = (int)$rec->visible === 1;
        $used = (int)($rec->persons ?? 0) > 0;
        $buckets = ['all'];
        if ($visible) {
            $buckets[] = 'visible';
        }
        if ($used) {
            $buckets[] = 'used';
        }
        foreach ($buckets as $b) {
            $s[$b]['count']++;
            $s[$b]['risk'] = round($s[$b]['risk'] + (float)($rec->risk ?? 0), 2);
            $s[$b]['findings'] += (int)($rec->findingscount ?? 0);
            $s[$b]['flow'][$f]++;
            $s[$b]['access'][$a]++;
            $s[$b]['overall'][$o]++;
            $s[$b]['participants'][$o] += (int)$rec->participants;
            $s[$b]['persons'][$o] += (int)($rec->persons ?? 0);
            $s[$b]['flowmax'] = max($s[$b]['flowmax'], $f);
            $s[$b]['accessmax'] = max($s[$b]['accessmax'], $a);
            $s[$b]['overallmax'] = max($s[$b]['overallmax'], $o);
        }
        if ($o === status::CRIT) {
            if ($used) {
                $s['critical'][] = (int)$rec->courseid;
            } else if ($visible) {
                $s['unusedcritical']++;
            } else {
                $s['hiddencritical']++;
            }
        }
        $s['items'][(int)$rec->courseid] = [max(0, min(100, (int)($rec->score ?? 100))), $o, $visible];
    }

    /**
     * Finish: compute the score of all courses (expected protection of a person).
     *
     * @param array $s
     * @param \stdClass $scan Scan record (reference time).
     */
    public static function finish(array &$s, \stdClass $scan): void {
        global $DB;
        $items = $s['items'];
        unset($s['items']);
        $since = reach::since((int)$scan->timestarted);
        [$sql, $params, $basis] = reach::relation_sql($since);
        $people = ['total' => 0, 'exposed' => [0, 0, 0], 'basis' => $basis];
        $sum = 0;
        $worst = status::OK;
        if ($sql !== '') {
            $current = null;
            $min = null;
            $minstatus = status::OK;
            $flush = function () use (&$min, &$minstatus, &$people, &$sum, &$worst) {
                if ($min !== null) {
                    $people['total']++;
                    $people['exposed'][$minstatus]++;
                    $sum += $min;
                    $worst = max($worst, $minstatus);
                }
            };
            $rs = $DB->get_recordset_sql($sql, $params);
            foreach ($rs as $r) {
                if ($r->userid !== $current) {
                    $flush();
                    $current = $r->userid;
                    $min = null;
                    $minstatus = status::OK;
                }
                $item = $items[(int)$r->courseid] ?? null;
                if ($item === null) {
                    continue;
                }
                if ($min === null || $item[0] < $min) {
                    $min = $item[0];
                }
                $minstatus = max($minstatus, $item[1]);
            }
            $rs->close();
            $flush();
        }
        if ($people['total'] > 0) {
            $expected = $sum / $people['total'] / 100;
        } else {
            // No person data: average over the visible courses.
            $people['basis'] = 'courses';
            $count = 0;
            foreach ($items as [$score, $st, $visible]) {
                if ($visible) {
                    $sum += $score;
                    $count++;
                    $worst = max($worst, $st);
                }
            }
            $expected = $count ? $sum / $count / 100 : 1.0;
        }
        $s['people'] = $people;
        $s['area'] = score::area($expected, $worst);
        $s['score'] = $s['area']['score'];
    }

    /**
     * Summary of a course scan with the current manual ratings applied (adds the keys flow and overall).
     *
     * The result is cached per scan and state of the manual ratings: the per-person aggregation reads all course
     * accesses of the reference period.
     *
     * @param \stdClass $scan
     * @return array
     */
    public static function live(\stdClass $scan): array {
        global $DB;
        $key = 'c' . (int)$scan->id . '_' . overrides::revision('course');
        $cache = \cache::make('local_privacyscanner', 'summaries');
        $s = $cache->get($key);
        if (is_array($s)) {
            return $s;
        }
        $stored = self::from_scan($scan);
        $s = self::empty();
        $s['hassystemscan'] = $stored['hassystemscan'];
        $s['personbasis'] = $stored['personbasis'];
        $rs = $DB->get_recordset(
            'local_privacyscanner_cresult',
            ['scanid' => $scan->id],
            '',
            'id, courseid, visible, participants, persons, privacystatus, flowstatus, risk, findingscount, score'
        );
        foreach ($rs as $rec) {
            overrides::apply('course', $rec);
            unset($rec->d);
            self::add($s, $rec);
        }
        $rs->close();
        self::finish($s, $scan);
        $s['flow'] = $s['area']['status'];
        $s['overall'] = $s['area']['status'];
        $cache->set($key, $s);
        return $s;
    }

    /**
     * Decode the summary of a course scan record.
     *
     * @param \stdClass $scan
     * @return array
     */
    public static function from_scan(\stdClass $scan): array {
        $s = json_decode((string)$scan->summary, true);
        return is_array($s) ? array_replace_recursive(self::empty(), $s) : self::empty();
    }
}
