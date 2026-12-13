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
 * Builds format independent report content (blocks / rows) from scan results.
 *
 * Block types: h1, h2, h3, p, note, kv, table, list, pagebreak.
 * Table cells are strings or ['t' => text, 's' => status].
 *
 * @package    local_privacyscanner
 * @author     Andreas Koch (info@andreas-koch.de)
 * @copyright  2026 Andreas Koch (info@andreas-koch.de)
 * @license    https://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */
class report extends report_base {
    /**
     * Load a report.
     *
     * @param int $scanid
     * @param string $type
     * @param array $opts addonsonly, activeonly, resultid
     * @return report
     */
    public static function load(int $scanid, string $type = 'compact', array $opts = []): report {
        global $DB;
        $r = new self();
        $r->scan = $DB->get_record('local_privacyscanner_scan', ['id' => $scanid], '*', MUST_EXIST);
        $r->type = in_array($type, self::TYPES, true) ? $type : 'compact';
        $r->summary = summary::live($r->scan);
        $conditions = ['scanid' => $scanid];
        if (!empty($opts['resultid'])) {
            $conditions['id'] = (int)$opts['resultid'];
            $r->single = true;
        }
        $records = $DB->get_records('local_privacyscanner_result', $conditions);
        foreach ($records as $rec) {
            if (!empty($opts['addonsonly']) && $rec->source !== 'addon') {
                continue;
            }
            if (!empty($opts['activeonly']) && $rec->enabled !== null && (int)$rec->enabled === 0) {
                continue;
            }
            $rec->d = json_decode((string)$rec->details, true) ?: [];
            unset($rec->details);
            overrides::apply('system', $rec);
            if ($r->type === 'findings' && !$r->single && $rec->privacystatus == 0 && $rec->flowstatus == 0) {
                continue;
            }
            $r->results[] = $rec;
        }
        usort($r->results, function ($a, $b) {
            $sa = ['config' => 0, 'addon' => 1, 'standard' => 2, 'core' => 3];
            return [max($b->privacystatus, $b->flowstatus), $sa[$a->source] ?? 3, $a->component] <=>
                [max($a->privacystatus, $a->flowstatus), $sa[$b->source] ?? 3, $b->component];
        });
        return $r;
    }

    /**
     * Resolve a language string id of a component if it exists.
     *
     * @param string $id
     * @param string $component
     * @return string
     */
    public static function cstr(string $id, string $component): string {
        if ($id === '') {
            return '';
        }
        try {
            if (get_string_manager()->string_exists($id, $component)) {
                return get_string($id, $component);
            }
        } catch (\Throwable $e) {
            return $id;
        }
        return $id;
    }

    /**
     * Local string helper.
     *
     * @param string $id
     * @param mixed $a
     * @return string
     */
    public static function str(string $id, $a = null): string {
        return get_string($id, 'local_privacyscanner', $a);
    }

    /**
     * Human readable text for a finding.
     *
     * @param array $f
     * @return string
     */
    public static function finding_text(array $f): string {
        $text = self::finding_text_plain($f);
        return empty($f['g']) ? $text : $text . ' ' . self::str('f_grouped');
    }

    /**
     * Human readable text for a finding without notes.
     *
     * @param array $f
     * @return string
     */
    protected static function finding_text_plain(array $f): string {
        $code = $f['c'];
        $p = $f['p'] ?? null;
        $sm = get_string_manager();
        if ($code === 'runtime_inactive') {
            // Reason code, or ['reason' => code, 'a' => component] for reasons naming a parent or required plugin.
            $reason = is_array($p) ? self::str('runtime_' . ($p['reason'] ?? ''), $p['a'] ?? '') : self::str('runtime_' . $p);
            return self::str('f_runtime_inactive', $reason);
        }
        if ($code === 'runtime_gated') {
            return self::str('f_runtime_gated', self::str('gated_' . $p));
        }
        if ($code === 'known_service') {
            $kb = $sm->string_exists('kb_' . $p, 'local_privacyscanner') ? get_string('kb_' . $p, 'local_privacyscanner') : '';
            return self::str('f_known_service', $kb);
        }
        if (is_array($p)) {
            if (isset($p['cat'])) {
                $p['catname'] = $sm->string_exists('cat_' . $p['cat'], 'local_privacyscanner') ?
                    get_string('cat_' . $p['cat'], 'local_privacyscanner') : $p['cat'];
            }
            if (strpos($code, 'domain_') === 0 || isset($p['use'])) {
                $p['usename'] = self::str('use_' . ($p['use'] ?? 'unknown'));
            }
            if (isset($p['before'])) {
                $p['beforename'] = self::str('use_' . $p['before']);
            }
            if (isset($p['method'])) {
                $p['methodname'] = self::str('deobf_' . $p['method']);
            }
            if (isset($p['pattern'])) {
                $p['patternname'] = $sm->string_exists('rk_p_' . $p['pattern'], 'local_privacyscanner') ?
                    self::str('rk_p_' . $p['pattern']) : $p['pattern'];
            }
            if (isset($p['roles'])) {
                $p['rolenames'] = implode(', ', array_map(function ($role) {
                    return self::str('sim_role_' . trim($role));
                }, explode(',', $p['roles'])));
            }
            $p = (object)$p;
        }
        if (!$sm->string_exists('f_' . $code, 'local_privacyscanner')) {
            return $code . ($p !== null && !is_object($p) ? ': ' . $p : '');
        }
        return get_string('f_' . $code, 'local_privacyscanner', $p);
    }

