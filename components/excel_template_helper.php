<?php

function seb_xlsx_xml_escape($text)
{
    return htmlspecialchars((string) $text, ENT_XML1 | ENT_QUOTES, 'UTF-8');
}

function seb_xlsx_col_letter($index)
{
    $letter = '';
    while ($index >= 0) {
        $letter = chr(($index % 26) + 65) . $letter;
        $index = intdiv($index, 26) - 1;
    }
    return $letter;
}

function seb_xlsx_build_cell($colIdx, $rowNum, $value, $styleIdx = 0, $isNumeric = false)
{
    $ref = seb_xlsx_col_letter($colIdx) . $rowNum;
    if ($isNumeric && is_numeric($value)) {
        return '<c r="' . $ref . '" s="' . (int) $styleIdx . '"><v>' . (float) $value . '</v></c>';
    }
    $escaped = seb_xlsx_xml_escape($value);
    return '<c r="' . $ref . '" t="inlineStr" s="' . (int) $styleIdx . '"><is><t xml:space="preserve">' . $escaped . '</t></is></c>';
}

/**
 * Tạo và xuất file Excel mẫu (.xlsx) gồm 2 sheet:
 * - Sheet 1: HuongDan (Hướng dẫn nhập liệu + bảng danh mục hợp lệ)
 * - Sheet 2: NhapThietBi (Bảng nhập thiết bị có sẵn Dropdown Danh mục & Tình trạng)
 */
