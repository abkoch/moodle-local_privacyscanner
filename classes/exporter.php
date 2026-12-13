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
 * Renders reports into the supported export formats.
 *
 * @package    local_privacyscanner
 * @author     Andreas Koch (info@andreas-koch.de)
 * @copyright  2026 Andreas Koch (info@andreas-koch.de)
 * @license    https://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */
class exporter {
    /** @var array Supported formats => [extension, mimetype]. */
    public const FORMATS = [
        'pdf' => ['pdf', 'application/pdf'],
        'docx' => ['docx', 'application/vnd.openxmlformats-officedocument.wordprocessingml.document'],
        'odt' => ['odt', 'application/vnd.oasis.opendocument.text'],
        'doc' => ['doc', 'application/msword'],
        'html' => ['html', 'text/html'],
        'md' => ['md', 'text/markdown'],
        'csv' => ['csv', 'text/csv'],
        'xlsx' => ['xlsx', 'application/vnd.openxmlformats-officedocument.spreadsheetml.sheet'],
        'ods' => ['ods', 'application/vnd.oasis.opendocument.spreadsheet'],
        'json' => ['json', 'application/json'],
    ];

    /**
     * Colours for a status cell: [background, text].
     *
     * @param int $s Status, -1 = information.
     * @return string[]
     */
    public static function colors(int $s): array {
        if ($s < 0) {
            return ['#e9ecef', '#333333'];
        }
        return [status::color($s), '#ffffff'];
    }

    /**
     * Build file name.
     *
     * @param report_base $r
     * @param string $format
     * @return string
     */
    public static function filename(report_base $r, string $format): string {
        $name = preg_replace('/[^A-Za-z0-9._-]+/', '_', $r->filename_stub());
        return $name . '.' . self::FORMATS[$format][0];
    }

    /**
     * Send the export to the browser and terminate.
     *
     * @param report_base $r
     * @param string $format
     */
    public static function send(report_base $r, string $format): void {
        global $CFG;
        require_once($CFG->libdir . '/filelib.php');
        if (!isset(self::FORMATS[$format])) {
            throw new \moodle_exception('invalidformat', 'local_privacyscanner');
        }
        \core_php_time_limit::raise();
        raise_memory_limit(MEMORY_HUGE);
        $filename = self::filename($r, $format);
        $mime = self::FORMATS[$format][1];
        switch ($format) {
            case 'pdf':
                self::send_pdf($r, $filename);
                return;
            case 'xlsx':
            case 'ods':
                self::send_spreadsheet($r, $format, $filename);
                return;
            case 'docx':
                $content = self::docx($r->blocks(), $r->title());
                break;
            case 'odt':
                $content = self::odt($r->blocks(), $r->title());
                break;
            case 'doc':
                $content = self::document_html($r->blocks(), $r->title(), true);
                break;
            case 'html':
                $content = self::document_html($r->blocks(), $r->title(), false);
                $mime .= '; charset=utf-8';
                break;
            case 'md':
                $content = self::markdown($r->blocks());
                $mime .= '; charset=utf-8';
                break;
            case 'csv':
                $content = self::csv($r->rows());
                $mime .= '; charset=utf-8';
                break;
            case 'json':
                $content = json_encode($r->data(), JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE);
                break;
        }
        send_file($content, $filename, 0, 0, true, true, $mime);
    }

    /**
     * Normalise a cell: link lists become plain text outside the web UI.
     *
     * @param mixed $cell
     * @param bool $web
     * @return mixed
     */
    protected static function norm($cell, bool $web = false) {
        if (is_array($cell) && isset($cell['override'])) {
            return $web ? $cell : overrides::text($cell['override']);
        }
        if (is_array($cell) && isset($cell['sub']) && !$web) {
            // Explanation below a coloured value: plain text after the value outside the web UI.
            return ['t' => $cell['t'] . "\n" . $cell['sub'], 's' => $cell['s']];
        }
        if (is_array($cell) && isset($cell['links'])) {
            if ($web) {
                return $cell;
            }
            return implode("\n", array_map(function ($l) {
                return $l[0];
            }, $cell['links']));
        }
        return $cell;
    }

    /**
     * Interactive control for the manual rating and the comment of an entry or finding (web UI only).
     *
     * @param array $o Override cell data (kind, item, fkey, accepted, comment).
     * @param bool $compact Only the switch (used in overview tables).
     * @return string
     */
    public static function override_html(array $o, bool $compact): string {
        global $OUTPUT;
        $label = get_string('acceptswitch', 'local_privacyscanner');
        $input = ['type' => 'checkbox', 'data-action' => 'accept', 'aria-label' => $label];
        if (!empty($o['accepted'])) {
            $input['checked'] = 'checked';
        }
        $switch = \html_writer::tag(
            'label',
            \html_writer::empty_tag('input', $input) .
            \html_writer::span('', 'local-privacyscanner-slider') .
            ($compact ? '' : \html_writer::span(s($label), 'local-privacyscanner-switchlabel')),
            ['class' => 'local-privacyscanner-switch', 'title' => get_string('acceptswitch_help', 'local_privacyscanner')]
        );
        $out = $switch;
        if (!$compact) {
            $comment = (string)($o['comment'] ?? '');
            $out .= \html_writer::tag(
                'button',
                $OUTPUT->pix_icon('t/message', '') . ' ' . get_string('comment', 'local_privacyscanner'),
                ['type' => 'button', 'class' => 'btn btn-link btn-sm p-0 ms-2 ml-2', 'data-action' => 'togglecomment']
            );
            $out .= \html_writer::div(
                \html_writer::tag('textarea', s($comment), ['class' => 'form-control form-control-sm', 'rows' => 2,
                    'maxlength' => 2000, 'aria-label' => get_string('comment', 'local_privacyscanner')]) .
                \html_writer::tag('button', get_string('savechanges'), ['type' => 'button',
                    'class' => 'btn btn-sm btn-primary mt-1', 'data-action' => 'savecomment']),
                'local-privacyscanner-commentbox mt-1',
                ['hidden' => 'hidden']
            );
            $out .= \html_writer::div(s($comment), 'local-privacyscanner-commenttext small text-muted mt-1');
        }
        return \html_writer::div($out, 'local-privacyscanner-override' . ($compact ? ' local-privacyscanner-override-compact'
            : ''), [
            'data-kind' => $o['kind'],
            'data-item' => $o['item'],
            'data-fkey' => $o['fkey'],
            'data-comment' => (string)($o['comment'] ?? ''),
            'data-reload' => $compact ? '0' : '1',
        ]);
    }

