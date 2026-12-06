<?php
/**
 * Shared export layer for the Report Centre — one Excel (.xlsx) writer and one
 * print/PDF route, so every report exports the same way and a client gets the
 * same-looking file no matter which report they ran.
 *
 * Excel: written by hand as a real OOXML .xlsx. There is no composer/vendor in
 * this project and ZipArchive is not guaranteed on the shared host, so the ZIP
 * container is emitted directly with the "store" (no compression) method — a
 * stored ZIP is just header + raw bytes + central directory, and Excel/Sheets/
 * Numbers/LibreOffice all open it. A genuine .xlsx matters here because the
 * previous CSV-with-a-BOM approach loses number formats: the client's finance
 * person wants RM columns that sum, and dates that sort as dates.
 *
 * PDF: no PDF library either, so "Download PDF" opens the same report with
 * ?print=1, which triggers the browser's own print dialog against the print
 * stylesheet in style.css. The user picks "Save as PDF". This keeps one source
 * of truth for the layout instead of a second renderer that drifts.
 *
 * Column spec used by both paths (and by the on-screen table, so all three stay
 * in step):
 *   ['label' => 'Amount', 'key' => 'amount', 'type' => 'money', 'width' => 14]
 * Types: text | money | int | number | date | percent.
 */

/* ---------------------------------------------------------------- toolbar -- */

/**
 * Excel + PDF buttons for a report page. Both carry the page's current filters
 * through unchanged (minus pagination), so the export is always exactly the
 * rows the user is looking at, not the unfiltered table.
 *
 * $dataset names which table on the page the Excel button exports, for pages
 * that show more than one (the attendance report has both per-mark records and
 * a per-teacher summary). It is read back as $_GET['dataset'].
 *
 * $withPrint is off for secondary sections: printing is per page, not per
 * table, so a second "Download PDF" button would just produce the same PDF.
 */
function report_toolbar(?string $dataset = null, bool $withPrint = true): string
{
    $params = $_GET;
    unset($params['page'], $params['export'], $params['print'], $params['dataset']);

    $excelParams = array_merge($params, ['export' => 'excel']);
    if ($dataset !== null) {
        $excelParams['dataset'] = $dataset;
    }

    $html = '<div class="report-toolbar">'
        . '<a class="report-export-btn" href="' . e('?' . http_build_query($excelParams)) . '">'
        . '<span aria-hidden="true">⬇</span> Download Excel</a>';

    if ($withPrint) {
        $html .= '<a class="report-export-btn" href="' . e('?' . http_build_query(array_merge($params, ['print' => '1']))) . '" target="_blank" rel="noopener">'
            . '<span aria-hidden="true">🖨</span> Download PDF</a>';
    }

    return $html . '</div>';
}

/** True when the page was opened by the "Download PDF" button. */
function report_is_print_mode(): bool
{
    return ($_GET['print'] ?? '') === '1';
}

/**
 * Letterhead shown only on the printed/PDF page (hidden on screen by CSS).
 * Carries the things a client needs to trust a printed figure: who produced it,
 * what filters were applied, and exactly when it was generated — a report with
 * no visible date range is not auditable.
 *
 * $filters: ['Date Range' => '01 Jan 2026 – 31 Jan 2026', 'Branch' => 'All']
 */
function report_print_head(string $title, array $filters = []): string
{
    // Letterhead for the PDF (hidden on screen). Brand band, title, the filters
    // as label/value chips, and who generated it when — a printed figure with no
    // date range or author is not auditable.
    $html = '<div class="report-print-head">'
        . '<div class="rph-band"><span class="rph-brand">EDU Mandarin (KL) 吉隆坡卓越汉语</span>'
        . '<span class="rph-app">' . e(APP_NAME) . '</span></div>'
        . '<h1 class="rph-title">' . e($title) . '</h1>';

    $chips = '';
    foreach ($filters as $label => $value) {
        if ($value === '' || $value === null) {
            continue;
        }
        $chips .= '<div class="rph-chip"><span>' . e($label) . '</span><b>' . e($value) . '</b></div>';
    }
    if ($chips !== '') {
        $html .= '<div class="rph-chips">' . $chips . '</div>';
    }

    $html .= '<p class="rph-generated">Generated ' . e(date('j M Y, g:i a', app_now()))
        . ' by ' . e($_SESSION['full_name'] ?? $_SESSION['username'] ?? 'System') . '</p>'
        . '</div>';

    return $html;
}