    /**
     * Recommendation for a finding (or '').
     *
     * @param array $f
     * @return string
     */
    public static function recommendation(array $f): string {
        if (($f['s'] ?? 0) < 1 || !empty($f['x'])) {
            return '';
        }
        $code = $f['c'];
        if (
            strpos($code, 'p_http') === 0 || strpos($code, 'p_js_') === 0 || strpos($code, 'p_html_') === 0
                || $code === 'p_css_import' || $code === 'p_outgoing'
        ) {
            $code = 'outgoing';
        }
        $sm = get_string_manager();
        return $sm->string_exists('rec_' . $code, 'local_privacyscanner') ? get_string('rec_' . $code, 'local_privacyscanner') : '';
    }

    /**
     * Location list as text.
     *
     * @param array $f
     * @param int $max
     * @return string
     */
    public static function locations(array $f, int $max = 8): string {
        $out = [];
        foreach (array_slice($f['l'] ?? [], 0, $max) as $loc) {
            if (isset($loc[2]) && is_array($loc[2])) {
                $out[] = self::location_label($loc);
            } else {
                $out[] = is_int($loc[1]) ? $loc[0] . ':' . $loc[1] : $loc[0];
            }
        }
        return implode(', ', $out);
    }

    /**
     * Label of a location stored as [string id, url, parameters, line] (website configuration).
     *
     * @param array $loc
     * @return string
     */
    public static function location_label(array $loc): string {
        $label = self::str($loc[0], (object)$loc[2]);
        if (!empty($loc[3])) {
            $label = self::str('config_location_line', (object)['label' => $label, 'line' => (int)$loc[3]]);
        }
        return $label;
    }

    /**
     * Link cell of locations stored as [string id, url, parameters, line].
     *
     * @param array $locations
     * @return array
     */
    public static function location_links(array $locations): array {
        return ['links' => array_map(function ($loc) {
            return [self::location_label($loc), $loc[1]];
        }, $locations)];
    }

    /**
     * Name of the source.
     *
     * @param string $source
     * @return string
     */
    public static function source_name(string $source): string {
        return self::str('source_' . $source);
    }

    /**
     * Enabled state as text.
     *
     * @param mixed $enabled
     * @return string
     */
    public static function enabled_name($enabled): string {
        if ($enabled === null || $enabled === '') {
            return self::str('enabled_na');
        }
        return (int)$enabled ? get_string('yes') : get_string('no');
    }

    /**
     * Plugin type name.
     *
     * @param string $type
     * @return string
     */
    public static function type_name(string $type): string {
        if ($type === 'core') {
            return self::str('type_core');
        }
        try {
            return \core_plugin_manager::instance()->plugintype_name($type);
        } catch (\Throwable $e) {
            return $type;
        }
    }

    /**
     * Privacy API type label.
     *
     * @param string $type
     * @return string
     */
    public static function api_name(string $type): string {
        return self::str('api_' . (in_array($type, ['none', 'null', 'metadata', 'incomplete'], true) ? $type : 'none'));
    }

    /**
     * Score cell (coloured by its band).
     *
     * @param int $score
     * @return array
     */
    public static function score_cell(int $score): array {
        return ['t' => (string)$score, 's' => score::status($score)];
    }

    /**
     * Risk cell of a finding: weight (0–1) and how it was determined.
     *
     * @param array $f
     * @param bool $accepted Manually rated as unproblematic.
     * @return array|string
     */
    public static function risk_cell(array $f, bool $accepted = false) {
        if (($f['a'] ?? '') === 'info') {
            return '–';
        }
        $value = risk::format(risk::weight($f));
        $explain = risk::explain($f);
        if (!risk::counts($f) || $accepted) {
            $reason = !empty($f['x']) ? 'risk_notcounted_inactive' : ($accepted ? 'risk_notcounted_manual' :
                'risk_notcounted_green');
            return ['t' => $value, 's' => -1, 'sub' => $explain . "\n" . self::str($reason)];
        }
        return ['t' => $value, 's' => (int)$f['s'], 'sub' => $explain];
    }