    /**
     * Render cell content to HTML.
     *
     * @param mixed $cell
     * @param string $mode web|doc|pdf
     * @return array [attributes string, inner html]
     */
    protected static function html_cell($cell, string $mode): array {
        $cell = self::norm($cell, $mode === 'web');
        if (is_array($cell) && isset($cell['override'])) {
            $o = $cell['override'];
            $fb = $mode === 'web' ? feedback::control_html((string)$o['kind'], (string)$o['item'], (string)$o['fkey']) : '';
            return ['', self::override_html($o, false) . $fb];
        }
        if (is_array($cell) && isset($cell['links'])) {
            $links = [];
            foreach ($cell['links'] as $l) {
                $links[] = empty($l[1]) ? s($l[0]) : \html_writer::link(new \moodle_url($l[1]), s($l[0]));
            }
            return ['', implode('<br>', $links)];
        }
        if (is_array($cell)) {
            $text = nl2br(s($cell['t']));
            $st = (int)$cell['s'];
            if ($mode === 'web') {
                $cls = $st < 0 ? 'local-privacyscanner-badge local-privacyscanner-status-info'
                    : 'local-privacyscanner-badge local-privacyscanner-status-' . $st;
                $sub = isset($cell['sub']) ? '<div class="local-privacyscanner-cellsub text-muted">' . nl2br(s($cell['sub']))
                    . '</div>' : '';
                return ['', '<span class="' . $cls . '">' . $text . '</span>' . $sub];
            }
            [$bg, $fg] = self::colors($st);
            return [' bgcolor="' . $bg . '" style="background-color:' . $bg . ';color:' . $fg . ';font-weight:bold;"',
                $mode === 'pdf' ? '<font color="' . $fg . '"><b>' . $text . '</b></font>' : $text];
        }
        return ['', nl2br(s((string)$cell))];
    }

    /**
     * Render blocks to HTML.
     *
     * @param array $blocks
     * @param string $mode web|doc|pdf
     * @return string
     */
    public static function blocks_html(array $blocks, string $mode = 'doc'): string {
        $out = '';
        foreach ($blocks as $b) {
            switch ($b['type']) {
                case 'h1':
                case 'h2':
                    $out .= '<' . $b['type'] . '>' . s($b['text']) . '</' . $b['type'] . '>';
                    break;
                case 'h3':
                    $tag = 'h' . ($b['level'] ?? 3);
                    $out .= '<' . $tag . '>' . s($b['text']) . '</' . $tag . '>';
                    break;
                case 'p':
                    $out .= '<p>' . nl2br(s($b['text'])) . '</p>';
                    break;
                case 'note':
                    $out .= '<p class="note"><small><em>' . nl2br(s($b['text'])) . '</em></small></p>';
                    break;
                case 'list':
                    $out .= '<ul>';
                    foreach ($b['items'] as $item) {
                        $out .= '<li>' . nl2br(s($item)) . '</li>';
                    }
                    $out .= '</ul>';
                    break;
                case 'pagebreak':
                    if ($mode === 'pdf') {
                        $out .= '<br pagebreak="true"/>';
                    } else if ($mode === 'doc') {
                        $out .= '<br style="page-break-before:always" clear="all"/>';
                    }
                    break;
                case 'kv':
                    $out .= self::html_table(null, $b['rows'], $mode, 'kv', [30, 70]);
                    break;
                case 'table':
                    $out .= self::html_table(
                        $b['head'],
                        $b['rows'],
                        $mode,
                        empty($b['small']) ? '' : 'small',
                        $b['widths'] ?? null
                    );
                    break;
            }
        }
        return $out;
    }

    /**
     * Render a table to HTML.
     *
     * @param array|null $head
     * @param array $rows
     * @param string $mode
     * @param string $class
     * @param array|null $widths Percent widths.
     * @return string
     */
    protected static function html_table(?array $head, array $rows, string $mode, string $class, ?array $widths): string {
        $attrs = $mode === 'web' ? ' class="generaltable table table-sm table-bordered local-privacyscanner-report-table '
            . $class . '"' :
            ' class="' . $class . '" border="1" cellpadding="3" cellspacing="0" width="100%"';
        $out = '<table' . $attrs . '>';
        // TCPDF can loop endlessly when a table with a repeated header (thead) starts at the bottom of a page: in PDFs the
        // header is an ordinary first row (large tables are written in chunks, each with this row).
        $thead = $mode !== 'pdf';
        if ($head) {
            $out .= $thead ? '<thead><tr>' : '<tr>';
            foreach ($head as $i => $h) {
                $w = ($mode === 'pdf' && $widths) ? ' width="' . $widths[$i] . '%"' : '';
                $out .= '<th' . $w . ($mode === 'pdf' ? ' bgcolor="#e9ecef"' : '') . '>' . s($h) . '</th>';
            }
            $out .= $thead ? '</tr></thead>' : '</tr>';
        }
        $out .= $thead ? '<tbody>' : '';
        foreach ($rows as $row) {
            $out .= '<tr>';
            foreach (array_values($row) as $i => $cell) {
                [$a, $inner] = self::html_cell($cell, $mode);
                $w = ($mode === 'pdf' && $widths && isset($widths[$i])) ? ' width="' . $widths[$i] . '%"' : '';
                $tag = ($class === 'kv' && $i === 0) ? 'th' : 'td';
                $out .= '<' . $tag . $w . $a . '>' . $inner . '</' . $tag . '>';
            }
            $out .= '</tr>';
        }
        return $out . ($thead ? '</tbody>' : '') . '</table>';
    }