/**
 * Auto-opens the browser print dialog on a ?print=1 load. Deferred to the load
 * event so fonts and the table are laid out before the preview is captured —
 * printing from DOMContentLoaded gives a preview with fallback fonts.
 */
function report_print_script(): string
{
    if (!report_is_print_mode()) {
        return '';
    }

    return '<script>window.addEventListener("load", function () { setTimeout(function () { window.print(); }, 350); });</script>';
}

/* ------------------------------------------------------------ value prep -- */

/**
 * Formats one cell for the on-screen table, so the HTML table and the Excel
 * export never disagree about how a figure is rendered.
 */
function report_cell_display($value, string $type): string
{
    switch ($type) {
        case 'money':
            $v = (float)$value;
            return $v < 0
                ? '-RM' . number_format(abs($v), 2)
                : 'RM' . number_format($v, 2);
        case 'int':
            return number_format((int)$value);
        case 'number':
            return number_format((float)$value, 2);
        case 'percent':
            return number_format((float)$value, 1) . '%';
        case 'date':
            return ($value === null || $value === '' || $value === '0000-00-00')
                ? '—'
                : date('d M Y', strtotime((string)$value));
        case 'datetime':
            // Drops a midnight rather than printing "12:00 am": the reporting
            // columns that store a moment sit alongside historic rows the
            // backfill could not time, and a fake time reads worse than none.
            if ($value === null || $value === '' || $value === '0000-00-00') {
                return '—';
            }
            $ts = strtotime((string)$value);
            if ($ts === false) {
                return (string)$value;
            }
            return date('H:i:s', $ts) === '00:00:00'
                ? date('d M Y', $ts)
                : date('d M Y, g:i a', $ts);
        default:
            $s = trim((string)$value);
            return $s === '' ? '—' : $s;
    }
}

/* --------------------------------------------------------------- .xlsx ---- */

/**
 * Streams an .xlsx download and exits. Must be called before any output —
 * report pages therefore do their export check before including header.php.
 *
 * $sheet keys:
 *   title    string  — bold heading in row 1
 *   filters  array   — ['Date Range' => '…'] printed as context rows
 *   columns  array   — column spec (see file header)
 *   rows     array   — associative rows keyed to match the column spec
 *   totals   array   — optional totals row, same keys; rendered bold + shaded
 */