    /**
     * Rows "risk load" and "calculation" of an entry.
     *
     * @param \stdClass $rec Result record with overrides applied.
     * @return array
     */
    public static function score_rows(\stdClass $rec): array {
        $status = max((int)($rec->privacystatus ?? 0), (int)$rec->flowstatus);
        return [
            [self::str('col_risk'), risk::format((float)($rec->risk ?? 0)) . ' (' .
                self::str('riskload_of', (int)($rec->findingscount ?? 0)) . ')'],
            [self::str('scorecalc'), score::formula($status, (float)($rec->risk ?? 0), (int)$rec->score)],
        ];
    }

    /**
     * Reach of a component as text: share of the people who encounter it and its basis.
     *
     * @param \stdClass $rec
     * @return string
     */
    public static function reach_text(\stdClass $rec): string {
        $info = $rec->d['reach'] ?? null;
        $reach = isset($rec->reach) ? (float)$rec->reach : 1.0;
        $text = $reach > 0 ? format_float($reach * 100, 0) . ' %' : self::str('potential_short');
        if (is_array($info) && !empty($info['basis'])) {
            $text .= ' – ' . self::str('reach_' . $info['basis'], (object)[
                'count' => (int)($info['count'] ?? 0),
                'total' => (int)($info['total'] ?? 0),
                'unit' => self::str('reachunit_' . ($info['unit'] ?? 'persons')),
                'share' => format_float(reach::EDITINGSHARE * 100, 0),
            ]);
        }
        if (in_array($rec->source, ['core', 'standard'], true)) {
            $text .= "\n" . self::str('reach_standard', (object)['share' => format_float(score::STANDARD_SHARE, 1)]);
        }
        return $text;
    }

    /**
     * Flow cell including the potential rating if the configuration rules the flows out.
     *
     * @param \stdClass $rec
     * @return array
     */
    public static function flow_cell(\stdClass $rec): array {
        $cell = self::cell('flow', (int)$rec->flowstatus);
        $potential = (int)($rec->d['potential']['flow'] ?? $rec->flowstatus);
        if ($potential > (int)$rec->flowstatus && ($rec->d['runtime']['state'] ?? '') === 'inactive') {
            $cell['t'] .= "\n" . self::str('potentialflow', status::flow_label($potential));
        }
        return $cell;
    }

    /**
     * Text of the manual rating of an entry (entry or partially accepted).
     *
     * @param \stdClass $rec Record after overrides::apply().
     * @return string
     */
    public static function manual_text(\stdClass $rec): string {
        if (!empty($rec->accepted)) {
            return self::str('acceptedmanually');
        }
        return !empty($rec->overridden) ? self::str('acceptedpartially') : '';
    }

    /**
     * Note cell: manual rating and comments of an entry.
     *
     * @param string $kind
     * @param \stdClass $rec
     * @return string
     */
    public static function manual_note(string $kind, \stdClass $rec): string {
        $parts = array_filter(array_merge(
            [self::manual_text($rec)],
            overrides::comments($kind, overrides::item_key($kind, $rec))
        ));
        return implode("\n", $parts);
    }

    /**
     * Status cell.
     *
     * @param string $kind
     * @param int $s
     * @return array
     */
    public static function cell(string $kind, int $s): array {
        return ['t' => status::label($kind, $s), 's' => status::clamp($s)];
    }

    /**
     * File name without extension.
     *
     * @return string
     */
    public function filename_stub(): string {
        global $SITE;
        if ($this->single && $this->results) {
            return 'privacyscanner_' . $this->results[0]->component . '_' . date('Y-m-d_Hi', $this->scan->timestarted);
        }
        return 'privacyscanner_system_' . $SITE->shortname . '_' . date('Y-m-d_Hi', $this->scan->timestarted) . '_' . $this->type;
    }

    /**
     * Title of the report.
     *
     * @return string
     */
    public function title(): string {
        return self::str('report_title_' . $this->type);
    }