    /**
     * Stylesheet for standalone documents.
     *
     * @return string
     */
    protected static function css(): string {
        return 'body{font-family:Calibri,Arial,Helvetica,sans-serif;font-size:10pt;color:#222;margin:2em;}' .
            'h1{font-size:18pt;color:#1f3864;}h2{font-size:14pt;color:#1f3864;border-bottom:1px solid #ccc;margin-top:1.5em;}' .
            'h3{font-size:12pt;margin-top:1.4em;}h4{font-size:10.5pt;margin:0.8em 0 0.3em;}' .
            'table{border-collapse:collapse;width:100%;margin:0.4em 0 1em;}' .
            'th,td{border:1px solid #999;padding:3px 5px;vertical-align:top;text-align:left;}' .
            'thead th{background:#e9ecef;}table.small td,table.small th{font-size:8.5pt;}' .
            'table.kv th{width:30%;background:#f6f6f6;}.note{color:#555;}';
    }

    /**
     * Standalone HTML document (also used for .doc).
     *
     * @param array $blocks
     * @param string $title
     * @param bool $word
     * @return string
     */
    public static function document_html(array $blocks, string $title, bool $word): string {
        $lang = current_language();
        $head = '<meta charset="utf-8"><title>' . s($title) . '</title><style>' . self::css() . '</style>';
        if ($word) {
            return '<html xmlns:o="urn:schemas-microsoft-com:office:office" ' .
                'xmlns:w="urn:schemas-microsoft-com:office:word" xmlns="http://www.w3.org/TR/REC-html40" lang="' . $lang . '">' .
                '<head>' . $head . '<!--[if gte mso 9]><xml><w:WordDocument><w:View>Print</w:View><w:Zoom>100</w:Zoom>' .
                '</w:WordDocument></xml><![endif]--></head><body>' . self::blocks_html($blocks, 'doc') . '</body></html>';
        }
        return "<!DOCTYPE html>\n<html lang=\"" . $lang . '"><head>' . $head . '</head><body>' .
            self::blocks_html($blocks, 'doc') . '</body></html>';
    }

    /**
     * Send PDF.
     *
     * @param report_base $r
     * @param string $filename
     */
    protected static function send_pdf(report_base $r, string $filename): void {
        $content = self::pdf_content($r);
        send_file($content, $filename, 0, 0, true, true, self::FORMATS['pdf'][1]);
    }

    /** @var int Rows of a table written to the PDF at once (TCPDF slows down sharply with very large HTML tables). */
    public const PDFCHUNK = 40;

    /**
     * PDF as string.
     *
     * The blocks are written one by one and large tables in chunks of PDFCHUNK rows with repeated header: one large
     * HTML document takes TCPDF disproportionately long (minutes for thousands of courses).
     *
     * @param report_base $r
     * @return string
     */
    protected static function pdf_content(report_base $r): string {
        global $CFG;
        require_once($CFG->libdir . '/pdflib.php');
        \core_php_time_limit::raise();
        raise_memory_limit(MEMORY_HUGE);
        $pdf = new \pdf('P', 'mm', 'A4', true, 'UTF-8');
        $pdf->SetTitle($r->title());
        $pdf->SetCreator('Moodle local_privacyscanner');
        $pdf->setPrintHeader(false);
        $pdf->setPrintFooter(true);
        $pdf->SetMargins(12, 12, 12);
        $pdf->SetAutoPageBreak(true, 15);
        $pdf->SetFont('freesans', '', 8.5);
        $pdf->AddPage();
        $style = '<style>h1{font-size:16pt;color:#1f3864;}h2{font-size:13pt;color:#1f3864;}h3{font-size:11pt;}' .
            'h4{font-size:9.5pt;}th{font-weight:bold;}.note{color:#555555;}</style>';
        foreach ($r->blocks() as $block) {
            if ($block['type'] === 'pagebreak') {
                $pdf->AddPage();
                continue;
            }
            if ($block['type'] === 'table' && count($block['rows']) > self::PDFCHUNK) {
                foreach (array_chunk($block['rows'], self::PDFCHUNK) as $rows) {
                    $part = $block;
                    $part['rows'] = $rows;
                    $pdf->writeHTML($style . self::blocks_html([$part], 'pdf'), false, false, true, false, '');
                }
                $pdf->Ln(2);
                continue;
            }
            $pdf->writeHTML($style . self::blocks_html([$block], 'pdf'), false, false, true, false, '');
        }
        return $pdf->Output('report.pdf', 'S');
    }

    /** @var string[] Formats that can be generated without a browser (CLI and web service API). */
    public const APIFORMATS = ['json', 'csv', 'md', 'html', 'doc', 'docx', 'odt', 'pdf', 'xlsx', 'ods'];

    /**
     * Generate a report file in memory (for the command line and the web service API).
     *
     * @param report_base $r
     * @param string $format One of APIFORMATS.
     * @return array ['filename' => string, 'mimetype' => string, 'content' => string]
     */
    public static function render(report_base $r, string $format): array {
        if (!in_array($format, self::APIFORMATS, true)) {
            throw new \moodle_exception('invalidformat', 'local_privacyscanner');
        }
        \core_php_time_limit::raise();
        raise_memory_limit(MEMORY_HUGE);
        switch ($format) {
            case 'pdf':
                $content = self::pdf_content($r);
                break;
            case 'xlsx':
            case 'ods':
                $content = self::spreadsheet($r, $format);
                break;
            case 'docx':
                $content = self::docx($r->blocks(), $r->title());
                break;
            case 'odt':
                $content = self::odt($r->blocks(), $r->title());
                break;
            case 'doc':
                $content = self::document_html($r->blocks(), $r->title(), true);
                break;
            case 'html':
                $content = self::document_html($r->blocks(), $r->title(), false);
                break;
            case 'md':
                $content = self::markdown($r->blocks());
                break;
            case 'csv':
                $content = self::csv($r->rows());
                break;
            default:
                $content = json_encode($r->data(), JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE);
        }
        return ['filename' => self::filename($r, $format), 'mimetype' => self::FORMATS[$format][1], 'content' => $content];
    }