function seb_output_devices_xlsx_template(array $categoryMap)
{
    $catNames = [];
    foreach ($categoryMap as $code => $name) {
        $label = trim((string) $name);
        if ($label !== '' && !in_array($label, $catNames, true)) {
            $catNames[] = $label;
        }
    }
    if (empty($catNames)) {
        $catNames = ['Âm thanh', 'Thiết bị trình chiếu', 'Thiết bị tin học', 'Thiết bị thí nghiệm', 'Khác'];
    }

    $sampleCat1 = $catNames[0];
    $sampleCat2 = $catNames[min(1, count($catNames) - 1)];

    // --- Sheet 1: HuongDan ---
    $s1Rows = [
        ['HƯỚNG DẪN NHẬP DANH SÁCH THIẾT BỊ HÀNG LOẠT — HỆ THỐNG SEB', '', ''],
        ['Chuyển sang sheet "NhapThietBi" ở thanh dưới cùng để điền danh sách thiết bị cần nhập.', '', ''],
        ['', '', ''],
        ['Cột', 'Mô tả & Quy cách nhập', 'Ví dụ'],
        ['Tên thiết bị *', 'Bắt buộc. Nhập tên đầy đủ của thiết bị.', 'Micro không dây Shure BLX'],
        ['Danh mục *', 'Bắt buộc. Bấm mũi tên dropdown ở ô để CHỌN tên danh mục (hệ thống tự chuyển sang mã).', $sampleCat1],
        ['Số lượng *', 'Bắt buộc. Nhập số nguyên dương (>= 1).', '5'],
        ['Tình trạng', 'Bấm mũi tên dropdown để chọn: Sẵn sàng / Đang bảo trì / Hỏng.', 'Sẵn sàng'],
        ['Thông tin', 'Mô tả thông số kỹ thuật hoặc ghi chú (có thể để trống).', 'Micro cầm tay không dây'],
        ['Phụ kiện', 'Các phụ kiện đi kèm thiết bị (có thể để trống).', 'Đầu thu, 2 tay mic, pin AA'],
        ['Tên hình ảnh', 'CHỈ NHẬP TÊN ẢNH KHÔNG CẦN ĐUÔI (.jpg/.png). Khi upload, chọn toàn bộ ảnh cùng lúc.', 'micro_shure'],
        ['', '', ''],
        ['STT', 'Danh mục thiết bị hợp lệ (dùng cho dropdown)', 'Ghi chú'],
    ];
    $catStartRow = count($s1Rows) + 1;
    foreach ($catNames as $i => $cName) {
        $s1Rows[] = [(string) ($i + 1), $cName, 'Chọn trực tiếp ở sheet NhapThietBi'];
    }
    $catEndRow = count($s1Rows);

    $sheet1Xml = '<?xml version="1.0" encoding="UTF-8" standalone="yes"?>'
        . '<worksheet xmlns="http://schemas.openxmlformats.org/spreadsheetml/2006/main">'
        . '<cols>'
        . '<col min="1" max="1" width="22" customWidth="1"/>'
        . '<col min="2" max="2" width="68" customWidth="1"/>'
        . '<col min="3" max="3" width="32" customWidth="1"/>'
        . '</cols>'
        . '<sheetData>';

    foreach ($s1Rows as $rIdx => $rData) {
        $rNum = $rIdx + 1;
        $sheet1Xml .= '<row r="' . $rNum . '"' . ($rNum === 1 ? ' ht="28" customHeight="1"' : ($rNum === 4 || $rNum === 13 ? ' ht="22" customHeight="1"' : '')) . '>';
        foreach ($rData as $cIdx => $val) {
            $style = 0;
            if ($rNum === 1) {
                $style = 1; // Title banner
            } elseif ($rNum === 2) {
                $style = 4; // Note italic/blue
            } elseif ($rNum === 4 || $rNum === 13) {
                $style = 2; // Table header
            } elseif (($rNum >= 5 && $rNum <= 11) || $rNum >= $catStartRow) {
                $style = 3; // Bordered cell
            }
            $sheet1Xml .= seb_xlsx_build_cell($cIdx, $rNum, $val, $style, false);
        }
        $sheet1Xml .= '</row>';
    }
    $sheet1Xml .= '</sheetData>'
        . '<mergeCells count="2">'
        . '<mergeCell ref="A1:C1"/>'
        . '<mergeCell ref="A2:C2"/>'
        . '</mergeCells>'
        . '</worksheet>';

    // --- Sheet 2: NhapThietBi ---
    $s2Headers = ['Tên thiết bị', 'Danh mục', 'Số lượng', 'Tình trạng', 'Thông tin', 'Phụ kiện', 'Tên hình ảnh'];
    $s2Samples = [
        ['Micro không dây Shure BLX', $sampleCat1, 5, 'Sẵn sàng', 'Micro cầm tay không dây phục vụ giảng dạy', 'Đầu thu, 2 tay mic, pin AA', 'micro_shure'],
        ['Máy chiếu Epson EB-X06', $sampleCat2, 3, 'Sẵn sàng', 'Độ sáng 3600 lumens, độ phân giải XGA', 'Dây HDMI, remote, túi đựng', 'may_chieu_epson'],
    ];

    $sheet2Xml = '<?xml version="1.0" encoding="UTF-8" standalone="yes"?>'
        . '<worksheet xmlns="http://schemas.openxmlformats.org/spreadsheetml/2006/main">'
        . '<sheetViews><sheetView tabSelected="0" workbookViewId="0"><pane ySplit="1" topLeftCell="A2" activePane="bottomLeft" state="frozen"/></sheetView></sheetViews>'
        . '<cols>'
        . '<col min="1" max="1" width="32" customWidth="1"/>'
        . '<col min="2" max="2" width="26" customWidth="1"/>'
        . '<col min="3" max="3" width="13" customWidth="1"/>'
        . '<col min="4" max="4" width="18" customWidth="1"/>'
        . '<col min="5" max="5" width="38" customWidth="1"/>'
        . '<col min="6" max="6" width="30" customWidth="1"/>'
        . '<col min="7" max="7" width="24" customWidth="1"/>'
        . '</cols>'
        . '<sheetData>';

    // Header row
    $sheet2Xml .= '<row r="1" ht="24" customHeight="1">';
    foreach ($s2Headers as $cIdx => $hText) {
        $sheet2Xml .= seb_xlsx_build_cell($cIdx, 1, $hText, 2, false);
    }
    $sheet2Xml .= '</row>';

    // Sample rows
    foreach ($s2Samples as $i => $sample) {
        $rNum = $i + 2;
        $sheet2Xml .= '<row r="' . $rNum . '" ht="20" customHeight="1">';
        foreach ($sample as $cIdx => $val) {
            $sheet2Xml .= seb_xlsx_build_cell($cIdx, $rNum, $val, 3, $cIdx === 2);
        }
        $sheet2Xml .= '</row>';
    }

    // Empty bordered rows 4..30 for neat appearance
    for ($rNum = 4; $rNum <= 30; $rNum++) {
        $sheet2Xml .= '<row r="' . $rNum . '">';
        for ($cIdx = 0; $cIdx < 7; $cIdx++) {
            $sheet2Xml .= seb_xlsx_build_cell($cIdx, $rNum, '', 3, false);
        }
        $sheet2Xml .= '</row>';
    }

    $sheet2Xml .= '</sheetData>'
        . '<dataValidations count="2">'
        . '<dataValidation type="list" allowBlank="1" showInputMessage="1" showErrorMessage="1" sqref="B2:B500">'
        . '<formula1>HuongDan!$B$' . $catStartRow . ':$B$' . $catEndRow . '</formula1>'
        . '</dataValidation>'
        . '<dataValidation type="list" allowBlank="1" showInputMessage="1" showErrorMessage="1" sqref="D2:D500">'
        . '<formula1>"Sẵn sàng,Đang bảo trì,Hỏng"</formula1>'
        . '</dataValidation>'
        . '</dataValidations>'
        . '</worksheet>';

    // --- Styles XML ---
    $stylesXml = '<?xml version="1.0" encoding="UTF-8" standalone="yes"?>'
        . '<styleSheet xmlns="http://schemas.openxmlformats.org/spreadsheetml/2006/main">'
        . '<fonts count="4">'
        . '<font><sz val="11"/><name val="Calibri"/></font>'
        . '<font><b/><sz val="13"/><color rgb="FFFFFFFF"/><name val="Calibri"/></font>'
        . '<font><b/><sz val="11"/><color rgb="FFFFFFFF"/><name val="Calibri"/></font>'
        . '<font><i/><sz val="11"/><color rgb="FF0369A1"/><name val="Calibri"/></font>'
        . '</fonts>'
        . '<fills count="4">'
        . '<fill><patternFill patternType="none"/></fill>'
        . '<fill><patternFill patternType="gray125"/></fill>'
        . '<fill><patternFill patternType="solid"><fgColor rgb="FF0F4C81"/><bgColor indexed="64"/></patternFill></fill>'
        . '<fill><patternFill patternType="solid"><fgColor rgb="FF0D8ABC"/><bgColor indexed="64"/></patternFill></fill>'
        . '</fills>'
        . '<borders count="2">'
        . '<border><left/><right/><top/><bottom/><diagonal/></border>'
        . '<border>'
        . '<left style="thin"><color rgb="FFCBD5E1"/></left>'
        . '<right style="thin"><color rgb="FFCBD5E1"/></right>'
        . '<top style="thin"><color rgb="FFCBD5E1"/></top>'
        . '<bottom style="thin"><color rgb="FFCBD5E1"/></bottom>'
        . '<diagonal/>'
        . '</border>'
        . '</borders>'
        . '<cellStyleXfs count="1"><xf numFmtId="0" fontId="0" fillId="0" borderId="0"/></cellStyleXfs>'
        . '<cellXfs count="5">'
        . '<xf numFmtId="0" fontId="0" fillId="0" borderId="0" xfId="0"/>'
        . '<xf numFmtId="0" fontId="1" fillId="2" borderId="0" xfId="0" applyFont="1" applyFill="1" applyAlignment="1"><alignment horizontal="left" vertical="center"/></xf>'
        . '<xf numFmtId="0" fontId="2" fillId="3" borderId="1" xfId="0" applyFont="1" applyFill="1" applyBorder="1" applyAlignment="1"><alignment horizontal="center" vertical="center" wrapText="1"/></xf>'
        . '<xf numFmtId="0" fontId="0" fillId="0" borderId="1" xfId="0" applyBorder="1" applyAlignment="1"><alignment vertical="center" wrapText="1"/></xf>'
        . '<xf numFmtId="0" fontId="3" fillId="0" borderId="0" xfId="0" applyFont="1"/>'
        . '</cellXfs>'
        . '</styleSheet>';

    $contentTypesXml = '<?xml version="1.0" encoding="UTF-8" standalone="yes"?>'
        . '<Types xmlns="http://schemas.openxmlformats.org/package/2006/content-types">'
        . '<Default Extension="rels" ContentType="application/vnd.openxmlformats-package.relationships+xml"/>'
        . '<Default Extension="xml" ContentType="application/xml"/>'
        . '<Override PartName="/xl/workbook.xml" ContentType="application/vnd.openxmlformats-officedocument.spreadsheetml.sheet.main+xml"/>'
        . '<Override PartName="/xl/worksheets/sheet1.xml" ContentType="application/vnd.openxmlformats-officedocument.spreadsheetml.worksheet+xml"/>'
        . '<Override PartName="/xl/worksheets/sheet2.xml" ContentType="application/vnd.openxmlformats-officedocument.spreadsheetml.worksheet+xml"/>'
        . '<Override PartName="/xl/styles.xml" ContentType="application/vnd.openxmlformats-officedocument.spreadsheetml.styles+xml"/>'
        . '</Types>';

    $relsXml = '<?xml version="1.0" encoding="UTF-8" standalone="yes"?>'
        . '<Relationships xmlns="http://schemas.openxmlformats.org/package/2006/relationships">'
        . '<Relationship Id="rId1" Type="http://schemas.openxmlformats.org/officeDocument/2006/relationships/officeDocument" Target="xl/workbook.xml"/>'
        . '</Relationships>';

    $workbookXml = '<?xml version="1.0" encoding="UTF-8" standalone="yes"?>'
        . '<workbook xmlns="http://schemas.openxmlformats.org/spreadsheetml/2006/main" xmlns:r="http://schemas.openxmlformats.org/officeDocument/2006/relationships">'
        . '<sheets>'
        . '<sheet name="HuongDan" sheetId="1" r:id="rId1"/>'
        . '<sheet name="NhapThietBi" sheetId="2" r:id="rId2"/>'
        . '</sheets>'
        . '</workbook>';

    $wbRelsXml = '<?xml version="1.0" encoding="UTF-8" standalone="yes"?>'
        . '<Relationships xmlns="http://schemas.openxmlformats.org/package/2006/relationships">'
        . '<Relationship Id="rId1" Type="http://schemas.openxmlformats.org/officeDocument/2006/relationships/worksheet" Target="worksheets/sheet1.xml"/>'
        . '<Relationship Id="rId2" Type="http://schemas.openxmlformats.org/officeDocument/2006/relationships/worksheet" Target="worksheets/sheet2.xml"/>'
        . '<Relationship Id="rId3" Type="http://schemas.openxmlformats.org/officeDocument/2006/relationships/styles" Target="styles.xml"/>'
        . '</Relationships>';

    $tmpFile = tempnam(sys_get_temp_dir(), 'seb_tpl_');
    $zip = new ZipArchive();
    if ($zip->open($tmpFile, ZipArchive::OVERWRITE) !== true) {
        header('Content-Type: text/plain; charset=UTF-8');
        echo 'Không thể tạo file Excel (.xlsx).';
        exit;
    }

    $zip->addFromString('[Content_Types].xml', $contentTypesXml);
    $zip->addFromString('_rels/.rels', $relsXml);
    $zip->addFromString('xl/workbook.xml', $workbookXml);
    $zip->addFromString('xl/_rels/workbook.xml.rels', $wbRelsXml);
    $zip->addFromString('xl/styles.xml', $stylesXml);
    $zip->addFromString('xl/worksheets/sheet1.xml', $sheet1Xml);
    $zip->addFromString('xl/worksheets/sheet2.xml', $sheet2Xml);
    $zip->close();

    header('Content-Type: application/vnd.openxmlformats-officedocument.spreadsheetml.sheet');
    header('Content-Disposition: attachment; filename="mau_nhap_thiet_bi_SEB.xlsx"');
    header('Content-Length: ' . filesize($tmpFile));
    readfile($tmpFile);
    @unlink($tmpFile);
    exit;
}

