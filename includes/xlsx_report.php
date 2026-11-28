<?php
/**
 * XlsxReport — منشئ تقارير Excel أصلي (بدون مكتبات خارجية).
 * يدعم: جداول Excel رسمية، تجميد الرأس، ألوان وأرقام، مخططات أعمدة ودائرية.
 *
 * تنسيق الخلية: [type, value, style]
 *   type: 'inline' | 'num' | 'formula'
 *   style: فهرس النمط (انظر styles_xml)
 */

if (!class_exists('XlsxReport')) {
    class XlsxReport
    {
        private array $sheets = [];
        private int $chartSeq = 0;
        private int $tableSeq = 0;

        /** إضافة ورقة */
        public function addSheet(string $name, array $rows, array $options = []): void
        {
            $this->sheets[] = [
                'name' => $this->safeName($name),
                'rows' => $rows,
                'freeze' => (int)($options['freeze'] ?? 0),
                'table' => $options['table'] ?? null, // ['ref'=>..., 'columns'=>[...]]
                'filter' => $options['filter'] ?? null,
                'charts' => $options['charts'] ?? [],
            ];
        }

        private function safeName(string $name): string
        {
            $name = preg_replace('/[\\\\\/\?\*\[\]:]/u', '_', trim($name));
            $name = mb_substr($name, 0, 31, 'UTF-8');
            return $name === '' ? 'Sheet' : $name;
        }

        public static function esc($v): string
        {
            $v = preg_replace('/[\x00-\x08\x0B\x0C\x0E-\x1F]/u', '', (string)$v);
            return htmlspecialchars($v, ENT_QUOTES | ENT_XML1, 'UTF-8');
        }

        public static function col(int $n): string
        {
            $s = '';
            while ($n > 0) { $n--; $s = chr(65 + ($n % 26)) . $s; $n = intdiv($n, 26); }
            return $s;
        }

        private function visLen($v): int
        {
            $v = (string)$v;
            $len = 0;
            $max = mb_strlen($v, 'UTF-8');
            for ($i = 0; $i < $max; $i++) {
                $c = mb_substr($v, $i, 1, 'UTF-8');
                $len += strlen($c) > 1 ? 2 : 1;
            }
            return $len;
        }

        private function sheetXml(array $sheet, int $index): string
        {
            $rows = $sheet['rows'];
            $numCols = 1;
            foreach ($rows as $row) $numCols = max($numCols, count($row));

            $widths = array_fill(0, $numCols, 0);
            foreach ($rows as $row) {
                foreach ($row as $ci => $cell) {
                    $txt = ($cell[1] ?? '') === 'num' ? number_format((float)$cell[0], 2) : (string)($cell[0] ?? '');
                    $w = $this->visLen($txt);
                    if ($w > $widths[$ci]) $widths[$ci] = $w;
                }
            }

            $xml = '<?xml version="1.0" encoding="UTF-8" standalone="yes"?>' . "\n"
                . '<worksheet xmlns="http://schemas.openxmlformats.org/spreadsheetml/2006/main"'
                . ' xmlns:r="http://schemas.openxmlformats.org/officeDocument/2006/relationships">'
                . '<dimension ref="A1:' . self::col($numCols) . max(1, count($rows)) . '"/>'
                . '<sheetViews><sheetView workbookViewId="0" rightToLeft="1" showGridLines="0">';

            if ($sheet['freeze'] > 0) {
                $fr = $sheet['freeze'] + 1;
                $xml .= '<pane ySplit="' . $sheet['freeze'] . '" topLeftCell="A' . $fr . '" activePane="bottomLeft" state="frozen"/>'
                    . '<selection pane="bottomLeft" activeCell="A' . $fr . '" sqref="A' . $fr . '"/>';
            }
            $xml .= '</sheetView></sheetViews><sheetFormatPr defaultRowHeight="16"/>';
            $xml .= '<cols>';
            foreach ($widths as $i => $w) {
                $xml .= '<col min="' . ($i + 1) . '" max="' . ($i + 1) . '" width="' . min(60, max(9, $w + 2)) . '" customWidth="1"/>';
            }
            $xml .= '</cols><sheetData>';

            foreach ($rows as $ri => $row) {
                $rn = $ri + 1;
                $xml .= '<row r="' . $rn . '" ht="17" customHeight="1">';
                foreach ($row as $ci => $cell) {
                    $v = $cell[0] ?? '';
                    $t = $cell[1] ?? 'inline';
                    $s = $cell[2] ?? 0;
                    $ref = self::col($ci + 1) . $rn;
                    $sAttr = $s ? ' s="' . (int)$s . '"' : '';
                    if ($t === 'num') {
                        $xml .= '<c r="' . $ref . '"' . $sAttr . '><v>' . self::esc((string)(float)$v) . '</v></c>';
                    } elseif ($t === 'formula') {
                        $xml .= '<c r="' . $ref . '"' . $sAttr . '><f>' . self::esc($v) . '</f></c>';
                    } else {
                        $xml .= '<c r="' . $ref . '"' . $sAttr . ' t="inlineStr"><is><t xml:space="preserve">' . self::esc($v) . '</t></is></c>';
                    }
                }
                $xml .= '</row>';
            }
            $xml .= '</sheetData>';

            // ترتيب عناصر الورقة حسب مخطط OOXML: autoFilter ← drawing ← tableParts
            if (empty($sheet['table']) && !empty($sheet['filter'])) {
                $xml .= '<autoFilter ref="' . self::esc($sheet['filter']) . '"/>';
            }
            if (!empty($sheet['charts'])) {
                $xml .= '<drawing r:id="rId2"/>';
            }
            // جدول Excel رسمي (يوفّر الفلاتر والتنسيق المتباين)
            if (!empty($sheet['table'])) {
                $xml .= '<tableParts count="1"><tablePart r:id="rId1"/></tableParts>';
            }

            return $xml . '</worksheet>';
        }

        private function tableXml(array $table, int $num): string
        {
            $ref = (string)($table['ref'] ?? 'A1:A1');
            $cols = $table['columns'] ?? [];
            $xml = '<?xml version="1.0" encoding="UTF-8" standalone="yes"?>' . "\n"
                . '<table xmlns="http://schemas.openxmlformats.org/spreadsheetml/2006/main"'
                . ' id="' . $num . '" name="Table' . $num . '" displayName="Table' . $num . '" ref="' . self::esc($ref) . '" totalsRowShown="0">'
                . '<autoFilter ref="' . self::esc($ref) . '"/>';
            if (!empty($cols)) {
                $xml .= '<tableColumns count="' . count($cols) . '">';
                foreach ($cols as $i => $c) {
                    $xml .= '<tableColumn id="' . ($i + 1) . '" name="' . self::esc($c) . '"/>';
                }
                $xml .= '</tableColumns>';
            }
            $xml .= '<tableStyleInfo name="TableStyleMedium2" showFirstColumn="0" showLastColumn="0" showRowStripes="1" showColumnStripes="0"/>';
            return $xml . '</table>';
        }

        private function drawingXml(array $charts, int $num): string
        {
            $xml = '<?xml version="1.0" encoding="UTF-8" standalone="yes"?>' . "\n"
                . '<xdr:wsDr xmlns:xdr="http://schemas.openxmlformats.org/drawingml/2006/spreadsheetDrawing"'
                . ' xmlns:a="http://schemas.openxmlformats.org/drawingml/2006/main"'
                . ' xmlns:c="http://schemas.openxmlformats.org/drawingml/2006/chart"'
                . ' xmlns:r="http://schemas.openxmlformats.org/officeDocument/2006/relationships">';
            foreach ($charts as $i => $ch) {
                $fromCol = (int)($ch['col'] ?? 0);
                $fromRow = (int)($ch['row'] ?? 2);
                $cols = (int)($ch['width'] ?? 14);
                $rowH = (int)($ch['height'] ?? 16);
                $id = ($num * 100) + $i + 2;
                $xml .= '<xdr:twoCellAnchor editAs="oneCell">'
                    . '<xdr:from><xdr:col>' . $fromCol . '</xdr:col><xdr:colOff>0</xdr:colOff><xdr:row>' . $fromRow . '</xdr:row><xdr:rowOff>0</xdr:rowOff></xdr:from>'
                    . '<xdr:to><xdr:col>' . ($fromCol + $cols) . '</xdr:col><xdr:colOff>0</xdr:colOff><xdr:row>' . ($fromRow + $rowH) . '</xdr:row><xdr:rowOff>0</xdr:rowOff></xdr:to>'
                    . '<xdr:graphicFrame macro=""><xdr:nvGraphicFramePr>'
                    . '<xdr:cNvPr id="' . $id . '" name="Chart ' . $id . '"/><xdr:cNvGraphicFramePr/></xdr:nvGraphicFramePr>'
                    . '<xdr:xfrm><a:off x="0" y="0"/><a:ext cx="0" cy="0"/></xdr:xfrm>'
                    . '<a:graphic><a:graphicData uri="http://schemas.openxmlformats.org/drawingml/2006/chart">'
                    . '<c:chart r:id="rId' . ($i + 1) . '"/>'
                    . '</a:graphicData></a:graphic></xdr:graphicFrame><xdr:clientData/></xdr:twoCellAnchor>';
            }
            return $xml . '</xdr:wsDr>';
        }

        private function chartXml(array $ch): string
        {
            $cats = $ch['cats'] ?? [];   // مصفوفة أسماء
            $vals = $ch['vals'] ?? [];   // مصفوفة أرقام
            $catRef = (string)($ch['cat_ref'] ?? '');
            $valRef = (string)($ch['val_ref'] ?? '');
            $title = (string)($ch['title'] ?? '');
            $type = ($ch['type'] ?? 'bar') === 'pie' ? 'pie' : 'bar';

            $catCache = '<c:strCache><c:ptCount val="' . count($cats) . '"/>';
            foreach ($cats as $i => $v) {
                $catCache .= '<c:pt idx="' . $i . '"><c:v>' . self::esc($v) . '</c:v></c:pt>';
            }
            $catCache .= '</c:strCache>';
            $valCache = '<c:numCache><c:formatCode>General</c:formatCode><c:ptCount val="' . count($vals) . '"/>';
            foreach ($vals as $i => $v) {
                $valCache .= '<c:pt idx="' . $i . '"><c:v>' . self::esc((string)(float)$v) . '</c:v></c:pt>';
            }
            $valCache .= '</c:numCache>';

            $xml = '<?xml version="1.0" encoding="UTF-8" standalone="yes"?>' . "\n"
                . '<c:chartSpace xmlns:c="http://schemas.openxmlformats.org/drawingml/2006/chart"'
                . ' xmlns:a="http://schemas.openxmlformats.org/drawingml/2006/main"'
                . ' xmlns:r="http://schemas.openxmlformats.org/officeDocument/2006/relationships">'
                . '<c:chart><c:title><c:tx><c:rich><a:bodyPr/><a:lstStyle/><a:p><a:r>'
                . '<a:rPr lang="ar"/><a:t>' . self::esc($title) . '</a:t></a:r></a:p></c:rich></c:tx>'
                . '<c:overlay val="0"/></c:title>'
                . '<c:autoTitleDeleted val="0"/><c:plotArea><c:layout/>';

            $series = '<c:ser><c:idx val="0"/><c:order val="0"/>'
                . '<c:tx><c:v>الإجمالي</c:v></c:tx>'
                . '<c:cat><c:strRef><c:f>' . self::esc($catRef) . '</c:f>' . $catCache . '</c:strRef></c:cat>'
                . '<c:val><c:numRef><c:f>' . self::esc($valRef) . '</c:f>' . $valCache . '</c:numRef></c:val></c:ser>';

            if ($type === 'pie') {
                $xml .= '<c:pieChart><c:varyColors val="1"/>' . $series
                    . '<c:dLbls><c:showLegendKey val="0"/><c:showVal val="1"/><c:showPercent val="0"/><c:showCatName val="1"/></c:dLbls>'
                    . '</c:pieChart>';
            } else {
                $xml .= '<c:barChart><c:barDir val="col"/><c:grouping val="clustered"/><c:varyColors val="0"/>'
                    . $series
                    . '<c:gapWidth val="120"/>'
                    . '<c:axId val="111"/><c:axId val="112"/></c:barChart>'
                    . '<c:catAx><c:axId val="111"/><c:scaling><c:orientation val="minMax"/></c:scaling><c:delete val="0"/>'
                    . '<c:axPos val="b"/><c:crossAx val="112"/></c:catAx>'
                    . '<c:valAx><c:axId val="112"/><c:scaling><c:orientation val="minMax"/></c:scaling><c:delete val="0"/>'
                    . '<c:axPos val="l"/><c:numFmt formatCode="#,##0.00" sourceLinked="1"/><c:crossAx val="111"/></c:valAx>';
            }

            $xml .= '</c:plotArea><c:legend><c:legendPos val="b"/></c:legend>'
                . '<c:plotVisOnly val="1"/><c:dispBlanksAs val="gap"/></c:chart></c:chartSpace>';
            return $xml;
        }

        private function stylesXml(): string
        {
            return '<?xml version="1.0" encoding="UTF-8" standalone="yes"?>' . "\n"
                . '<styleSheet xmlns="http://schemas.openxmlformats.org/spreadsheetml/2006/main">'
                . '<numFmts count="2"><numFmt numFmtId="164" formatCode="#,##0.00"/><numFmt numFmtId="165" formatCode="yyyy-mm-dd"/></numFmts>'
                . '<fonts count="8">'
                . '<font><sz val="11"/><name val="Calibri"/></font>'
                . '<font><b/><sz val="11"/><color rgb="FFFFFFFF"/><name val="Calibri"/></font>'
                . '<font><b/><sz val="11"/><name val="Calibri"/></font>'
                . '<font><b/><sz val="14"/><color rgb="FF1F4E79"/><name val="Calibri"/></font>'
                . '<font><sz val="11"/><color rgb="FF8B0000"/><name val="Calibri"/></font>'
                . '<font><sz val="11"/><color rgb="FF28A745"/><name val="Calibri"/></font>'
                . '<font><b/><sz val="12"/><color rgb="FFFFFFFF"/><name val="Calibri"/></font>'
                . '<font><b/><sz val="11"/><color rgb="FF1F4E79"/><name val="Calibri"/></font>'
                . '</fonts>'
                . '<fills count="5">'
                . '<fill><patternFill patternType="none"/></fill>'
                . '<fill><patternFill patternType="gray125"/></fill>'
                . '<fill><patternFill patternType="solid"><fgColor rgb="FF2F5496"/><bgColor indexed="64"/></patternFill></fill>'
                . '<fill><patternFill patternType="solid"><fgColor rgb="FFE8F5E9"/><bgColor indexed="64"/></patternFill></fill>'
                . '<fill><patternFill patternType="solid"><fgColor rgb="FFFDE8E8"/><bgColor indexed="64"/></patternFill></fill>'
                . '</fills>'
                . '<borders count="1"><border><left/><right/><top/><bottom/><diagonal/></border></borders>'
                . '<cellStyleXfs count="1"><xf numFmtId="0" fontId="0" fillId="0" borderId="0"/></cellStyleXfs>'
                . '<cellXfs count="17">'
                . '<xf numFmtId="0" fontId="0" fillId="0" borderId="0" xfId="0"/>'
                . '<xf numFmtId="0" fontId="1" fillId="2" borderId="0" xfId="0" applyFont="1" applyFill="1"/>'
                . '<xf numFmtId="164" fontId="0" fillId="0" borderId="0" xfId="0" applyNumberFormat="1"/>'
                . '<xf numFmtId="165" fontId="0" fillId="0" borderId="0" xfId="0" applyNumberFormat="1"/>'
                . '<xf numFmtId="164" fontId="2" fillId="3" borderId="0" xfId="0" applyNumberFormat="1" applyFont="1" applyFill="1"/>'
                . '<xf numFmtId="0" fontId="2" fillId="3" borderId="0" xfId="0" applyFont="1" applyFill="1"/>'
                . '<xf numFmtId="0" fontId="4" fillId="4" borderId="0" xfId="0" applyFont="1" applyFill="1"/>'
                . '<xf numFmtId="164" fontId="4" fillId="4" borderId="0" xfId="0" applyNumberFormat="1" applyFont="1" applyFill="1"/>'
                . '<xf numFmtId="165" fontId="4" fillId="4" borderId="0" xfId="0" applyNumberFormat="1" applyFont="1" applyFill="1"/>'
                . '<xf numFmtId="0" fontId="3" fillId="0" borderId="0" xfId="0" applyFont="1"/>'
                . '<xf numFmtId="0" fontId="7" fillId="0" borderId="0" xfId="0" applyFont="1"/>'
                . '<xf numFmtId="0" fontId="5" fillId="0" borderId="0" xfId="0" applyFont="1"/>'
                . '<xf numFmtId="0" fontId="2" fillId="0" borderId="0" xfId="0" applyFont="1"/>'
                . '<xf numFmtId="0" fontId="6" fillId="2" borderId="0" xfId="0" applyFont="1" applyFill="1"/>'
                . '<xf numFmtId="164" fontId="2" fillId="0" borderId="0" xfId="0" applyNumberFormat="1" applyFont="1"/>'
                . '<xf numFmtId="164" fontId="5" fillId="3" borderId="0" xfId="0" applyNumberFormat="1" applyFont="1" applyFill="1"/>'
                . '<xf numFmtId="0" fontId="4" fillId="0" borderId="0" xfId="0" applyFont="1"/>'
                . '</cellXfs>'
                . '<cellStyles count="1"><cellStyle name="Normal" xfId="0" builtinId="0"/></cellStyles>'
                . '</styleSheet>';
        }

        /** إنشاء الملف وإرساله للمتصفح */
        public function download(string $fileName): void
        {
            // نسخة CSV احتياطية
            if (!class_exists('ZipArchive')) {
                $this->downloadCsv($fileName);
                return;
            }

            $tmp = tempnam(sys_get_temp_dir(), 'xr_');
            $zip = new ZipArchive();
            if ($zip->open($tmp, ZipArchive::CREATE | ZipArchive::OVERWRITE) !== true) {
                $this->downloadCsv($fileName);
                return;
            }

            $sheets = $this->sheets;
            $contentTypes = '<?xml version="1.0" encoding="UTF-8" standalone="yes"?>' . "\n"
                . '<Types xmlns="http://schemas.openxmlformats.org/package/2006/content-types">'
                . '<Default Extension="rels" ContentType="application/vnd.openxmlformats-package.relationships+xml"/>'
                . '<Default Extension="xml" ContentType="application/xml"/>'
                . '<Override PartName="/xl/workbook.xml" ContentType="application/vnd.openxmlformats-officedocument.spreadsheetml.sheet.main+xml"/>'
                . '<Override PartName="/xl/styles.xml" ContentType="application/vnd.openxmlformats-officedocument.spreadsheetml.styles+xml"/>';

            $wbSheets = '';
            $wbRels = '';
            $tableParts = [];
            $drawingParts = [];
            $chartParts = [];

            foreach ($sheets as $i => $sheet) {
                $n = $i + 1;
                $wbSheets .= '<sheet name="' . self::esc($sheet['name']) . '" sheetId="' . $n . '" r:id="rId' . $n . '"/>';
                $wbRels .= '<Relationship Id="rId' . $n . '" Type="http://schemas.openxmlformats.org/officeDocument/2006/relationships/worksheet" Target="worksheets/sheet' . $n . '.xml"/>';
                $contentTypes .= '<Override PartName="/xl/worksheets/sheet' . $n . '.xml" ContentType="application/vnd.openxmlformats-officedocument.spreadsheetml.worksheet+xml"/>';

                $sheetRel = '<?xml version="1.0" encoding="UTF-8" standalone="yes"?>' . "\n"
                    . '<Relationships xmlns="http://schemas.openxmlformats.org/package/2006/relationships">';
                if (!empty($sheet['table'])) {
                    $ti = ++$this->tableSeq;
                    $sheetRel .= '<Relationship Id="rId1" Type="http://schemas.openxmlformats.org/officeDocument/2006/relationships/table" Target="../tables/table' . $ti . '.xml"/>';
                    $tableParts[] = ['n' => $ti, 'xml' => $this->tableXml($sheet['table'], $ti)];
                    $contentTypes .= '<Override PartName="/xl/tables/table' . $ti . '.xml" ContentType="application/vnd.openxmlformats-officedocument.spreadsheetml.table+xml"/>';
                }
                if (!empty($sheet['charts'])) {
                    $di = ++$this->chartSeq;
                    $sheetRel .= '<Relationship Id="rId2" Type="http://schemas.openxmlformats.org/officeDocument/2006/relationships/drawing" Target="../drawings/drawing' . $di . '.xml"/>';
                    $drawingParts[] = ['n' => $di, 'xml' => $this->drawingXml($sheet['charts'], $di), 'charts' => $sheet['charts']];
                    $contentTypes .= '<Override PartName="/xl/drawings/drawing' . $di . '.xml" ContentType="application/vnd.openxmlformats-officedocument.drawing+xml"/>';
                }
                $sheetRel .= '</Relationships>';
                $zip->addFromString('xl/worksheets/_rels/sheet' . $n . '.xml.rels', $sheetRel);
                $zip->addFromString('xl/worksheets/sheet' . $n . '.xml', $this->sheetXml($sheet, $n));
            }

            foreach ($tableParts as $t) {
                $zip->addFromString('xl/tables/table' . $t['n'] . '.xml', $t['xml']);
            }
            foreach ($drawingParts as $d) {
                $zip->addFromString('xl/drawings/drawing' . $d['n'] . '.xml', $d['xml']);
                $dRel = '<?xml version="1.0" encoding="UTF-8" standalone="yes"?>' . "\n"
                    . '<Relationships xmlns="http://schemas.openxmlformats.org/package/2006/relationships">';
                foreach ($d['charts'] as $ci => $ch) {
                    $ciNum = ++$this->chartSeq;
                    $contentTypes .= '<Override PartName="/xl/charts/chart' . $ciNum . '.xml" ContentType="application/vnd.openxmlformats-officedocument.drawingml.chart+xml"/>';
                    $zip->addFromString('xl/charts/chart' . $ciNum . '.xml', $this->chartXml($ch));
                    $dRel .= '<Relationship Id="rId' . ($ci + 1) . '" Type="http://schemas.openxmlformats.org/officeDocument/2006/relationships/chart" Target="../charts/chart' . $ciNum . '.xml"/>';
                }
                $dRel .= '</Relationships>';
                $zip->addFromString('xl/drawings/_rels/drawing' . $d['n'] . '.xml.rels', $dRel);
            }

            $stylesRelId = count($sheets) + 1;
            $wbRels .= '<Relationship Id="rId' . $stylesRelId . '" Type="http://schemas.openxmlformats.org/officeDocument/2006/relationships/styles" Target="styles.xml"/>';
            $contentTypes .= '</Types>';

            $workbook = '<?xml version="1.0" encoding="UTF-8" standalone="yes"?>' . "\n"
                . '<workbook xmlns="http://schemas.openxmlformats.org/spreadsheetml/2006/main"'
                . ' xmlns:r="http://schemas.openxmlformats.org/officeDocument/2006/relationships">'
                . '<sheets>' . $wbSheets . '</sheets><calcPr calcId="0" fullCalcOnLoad="1"/></workbook>';
            $rels = '<?xml version="1.0" encoding="UTF-8" standalone="yes"?>' . "\n"
                . '<Relationships xmlns="http://schemas.openxmlformats.org/package/2006/relationships">' . $wbRels . '</Relationships>';
            $rootRels = '<?xml version="1.0" encoding="UTF-8" standalone="yes"?>' . "\n"
                . '<Relationships xmlns="http://schemas.openxmlformats.org/package/2006/relationships">'
                . '<Relationship Id="rId1" Type="http://schemas.openxmlformats.org/officeDocument/2006/relationships/officeDocument" Target="xl/workbook.xml"/>'
                . '</Relationships>';

            $zip->addFromString('[Content_Types].xml', $contentTypes);
            $zip->addFromString('_rels/.rels', $rootRels);
            $zip->addFromString('xl/workbook.xml', $workbook);
            $zip->addFromString('xl/_rels/workbook.xml.rels', $rels);
            $zip->addFromString('xl/styles.xml', $this->stylesXml());
            $zip->close();

            if (!file_exists($tmp) || filesize($tmp) === 0) {
                $this->downloadCsv($fileName);
                return;
            }

            header('Content-Type: application/vnd.openxmlformats-officedocument.spreadsheetml.sheet');
            header('Content-Disposition: attachment; filename="' . $fileName . '.xlsx"');
            header('Cache-Control: max-age=0');
            header('Content-Length: ' . filesize($tmp));
            readfile($tmp);
            unlink($tmp);
            exit;
        }

        private function downloadCsv(string $fileName): void
        {
            header('Content-Type: text/csv; charset=utf-8');
            header('Content-Disposition: attachment; filename="' . $fileName . '.csv"');
            $out = fopen('php://output', 'w');
            fwrite($out, "\xEF\xBB\xBF");
            foreach ($this->sheets as $sheet) {
                fputcsv($out, ['=== ' . $sheet['name'] . ' ===']);
                foreach ($sheet['rows'] as $row) {
                    $cells = [];
                    foreach ($row as $cell) $cells[] = $cell[0] ?? '';
                    fputcsv($out, $cells);
                }
                fputcsv($out, []);
            }
            fclose($out);
            exit;
        }
    }
}