    /**
     * XML escape (also removes characters invalid in XML).
     *
     * @param string $s
     * @return string
     */
    protected static function x(string $s): string {
        $s = preg_replace('/[^\x{9}\x{A}\x{D}\x{20}-\x{D7FF}\x{E000}-\x{FFFD}]/u', '', $s) ?? '';
        return htmlspecialchars($s, ENT_XML1 | ENT_QUOTES, 'UTF-8');
    }

    /**
     * DOCX run(s) for a text with line breaks.
     *
     * @param string $text
     * @param string $rpr Run properties XML.
     * @return string
     */
    protected static function docx_runs(string $text, string $rpr = ''): string {
        $parts = explode("\n", $text);
        $out = '';
        foreach ($parts as $i => $part) {
            $out .= '<w:r>' . ($rpr ? '<w:rPr>' . $rpr . '</w:rPr>' : '') . ($i > 0 ? '<w:br/>' : '') .
                '<w:t xml:space="preserve">' . self::x($part) . '</w:t></w:r>';
        }
        return $out;
    }

    /**
     * DOCX paragraph.
     *
     * @param string $text
     * @param string $style
     * @param string $rpr
     * @return string
     */
    protected static function docx_p(string $text, string $style = '', string $rpr = ''): string {
        return '<w:p>' . ($style ? '<w:pPr><w:pStyle w:val="' . $style . '"/></w:pPr>' : '') .
            self::docx_runs($text, $rpr) . '</w:p>';
    }

    /**
     * DOCX table.
     *
     * @param array|null $head
     * @param array $rows
     * @param bool $small
     * @param bool $kv
     * @return string
     */
    protected static function docx_table(?array $head, array $rows, bool $small, bool $kv): string {
        $ncols = $head ? count($head) : (count($rows[0] ?? []) ?: 1);
        $total = 10200; // Twips available on A4 portrait with 1.5 cm margins (approx.).
        $widths = $kv ? [3000, 7200] : array_fill(0, $ncols, (int)floor($total / $ncols));
        $sz = $small ? '<w:sz w:val="16"/><w:szCs w:val="16"/>' : '<w:sz w:val="19"/><w:szCs w:val="19"/>';
        $border = '<w:top w:val="single" w:sz="4" w:color="999999"/><w:left w:val="single" w:sz="4" w:color="999999"/>' .
            '<w:bottom w:val="single" w:sz="4" w:color="999999"/><w:right w:val="single" w:sz="4" w:color="999999"/>' .
            '<w:insideH w:val="single" w:sz="4" w:color="999999"/><w:insideV w:val="single" w:sz="4" w:color="999999"/>';
        $out = '<w:tbl><w:tblPr><w:tblW w:w="5000" w:type="pct"/><w:tblBorders>' . $border . '</w:tblBorders>' .
            '<w:tblCellMar><w:left w:w="70" w:type="dxa"/><w:right w:w="70" w:type="dxa"/></w:tblCellMar>' .
            '<w:tblLook w:val="04A0"/></w:tblPr><w:tblGrid>';
        foreach ($widths as $w) {
            $out .= '<w:gridCol w:w="' . $w . '"/>';
        }
        $out .= '</w:tblGrid>';
        $cell = function ($content, int $i, bool $header) use ($widths, $sz, $kv) {
            $fill = '';
            $rpr = $sz;
            $content = self::norm($content);
            if (is_array($content)) {
                [$bg, $fg] = self::colors((int)$content['s']);
                $fill = '<w:shd w:val="clear" w:color="auto" w:fill="' . substr($bg, 1) . '"/>';
                $rpr .= '<w:b/><w:color w:val="' . substr($fg, 1) . '"/>';
                $text = (string)$content['t'];
            } else {
                $text = (string)$content;
            }
            if ($header || ($kv && $i === 0)) {
                $fill = $fill ?: '<w:shd w:val="clear" w:color="auto" w:fill="E9ECEF"/>';
                $rpr .= '<w:b/>';
            }
            $w = $widths[$i] ?? $widths[0];
            return '<w:tc><w:tcPr><w:tcW w:w="' . $w . '" w:type="dxa"/>' . $fill . '</w:tcPr>' .
                '<w:p><w:pPr><w:spacing w:before="0" w:after="0"/></w:pPr>' . self::docx_runs($text, $rpr) . '</w:p></w:tc>';
        };
        if ($head) {
            $out .= '<w:tr><w:trPr><w:tblHeader/></w:trPr>';
            foreach ($head as $i => $h) {
                $out .= $cell($h, $i, true);
            }
            $out .= '</w:tr>';
        }
        foreach ($rows as $row) {
            $out .= '<w:tr><w:trPr><w:cantSplit/></w:trPr>';
            foreach (array_values($row) as $i => $c) {
                $out .= $cell($c, $i, false);
            }
            $out .= '</w:tr>';
        }
        return $out . '</w:tbl>' . self::docx_p('', '', '<w:sz w:val="8"/>');
    }