function report_send_excel(string $filename, array $sheet): void
{
    $columns = $sheet['columns'] ?? [];
    $rows    = $sheet['rows'] ?? [];
    $filters = $sheet['filters'] ?? [];
    $totals  = $sheet['totals'] ?? [];
    $title   = $sheet['title'] ?? 'Report';

    $colCount = max(1, count($columns));
    $xml      = [];
    $rowNum   = 0;

    // Title + filter context above the table. A client opening the file a month
    // later must be able to see what it covers without asking.
    $xml[] = xlsx_row(++$rowNum, [xlsx_cell_str(1, $rowNum, $title, 1)]);
    foreach ($filters as $label => $value) {
        if ($value === '' || $value === null) {
            continue;
        }
        $xml[] = xlsx_row(++$rowNum, [xlsx_cell_str(1, $rowNum, $label . ': ' . $value, 2)]);
    }
    $xml[] = xlsx_row(++$rowNum, [xlsx_cell_str(1, $rowNum,
        'Generated ' . date('d M Y, g:i a') . ' by ' . ($_SESSION['full_name'] ?? 'System'), 2)]);
    $xml[] = xlsx_row(++$rowNum, []); // spacer

    // Header row — frozen below, so it stays visible while scrolling a long report.
    $headerRowNum = ++$rowNum;
    $cells = [];
    foreach ($columns as $i => $col) {
        $cells[] = xlsx_cell_str($i + 1, $headerRowNum, (string)$col['label'], 3);
    }
    $xml[] = xlsx_row($headerRowNum, $cells);

    foreach ($rows as $row) {
        $rowNum++;
        $cells = [];
        foreach ($columns as $i => $col) {
            $cells[] = xlsx_cell($i + 1, $rowNum, $row[$col['key']] ?? null, $col['type'] ?? 'text', false);
        }
        $xml[] = xlsx_row($rowNum, $cells);
    }

    if ($totals) {
        $rowNum++;
        $cells = [];
        foreach ($columns as $i => $col) {
            $key = $col['key'];
            if (array_key_exists($key, $totals)) {
                $cells[] = xlsx_cell($i + 1, $rowNum, $totals[$key], $col['type'] ?? 'text', true);
            } else {
                // First column with no total of its own carries the "TOTAL" label.
                $cells[] = xlsx_cell_str($i + 1, $rowNum, $i === 0 ? 'TOTAL' : '', 12);
            }
        }
        $xml[] = xlsx_row($rowNum, $cells);
    }

    $lastCol  = xlsx_col_letter($colCount);
    $sheetXml = '<?xml version="1.0" encoding="UTF-8" standalone="yes"?>'
        . '<worksheet xmlns="http://schemas.openxmlformats.org/spreadsheetml/2006/main">'
        . '<sheetPr><pageSetUpPr fitToPage="1"/></sheetPr>'
        . '<dimension ref="A1:' . $lastCol . max(1, $rowNum) . '"/>'
        . '<sheetViews><sheetView workbookViewId="0" showGridLines="0">'
        . '<pane ySplit="' . $headerRowNum . '" topLeftCell="A' . ($headerRowNum + 1) . '" activePane="bottomLeft" state="frozen"/>'
        . '</sheetView></sheetViews>'
        . '<sheetFormatPr defaultRowHeight="15"/>'
        . xlsx_cols($columns)
        . '<sheetData>' . implode('', $xml) . '</sheetData>'
        . '<autoFilter ref="A' . $headerRowNum . ':' . $lastCol . max($headerRowNum, $rowNum) . '"/>'
        . '<pageMargins left="0.4" right="0.4" top="0.6" bottom="0.6" header="0.3" footer="0.3"/>'
        . '<pageSetup orientation="landscape" fitToWidth="1" fitToHeight="0"/>'
        . '</worksheet>';

    $files = [
        '[Content_Types].xml'      => xlsx_content_types(),
        '_rels/.rels'              => xlsx_root_rels(),
        'xl/workbook.xml'          => xlsx_workbook(),
        'xl/_rels/workbook.xml.rels' => xlsx_workbook_rels(),
        'xl/styles.xml'            => xlsx_styles(),
        'xl/worksheets/sheet1.xml' => $sheetXml,
    ];

    $zip = zip_build_store($files);

    // Any stray output (a notice, a stray newline in an include) corrupts the
    // download, so discard whatever buffers are open before sending bytes.
    while (ob_get_level() > 0) {
        ob_end_clean();
    }

    header('Content-Type: application/vnd.openxmlformats-officedocument.spreadsheetml.sheet');
    header('Content-Disposition: attachment; filename="' . $filename . '.xlsx"');
    header('Content-Length: ' . strlen($zip));
    header('Cache-Control: max-age=0, must-revalidate');
    header('Pragma: public');
    echo $zip;
    exit;
}

