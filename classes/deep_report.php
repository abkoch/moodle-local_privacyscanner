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
 * Report blocks of a deep scan result.
 *
 * @package    local_privacyscanner
 * @author     Andreas Koch (info@andreas-koch.de)
 * @copyright  2026 Andreas Koch (info@andreas-koch.de)
 * @license    https://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */
class deep_report {
    /**
     * Blocks for exporter::blocks_html().
     *
     * @param \stdClass $deep Record of local_privacyscanner_deep.
     * @return array
     */
    public static function blocks(\stdClass $deep): array {
        global $DB;
        $d = json_decode((string)$deep->details, true) ?: [];
        $sim = $d['simulation'] ?? [];
        $b = [];
        $user = $deep->userid ? $DB->get_record('user', ['id' => $deep->userid]) : null;
        $dbok = !in_array(false, $sim['dbcheck'] ?? [], true);
        $rows = [
            [report::str('deep_date'), userdate($deep->timestarted) . ($user ? ' – ' . fullname($user) : '')],
            [report::str('deep_files'), report::str('deep_files_value', (object)[
                'normal' => (int)($d['normal']['files'] ?? 0),
                'deep' => (int)($d['deep']['files'] ?? 0),
            ])],
            [report::str('deep_result'), (int)$deep->findingscount ?
                ['t' => report::str('deep_result_found', (int)$deep->findingscount), 's' => (int)$deep->status] :
                ['t' => report::str('deep_result_none'), 's' => 0]],
            [report::str('deep_simulation'), report::str('deep_sim_' . ($sim['status'] ?? 'skipped')) .
                (!empty($sim['reason']) ? ' (' . self::reason((string)$sim['reason']) . ')' : '')],
        ];
        if (($sim['status'] ?? '') !== 'skipped' && !empty($sim['dbcheck'])) {
            $rows[] = [report::str('deep_dbcheck'), $dbok ? ['t' => report::str('deep_dbcheck_ok'), 's' => 0] :
                ['t' => report::str('deep_dbcheck_changed', implode(', ', array_keys(array_filter($sim['dbcheck'], function ($v) {
                    return !$v;
                })))), 's' => 1]];
        }
        $b[] = ['type' => 'kv', 'rows' => $rows];

        $rows = [];
        foreach ($d['findings'] ?? [] as $f) {
            $sev = $f['s'] > 0 ? report::cell('flow', (int)$f['s']) : ['t' => report::str('sev_info'), 's' => -1];
            $rows[] = [$sev, report::risk_cell($f), report::finding_text($f), report::locations($f, 5)];
        }
        $b[] = ['type' => 'h3', 'text' => report::str('deep_findings'), 'level' => 4];
        $b[] = $rows ? ['type' => 'table', 'head' => [report::str('col_severity'), report::str('col_riskweight'),
            report::str('col_finding'), report::str('col_locations')], 'rows' => $rows, 'small' => true] :
            ['type' => 'note', 'text' => report::str('deep_nofindings')];

        if (($sim['status'] ?? '') !== 'skipped') {
            $b[] = ['type' => 'h3', 'text' => report::str('deep_simtitle'), 'level' => 4];
            $b[] = ['type' => 'note', 'text' => report::str('deep_executed', implode(', ', $sim['executed'] ?? []))];
            $rows = [];
            foreach ($sim['roles'] ?? [] as $role => $info) {
                $hosts = array_keys($info['hosts'] ?? []);
                $rows[] = [
                    report::str('sim_role_' . $role),
                    display_size((int)($info['bytes'] ?? 0)),
                    $hosts ? implode(', ', $hosts) : '–',
                    $info['errors'] ? implode("\n", array_map(function ($e) {
                        return \core_text::substr($e, 0, 200);
                    }, $info['errors'])) : '–',
                ];
            }
            if ($rows) {
                $b[] = ['type' => 'table', 'head' => [report::str('deep_col_role'), report::str('deep_col_output'),
                    report::str('deep_col_hosts'), report::str('deep_col_errors')], 'rows' => $rows, 'small' => true];
            }
        }
        $b[] = ['type' => 'note', 'text' => report::str('deep_notscored')];
        return $b;
    }

    /**
     * Readable reason why the simulation was skipped or failed.
     *
     * @param string $reason
     * @return string
     */
    protected static function reason(string $reason): string {
        if (in_array($reason, ['nooutput', 'transaction', 'transactionlost'], true)) {
            return report::str('deep_reason_' . $reason);
        }
        return \core_text::substr($reason, 0, 200);
    }
}