    /**
     * Build a DOCX file.
     *
     * @param array $blocks
     * @param string $title
     * @return string Binary content.
     */
    public static function docx(array $blocks, string $title): string {
        $body = '';
        foreach ($blocks as $b) {
            switch ($b['type']) {
                case 'h1':
                    $body .= self::docx_p($b['text'], 'Heading1');
                    break;
                case 'h2':
                    $body .= self::docx_p($b['text'], 'Heading2');
                    break;
                case 'h3':
                    $body .= self::docx_p($b['text'], ($b['level'] ?? 3) == 4 ? 'Heading4' : 'Heading3');
                    break;
                case 'p':
                    $body .= self::docx_p($b['text']);
                    break;
                case 'note':
                    $body .= self::docx_p($b['text'], '', '<w:i/><w:color w:val="555555"/><w:sz w:val="16"/>');
                    break;
                case 'list':
                    foreach ($b['items'] as $item) {
                        $body .= self::docx_p('•  ' . $item, 'ListParagraph');
                    }
                    break;
                case 'pagebreak':
                    $body .= '<w:p><w:r><w:br w:type="page"/></w:r></w:p>';
                    break;
                case 'kv':
                    $body .= self::docx_table(null, $b['rows'], false, true);
                    break;
                case 'table':
                    $body .= self::docx_table($b['head'], $b['rows'], !empty($b['small']), false);
                    break;
            }
        }
        $ns = 'xmlns:w="http://schemas.openxmlformats.org/wordprocessingml/2006/main" ' .
            'xmlns:r="http://schemas.openxmlformats.org/officeDocument/2006/relationships"';
        $document = '<?xml version="1.0" encoding="UTF-8" standalone="yes"?>' .
            '<w:document ' . $ns . '><w:body>' . $body .
            '<w:sectPr><w:pgSz w:w="11906" w:h="16838"/>' .
            '<w:pgMar w:top="850" w:right="850" w:bottom="850" w:left="850" w:header="567" w:footer="567" w:gutter="0"/>' .
            '</w:sectPr></w:body></w:document>';
        $heading = function ($id, $name, $size, $color, $italic = false) {
            return '<w:style w:type="paragraph" w:styleId="' . $id . '"><w:name w:val="' . $name . '"/>' .
                '<w:basedOn w:val="Normal"/><w:next w:val="Normal"/><w:qFormat/>' .
                '<w:pPr><w:keepNext/><w:spacing w:before="240" w:after="80"/><w:outlineLvl w:val="' .
                ((int)substr($id, -1) - 1) . '"/></w:pPr>' .
                '<w:rPr><w:b/>' . ($italic ? '<w:i/>' : '') . '<w:color w:val="' . $color . '"/><w:sz w:val="' . $size .
                '"/><w:szCs w:val="' . $size . '"/></w:rPr></w:style>';
        };
        $styles = '<?xml version="1.0" encoding="UTF-8" standalone="yes"?>' .
            '<w:styles xmlns:w="http://schemas.openxmlformats.org/wordprocessingml/2006/main">' .
            '<w:docDefaults><w:rPrDefault><w:rPr><w:rFonts w:ascii="Calibri" w:hAnsi="Calibri" w:cs="Calibri" ' .
            'w:eastAsia="Calibri"/><w:sz w:val="20"/><w:szCs w:val="20"/><w:lang w:val="de-DE"/></w:rPr></w:rPrDefault>' .
            '<w:pPrDefault><w:pPr><w:spacing w:after="100" w:line="259" w:lineRule="auto"/></w:pPr></w:pPrDefault>' .
            '</w:docDefaults>' .
            '<w:style w:type="paragraph" w:default="1" w:styleId="Normal"><w:name w:val="Normal"/><w:qFormat/></w:style>' .
            $heading('Heading1', 'heading 1', 32, '1F3864') . $heading('Heading2', 'heading 2', 26, '1F3864') .
            $heading('Heading3', 'heading 3', 22, '222222') . $heading('Heading4', 'heading 4', 20, '333333', true) .
            '<w:style w:type="paragraph" w:styleId="ListParagraph"><w:name w:val="List Paragraph"/>' .
            '<w:basedOn w:val="Normal"/><w:pPr><w:ind w:left="360" w:hanging="200"/><w:spacing w:after="40"/></w:pPr>' .
            '</w:style></w:styles>';
        $core = '<?xml version="1.0" encoding="UTF-8" standalone="yes"?>' .
            '<cp:coreProperties xmlns:cp="http://schemas.openxmlformats.org/package/2006/metadata/core-properties" ' .
            'xmlns:dc="http://purl.org/dc/elements/1.1/" xmlns:dcterms="http://purl.org/dc/terms/" ' .
            'xmlns:xsi="http://www.w3.org/2001/XMLSchema-instance">' .
            '<dc:title>' . self::x($title) . '</dc:title><dc:creator>Moodle local_privacyscanner</dc:creator>' .
            '<dcterms:created xsi:type="dcterms:W3CDTF">' . gmdate('Y-m-d\TH:i:s\Z') . '</dcterms:created>' .
            '</cp:coreProperties>';
        $files = [
            '[Content_Types].xml' => '<?xml version="1.0" encoding="UTF-8" standalone="yes"?>' .
                '<Types xmlns="http://schemas.openxmlformats.org/package/2006/content-types">' .
                '<Default Extension="rels" ContentType="application/vnd.openxmlformats-package.relationships+xml"/>' .
                '<Default Extension="xml" ContentType="application/xml"/>' .
                '<Override PartName="/word/document.xml" ' .
                'ContentType="application/vnd.openxmlformats-officedocument.wordprocessingml.document.main+xml"/>' .
                '<Override PartName="/word/styles.xml" ' .
                'ContentType="application/vnd.openxmlformats-officedocument.wordprocessingml.styles+xml"/>' .
                '<Override PartName="/docProps/core.xml" ' .
                'ContentType="application/vnd.openxmlformats-package.core-properties+xml"/></Types>',
            '_rels/.rels' => '<?xml version="1.0" encoding="UTF-8" standalone="yes"?>' .
                '<Relationships xmlns="http://schemas.openxmlformats.org/package/2006/relationships">' .
                '<Relationship Id="rId1" ' .
                'Type="http://schemas.openxmlformats.org/officeDocument/2006/relationships/officeDocument" ' .
                'Target="word/document.xml"/>' .
                '<Relationship Id="rId2" ' .
                'Type="http://schemas.openxmlformats.org/package/2006/relationships/metadata/core-properties" ' .
                'Target="docProps/core.xml"/></Relationships>',
            'word/_rels/document.xml.rels' => '<?xml version="1.0" encoding="UTF-8" standalone="yes"?>' .
                '<Relationships xmlns="http://schemas.openxmlformats.org/package/2006/relationships">' .
                '<Relationship Id="rId1" Type="http://schemas.openxmlformats.org/officeDocument/2006/relationships/styles" ' .
                'Target="styles.xml"/></Relationships>',
            'word/document.xml' => $document,
            'word/styles.xml' => $styles,
            'docProps/core.xml' => $core,
        ];
        return self::zip($files);
    }

    /**
     * ODT paragraph content with line breaks.
     *
     * @param string $text
     * @return string
     */
    protected static function odt_text(string $text): string {
        return implode('<text:line-break/>', array_map([self::class, 'x'], explode("\n", $text)));
    }