    /**
     * Build document blocks.
     *
     * @return array
     */
    public function blocks(): array {
        global $SITE;
        $b = [];
        $sum = $this->summary;
        $overall = (int)$sum['overall'];

        if ($this->single && $this->results) {
            $rec = $this->results[0];
            $b[] = ['type' => 'h1', 'text' => self::str('componentreport', $rec->displayname)];
            $b[] = ['type' => 'kv', 'rows' => [
                [self::str('site'), format_string($SITE->fullname) . ' (' . $this->wwwroot() . ')'],
                [self::str('scandate'), userdate($this->scan->timestarted)],
            ]];
            $b = array_merge($b, $this->component_blocks($rec, true, false));
            $b[] = ['type' => 'note', 'text' => self::str('disclaimer_overview')];
            return $b;
        }

        $b[] = ['type' => 'h1', 'text' => $this->title()];
        $b[] = ['type' => 'kv', 'rows' => [
            [self::str('site'), format_string($SITE->fullname) . ' (' . $this->wwwroot() . ')'],
            [self::str('moodlerelease'), (string)$this->scan->moodlerelease],
            [self::str('scandate'), userdate($this->scan->timestarted)],
            [self::str('generated'), userdate(time())],
            [self::str('overallstatus'), self::cell('overall', $overall)],
            [self::str('col_privacy'), self::cell('privacy', (int)$sum['privacy'])],
            [self::str('col_flow'), self::cell('flow', (int)$sum['flow'])],
            [self::str('score'), ['t' => $sum['score'] . ' %', 's' => $overall]],
            [self::str('scorecalc'), score::area_formula($sum, 'system')],
            [self::str('exposure_critical'), format_float((float)($sum['exposure'][status::CRIT] ?? 0) * 100, 0) . ' %'],
            [self::str('exposure_warn_label'), format_float((float)($sum['exposure'][status::WARN] ?? 0) * 100, 0) . ' %'],
            [self::str('kf_findings'), (string)$sum['active']['findings']],
            [self::str('kf_criticalcomponents'), (string)count($sum['critical'])],
            [self::str('potential_summary'), self::str('potential_desc', (object)[
                'crit' => (int)($sum['potential'][status::CRIT] ?? 0), 'warn' => (int)($sum['potential'][status::WARN] ?? 0)])],
        ]];
        $b[] = ['type' => 'note', 'text' => self::str('disclaimer_overview')];

        // Summary table.
        $b[] = ['type' => 'h2', 'text' => self::str('summary')];
        $rows = [];
        foreach (['all', 'active', 'addon', 'addonactive'] as $bucket) {
            $x = $sum[$bucket];
            $rows[] = [
                self::str('bucket_' . $bucket), (string)$x['count'],
                ['t' => (string)$x['privacy'][0], 's' => 0], ['t' => (string)$x['privacy'][1], 's' => 1],
                ['t' => (string)$x['privacy'][2], 's' => 2],
                ['t' => (string)$x['flow'][0], 's' => 0], ['t' => (string)$x['flow'][1], 's' => 1],
                ['t' => (string)$x['flow'][2], 's' => 2],
            ];
        }
        $b[] = ['type' => 'table', 'head' => [
            '', self::str('count'),
            self::str('col_privacy') . ': ' . status::privacy_label(0), status::privacy_label(1), status::privacy_label(2),
            self::str('col_flow') . ': ' . status::flow_label(0), status::flow_label(1), status::flow_label(2),
        ], 'rows' => $rows];
        $b[] = ['type' => 'note', 'text' => self::str('overall_explanation')];

        if ($this->type === 'summary') {
            return array_merge($b, $this->summary_blocks());
        }

        // Component table.
        $b[] = ['type' => 'h2', 'text' => self::str('components') . ' (' . count($this->results) . ')'];
        $rows = [];
        foreach ($this->results as $rec) {
            $rows[] = [
                $rec->displayname, $rec->component, self::type_name($rec->plugintype), self::source_name($rec->source),
                self::enabled_name($rec->enabled), self::score_cell((int)$rec->score),
                self::cell('privacy', (int)$rec->privacystatus), self::cell('flow', (int)$rec->flowstatus),
                self::manual_note('system', $rec),
            ];
        }
        $b[] = ['type' => 'table', 'head' => [
            self::str('col_name'), self::str('col_component'), self::str('col_type'), self::str('col_source'),
            self::str('col_enabled'), self::str('col_score'), self::str('col_privacy'), self::str('col_flow'),
            self::str('col_note'),
        ], 'rows' => $rows, 'small' => true];

        if ($this->type === 'detailed' || $this->type === 'findings') {
            $b[] = ['type' => 'pagebreak'];
            $b[] = ['type' => 'h2', 'text' => self::str('componentdetails')];
            foreach ($this->results as $rec) {
                $b = array_merge($b, $this->component_blocks($rec, $this->type === 'detailed', $this->type === 'findings'));
            }
        }
        $b[] = ['type' => 'note', 'text' => self::str('disclaimer')];
        return $b;
    }