/** Column widths — falls back to a readable default when a spec omits one. */
function xlsx_cols(array $columns): string
{
    if (!$columns) {
        return '';
    }

    $out = '<cols>';
    foreach ($columns as $i => $col) {
        $width = $col['width'] ?? (in_array($col['type'] ?? 'text', ['money', 'number'], true) ? 14 : 18);
        $out .= '<col min="' . ($i + 1) . '" max="' . ($i + 1) . '" width="' . (float)$width . '" customWidth="1"/>';
    }
    return $out . '</cols>';
}

function xlsx_row(int $rowNum, array $cells): string
{
    return '<row r="' . $rowNum . '">' . implode('', $cells) . '</row>';
}

/** Spreadsheet column index (1-based) to letter: 1→A, 27→AA. */
function xlsx_col_letter(int $index): string
{
    $letter = '';
    while ($index > 0) {
        $mod    = ($index - 1) % 26;
        $letter = chr(65 + $mod) . $letter;
        $index  = (int)(($index - $mod) / 26);
    }
    return $letter;
}

/**
 * Inline string cell. Inline strings avoid a sharedStrings.xml part entirely —
 * one less file to keep consistent, at a small size cost that does not matter
 * for report-sized exports.
 */
function xlsx_cell_str(int $col, int $row, string $value, int $style = 0): string
{
    $ref = xlsx_col_letter($col) . $row;
    if ($value === '') {
        return '<c r="' . $ref . '" s="' . $style . '"/>';
    }
    return '<c r="' . $ref . '" s="' . $style . '" t="inlineStr"><is><t xml:space="preserve">'
        . xlsx_escape($value) . '</t></is></c>';
}

/**
 * Typed cell. Money/int/number/percent are written as real numbers so the
 * client can sum and sort them; dates as real date serials for the same reason.
 * $isTotal picks the bold + shaded variant of the same format.
 */
function xlsx_cell(int $col, int $row, $value, string $type, bool $isTotal = false): string
{
    $ref = xlsx_col_letter($col) . $row;

    // A null numeric means "not applicable", not zero — e.g. the returned amount
    // of a deposit still being held. Writing 0 there would read as "returned
    // nothing" and would drag any average the client builds on the column.
    if ($value === null && in_array($type, ['money', 'int', 'number', 'percent'], true)) {
        return '<c r="' . $ref . '" s="' . ($isTotal ? 12 : 4) . '"/>';
    }

    switch ($type) {
        case 'money':
            $style = $isTotal ? 10 : 5;
            return '<c r="' . $ref . '" s="' . $style . '"><v>' . round((float)$value, 2) . '</v></c>';

        case 'int':
            $style = $isTotal ? 11 : 6;
            return '<c r="' . $ref . '" s="' . $style . '"><v>' . (int)$value . '</v></c>';

        case 'number':
            $style = $isTotal ? 10 : 5;
            return '<c r="' . $ref . '" s="' . $style . '"><v>' . round((float)$value, 2) . '</v></c>';

        case 'percent':
            $style = $isTotal ? 11 : 8;
            return '<c r="' . $ref . '" s="' . $style . '"><v>' . round((float)$value, 2) . '</v></c>';

        case 'date':
            $serial = xlsx_date_serial($value);
            if ($serial === null) {
                return xlsx_cell_str($col, $row, '', $isTotal ? 12 : 4);
            }
            return '<c r="' . $ref . '" s="' . ($isTotal ? 12 : 7) . '"><v>' . $serial . '</v></c>';

        case 'datetime':
            // Written as text, not a date serial: the date styles in this
            // workbook carry a day-only number format, so a serial with a time
            // fraction would round-trip into Excel and display the time back to
            // the reader as nothing at all.
            return xlsx_cell_str($col, $row, report_cell_display($value, 'datetime'), $isTotal ? 12 : 4);

        default:
            return xlsx_cell_str($col, $row, trim((string)$value), $isTotal ? 12 : 4);
    }
}