    /**
     * Build an ODT file.
     *
     * @param array $blocks
     * @param string $title
     * @return string Binary content.
     */
    public static function odt(array $blocks, string $title): string {
        $body = '';
        $tableno = 0;
        foreach ($blocks as $b) {
            switch ($b['type']) {
                case 'h1':
                case 'h2':
                case 'h3':
                    $level = $b['type'] === 'h3' ? ($b['level'] ?? 3) : (int)substr($b['type'], 1);
                    $body .= '<text:h text:style-name="H' . $level . '" text:outline-level="' . $level . '">' .
                        self::odt_text($b['text']) . '</text:h>';
                    break;
                case 'p':
                    $body .= '<text:p text:style-name="P">' . self::odt_text($b['text']) . '</text:p>';
                    break;
                case 'note':
                    $body .= '<text:p text:style-name="Note">' . self::odt_text($b['text']) . '</text:p>';
                    break;
                case 'list':
                    foreach ($b['items'] as $item) {
                        $body .= '<text:p text:style-name="Li">•  ' . self::odt_text($item) . '</text:p>';
                    }
                    break;
                case 'pagebreak':
                    $body .= '<text:p text:style-name="PB"/>';
                    break;
                case 'kv':
                case 'table':
                    $tableno++;
                    $head = $b['type'] === 'kv' ? null : $b['head'];
                    $rows = $b['rows'];
                    $ncols = $head ? count($head) : count($rows[0] ?? [1]);
                    $kv = $b['type'] === 'kv';
                    $body .= '<table:table table:name="T' . $tableno . '" table:style-name="Tbl">';
                    if ($kv) {
                        $body .= '<table:table-column table:style-name="ColK"/><table:table-column table:style-name="ColV"/>';
                    } else {
                        $body .= '<table:table-column table:number-columns-repeated="' . $ncols . '"/>';
                    }
                    $cell = function ($c, bool $header) {
                        $c = self::norm($c);
                        if (is_array($c)) {
                            $st = (int)$c['s'];
                            $style = $st < 0 ? 'CI' : 'C' . $st;
                            return '<table:table-cell table:style-name="' . $style . '" office:value-type="string">' .
                                '<text:p text:style-name="' . ($st < 0 ? 'SmallB' : 'White') . '">' .
                                self::odt_text((string)$c['t']) . '</text:p></table:table-cell>';
                        }
                        return '<table:table-cell table:style-name="' . ($header ? 'CH' : 'C') .
                            '" office:value-type="string"><text:p text:style-name="' . ($header ? 'SmallB' : 'Small') . '">' .
                            self::odt_text((string)$c) . '</text:p></table:table-cell>';
                    };
                    if ($head) {
                        $body .= '<table:table-header-rows><table:table-row>';
                        foreach ($head as $h) {
                            $body .= $cell($h, true);
                        }
                        $body .= '</table:table-row></table:table-header-rows>';
                    }
                    foreach ($rows as $row) {
                        $body .= '<table:table-row>';
                        foreach (array_values($row) as $i => $c) {
                            $body .= $cell($c, $kv && $i === 0);
                        }
                        $body .= '</table:table-row>';
                    }
                    $body .= '</table:table><text:p text:style-name="Gap"/>';
                    break;
            }
        }
        $ns = 'xmlns:office="urn:oasis:names:tc:opendocument:xmlns:office:1.0" ' .
            'xmlns:style="urn:oasis:names:tc:opendocument:xmlns:style:1.0" ' .
            'xmlns:text="urn:oasis:names:tc:opendocument:xmlns:text:1.0" ' .
            'xmlns:table="urn:oasis:names:tc:opendocument:xmlns:table:1.0" ' .
            'xmlns:fo="urn:oasis:names:tc:opendocument:xmlns:xsl-fo-compatible:1.0" ' .
            'xmlns:dc="http://purl.org/dc/elements/1.1/" ' .
            'xmlns:meta="urn:oasis:names:tc:opendocument:xmlns:meta:1.0"';
        $pstyle = function ($name, $props, $para = '') {
            return '<style:style style:name="' . $name . '" style:family="paragraph">' .
                ($para ? '<style:paragraph-properties ' . $para . '/>' : '') .
                '<style:text-properties style:font-name="Liberation Sans" ' . $props . '/></style:style>';
        };
        $cstyle = function ($name, $bg) {
            return '<style:style style:name="' . $name . '" style:family="table-cell"><style:table-cell-properties ' .
                ($bg ? 'fo:background-color="' . $bg . '" ' : '') .
                'fo:padding="0.06cm" fo:border="0.5pt solid #999999"/></style:style>';
        };
        $auto = '<office:font-face-decls><style:font-face style:name="Liberation Sans" ' .
            'svg:font-family="\'Liberation Sans\'" xmlns:svg="urn:oasis:names:tc:opendocument:xmlns:svg-compatible:1.0"/>' .
            '</office:font-face-decls><office:automatic-styles>' .
            $pstyle(
                'H1',
                'fo:font-size="18pt" fo:font-weight="bold" fo:color="#1f3864"',
                'fo:margin-top="0.3cm" fo:margin-bottom="0.2cm"'
            ) .
            $pstyle(
                'H2',
                'fo:font-size="14pt" fo:font-weight="bold" fo:color="#1f3864"',
                'fo:margin-top="0.5cm" fo:margin-bottom="0.15cm" fo:keep-with-next="always"'
            ) .
            $pstyle(
                'H3',
                'fo:font-size="12pt" fo:font-weight="bold"',
                'fo:margin-top="0.4cm" fo:margin-bottom="0.1cm" fo:keep-with-next="always"'
            ) .
            $pstyle(
                'H4',
                'fo:font-size="10pt" fo:font-weight="bold" fo:font-style="italic"',
                'fo:margin-top="0.25cm" fo:margin-bottom="0.1cm" fo:keep-with-next="always"'
            ) .
            $pstyle('P', 'fo:font-size="10pt"', 'fo:margin-bottom="0.15cm"') .
            $pstyle('Li', 'fo:font-size="10pt"', 'fo:margin-left="0.5cm" fo:margin-bottom="0.05cm"') .
            $pstyle('Note', 'fo:font-size="8pt" fo:font-style="italic" fo:color="#555555"', 'fo:margin-bottom="0.15cm"') .
            $pstyle('Small', 'fo:font-size="8pt"') .
            $pstyle('SmallB', 'fo:font-size="8pt" fo:font-weight="bold"') .
            $pstyle('White', 'fo:font-size="8pt" fo:font-weight="bold" fo:color="#ffffff"') .
            $pstyle('Gap', 'fo:font-size="4pt"') .
            '<style:style style:name="PB" style:family="paragraph"><style:paragraph-properties fo:break-before="page"/>' .
            '</style:style>' .
            '<style:style style:name="Tbl" style:family="table"><style:table-properties style:width="18cm" ' .
            'table:align="margins"/></style:style>' .
            '<style:style style:name="ColK" style:family="table-column"><style:table-column-properties ' .
            'style:column-width="5.4cm"/></style:style>' .
            '<style:style style:name="ColV" style:family="table-column"><style:table-column-properties ' .
            'style:column-width="12.6cm"/></style:style>' .
            $cstyle('C', '') . $cstyle('CH', '#e9ecef') . $cstyle('CI', '#e9ecef') .
            $cstyle('C0', status::color(0)) . $cstyle('C1', status::color(1)) . $cstyle('C2', status::color(2)) .
            '</office:automatic-styles>';
        $content = '<?xml version="1.0" encoding="UTF-8"?><office:document-content ' . $ns . ' office:version="1.2">' .
            $auto . '<office:body><office:text>' . $body . '</office:text></office:body></office:document-content>';
        $stylesxml = '<?xml version="1.0" encoding="UTF-8"?><office:document-styles ' . $ns . ' office:version="1.2">' .
            '<office:automatic-styles><style:page-layout style:name="pm1"><style:page-layout-properties ' .
            'fo:page-width="21cm" fo:page-height="29.7cm" fo:margin-top="1.5cm" fo:margin-bottom="1.5cm" ' .
            'fo:margin-left="1.5cm" fo:margin-right="1.5cm" style:print-orientation="portrait"/></style:page-layout>' .
            '</office:automatic-styles><office:master-styles><style:master-page style:name="Standard" ' .
            'style:page-layout-name="pm1"/></office:master-styles></office:document-styles>';
        $meta = '<?xml version="1.0" encoding="UTF-8"?><office:document-meta ' . $ns . ' office:version="1.2"><office:meta>' .
            '<dc:title>' . self::x($title) . '</dc:title><meta:generator>Moodle local_privacyscanner</meta:generator>' .
            '</office:meta></office:document-meta>';
        $manifest = '<?xml version="1.0" encoding="UTF-8"?>' .
            '<manifest:manifest xmlns:manifest="urn:oasis:names:tc:opendocument:xmlns:manifest:1.0" manifest:version="1.2">' .
            '<manifest:file-entry manifest:full-path="/" manifest:version="1.2" ' .
            'manifest:media-type="application/vnd.oasis.opendocument.text"/>' .
            '<manifest:file-entry manifest:full-path="content.xml" manifest:media-type="text/xml"/>' .
            '<manifest:file-entry manifest:full-path="styles.xml" manifest:media-type="text/xml"/>' .
            '<manifest:file-entry manifest:full-path="meta.xml" manifest:media-type="text/xml"/>' .
            '</manifest:manifest>';
        return self::zip([
            'mimetype' => 'application/vnd.oasis.opendocument.text',
            'content.xml' => $content,
            'styles.xml' => $stylesxml,
            'meta.xml' => $meta,
            'META-INF/manifest.xml' => $manifest,
        ], 'mimetype');
    }