    /**
     * Management summary blocks.
     *
     * @return array
     */
    protected function summary_blocks(): array {
        $b = [];
        $crit = array_filter($this->results, function ($r) {
            return max($r->privacystatus, $r->flowstatus) == status::CRIT && ($r->enabled === null || (int)$r->enabled === 1);
        });
        $warn = array_filter($this->results, function ($r) {
            return max($r->privacystatus, $r->flowstatus) == status::WARN && ($r->enabled === null || (int)$r->enabled === 1);
        });
        $b[] = ['type' => 'h2', 'text' => self::str('criticalcomponents') . ' (' . count($crit) . ')'];
        if (!$crit) {
            $b[] = ['type' => 'p', 'text' => self::str('nocritical')];
        } else {
            $rows = [];
            foreach ($crit as $rec) {
                $top = [];
                foreach ($rec->d['findings'] ?? [] as $f) {
                    if ($f['s'] == status::CRIT) {
                        $top[] = self::finding_text($f);
                    }
                }
                $rows[] = [$rec->displayname . "\n" . $rec->component, self::cell('privacy', (int)$rec->privacystatus),
                    self::cell('flow', (int)$rec->flowstatus), implode("\n", array_slice(array_unique($top), 0, 4))];
            }
            $b[] = ['type' => 'table', 'head' => [self::str('col_name'), self::str('col_privacy'), self::str('col_flow'),
                self::str('mainfindings')], 'rows' => $rows];
        }
        $b[] = ['type' => 'h2', 'text' => self::str('warncomponents') . ' (' . count($warn) . ')'];
        $items = [];
        foreach ($warn as $rec) {
            $items[] = $rec->displayname . ' (' . $rec->component . ') – ' . status::privacy_label((int)$rec->privacystatus) .
                ' / ' . status::flow_label((int)$rec->flowstatus);
        }
        $b[] = $items ? ['type' => 'list', 'items' => $items] : ['type' => 'p', 'text' => '-'];

        $recs = [];
        foreach (array_merge($crit, $warn) as $rec) {
            foreach ($rec->d['findings'] ?? [] as $f) {
                $text = self::recommendation($f);
                if ($text !== '') {
                    $recs[$text] = ($recs[$text] ?? 0) + 1;
                }
            }
        }
        arsort($recs);
        $b[] = ['type' => 'h2', 'text' => self::str('recommendations')];
        $items = [];
        foreach ($recs as $text => $n) {
            $items[] = $text . ' (' . self::str('affects', $n) . ')';
        }
        $b[] = $items ? ['type' => 'list', 'items' => $items] : ['type' => 'p', 'text' => '-'];
        $b[] = ['type' => 'h2', 'text' => self::str('methodology')];
        $b[] = ['type' => 'p', 'text' => self::str('methodology_text')];
        $b[] = ['type' => 'note', 'text' => self::str('disclaimer')];
        return $b;
    }

    /**
     * Blocks for one component.
     *
     * @param \stdClass $rec
     * @param bool $full Include information findings and technical details.
     * @param bool $issuesonly Only findings with severity > 0.
     * @return array
     */
    public function component_blocks(\stdClass $rec, bool $full = true, bool $issuesonly = false): array {
        if ($rec->source === 'config') {
            return $this->config_blocks($rec, $full, $issuesonly);
        }
        $d = $rec->d;
        $b = [];
        $b[] = ['type' => 'h3', 'text' => $rec->displayname . ' (' . $rec->component . ')'];
        $b[] = ['type' => 'kv', 'rows' => array_merge([
            [self::str('col_score'), self::score_cell((int)$rec->score)]], self::score_rows($rec), [
            [self::str('col_privacy'), self::cell('privacy', (int)$rec->privacystatus)],
            [self::str('col_flow'), self::flow_cell($rec)],
            [self::str('col_reach'), self::reach_text($rec)],
            [self::str('col_type'), self::type_name($rec->plugintype)],
            [self::str('col_source'), self::source_name($rec->source)],
            [self::str('col_enabled'), self::enabled_name($rec->enabled)],
            [self::str('col_version'), trim(($rec->pluginrelease ?? '') . ' (' . ($rec->versiondisk ?? '-') . ')')],
            [self::str('col_path'), (string)$rec->path],
            [self::str('col_api'), self::api_name($rec->privacyapi)],
            [self::str('manualrating'), overrides::cell('system', $rec->component)],
            ])];

        // Findings.
        $rows = [];
        foreach ($d['findings'] ?? [] as $f) {
            if ($issuesonly && $f['s'] < 1) {
                continue;
            }
            if (!$full && $f['a'] === 'info') {
                continue;
            }
            $kind = $f['a'] === 'flow' ? 'flow' : 'privacy';
            $sev = $f['a'] === 'info' ? ['t' => self::str('sev_info'), 's' => -1] : self::cell($kind, (int)$f['s']);
            if (!empty($f['x'])) {
                $sev = ['t' => status::label($kind, (int)$f['s']) . "\n" . self::str('inactive_short'), 's' => -1];
            }
            $manual = $f['a'] === 'info' ? '' : overrides::cell('system', $rec->component, overrides::finding_key($f));
            $risk = self::risk_cell($f, overrides::finding_accepted('system', $rec->component, $f));
            $rows[] = [$sev, $risk, self::str('area_' . $f['a']), self::finding_text($f), self::locations($f), $manual];
        }
        $b[] = ['type' => 'h3', 'text' => self::str('findings'), 'level' => 4];
        $b[] = $rows ? ['type' => 'table', 'head' => [self::str('col_severity'), self::str('col_riskweight'), self::str('col_area'),
            self::str('col_finding'), self::str('col_locations'), self::str('col_manual')], 'rows' => $rows, 'small' => true] :
            ['type' => 'p', 'text' => self::str('nofindings')];

        // Recommendations.
        $recs = [];
        foreach ($d['findings'] ?? [] as $f) {
            $t = self::recommendation($f);
            if ($t !== '') {
                $recs[$t] = true;
            }
        }
        if ($recs) {
            $b[] = ['type' => 'h3', 'text' => self::str('recommendations'), 'level' => 4];
            $b[] = ['type' => 'list', 'items' => array_keys($recs)];
        }

        if ($full) {
            $b = array_merge($b, $this->technical_blocks($rec));
        }
        return $b;
    }