/**
 * Y-m-d (or any strtotime-able date) to an Excel serial — whole days since the
 * 1899-12-30 epoch. Computed in UTC on both sides so a server timezone with a
 * DST shift can never move a date by one day.
 */
function xlsx_date_serial($value): ?int
{
    if ($value === null || $value === '' || $value === '0000-00-00') {
        return null;
    }

    try {
        $date  = new DateTimeImmutable((string)$value, new DateTimeZone('UTC'));
        $epoch = new DateTimeImmutable('1899-12-30 00:00:00', new DateTimeZone('UTC'));
    } catch (Exception $e) {
        return null;
    }

    return (int)floor(($date->getTimestamp() - $epoch->getTimestamp()) / 86400);
}

function xlsx_escape(string $value): string
{
    // Control characters are illegal in XML 1.0 and make Excel reject the whole
    // file — a stray one in a free-text remark would otherwise break the export.
    $value = preg_replace('/[\x00-\x08\x0B\x0C\x0E-\x1F]/u', '', $value) ?? $value;
    return htmlspecialchars($value, ENT_QUOTES | ENT_XML1, 'UTF-8');
}

/* ------------------------------------------------------- .xlsx boilerplate */

function xlsx_content_types(): string
{
    return '<?xml version="1.0" encoding="UTF-8" standalone="yes"?>'
        . '<Types xmlns="http://schemas.openxmlformats.org/package/2006/content-types">'
        . '<Default Extension="rels" ContentType="application/vnd.openxmlformats-package.relationships+xml"/>'
        . '<Default Extension="xml" ContentType="application/xml"/>'
        . '<Override PartName="/xl/workbook.xml" ContentType="application/vnd.openxmlformats-officedocument.spreadsheetml.sheet.main+xml"/>'
        . '<Override PartName="/xl/worksheets/sheet1.xml" ContentType="application/vnd.openxmlformats-officedocument.spreadsheetml.worksheet+xml"/>'
        . '<Override PartName="/xl/styles.xml" ContentType="application/vnd.openxmlformats-officedocument.spreadsheetml.styles+xml"/>'
        . '</Types>';
}

function xlsx_root_rels(): string
{
    return '<?xml version="1.0" encoding="UTF-8" standalone="yes"?>'
        . '<Relationships xmlns="http://schemas.openxmlformats.org/package/2006/relationships">'
        . '<Relationship Id="rId1" Type="http://schemas.openxmlformats.org/officeDocument/2006/relationships/officeDocument" Target="xl/workbook.xml"/>'
        . '</Relationships>';
}

function xlsx_workbook(): string
{
    return '<?xml version="1.0" encoding="UTF-8" standalone="yes"?>'
        . '<workbook xmlns="http://schemas.openxmlformats.org/spreadsheetml/2006/main"'
        . ' xmlns:r="http://schemas.openxmlformats.org/officeDocument/2006/relationships">'
        . '<sheets><sheet name="Report" sheetId="1" r:id="rId1"/></sheets>'
        . '</workbook>';
}

function xlsx_workbook_rels(): string
{
    return '<?xml version="1.0" encoding="UTF-8" standalone="yes"?>'
        . '<Relationships xmlns="http://schemas.openxmlformats.org/package/2006/relationships">'
        . '<Relationship Id="rId1" Type="http://schemas.openxmlformats.org/officeDocument/2006/relationships/worksheet" Target="worksheets/sheet1.xml"/>'
        . '<Relationship Id="rId2" Type="http://schemas.openxmlformats.org/officeDocument/2006/relationships/styles" Target="styles.xml"/>'
        . '</Relationships>';
}

/**
 * Style table. Indices are referenced by the s="" attributes above:
 *   0 general · 1 title · 2 subtitle · 3 header · 4 text · 5 money · 6 int
 *   7 date · 8 percent · 10 total money · 11 total int · 12 total text
 */