    /**
     * Create a zip archive in memory.
     *
     * @param array $files name => content
     * @param string|null $stored Name of a file to store uncompressed (must be first).
     * @return string
     */
    protected static function zip(array $files, ?string $stored = null): string {
        $dir = make_request_directory();
        $path = $dir . '/export.zip';
        $zip = new \ZipArchive();
        if ($zip->open($path, \ZipArchive::CREATE | \ZipArchive::OVERWRITE) !== true) {
            throw new \moodle_exception('exportfailed', 'local_privacyscanner');
        }
        foreach ($files as $name => $content) {
            $zip->addFromString($name, $content);
            if ($name === $stored) {
                $zip->setCompressionName($name, \ZipArchive::CM_STORE);
            }
        }
        $zip->close();
        $data = file_get_contents($path);
        @unlink($path);
        return $data;
    }

    /**
     * Markdown cell text.
     *
     * @param mixed $cell
     * @return string
     */
    protected static function md_cell($cell): string {
        $cell = self::norm($cell);
        if (is_array($cell)) {
            $icons = [-1 => 'ℹ️', 0 => '🟢', 1 => '🟠', 2 => '🔴'];
            $text = ($icons[(int)$cell['s']] ?? '') . ' ' . $cell['t'];
        } else {
            $text = (string)$cell;
        }
        return str_replace(['|', "\r", "\n"], ['\\|', '', '<br>'], trim($text));
    }

    /**
     * Markdown document.
     *
     * @param array $blocks
     * @return string
     */
    public static function markdown(array $blocks): string {
        $out = '';
        foreach ($blocks as $b) {
            switch ($b['type']) {
                case 'h1':
                    $out .= '# ' . $b['text'] . "\n\n";
                    break;
                case 'h2':
                    $out .= '## ' . $b['text'] . "\n\n";
                    break;
                case 'h3':
                    $out .= str_repeat('#', $b['level'] ?? 3) . ' ' . $b['text'] . "\n\n";
                    break;
                case 'p':
                    $out .= $b['text'] . "\n\n";
                    break;
                case 'note':
                    $out .= '_' . str_replace("\n", ' ', $b['text']) . "_\n\n";
                    break;
                case 'list':
                    foreach ($b['items'] as $item) {
                        $out .= '- ' . str_replace("\n", ' ', $item) . "\n";
                    }
                    $out .= "\n";
                    break;
                case 'pagebreak':
                    $out .= "---\n\n";
                    break;
                case 'kv':
                case 'table':
                    $head = $b['type'] === 'kv' ? ['', ''] : $b['head'];
                    $out .= '| ' . implode(' | ', array_map([self::class, 'md_cell'], $head)) . " |\n";
                    $out .= '|' . str_repeat(' --- |', count($head)) . "\n";
                    foreach ($b['rows'] as $row) {
                        $out .= '| ' . implode(' | ', array_map([self::class, 'md_cell'], array_values($row))) . " |\n";
                    }
                    $out .= "\n";
                    break;
            }
        }
        return $out;
    }