    /**
     * Blocks of the website configuration (content entered by administrators).
     *
     * @param \stdClass $rec
     * @param bool $full
     * @param bool $issuesonly
     * @return array
     */
    protected function config_blocks(\stdClass $rec, bool $full, bool $issuesonly): array {
        $d = $rec->d;
        $b = [];
        $access = $rec->component === access_scanner::COMPONENT;
        $b[] = ['type' => 'h3', 'text' => self::str($access ? 'siteaccess' : 'siteconfig')];
        $b[] = ['type' => 'p', 'text' => self::str($access ? 'siteaccess_desc' : 'siteconfig_desc')];
        $b[] = ['type' => 'kv', 'rows' => array_merge([
            [self::str('col_score'), self::score_cell((int)$rec->score)]], self::score_rows($rec), [
            $access ? [self::str('col_access'), self::cell('privacy', (int)$rec->privacystatus)] :
                [self::str('col_flow'), self::flow_cell($rec)],
            [self::str('col_reach'), self::reach_text($rec)],
            [self::str('col_source'), self::source_name($rec->source)],
            [self::str('manualrating'), overrides::cell('system', $rec->component)],
            ])];
        $rows = [];
        foreach ($d['findings'] ?? [] as $f) {
            if (($issuesonly && $f['s'] < 1) || (!$full && $f['a'] === 'info')) {
                continue;
            }
            $sev = $f['a'] === 'info' ? ['t' => self::str('sev_info'), 's' => -1] :
                self::cell($f['a'] === 'flow' ? 'flow' : 'privacy', (int)$f['s']);
            $manual = $f['a'] === 'info' ? '' : overrides::cell('system', $rec->component, overrides::finding_key($f));
            $risk = self::risk_cell($f, overrides::finding_accepted('system', $rec->component, $f));
            $rows[] = [$sev, $risk, self::finding_text($f), self::location_links(array_slice($f['l'] ?? [], 0, 5)), $manual];
        }
        $b[] = ['type' => 'h3', 'text' => self::str('findings'), 'level' => 4];
        $b[] = $rows ? ['type' => 'table', 'head' => [self::str('col_severity'), self::str('col_riskweight'),
            self::str('col_finding'), self::str('col_locations'), self::str('col_manual')], 'rows' => $rows, 'small' => true] :
            ['type' => 'p', 'text' => self::str('nofindings')];
        $recs = [];
        foreach ($d['findings'] ?? [] as $f) {
            $t = self::recommendation($f);
            if ($t !== '') {
                $recs[$t] = true;
            }
        }
        if ($recs) {
            $b[] = ['type' => 'h3', 'text' => self::str('recommendations'), 'level' => 4];
            $b[] = ['type' => 'list', 'items' => array_keys($recs)];
        }
        if ($full && !empty($d['checked'])) {
            $b[] = ['type' => 'h3', 'text' => self::str('config_checkedtitle'), 'level' => 4];
            $b[] = ['type' => 'p', 'text' => self::str('config_checkedhint')];
            $b[] = ['type' => 'table', 'head' => [self::str('config_col_setting')], 'rows' => array_map(function ($c) {
                return [self::location_links([$c])];
            }, $d['checked']), 'small' => true];
        }
        return $b;
    }