function xlsx_styles(): string
{
    return '<?xml version="1.0" encoding="UTF-8" standalone="yes"?>'
        . '<styleSheet xmlns="http://schemas.openxmlformats.org/spreadsheetml/2006/main">'
        . '<numFmts count="4">'
        . '<numFmt numFmtId="164" formatCode="&quot;RM&quot;#,##0.00;[Red]&quot;-RM&quot;#,##0.00"/>'
        . '<numFmt numFmtId="165" formatCode="dd\ mmm\ yyyy"/>'
        . '<numFmt numFmtId="166" formatCode="#,##0"/>'
        . '<numFmt numFmtId="167" formatCode="0.0&quot;%&quot;"/>'
        . '</numFmts>'
        . '<fonts count="5">'
        . '<font><sz val="11"/><name val="Calibri"/></font>'
        . '<font><b/><sz val="15"/><color rgb="FF8B451E"/><name val="Calibri"/></font>'
        . '<font><i/><sz val="10"/><color rgb="FF6D584A"/><name val="Calibri"/></font>'
        . '<font><b/><sz val="11"/><color rgb="FFFFFFFF"/><name val="Calibri"/></font>'
        . '<font><b/><sz val="11"/><name val="Calibri"/></font>'
        . '</fonts>'
        . '<fills count="4">'
        . '<fill><patternFill patternType="none"/></fill>'
        . '<fill><patternFill patternType="gray125"/></fill>'
        . '<fill><patternFill patternType="solid"><fgColor rgb="FF8B451E"/><bgColor indexed="64"/></patternFill></fill>'
        . '<fill><patternFill patternType="solid"><fgColor rgb="FFF5EEE4"/><bgColor indexed="64"/></patternFill></fill>'
        . '</fills>'
        . '<borders count="2">'
        . '<border><left/><right/><top/><bottom/><diagonal/></border>'
        . '<border>'
        . '<left style="thin"><color rgb="FFD8CABB"/></left><right style="thin"><color rgb="FFD8CABB"/></right>'
        . '<top style="thin"><color rgb="FFD8CABB"/></top><bottom style="thin"><color rgb="FFD8CABB"/></bottom>'
        . '<diagonal/></border>'
        . '</borders>'
        . '<cellStyleXfs count="1"><xf numFmtId="0" fontId="0" fillId="0" borderId="0"/></cellStyleXfs>'
        . '<cellXfs count="13">'
        . '<xf numFmtId="0" fontId="0" fillId="0" borderId="0" xfId="0"/>'                                                        // 0 general
        . '<xf numFmtId="0" fontId="1" fillId="0" borderId="0" xfId="0" applyFont="1"/>'                                          // 1 title
        . '<xf numFmtId="0" fontId="2" fillId="0" borderId="0" xfId="0" applyFont="1"/>'                                          // 2 subtitle
        . '<xf numFmtId="0" fontId="3" fillId="2" borderId="1" xfId="0" applyFont="1" applyFill="1" applyBorder="1" applyAlignment="1"><alignment vertical="center" wrapText="1"/></xf>' // 3 header
        . '<xf numFmtId="0" fontId="0" fillId="0" borderId="1" xfId="0" applyBorder="1"/>'                                        // 4 text
        . '<xf numFmtId="164" fontId="0" fillId="0" borderId="1" xfId="0" applyNumberFormat="1" applyBorder="1"/>'                // 5 money
        . '<xf numFmtId="166" fontId="0" fillId="0" borderId="1" xfId="0" applyNumberFormat="1" applyBorder="1"/>'                // 6 int
        . '<xf numFmtId="165" fontId="0" fillId="0" borderId="1" xfId="0" applyNumberFormat="1" applyBorder="1"/>'                // 7 date
        . '<xf numFmtId="167" fontId="0" fillId="0" borderId="1" xfId="0" applyNumberFormat="1" applyBorder="1"/>'                // 8 percent
        . '<xf numFmtId="0" fontId="0" fillId="0" borderId="0" xfId="0"/>'                                                        // 9 spare
        . '<xf numFmtId="164" fontId="4" fillId="3" borderId="1" xfId="0" applyNumberFormat="1" applyFont="1" applyFill="1" applyBorder="1"/>' // 10 total money
        . '<xf numFmtId="166" fontId="4" fillId="3" borderId="1" xfId="0" applyNumberFormat="1" applyFont="1" applyFill="1" applyBorder="1"/>' // 11 total int
        . '<xf numFmtId="0" fontId="4" fillId="3" borderId="1" xfId="0" applyFont="1" applyFill="1" applyBorder="1"/>'            // 12 total text
        . '</cellXfs>'
        . '<cellStyles count="1"><cellStyle name="Normal" xfId="0" builtinId="0"/></cellStyles>'
        . '</styleSheet>';
}