    /**
     * Plain text of a cell.
     *
     * @param mixed $cell
     * @return string
     */
    protected static function plain($cell): string {
        $cell = self::norm($cell);
        return is_array($cell) ? (string)$cell['t'] : (string)$cell;
    }

    /**
     * CSV (UTF-8 with BOM, semicolon separated – opens directly in German Excel/LibreOffice).
     *
     * @param array $data
     * @return string
     */
    public static function csv(array $data): string {
        $delimiter = get_config('local_privacyscanner', 'csvdelimiter') === 'comma' ? ',' : ';';
        $fh = fopen('php://temp', 'w+');
        fwrite($fh, "\xEF\xBB\xBF");
        fputcsv($fh, $data['head'], $delimiter, '"', '');
        foreach ($data['rows'] as $row) {
            fputcsv($fh, array_map([self::class, 'plain'], $row), $delimiter, '"', '');
        }
        rewind($fh);
        $csv = stream_get_contents($fh);
        fclose($fh);
        return $csv;
    }

    /**
     * Send XLSX or ODS spreadsheet.
     *
     * @param report_base $r
     * @param string $format xlsx|ods
     * @param string $filename
     */
    protected static function send_spreadsheet(report_base $r, string $format, string $filename): void {
        send_file(self::spreadsheet($r, $format), $filename, 0, 0, true, true, self::FORMATS[$format][1]);
    }

    /**
     * XLSX or ODS spreadsheet as string (sheet 1: entries, sheet 2: summary).
     *
     * @param report_base $r
     * @param string $format xlsx|ods
     * @return string
     */
    public static function spreadsheet(report_base $r, string $format): string {
        $book = new \PhpOffice\PhpSpreadsheet\Spreadsheet();
        $style = function (?int $status, bool $head = false): array {
            $out = ['alignment' => ['wrapText' => true, 'vertical' => 'top']];
            if ($head) {
                $out['font'] = ['bold' => true];
                $out['fill'] = ['fillType' => 'solid', 'startColor' => ['rgb' => 'E9ECEF']];
            } else if ($status !== null) {
                $out['font'] = ['bold' => true, 'color' => ['rgb' => 'FFFFFF']];
                $out['fill'] = ['fillType' => 'solid', 'startColor' => ['rgb' => ltrim(status::color($status), '#')]];
            }
            return $out;
        };
        $put = function ($sheet, int $col, int $row, string $value, array $format) {
            $cell = \PhpOffice\PhpSpreadsheet\Cell\Coordinate::stringFromColumnIndex($col + 1) . $row;
            $sheet->setCellValueExplicit($cell, $value, \PhpOffice\PhpSpreadsheet\Cell\DataType::TYPE_STRING);
            $sheet->getStyle($cell)->applyFromArray($format);
        };
        $title = function (string $name): string {
            return \core_text::substr(str_replace(['*', ':', '/', '\\', '?', '[', ']'], ' ', $name), 0, 31);
        };

        // Sheet 1: entries.
        $data = $r->rows();
        $ws = $book->getActiveSheet();
        $ws->setTitle($title($r->sheetname()));
        foreach ($data['head'] as $c => $h) {
            $put($ws, $c, 1, (string)$h, $style(null, true));
        }
        foreach ($data['rows'] as $i => $row) {
            foreach (array_values($row) as $c => $cell) {
                $cell = self::norm($cell);
                if (is_array($cell)) {
                    $put($ws, $c, $i + 2, (string)$cell['t'], $style(status::clamp($cell['s'])));
                } else {
                    $put($ws, $c, $i + 2, (string)$cell, $style(null));
                }
            }
        }
        foreach (array_keys($data['head']) as $c) {
            $letter = \PhpOffice\PhpSpreadsheet\Cell\Coordinate::stringFromColumnIndex($c + 1);
            $ws->getColumnDimension($letter)->setWidth($c < 2 ? 30 : ($c < 13 ? 16 : 60));
        }

        // Sheet 2: summary.
        $ws2 = $book->createSheet();
        $ws2->setTitle($title(report::str('summary')));
        $row = 1;
        foreach ($r->blocks() as $b) {
            if ($b['type'] === 'kv') {
                foreach ($b['rows'] as $kv) {
                    $put($ws2, 0, $row, self::plain($kv[0]), $style(null, true));
                    $put($ws2, 1, $row, self::plain($kv[1]), $style(is_array($kv[1]) ? status::clamp($kv[1]['s']) : null));
                    $row++;
                }
                break;
            }
        }
        $ws2->getColumnDimension('A')->setWidth(30);
        $ws2->getColumnDimension('B')->setWidth(60);
        $book->setActiveSheetIndex(0);

        $file = make_request_directory() . '/sheet.' . $format;
        $writer = \PhpOffice\PhpSpreadsheet\IOFactory::createWriter($book, $format === 'ods' ? 'Ods' : 'Xlsx');
        $writer->save($file);
        $content = (string)file_get_contents($file);
        @unlink($file);
        $book->disconnectWorksheets();
        return $content;
    }

    /**
     * Generate a report file in any format (exports in the background).
     *
     * @param report_base $r
     * @param string $format One of FORMATS.
     * @return array ['filename', 'mimetype', 'content']
     */
    public static function generate(report_base $r, string $format): array {
        if (!isset(self::FORMATS[$format])) {
            throw new \moodle_exception('invalidformat', 'local_privacyscanner');
        }
        return self::render($r, $format);
    }
}