    /**
     * Technical details (Privacy API metadata, tables, domains).
     *
     * @param \stdClass $rec
     * @return array
     */
    protected function technical_blocks(\stdClass $rec): array {
        $d = $rec->d;
        $api = $d['privacyapi'] ?? [];
        $b = [];
        $b[] = ['type' => 'h3', 'text' => self::str('privacyapi'), 'level' => 4];
        $kv = [[self::str('col_api'), self::api_name($api['type'] ?? 'none')]];
        if (!empty($api['class'])) {
            $kv[] = [self::str('providerclass'), $api['class']];
        }
        if (!empty($api['interfaces'])) {
            $kv[] = [self::str('interfaces'), implode(', ', $api['interfaces'])];
        }
        if (!empty($api['nullreason'])) {
            $kv[] = [self::str('nullreason'), self::cstr($api['nullreason'], $rec->component)];
        }
        $b[] = ['type' => 'kv', 'rows' => $kv];

        $meta = [];
        foreach (
            ['tables' => 'meta_table', 'external' => 'meta_external', 'prefs' => 'meta_pref',
                'subsystems' => 'meta_subsystem', 'plugintypes' => 'meta_plugintype'] as $key => $label
        ) {
            foreach ($api[$key] ?? [] as $item) {
                $fields = [];
                foreach ($item['fields'] as $field => $sid) {
                    $fields[] = $field . ': ' . self::cstr($sid, $rec->component);
                }
                $meta[] = [self::str($label), $item['name'], self::cstr($item['summary'], $rec->component),
                    implode("\n", $fields)];
            }
        }
        if ($meta) {
            $b[] = ['type' => 'table', 'head' => [self::str('col_kind'), self::str('col_name'), self::str('col_purpose'),
                self::str('col_fields')], 'rows' => $meta, 'small' => true];
        }

        $tables = array_filter($d['tables'] ?? [], function ($t) {
            return !empty($t['personal']);
        });
        if ($tables) {
            $declared = array_column($api['tables'] ?? [], 'name');
            $b[] = ['type' => 'h3', 'text' => self::str('dbtables'), 'level' => 4];
            $rows = [];
            foreach ($tables as $t) {
                $isdecl = in_array($t['name'], $declared, true);
                $rows[] = [$t['name'], implode(', ', $t['personal']),
                    ['t' => $isdecl ? get_string('yes') : get_string('no'), 's' => $isdecl ? 0 : 1]];
            }
            $b[] = ['type' => 'table', 'head' => [self::str('col_table'), self::str('col_personalfields'),
                self::str('col_declared')], 'rows' => $rows, 'small' => true];
        }

        if (!empty($d['domains']) || !empty($d['allowed'])) {
            $b[] = ['type' => 'h3', 'text' => self::str('domains'), 'level' => 4];
            $rows = [];
            foreach ($d['domains'] as $domain => $info) {
                $cat = get_string_manager()->string_exists('cat_' . $info['cat'], 'local_privacyscanner') ?
                    self::str('cat_' . $info['cat']) : $info['cat'];
                $use = (string)($info['use'] ?? 'unknown');
                $raw = round(risk::recipient((string)$info['cat']) * risk::usage($use, (string)$info['cat']), 2);
                $rows[] = [$domain, $cat, self::str('use_' . $use), ['t' => risk::format($raw), 's' => risk::status($raw)],
                    (string)$info['count'], self::locations(['l' => $info['locations']], 5)];
            }
            $b[] = ['type' => 'table', 'head' => [self::str('col_domain'), self::str('col_domaincategory'), self::str('col_usage'),
                self::str('col_riskweight'), self::str('count'), self::str('col_locations')], 'rows' => $rows, 'small' => true];
            foreach ($d['allowed'] ?? [] as $domain => $info) {
                $rows[] = [$domain, self::str('cat_allowed'), self::str('use_' . ($info['use'] ?? 'unknown')),
                    ['t' => risk::format(0.0), 's' => 0], (string)$info['count'], self::locations(['l' => $info['locations']], 5)];
            }
            $b[] = ['type' => 'note', 'text' => self::str('domains_riskhint')];
        }

        $st = $d['stats'] ?? [];
        $b[] = ['type' => 'note', 'text' => self::str('scanstats', (object)[
            'files' => $st['files'] ?? 0, 'skipped' => $st['skipped'] ?? 0,
            'deep' => !empty($st['deep']) ? get_string('yes') : get_string('no'),
        ])];
        return $b;
    }

    /**
     * Site URL.
     *
     * @return string
     */
    protected function wwwroot(): string {
        global $CFG;
        return $CFG->wwwroot;
    }

    /**
     * Rows for tabular formats.
     *
     * @return array [head => string[], rows => array of cells]
     */
    public function rows(): array {
        $detailed = $this->type !== 'compact';
        $head = [self::str('col_name'), self::str('col_component'), self::str('col_type'), self::str('col_source'),
            self::str('col_enabled'), self::str('col_version'), self::str('col_release'), self::str('col_score'),
            self::str('col_privacy'),
            self::str('col_flow'), self::str('col_api'), self::str('col_personaltables'), self::str('col_domains'),
            self::str('col_findings'), self::str('col_manual'), self::str('col_comment')];
        if ($detailed) {
            $head[] = self::str('col_privacyfindings');
            $head[] = self::str('col_flowfindings');
            $head[] = self::str('col_domainlist');
            $head[] = self::str('recommendations');
        }
        $rows = [];
        foreach ($this->results as $rec) {
            if ($this->type === 'summary' && max($rec->privacystatus, $rec->flowstatus) == 0) {
                continue;
            }
            $row = [$rec->displayname, $rec->component, self::type_name($rec->plugintype), self::source_name($rec->source),
                self::enabled_name($rec->enabled), (string)$rec->versiondisk, (string)$rec->pluginrelease,
                self::score_cell((int)$rec->score),
                self::cell('privacy', (int)$rec->privacystatus), self::cell('flow', (int)$rec->flowstatus),
                self::api_name($rec->privacyapi), (string)$rec->personaltables, (string)$rec->domaincount,
                (string)$rec->findingscount, self::manual_text($rec),
                implode("\n", overrides::comments('system', $rec->component))];
            if ($detailed) {
                $pf = [];
                $ff = [];
                $recs = [];
                foreach ($rec->d['findings'] ?? [] as $f) {
                    if ($f['s'] < 1) {
                        continue;
                    }
                    $line = '[' . status::label($f['a'] === 'flow' ? 'flow' : 'privacy', (int)$f['s']) . '] ' .
                        self::finding_text($f);
                    if (overrides::finding_accepted('system', $rec->component, $f)) {
                        $line .= ' [' . self::str('acceptedmanually') . ']';
                    }
                    if ($f['a'] === 'flow') {
                        $ff[] = $line;
                    } else {
                        $pf[] = $line;
                    }
                    $t = self::recommendation($f);
                    if ($t !== '') {
                        $recs[$t] = true;
                    }
                }
                $row[] = implode("\n", $pf);
                $row[] = implode("\n", $ff);
                $row[] = implode(', ', array_keys($rec->d['domains'] ?? []));
                $row[] = implode("\n", array_keys($recs));
            }
            $rows[] = $row;
        }
        return ['head' => $head, 'rows' => $rows];
    }