/* ------------------------------------------------------------ zip writer -- */

/**
 * Builds a ZIP archive in memory from [path => contents], using the "store"
 * method (compression 0). Written by hand rather than via ZipArchive because
 * that extension is not guaranteed on the host — and an .xlsx only needs the
 * container to be valid, not compressed.
 *
 * @param array<string,string> $files
 */
function zip_build_store(array $files): string
{
    $local   = '';
    $central = '';
    $offset  = 0;
    $count   = 0;

    [$dosTime, $dosDate] = zip_dos_datetime(time());

    foreach ($files as $name => $contents) {
        $crc  = crc32($contents);
        $size = strlen($contents);

        $header = "\x50\x4b\x03\x04"          // local file header signature
            . pack('v', 20)                    // version needed to extract (2.0)
            . pack('v', 0)                     // general purpose flags
            . pack('v', 0)                     // compression method: store
            . pack('v', $dosTime)
            . pack('v', $dosDate)
            . pack('V', $crc)
            . pack('V', $size)                 // compressed size == uncompressed
            . pack('V', $size)
            . pack('v', strlen($name))
            . pack('v', 0)                     // extra field length
            . $name;

        $local .= $header . $contents;

        $central .= "\x50\x4b\x01\x02"        // central directory header signature
            . pack('v', 20)                    // version made by
            . pack('v', 20)                    // version needed
            . pack('v', 0)
            . pack('v', 0)
            . pack('v', $dosTime)
            . pack('v', $dosDate)
            . pack('V', $crc)
            . pack('V', $size)
            . pack('V', $size)
            . pack('v', strlen($name))
            . pack('v', 0)                     // extra
            . pack('v', 0)                     // comment
            . pack('v', 0)                     // disk number start
            . pack('v', 0)                     // internal attributes
            . pack('V', 32)                    // external attributes (archive)
            . pack('V', $offset)
            . $name;

        $offset = strlen($local);
        $count++;
    }

    $eocd = "\x50\x4b\x05\x06"                // end of central directory
        . pack('v', 0)                         // this disk
        . pack('v', 0)                         // disk with central directory
        . pack('v', $count)
        . pack('v', $count)
        . pack('V', strlen($central))
        . pack('V', strlen($local))
        . pack('v', 0);                        // comment length

    return $local . $central . $eocd;
}

/** Unix timestamp to the packed DOS time/date pair a ZIP header expects. */
function zip_dos_datetime(int $timestamp): array
{
    $y = (int)date('Y', $timestamp);
    $m = (int)date('n', $timestamp);
    $d = (int)date('j', $timestamp);
    $h = (int)date('G', $timestamp);
    $i = (int)date('i', $timestamp);
    $s = (int)date('s', $timestamp);

    // DOS dates start at 1980 and store seconds in 2-second units.
    $dosTime = ($h << 11) | ($i << 5) | (int)($s / 2);
    $dosDate = (($y - 1980) << 9) | ($m << 5) | $d;

    return [$dosTime, $dosDate];
}