/**
 * Đọc file .xlsx: tự động ưu tiên sheet "NhapThietBi" (sheet2), fallback sang sheet1 nếu chỉ có 1 sheet.
 */
function seb_parse_devices_xlsx($filePath)
{
    if (!class_exists('ZipArchive')) {
        return ['error' => 'Máy chủ chưa bật ZipArchive để đọc file .xlsx.'];
    }
    $zip = new ZipArchive();
    if ($zip->open($filePath) !== true) {
        return ['error' => 'Không thể mở file Excel (.xlsx).'];
    }

    $sharedStrings = [];
    $ssXml = $zip->getFromName('xl/sharedStrings.xml');
    if ($ssXml !== false) {
        $xml = @simplexml_load_string($ssXml);
        if ($xml) {
            foreach ($xml->si as $si) {
                $text = '';
                if (isset($si->t)) {
                    $text .= (string) $si->t;
                }
                if (isset($si->r)) {
                    foreach ($si->r as $r) {
                        $text .= (string) $r->t;
                    }
                }
                $sharedStrings[] = $text;
            }
        }
    }

    // Ưu tiên đọc sheet2 (NhapThietBi) nếu tồn tại, không thì đọc sheet1
    $sheetXml = $zip->getFromName('xl/worksheets/sheet2.xml');
    if ($sheetXml === false) {
        $sheetXml = $zip->getFromName('xl/worksheets/sheet1.xml');
    }
    $zip->close();

    if ($sheetXml === false) {
        return ['error' => 'Không tìm thấy dữ liệu sheet trong file Excel.'];
    }

    $sheet = @simplexml_load_string($sheetXml);
    if (!$sheet || !isset($sheet->sheetData)) {
        return ['error' => 'Cấu trúc file Excel không hợp lệ.'];
    }

    $rows = [];
    foreach ($sheet->sheetData->row as $row) {
        $rowData = [];
        foreach ($row->c as $cell) {
            $ref = (string) $cell['r'];
            $colLetters = preg_replace('/[^A-Z]/i', '', $ref);
            $colIdx = 0;
            for ($i = 0; $i < strlen($colLetters); $i++) {
                $colIdx = $colIdx * 26 + (ord(strtoupper($colLetters[$i])) - 64);
            }
            $colIdx = max(0, $colIdx - 1);
            $type = (string) $cell['t'];
            $val = '';
            if ($type === 's') {
                $ssIdx = (int) $cell->v;
                $val = $sharedStrings[$ssIdx] ?? '';
            } elseif ($type === 'inlineStr') {
                $val = (string) ($cell->is->t ?? '');
            } else {
                $val = (string) ($cell->v ?? '');
            }
            $rowData[$colIdx] = trim($val);
        }
        if (!empty($rowData)) {
            $maxCol = max(array_keys($rowData));
            $normalized = [];
            for ($c = 0; $c <= $maxCol; $c++) {
                $normalized[] = $rowData[$c] ?? '';
            }
            $rows[] = $normalized;
        }
    }
    return ['rows' => $rows];
}