    /**
     * Full structured data for JSON export.
     *
     * @return array
     */
    public function data(): array {
        global $CFG;
        $out = self::meta('system') + [
            'scan' => [
                'id' => (int)$this->scan->id,
                'timestarted' => date('c', $this->scan->timestarted),
                'timefinished' => $this->scan->timefinished ? date('c', $this->scan->timefinished) : null,
                'moodlerelease' => $this->scan->moodlerelease,
                'privacystatus' => (int)$this->summary['privacy'],
                'flowstatus' => (int)$this->summary['flow'],
                'overallstatus' => (int)$this->summary['overall'],
                'score' => (int)$this->summary['score'],
                'scoreraw' => (float)$this->summary['area']['raw'],
                'exposure' => ['warning' => (float)($this->summary['exposure'][status::WARN] ?? 0),
                    'critical' => (float)($this->summary['exposure'][status::CRIT] ?? 0)],
                'risk' => (float)$this->summary['active']['risk'],
                'findings' => (int)$this->summary['active']['findings'],
                'criticalcomponents' => count($this->summary['critical']),
                'summary' => $this->summary,
            ],
            'reporttype' => $this->type,
            'components' => [],
        ];
        foreach ($this->results as $rec) {
            if ($this->type === 'summary' && (int)$rec->privacystatus === 0 && (int)$rec->flowstatus === 0) {
                // The summary only lists entries that need attention.
                continue;
            }
            $item = [
                'component' => $rec->component, 'name' => $rec->displayname, 'type' => $rec->plugintype,
                'source' => $rec->source, 'enabled' => $rec->enabled === null ? null : (bool)$rec->enabled,
                'version' => $rec->versiondisk, 'release' => $rec->pluginrelease, 'path' => $rec->path,
                'privacystatus' => (int)$rec->privacystatus, 'privacylabel' => status::privacy_label((int)$rec->privacystatus),
                'flowstatus' => (int)$rec->flowstatus, 'flowlabel' => status::flow_label((int)$rec->flowstatus),
                'privacyapi' => $rec->privacyapi, 'score' => (int)$rec->score, 'risk' => (float)$rec->risk,
                'reach' => (float)($rec->reach ?? 1), 'reachbasis' => $rec->d['reach']['basis'] ?? null,
                'potentialflowstatus' => (int)($rec->d['potential']['flow'] ?? $rec->rawflowstatus),
                'configuration' => $rec->d['runtime'] ?? null,
                'rawprivacystatus' => (int)$rec->rawprivacystatus, 'rawflowstatus' => (int)$rec->rawflowstatus,
                'acceptedmanually' => (bool)$rec->accepted,
                'comments' => overrides::comments('system', $rec->component), 'findings' => [],
            ];
            foreach ($rec->d['findings'] ?? [] as $f) {
                if ($this->type === 'compact' && $f['s'] < 1) {
                    continue;
                }
                $ov = overrides::get('system', $rec->component, overrides::finding_key($f));
                $item['findings'][] = ['code' => $f['c'], 'severity' => $f['s'], 'risk' => risk::weight($f), 'area' => $f['a'],
                    'inactive' => !empty($f['x']),
                    'text' => self::finding_text($f), 'locations' => $f['l'] ?? [],
                    'acceptedmanually' => $ov ? (bool)$ov->accepted : false, 'comment' => $ov ? (string)$ov->comment : ''];
            }
            if ($this->type === 'detailed') {
                $item['details'] = $rec->d;
            }
            $out['components'][] = $item;
        }
        return $out;
    }
}
