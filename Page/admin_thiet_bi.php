<?php
header('Cache-Control: no-store, no-cache, must-revalidate, max-age=0');
header('Cache-Control: post-check=0, pre-check=0', false);
header('Pragma: no-cache');
header('Expires: Wed, 11 Jan 1984 05:00:00 GMT');
include '../connect.php';
require_once 'admin_auth.php';
require_admin();
seb_require_admin_connection($conn, 'Quản lý thiết bị');
require_once __DIR__ . '/../components/category_helper.php';

function admin_pad_device_sequence($value)
{
  return str_pad((string) (int) $value, 3, '0', STR_PAD_LEFT);
}

function admin_build_device_code_state($conn)
{
  $categoryMap = seb_load_category_map($conn);
  $prefixCandidatesByCat = [];
  $sequenceByPrefixByCat = [];
  $defaultMaxSeqByCat = [];

  $stmt = sqlsrv_query($conn, 'EXEC sp_XemKho');
  if ($stmt) {
    while ($row = sqlsrv_fetch_array($stmt, SQLSRV_FETCH_ASSOC)) {
      $categoryInfo = seb_resolve_category_display($row, $categoryMap);
      $rowCategoryCode = trim((string) ($categoryInfo['code'] ?? ''));
      if ($rowCategoryCode === '') {
        continue;
      }

      $deviceCode = trim((string) ($row['MaThietBi'] ?? $row['IDThietBi'] ?? $row['ID'] ?? ''));
      if ($deviceCode === '') {
        continue;
      }

      if (preg_match('/^(.*?)(\d+)$/', $deviceCode, $matches)) {
        $prefix = $matches[1];
        $seq = (int) $matches[2];
        if ($prefix !== '') {
          if (!isset($prefixCandidatesByCat[$rowCategoryCode][$prefix])) {
            $prefixCandidatesByCat[$rowCategoryCode][$prefix] = 0;
            $sequenceByPrefixByCat[$rowCategoryCode][$prefix] = 0;
          }
          $prefixCandidatesByCat[$rowCategoryCode][$prefix]++;
          if ($seq > $sequenceByPrefixByCat[$rowCategoryCode][$prefix]) {
            $sequenceByPrefixByCat[$rowCategoryCode][$prefix] = $seq;
          }
        } else {
          if (!isset($defaultMaxSeqByCat[$rowCategoryCode]) || $seq > $defaultMaxSeqByCat[$rowCategoryCode]) {
            $defaultMaxSeqByCat[$rowCategoryCode] = $seq;
          }
        }
      }
    }
  }

  $state = [];
  $allCats = array_unique(array_merge(array_keys($prefixCandidatesByCat), array_keys($defaultMaxSeqByCat)));
  foreach ($allCats as $catCode) {
    $candidates = $prefixCandidatesByCat[$catCode] ?? [];
    $seqByPrefix = $sequenceByPrefixByCat[$catCode] ?? [];
    $defaultMax = $defaultMaxSeqByCat[$catCode] ?? 0;

    arsort($candidates);
    $bestPrefix = key($candidates);
    if (!$bestPrefix) {
      $bestPrefix = $catCode . '-';
    } elseif (stripos($bestPrefix, 'TB-') === 0) {
      $bestPrefix = substr($bestPrefix, 3);
    }

    $state[$catCode] = [
      'prefix' => $bestPrefix,
      'maxSequence' => $seqByPrefix[$bestPrefix] ?? $defaultMax,
    ];
  }

  return $state;
}

function admin_next_device_code_from_state(array &$codeState, $categoryCode)
{
  $categoryCode = trim((string) $categoryCode);
  if ($categoryCode === '') {
    return '';
  }

  if (!isset($codeState[$categoryCode])) {
    $codeState[$categoryCode] = [
      'prefix' => $categoryCode . '-',
      'maxSequence' => 0,
    ];
  }

  $codeState[$categoryCode]['maxSequence']++;
  return $codeState[$categoryCode]['prefix'] . admin_pad_device_sequence($codeState[$categoryCode]['maxSequence']);
}

function admin_generate_device_code($conn, $categoryCode)
{
  $categoryCode = trim((string) $categoryCode);
  if ($categoryCode === '') {
    return '';
  }

  $codeState = admin_build_device_code_state($conn);
  return admin_next_device_code_from_state($codeState, $categoryCode);
}

function admin_resolve_device_pk(array $row)
{
  $id = trim((string) ($row['ID'] ?? $row['IDThietBi'] ?? ''));
  if ($id !== '') {
    return ['column' => !empty($row['ID']) ? 'ID' : 'IDThietBi', 'value' => $id];
  }

  $code = trim((string) ($row['MaThietBi'] ?? ''));
  return ['column' => 'MaThietBi', 'value' => $code];
}

function admin_upload_device_image($fieldName, $currentFilename = '')
{
  if (empty($_FILES[$fieldName]) || ($_FILES[$fieldName]['error'] ?? UPLOAD_ERR_NO_FILE) === UPLOAD_ERR_NO_FILE) {
    return ['success' => true, 'filename' => $currentFilename, 'message' => ''];
  }

  $result = validate_and_upload_file($_FILES[$fieldName]);
  if (!$result['success']) {
    return ['success' => false, 'filename' => $currentFilename, 'message' => $result['message']];
  }

  return ['success' => true, 'filename' => $result['filename'], 'message' => $result['message']];
}

$message = '';
$messageType = 'success';
$newlyCreatedDeviceCode = '';
$scrollToExcelSection = false;
$csrf_token = generate_csrf_token();
require_once __DIR__ . '/../components/excel_template_helper.php';

// === 1. Tải file mẫu Excel (.xlsx thật, 2 sheet: HuongDan + NhapThietBi có Dropdown) ===
if (isset($_GET['action']) && $_GET['action'] === 'download_template') {
  $catMapForTemplate = seb_load_category_map($conn);
  seb_output_devices_xlsx_template($catMapForTemplate);
}

// === 1.5. Upload ảnh hàng loạt theo từng đợt nhỏ (AJAX chunked upload) ===
if ($_SERVER['REQUEST_METHOD'] === 'POST' && isset($_POST['action']) && $_POST['action'] === 'upload_batch_image_chunk') {
  header('Content-Type: application/json; charset=utf-8');

  if (!verify_csrf_token($_POST['csrf_token'] ?? '')) {
    http_response_code(403);
    echo json_encode([
      'success' => false,
      'message' => 'CSRF token không hợp lệ. Vui lòng tải lại trang và thử lại.',
    ], JSON_UNESCAPED_UNICODE);
    exit;
  }

  if (($_POST['reset'] ?? '') === '1' || !isset($_SESSION['excel_batch_uploaded_images']) || !is_array($_SESSION['excel_batch_uploaded_images'])) {
    $_SESSION['excel_batch_uploaded_images'] = [];
  }

  $uploaded = 0;
  $failed = 0;
  $errors = [];

  if (!empty($_FILES['BatchImages']['name']) && is_array($_FILES['BatchImages']['name'])) {
    $imgCount = count($_FILES['BatchImages']['name']);
    for ($i = 0; $i < $imgCount; $i++) {
      $errCode = $_FILES['BatchImages']['error'][$i] ?? UPLOAD_ERR_NO_FILE;
      $fileName = (string) ($_FILES['BatchImages']['name'][$i] ?? '');
      if ($errCode !== UPLOAD_ERR_OK) {
        $failed++;
        if (count($errors) < 5) {
          $errors[] = $fileName . ': lỗi upload (mã ' . (int) $errCode . ').';
        }
        continue;
      }

      $singleFile = [
        'name' => $fileName,
        'type' => $_FILES['BatchImages']['type'][$i] ?? '',
        'tmp_name' => $_FILES['BatchImages']['tmp_name'][$i] ?? '',
        'error' => $errCode,
        'size' => $_FILES['BatchImages']['size'][$i] ?? 0,
      ];
      $upRes = validate_and_upload_file($singleFile);
      if (!empty($upRes['success']) && !empty($upRes['filename'])) {
        $origLower = mb_strtolower(trim($fileName), 'UTF-8');
        $origBase = mb_strtolower(pathinfo($origLower, PATHINFO_FILENAME), 'UTF-8');
        $_SESSION['excel_batch_uploaded_images'][$origLower] = $upRes['filename'];
        $_SESSION['excel_batch_uploaded_images'][$origBase] = $upRes['filename'];
        $uploaded++;
      } else {
        $failed++;
        if (count($errors) < 5) {
          $errors[] = $fileName . ': ' . ($upRes['message'] ?? 'Không thể tải ảnh.');
        }
      }
    }
  }

  echo json_encode([
    'success' => true,
    'uploaded' => $uploaded,
    'failed' => $failed,
    'errors' => $errors,
  ], JSON_UNESCAPED_UNICODE);
  exit;
}

// === 2. Xử lý các thao tác trên bảng Xem trước (Xóa 1 dòng / Hủy / Xác nhận lưu) ===
if ($_SERVER['REQUEST_METHOD'] === 'POST' && isset($_POST['action']) && in_array($_POST['action'], ['import_remove_item', 'import_remove_items', 'import_cancel', 'import_confirm'], true)) {
  if (!verify_csrf_token($_POST['csrf_token'] ?? '')) {
    $message = 'CSRF token không hợp lệ. Vui lòng thử lại.';
    $messageType = 'danger';
  } else {
    $act = $_POST['action'];
    if ($act === 'import_cancel') {
      unset($_SESSION['excel_import_preview'], $_SESSION['excel_batch_uploaded_images']);
      $message = 'Đã hủy phiên nhập thiết bị từ Excel.';
      $messageType = 'success';
    } elseif ($act === 'import_remove_item') {
      $rmIdx = (int) ($_POST['item_index'] ?? -1);
      if (isset($_SESSION['excel_import_preview'][$rmIdx])) {
        array_splice($_SESSION['excel_import_preview'], $rmIdx, 1);
        $message = 'Đã xóa 1 thiết bị khỏi danh sách xem trước.';
      }
      $scrollToExcelSection = true;
    } elseif ($act === 'import_remove_items') {
      // Xóa nhiều dòng khỏi bảng xem trước (xóa từ chỉ số lớn xuống nhỏ để không lệch vị trí)
      $idxs = array_unique(array_map('intval', (array) ($_POST['item_indexes'] ?? [])));
      rsort($idxs);
      $removed = 0;
      foreach ($idxs as $rmIdx) {
        if (isset($_SESSION['excel_import_preview'][$rmIdx])) {
          array_splice($_SESSION['excel_import_preview'], $rmIdx, 1);
          $removed++;
        }
      }
      $message = $removed > 0 ? "Đã xóa {$removed} thiết bị khỏi danh sách xem trước." : 'Chưa chọn thiết bị nào để xóa.';
      $messageType = $removed > 0 ? 'success' : 'danger';
      $scrollToExcelSection = true;
    } elseif ($act === 'import_confirm') {
      $previewItems = $_SESSION['excel_import_preview'] ?? [];
      if (empty($previewItems)) {
        $message = 'Danh sách xem trước đang trống, không có thiết bị nào để nhập.';
        $messageType = 'danger';
      } else {
        $inserted = 0;
        $skipped = 0;
        $deviceCodeState = admin_build_device_code_state($conn);
        foreach ($previewItems as $item) {
          $ten = (string) ($item['ten'] ?? '');
          $danhmuc = (string) ($item['maDanhMuc'] ?? 'TB');
          $sl = max(1, (int) ($item['soLuong'] ?? 1));
          $tinhtrang = (string) ($item['tinhTrang'] ?? 'Sẵn sàng');
          $thongtin = (string) ($item['thongTin'] ?? '');
          $phukien = (string) ($item['phuKien'] ?? '');
          $hinh = (string) ($item['hinhAnh'] ?? '');
          $idActive = 2;
          $ma = admin_next_device_code_from_state($deviceCodeState, $danhmuc);

          $sql = "INSERT INTO Kho (MaThietBi, TenThietBi, MaDanhMuc, SoLuong, TinhTrang, HinhAnh, ThongTin, PhuKien, IDActive) VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?)";
          $params = array(&$ma, &$ten, &$danhmuc, &$sl, &$tinhtrang, &$hinh, &$thongtin, &$phukien, &$idActive);
          $stmt = sqlsrv_prepare($conn, $sql, $params);
          if ($stmt && sqlsrv_execute($stmt)) {
            $inserted++;
          } else {
            $skipped++;
          }
        }
        unset($_SESSION['excel_import_preview'], $_SESSION['excel_batch_uploaded_images']);
        $message = "Đã xác nhận và nhập thành công {$inserted} thiết bị vào kho" . ($skipped > 0 ? " (bỏ qua {$skipped} dòng lỗi)." : '.');
        $messageType = $inserted > 0 ? 'success' : 'danger';
        if ($inserted > 0) {
          add_admin_notification($conn, 'device', 'Nhập thiết bị từ Excel', "Đã nhập hàng loạt {$inserted} thiết bị vào kho.", 'admin_thiet_bi.php');
        }
      }
    }
  }
}

// === 3. Upload file Excel/CSV + nhiều ảnh -> Tạo danh sách Xem trước (chưa lưu DB) ===
if ($_SERVER['REQUEST_METHOD'] === 'POST' && isset($_POST['action']) && $_POST['action'] === 'import_excel') {
  if (!verify_csrf_token($_POST['csrf_token'] ?? '')) {
    $message = 'CSRF token không hợp lệ. Vui lòng thử lại.';
    $messageType = 'danger';
  } elseif (empty($_FILES['ExcelFile']) || ($_FILES['ExcelFile']['error'] ?? UPLOAD_ERR_NO_FILE) !== UPLOAD_ERR_OK) {
    $message = 'Vui lòng chọn file Excel (.xlsx hoặc .csv) hợp lệ.';
    $messageType = 'danger';
  } else {
    $uploadedImageMap = [];
    if (($_POST['batch_images_chunked'] ?? '') === '1' && !empty($_SESSION['excel_batch_uploaded_images']) && is_array($_SESSION['excel_batch_uploaded_images'])) {
      $uploadedImageMap = $_SESSION['excel_batch_uploaded_images'];
    }
    if (!empty($_FILES['BatchImages']['name']) && is_array($_FILES['BatchImages']['name'])) {
      $imgCount = count($_FILES['BatchImages']['name']);
      for ($i = 0; $i < $imgCount; $i++) {
        if (($_FILES['BatchImages']['error'][$i] ?? UPLOAD_ERR_NO_FILE) !== UPLOAD_ERR_OK) {
          continue;
        }
        $singleFile = [
          'name' => $_FILES['BatchImages']['name'][$i],
          'type' => $_FILES['BatchImages']['type'][$i],
          'tmp_name' => $_FILES['BatchImages']['tmp_name'][$i],
          'error' => $_FILES['BatchImages']['error'][$i],
          'size' => $_FILES['BatchImages']['size'][$i],
        ];
        $upRes = validate_and_upload_file($singleFile);
        if (!empty($upRes['success']) && !empty($upRes['filename'])) {
          $origLower = mb_strtolower(trim((string) $singleFile['name']), 'UTF-8');
          $origBase = mb_strtolower(pathinfo($origLower, PATHINFO_FILENAME), 'UTF-8');
          $uploadedImageMap[$origLower] = $upRes['filename'];
          $uploadedImageMap[$origBase] = $upRes['filename'];
        }
      }
    }
    unset($_SESSION['excel_batch_uploaded_images']);

    $ext = strtolower(pathinfo($_FILES['ExcelFile']['name'], PATHINFO_EXTENSION));
    $tmpPath = $_FILES['ExcelFile']['tmp_name'];
    $rows = [];
    $parseError = '';

    if ($ext === 'xlsx') {
      $parsed = seb_parse_devices_xlsx($tmpPath);
      if (!empty($parsed['error'])) {
        $parseError = $parsed['error'];
      } else {
        $rows = $parsed['rows'] ?? [];
      }
    } elseif ($ext === 'csv') {
      if (($fh = fopen($tmpPath, 'r')) !== false) {
        $firstLine = true;
        while (($data = fgetcsv($fh)) !== false) {
          if ($firstLine && isset($data[0])) {
            $data[0] = preg_replace('/^\xEF\xBB\xBF/', '', $data[0]);
            $firstLine = false;
          }
          $rows[] = array_map('trim', $data);
        }
        fclose($fh);
      } else {
        $parseError = 'Không thể đọc file CSV.';
      }
    } else {
      $parseError = 'Chỉ hỗ trợ định dạng .xlsx hoặc .csv.';
    }

    if ($parseError !== '') {
      $message = $parseError;
      $messageType = 'danger';
    } elseif (count($rows) < 2) {
      $message = 'File không có dữ liệu thiết bị (cần ít nhất 1 dòng tiêu đề và 1 dòng dữ liệu).';
      $messageType = 'danger';
    } else {
      $headers = array_map(function ($h) {
        return mb_strtolower(trim((string) $h), 'UTF-8');
      }, $rows[0]);

      $findCol = function ($candidates) use ($headers) {
        foreach ($candidates as $c) {
          $idx = array_search($c, $headers, true);
          if ($idx !== false) return $idx;
        }
        return -1;
      };

      $colTen = $findCol(['tên thiết bị', 'tenthietbi', 'ten_thiet_bi', 'ten']);
      $colDm = $findCol(['danh mục', 'madanhmuc', 'mã danh mục', 'danhmuc']);
      $colSl = $findCol(['số lượng', 'soluong', 'so_luong']);
      $colTt = $findCol(['tình trạng', 'tinhtrang', 'trangthai']);
      $colInfo = $findCol(['thông tin', 'thongtin', 'mota', 'mô tả']);
      $colPk = $findCol(['phụ kiện', 'phukien']);
      $colImg = $findCol(['tên hình ảnh', 'tenfileanh', 'hinhanh', 'hình ảnh', 'anh', 'image']);

      if ($colTen < 0) {
        $message = 'Không tìm thấy cột "Tên thiết bị" trong file. Vui lòng dùng đúng file mẫu .xlsx.';
        $messageType = 'danger';
      } else {
        // Tạo bảng ánh xạ Tên danh mục (chữ) -> Mã danh mục
        $catMap = seb_load_category_map($conn);
        $nameToCode = [];
        $codeToName = [];
        foreach ($catMap as $cCode => $cName) {
          $cCodeTrim = trim((string) $cCode);
          $cNameTrim = trim((string) $cName);
          if ($cCodeTrim !== '') {
            $codeToName[$cCodeTrim] = $cNameTrim !== '' ? $cNameTrim : $cCodeTrim;
            $nameToCode[mb_strtolower($cCodeTrim, 'UTF-8')] = $cCodeTrim;
            if ($cNameTrim !== '') {
              $nameToCode[mb_strtolower($cNameTrim, 'UTF-8')] = $cCodeTrim;
            }
          }
        }
        $defaultCode = !empty($codeToName) ? (string) array_key_first($codeToName) : 'TB';

        $previewList = [];
        for ($r = 1; $r < count($rows); $r++) {
          $row = $rows[$r];
          $ten = trim((string) ($row[$colTen] ?? ''));
          if ($ten === '') {
            continue;
          }
          $rawCat = $colDm >= 0 ? trim(preg_replace('/\s+/u', ' ', (string) ($row[$colDm] ?? ''))) : '';
          $rawCatLower = mb_strtolower($rawCat, 'UTF-8');
          // Chỉ dùng mã danh mục có sẵn trong bảng DanhMuc (không tự tạo mã danh mục mới)
          $resolvedCode = $nameToCode[$rawCatLower] ?? $defaultCode;
          $resolvedName = $codeToName[$resolvedCode] ?? $resolvedCode;

          $sl = $colSl >= 0 ? max(1, (int) ($row[$colSl] ?? 1)) : 1;
          $tinhtrang = $colTt >= 0 && trim((string) ($row[$colTt] ?? '')) !== '' ? trim((string) $row[$colTt]) : 'Sẵn sàng';
          $thongtin = $colInfo >= 0 ? trim((string) ($row[$colInfo] ?? '')) : '';
          $phukien = $colPk >= 0 ? trim((string) ($row[$colPk] ?? '')) : '';
          $rawImg = $colImg >= 0 ? trim((string) ($row[$colImg] ?? '')) : '';

          $hinh = '';
          if ($rawImg !== '') {
            $rawLower = mb_strtolower($rawImg, 'UTF-8');
            $rawBase = mb_strtolower(pathinfo($rawLower, PATHINFO_FILENAME), 'UTF-8');
            if (isset($uploadedImageMap[$rawBase])) {
              $hinh = $uploadedImageMap[$rawBase];
            } elseif (isset($uploadedImageMap[$rawLower])) {
              $hinh = $uploadedImageMap[$rawLower];
            } elseif (file_exists(__DIR__ . '/../Images/devices/' . basename($rawImg))) {
              $hinh = basename($rawImg);
            }
          }

          $previewList[] = [
            'ten' => $ten,
            'tenDanhMuc' => $resolvedName,
            'maDanhMuc' => $resolvedCode,
            'soLuong' => $sl,
            'tinhTrang' => $tinhtrang,
            'thongTin' => $thongtin,
            'phuKien' => $phukien,
            'tenAnhGoc' => $rawImg,
            'hinhAnh' => $hinh,
          ];
        }

        if (empty($previewList)) {
          $message = 'Không tìm thấy dòng thiết bị hợp lệ nào trong sheet NhapThietBi.';
          $messageType = 'danger';
        } else {
          $_SESSION['excel_import_preview'] = $previewList;
          $scrollToExcelSection = true;
          $message = 'Đã đọc ' . count($previewList) . ' thiết bị từ file Excel. Vui lòng kiểm tra bảng xem trước bên dưới rồi bấm "Xác nhận nhập vào kho".';
          $messageType = 'success';
        }
      }
    }
  }
}

if ($_SERVER['REQUEST_METHOD'] === 'POST' && isset($_POST['action']) && $_POST['action'] === 'add') {
  if (!verify_csrf_token($_POST['csrf_token'] ?? '')) {
    $message = 'CSRF token không hợp lệ. Vui lòng thử lại.';
    $messageType = 'danger';
  } else {
    $ten = trim($_POST['TenThietBi'] ?? '');
    $sl = (int) ($_POST['SoLuong'] ?? 0);
    $tinhtrang = trim($_POST['TinhTrang'] ?? 'Sẵn sàng');
    $idActive = (int) ($_POST['IDActive'] ?? 2);
    $idActive = (int) ($_POST['IDActive'] ?? 2);
    $danhmuc = trim($_POST['DanhMuc'] ?? '');
    $thongtin = trim($_POST['ThongTin'] ?? '');
    $phukien = trim($_POST['PhuKien'] ?? '');
    $ma = admin_generate_device_code($conn, $danhmuc);
    $deviceId = trim($_POST['ID'] ?? '');
    $imageUpload = admin_upload_device_image('HinhAnhFile');
    $hinh = $imageUpload['filename'];

    if ($ma === '' || $ten === '') {
      $message = 'Danh mục và tên thiết bị là bắt buộc.';
      $messageType = 'danger';
    } elseif (!$imageUpload['success']) {
      $message = $imageUpload['message'];
      $messageType = 'danger';
    } else {
      $sql = "INSERT INTO Kho (MaThietBi, TenThietBi, MaDanhMuc, SoLuong, TinhTrang, HinhAnh, ThongTin, PhuKien, IDActive) VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?)";
      $params = array(&$ma, &$ten, &$danhmuc, &$sl, &$tinhtrang, &$hinh, &$thongtin, &$phukien, &$idActive);
      $stmt = sqlsrv_prepare($conn, $sql, $params);
      if ($stmt && sqlsrv_execute($stmt)) {
        $message = 'Thêm thiết bị thành công (' . $ten . ' — Mã: ' . $ma . ').';
        $newlyCreatedDeviceCode = $ma;
        add_admin_notification($conn, 'device', 'Thiết bị mới', 'Đã thêm thiết bị ' . $ten . ' (' . $ma . ').', 'admin_thiet_bi.php');
      } else {
        $message = 'Thêm thiết bị thất bại.';
        $messageType = 'danger';
      }
    }
  }
}

if ($_SERVER['REQUEST_METHOD'] === 'POST' && isset($_POST['action']) && $_POST['action'] === 'edit') {
  if (!verify_csrf_token($_POST['csrf_token'] ?? '')) {
    $message = 'CSRF token không hợp lệ. Vui lòng thử lại.';
    $messageType = 'danger';
  } else {
    $id = trim($_POST['ID'] ?? '');
    $ma = trim($_POST['MaThietBi'] ?? '');
    $ten = trim($_POST['TenThietBi'] ?? '');
    $sl = (int) ($_POST['SoLuong'] ?? 0);
    $tinhtrang = trim($_POST['TinhTrang'] ?? 'Sẵn sàng');
    $danhmuc = trim($_POST['DanhMuc'] ?? '');
    // Ensure IDActive is present; if not, fetch current value from DB or use default (2 = Active)
    if (!isset($_POST['IDActive']) || $_POST['IDActive'] === '') {
      $whereCol = $id !== '' ? 'ID' : 'MaThietBi';
      $whereVal = $id !== '' ? $id : $ma;
      $fetchSql = "SELECT IDActive FROM Kho WHERE [{$whereCol}] = ?";
      $fetchStmt = sqlsrv_query($conn, $fetchSql, array(&$whereVal));
      if ($fetchStmt) {
        $fetchRow = sqlsrv_fetch_array($fetchStmt, SQLSRV_FETCH_ASSOC);
        $idActive = isset($fetchRow['IDActive']) ? (int) $fetchRow['IDActive'] : 2;
      } else {
        $idActive = 2;
      }
    } else {
      $idActive = (int) ($_POST['IDActive'] ?? 2);
    }
    $currentHinh = trim($_POST['HinhAnhCurrent'] ?? '');
    $thongtin = trim($_POST['ThongTin'] ?? '');
    $phukien = trim($_POST['PhuKien'] ?? '');
    $imageUpload = admin_upload_device_image('HinhAnhFile', $currentHinh);
    $hinh = $imageUpload['filename'];

    if ($ma === '' || $ten === '') {
      $message = 'Mã và tên thiết bị là bắt buộc.';
      $messageType = 'danger';
    } elseif (!$imageUpload['success']) {
      $message = $imageUpload['message'];
      $messageType = 'danger';
    } else {
      $whereColumn = $id !== '' ? 'ID' : 'MaThietBi';
      $whereValue = $id !== '' ? $id : $ma;
      $sql = "UPDATE Kho SET TenThietBi = ?, MaDanhMuc = ?, SoLuong = ?, TinhTrang = ?, HinhAnh = ?, ThongTin = ?, PhuKien = ?, IDActive = ? WHERE [{$whereColumn}] = ?";
      $params = array(&$ten, &$danhmuc, &$sl, &$tinhtrang, &$hinh, &$thongtin, &$phukien, &$idActive, &$whereValue);
      $stmt = sqlsrv_prepare($conn, $sql, $params);

      $updated = false;
      if ($stmt && sqlsrv_execute($stmt)) {
        $rows = sqlsrv_rows_affected($stmt);
        if ($rows !== false && $rows > 0) {
          $updated = true;
        }
      }

      if ($updated) {
        $message = 'Cập nhật thiết bị thành công.';
        add_admin_notification($conn, 'device', 'Thiết bị được cập nhật', 'Đã cập nhật thiết bị ' . $ten . ' (' . $ma . ').', 'admin_thiet_bi.php');
      } else {
        $message = 'Cập nhật thiết bị thất bại.';
        $messageType = 'danger';
        $errs = sqlsrv_errors();
        if ($errs) {
          $message .= ' SQLERR: ' . htmlspecialchars(print_r($errs, true));
        }
      }
    }
  }
}

function admin_device_status_class($status)
{
    $status = mb_strtolower(trim((string) $status), 'UTF-8');
  if (strpos($status, 'hỏng') !== false || strpos($status, 'hong') !== false || strpos($status, 'hết') !== false || strpos($status, 'het') !== false || strpos($status, 'broken') !== false) {
        return 'admin-chip-danger';
    }
    if (strpos($status, 'bảo trì') !== false || strpos($status, 'bao tri') !== false || strpos($status, 'unavailable') !== false) {
        return 'admin-chip-warning';
    }
    return 'admin-chip-success';
}

if ($_SERVER['REQUEST_METHOD'] === 'POST' && isset($_POST['action'])) {
    if (!verify_csrf_token($_POST['csrf_token'] ?? '')) {
        $message = 'CSRF token không hợp lệ. Vui lòng thử lại.';
        $messageType = 'danger';
    } else {
        $action = $_POST['action'];

        if ($action === 'upload_image' && !empty($_POST['ma'])) {
            $ma = trim($_POST['ma']);
            $id = trim($_POST['id'] ?? '');
            if (!empty($_FILES['image'])) {
                $result = validate_and_upload_file($_FILES['image']);
                if ($result['success']) {
                    $filename = $result['filename'];
                  $whereColumn = $id !== '' ? 'ID' : 'MaThietBi';
                  $whereValue = $id !== '' ? $id : $ma;
                  $sql = "UPDATE Kho SET HinhAnh = ? WHERE [{$whereColumn}] = ?";
                    $params = array(&$filename, &$whereValue);
                    $stmt = sqlsrv_prepare($conn, $sql, $params);
                    if ($stmt && sqlsrv_execute($stmt)) {
                        $message = 'Upload ảnh và cập nhật thành công.';
                    } else {
                        $message = 'Upload ảnh xong nhưng cập nhật DB lỗi.';
                        $messageType = 'danger';
                    }
                } else {
                    $message = $result['message'];
                    $messageType = 'danger';
                }
            } else {
                $message = 'Vui lòng chọn file ảnh.';
                $messageType = 'danger';
            }
        }

        if ($action === 'delete' && !empty($_POST['ma'])) {
            $ma = trim($_POST['ma']);
            $id = trim($_POST['id'] ?? '');
            $whereColumn = $id !== '' ? 'ID' : 'MaThietBi';
            $whereValue = $id !== '' ? $id : $ma;
          $sql = "DELETE FROM Kho WHERE [{$whereColumn}] = ?";
            $params = array(&$whereValue);
            $stmt = sqlsrv_prepare($conn, $sql, $params);
            if ($stmt && sqlsrv_execute($stmt)) {
                $message = 'Xóa thiết bị thành công.';
            } else {
                $message = 'Xóa thất bại.';
                $messageType = 'danger';
            }
        }
        
        if ($action === 'bulk_delete' || $action === 'bulk_disable') {
          $items = array_values(array_filter(array_map('trim', (array) ($_POST['items'] ?? []))));
          $done = 0;
          $hasHistory = [];
          $failed = [];
          foreach ($items as $item) {
            // value = "ID::MaThietBi"
            $parts = explode('::', $item, 2);
            $bId = trim((string) ($parts[0] ?? ''));
            $bMa = trim((string) ($parts[1] ?? ''));
            $whereColumn = $bId !== '' ? 'ID' : 'MaThietBi';
            $whereValue = $bId !== '' ? $bId : $bMa;
            if ($whereValue === '') {
              continue;
            }
            if ($action === 'bulk_disable') {
              $u = sqlsrv_query($conn, "UPDATE Kho SET IDActive = 1 WHERE [{$whereColumn}] = ?", [$whereValue]);
              if ($u !== false) { $done++; } else { $failed[] = $bMa ?: $whereValue; }
              continue;
            }
            // Thiết bị đã có phiếu mượn thì KHÔNG xóa (giữ lịch sử mượn trả) → đề nghị vô hiệu hóa
            if ($bMa !== '') {
              $h = sqlsrv_query($conn, 'SELECT TOP 1 1 AS x FROM PhieuMuon WHERE MaThietBi = ?', [$bMa]);
              if ($h && sqlsrv_fetch_array($h, SQLSRV_FETCH_ASSOC)) {
                $hasHistory[] = $bMa;
                continue;
              }
            }
            if (sqlsrv_begin_transaction($conn) === false) {
              $failed[] = $bMa ?: $whereValue;
              continue;
            }
            // Bỏ thiết bị khỏi kho yêu thích của giáo viên trước, rồi xóa khỏi Kho
            if ($bMa !== '') {
              @sqlsrv_query($conn, 'DELETE FROM KhoCaNhan WHERE MaThietBi = ?', [$bMa]);
            }
            $d = sqlsrv_query($conn, "DELETE FROM Kho WHERE [{$whereColumn}] = ?", [$whereValue]);
            if ($d !== false && sqlsrv_rows_affected($d) > 0 && sqlsrv_commit($conn) !== false) {
              $done++;
            } else {
              sqlsrv_rollback($conn);
              $failed[] = $bMa ?: $whereValue;
            }
          }
          if ($action === 'bulk_disable') {
            $message = "Đã vô hiệu hóa {$done} thiết bị (ẩn khỏi kho của giáo viên, vẫn giữ lịch sử).";
          } else {
            $message = "Đã xóa {$done} thiết bị.";
            if (!empty($hasHistory)) {
              $message .= ' Không xóa ' . count($hasHistory) . ' thiết bị đã có lịch sử mượn (' . implode(', ', array_slice($hasHistory, 0, 10)) . (count($hasHistory) > 10 ? '…' : '') . '): hãy dùng "Vô hiệu hóa" cho các thiết bị này.';
            }
          }
          if (!empty($failed)) {
            $message .= ' Lỗi: ' . implode(', ', array_slice($failed, 0, 10)) . '.';
          }
          $messageType = ($done > 0 && empty($failed)) ? 'success' : ($done > 0 ? 'success' : 'danger');
          if ($done > 0) {
            add_admin_notification($conn, 'device', $action === 'bulk_disable' ? 'Vô hiệu hóa nhiều thiết bị' : 'Xóa nhiều thiết bị', ($action === 'bulk_disable' ? 'Đã vô hiệu hóa ' : 'Đã xóa ') . $done . ' thiết bị.', 'admin_thiet_bi.php');
          }
        }

        if ($action === 'toggle_active') {
          $id = trim($_POST['id'] ?? '');
          $ma = trim($_POST['ma'] ?? '');
          $active = (isset($_POST['active']) && ($_POST['active'] === '1' || $_POST['active'] === 'true')) ? true : false;
          $whereColumn = $id !== '' ? 'ID' : 'MaThietBi';
          $whereValue = $id !== '' ? $id : $ma;
          // Dùng cột IDActive (1=ẩn, 2=hiện) — tránh FK conflict khi viết TinhTrang bằng giá trị ngoài bảng tra cứu
          $newActive = $active ? 2 : 1;
          $newStatus = $active ? 'Sẵn sàng' : 'Vô hiệu hóa';
          $sql = "UPDATE Kho SET IDActive = ? WHERE [{$whereColumn}] = ?";
          $params = array(&$newActive, &$whereValue);
          $stmt = sqlsrv_prepare($conn, $sql, $params);
          $ok = false;
          if ($stmt && sqlsrv_execute($stmt)) {
            $rows = sqlsrv_rows_affected($stmt);
            if ($rows !== false && $rows >= 0) $ok = true;
          }
          // If AJAX request, return JSON
          if (!empty($_SERVER['HTTP_X_REQUESTED_WITH']) || strpos($_SERVER['HTTP_ACCEPT'] ?? '', 'application/json') !== false) {
            header('Content-Type: application/json');
            echo json_encode(['success' => $ok, 'status_text' => $newStatus]);
            exit;
          }
          if ($ok) {
            $message = 'Cập nhật trạng thái thành công.';
          } else {
            $message = 'Cập nhật trạng thái thất bại.';
            $messageType = 'danger';
          }
        }
    }
}

$devices = [];
$sql = "EXEC sp_XemKho";
$stmt = sqlsrv_query($conn, $sql);
if ($stmt) {
    while ($row = sqlsrv_fetch_array($stmt, SQLSRV_FETCH_ASSOC)) {
        $devices[] = $row;
    }
}

// Đưa các thiết bị đã bị vô hiệu hóa (IDActive != 2) xuống cuối danh sách quản lý
if (!empty($devices)) {
    $indexed = [];
    foreach ($devices as $idx => $dev) {
        $indexed[] = ['idx' => $idx, 'dev' => $dev];
    }
    usort($indexed, function ($a, $b) {
        $aInactive = ((int) ($a['dev']['IDActive'] ?? 2) !== 2) ? 1 : 0;
        $bInactive = ((int) ($b['dev']['IDActive'] ?? 2) !== 2) ? 1 : 0;
        if ($aInactive !== $bInactive) {
            return $aInactive - $bInactive;
        }
        return $a['idx'] - $b['idx'];
    });
    $devices = array_column($indexed, 'dev');
}

// Load category names from dbo.DanhMuc
$categoryMap = seb_load_category_map($conn);

// Load device statuses directly from Kho.TinhTrang in SQL Server
// Standardize device status options to three canonical values
$deviceStatusOptions = array(
  'Sẵn sàng',
  'Đang bảo trì',
  'Hết'
);

// Mapping from DB status variants to canonical statuses
$status_map = array(
  // Sẵn sàng variants
  'sẵn sàng' => 'Sẵn sàng', 'san sang' => 'Sẵn sàng', 'sang' => 'Sẵn sàng', 'available' => 'Sẵn sàng',
  // Đang bảo trì variants
  'đang bảo trì' => 'Đang bảo trì', 'bao tri' => 'Đang bảo trì', 'bảo trì' => 'Đang bảo trì', 'baotri' => 'Đang bảo trì',
  // Hết / hỏng variants map to canonical 'Hết'
  'hỏng' => 'Hết', 'hong' => 'Hết', 'het' => 'Hết', 'hết' => 'Hết', 'hết hàng' => 'Hết', 'het hang' => 'Hết', 'broken' => 'Hết'
);

function map_device_status($raw) {
  global $status_map;
  $s = trim(mb_strtolower((string)$raw, 'UTF-8'));
  if ($s === '') return 'Sẵn sàng';
  if (isset($status_map[$s])) return $status_map[$s];
  // Try partial matches
  foreach ($status_map as $k => $v) {
    if (mb_stripos($s, $k, 0, 'UTF-8') !== false) return $v;
  }
  // fallback: capitalize first letter
  return mb_strtoupper(mb_substr($s, 0, 1, 'UTF-8'), 'UTF-8') . mb_substr($s, 1, null, 'UTF-8');
}

// Load Active visibility options from dbo.Active
$activeOptions = [];
$activeSql = "SELECT IDActive, TinhTrangHoatDong FROM dbo.Active ORDER BY IDActive";
$activeStmt = sqlsrv_query($conn, $activeSql);
if ($activeStmt) {
  while ($ar = sqlsrv_fetch_array($activeStmt, SQLSRV_FETCH_ASSOC)) {
    $aid = (int) ($ar['IDActive'] ?? 0);
    $alabel = trim((string) ($ar['TinhTrangHoatDong'] ?? ''));
    if ($aid > 0) $activeOptions[$aid] = $alabel;
  }
}

// Resolve category display name from MaDanhMuc
foreach ($devices as &$device) {
  $categoryInfo = seb_resolve_category_display($device, $categoryMap);
  $device['MaDanhMuc'] = $categoryInfo['code'];
  $device['TenDanhMuc'] = $categoryInfo['name'];
  $device['DanhMuc'] = $categoryInfo['name'];
}
unset($device);

// Build next sequence suggestion and detect common prefix per category
$categoryNextMap = array();
$categoryPrefixMap = array();
$categorySequenceMap = array();
foreach ($categoryMap as $catCode => $label) {
  $categoryNextMap[$catCode] = 1; // default next index
  $categoryPrefixMap[$catCode] = ''; // discovered prefix like 'TB-PC-'
  $categorySequenceMap[$catCode] = [];
}
// Collect prefix candidates per category
$prefixCandidates = [];
foreach ($devices as $d) {
  $ma = trim((string) ($d['MaThietBi'] ?? ''));
  $cat = trim((string) ($d['MaDanhMuc'] ?? ''));
  if ($ma === '' || $cat === '') continue;
  if (!isset($prefixCandidates[$cat])) $prefixCandidates[$cat] = [];
  if (preg_match('/^(.*?)(\d+)$/', $ma, $m)) {
    $prefix = $m[1];
    $num = (int) $m[2];
    if ($prefix !== '') {
      if (!isset($prefixCandidates[$cat][$prefix])) $prefixCandidates[$cat][$prefix] = 0;
      $prefixCandidates[$cat][$prefix]++;
      if (!isset($categorySequenceMap[$cat][$prefix])) $categorySequenceMap[$cat][$prefix] = 0;
      if ($num > $categorySequenceMap[$cat][$prefix]) {
        $categorySequenceMap[$cat][$prefix] = $num;
      }
    }
  } else {
    // fallback: treat whole code as prefix with no numeric suffix
    if (!isset($prefixCandidates[$cat][$ma])) $prefixCandidates[$cat][$ma] = 0;
    $prefixCandidates[$cat][$ma]++;
  }
}
// Choose most frequent prefix for each category
foreach ($prefixCandidates as $cat => $cands) {
  arsort($cands);
  $best = key($cands);
  if ($best) {
    $categoryPrefixMap[$cat] = $best;
    $categoryNextMap[$cat] = (($categorySequenceMap[$cat][$best] ?? 0) + 1);
  }
}


$totalDevices = (int) array_sum(array_map(function ($item) {
    return (int) ($item['SoLuong'] ?? 0);
}, $devices));
$lowStockDevices = (int) array_sum(array_map(function ($item) {
    $qty = (int) ($item['SoLuong'] ?? 0);
    return ($qty > 0 && $qty <= 2) ? $qty : 0;
}, $devices));
$maintenanceDevices = (int) array_sum(array_map(function ($item) {
    return (admin_device_status_class($item['TinhTrang'] ?? '') === 'admin-chip-warning') ? (int) ($item['SoLuong'] ?? 0) : 0;
}, $devices));
$brokenDevices = (int) array_sum(array_map(function ($item) {
    return (admin_device_status_class($item['TinhTrang'] ?? '') === 'admin-chip-danger') ? (int) ($item['SoLuong'] ?? 0) : 0;
}, $devices));

require_once __DIR__ . '/../components/admin_layout.php';
$adminUsername = $_SESSION['user']['username'] ?? '';
admin_render_head('Quản lý thiết bị');
admin_render_shell_open($adminUsername);
admin_render_nav('devices');
admin_render_page_intro(
    'Quản lý thiết bị',
    'fa-boxes-stacked',
    'Dữ liệu lấy trực tiếp từ SQL Server, hiển thị theo dạng thẻ dễ xem hơn bảng cũ.'
);
?>
    <section class="admin-grid-4">
      <article class="admin-card admin-stat">
        <p class="admin-stat-label">Tổng thiết bị</p>
        <p class="admin-stat-value"><?php echo $totalDevices; ?></p>
        <p class="admin-stat-desc">Tất cả thiết bị trong kho.</p>
      </article>
      <article class="admin-card admin-stat">
        <p class="admin-stat-label">Số lượng thấp</p>
        <p class="admin-stat-value"><?php echo $lowStockDevices; ?></p>
        <p class="admin-stat-desc">Thiết bị còn từ 1 đến 2 chiếc.</p>
      </article>
      <article class="admin-card admin-stat">
        <p class="admin-stat-label">Đang bảo trì</p>
        <p class="admin-stat-value"><?php echo $maintenanceDevices; ?></p>
        <p class="admin-stat-desc">Trạng thái bảo trì / không khả dụng.</p>
      </article>
      <article class="admin-card admin-stat">
        <p class="admin-stat-label">Thiết bị báo hỏng</p>
        <p class="admin-stat-value"><?php echo $brokenDevices; ?></p>
        <p class="admin-stat-desc">Thiết bị cần kiểm tra hoặc thay thế.</p>
      </article>
    </section>

    <?php if ($message): ?>
      <div class="admin-flash <?php echo $messageType === 'danger' ? 'admin-flash-danger' : ''; ?>"><?php echo htmlspecialchars($message); ?></div>
    <?php endif; ?>

    <section class="admin-card" style="margin-top:16px;">
      <div class="admin-card-head">
        <div>
          <h2 class="admin-card-title">Danh sách thiết bị</h2>
          <p class="admin-card-note">Tìm kiếm nhanh, chỉnh sửa, upload ảnh hoặc xóa từng thiết bị.</p>
        </div>
        <div class="admin-toolbar">
          <input id="deviceSearch" class="admin-input" style="width:220px;" placeholder="Tìm theo mã, tên, danh mục...">
          <select id="filterStatus" class="admin-input" style="width:180px;margin-left:8px;">
            <option value="all">Tất cả trạng thái</option>
            <?php if (!empty($deviceStatusOptions)): foreach ($deviceStatusOptions as $sv): ?>
              <option value="<?php echo htmlspecialchars(mb_strtolower($sv, 'UTF-8')); ?>"><?php echo htmlspecialchars($sv); ?></option>
            <?php endforeach; endif; ?>
          </select>
          <select id="filterActive" class="admin-input" style="width:140px;margin-left:8px;">
            <option value="all">Tất cả hoạt động</option>
            <?php if (!empty($activeOptions)): foreach ($activeOptions as $aid => $alabel): ?>
              <option value="<?php echo (int)$aid; ?>"><?php echo htmlspecialchars($alabel); ?></option>
            <?php endforeach; endif; ?>
          </select>
          <a class="admin-btn admin-btn-soft" href="#nhap-excel" style="text-decoration:none;display:inline-flex;align-items:center;gap:6px;margin-left:8px;"><i class="fas fa-file-excel" style="color:#16a34a;"></i> Nhập từ Excel</a>
          <a class="admin-btn admin-btn-primary" href="#them-moi" style="text-decoration:none;display:inline-flex;align-items:center;margin-left:8px;">Thêm thiết bị mới</a>
        </div>
      </div>
      <div class="admin-card-body">
        <?php if (empty($devices)): ?>
          <div class="admin-empty">Chưa có dữ liệu thiết bị.</div>
        <?php else: ?>
          <form method="post" id="deviceBulkForm" style="display:flex;flex-wrap:wrap;align-items:center;gap:8px;margin-bottom:12px;padding:8px 12px;background:#f8fafc;border:1px solid #e2e8f0;border-radius:8px;">
            <input type="hidden" name="csrf_token" value="<?php echo htmlspecialchars($csrf_token); ?>">
            <label style="display:flex;align-items:center;gap:6px;cursor:pointer;font-weight:600;color:#334155;">
              <input type="checkbox" id="deviceCheckAll"> Chọn tất cả (đang hiển thị)
            </label>
            <span style="color:#64748b;">Đã chọn: <strong class="bulk-count">0</strong></span>
            <button type="submit" name="action" value="bulk_disable" class="admin-btn admin-btn-soft bulk-btn" disabled
              onclick="return confirmBulk(this.form, '.device-bulk-cb', 'Vô hiệu hóa {n} thiết bị đã chọn? Thiết bị sẽ bị ẩn khỏi kho của giáo viên nhưng vẫn giữ lịch sử.');"><i class="fas fa-eye-slash"></i> Vô hiệu hóa</button>
            <button type="submit" name="action" value="bulk_delete" class="admin-btn admin-btn-danger bulk-btn" disabled
              onclick="return confirmBulk(this.form, '.device-bulk-cb', 'XÓA VĨNH VIỄN {n} thiết bị đã chọn? Thiết bị đã có lịch sử mượn sẽ được bỏ qua.');"><i class="fas fa-trash"></i> Xóa đã chọn</button>
          </form>
          <div class="admin-media-list">
            <?php foreach ($devices as $d):
              $rowId = htmlspecialchars((string) ($d['ID'] ?? $d['IDThietBi'] ?? ''));
              $ma = htmlspecialchars($d['MaThietBi'] ?? $d['ID'] ?? '');
              $ten = htmlspecialchars($d['TenThietBi'] ?? $d['Ten'] ?? '');
              $sl = htmlspecialchars((string) ($d['SoLuong'] ?? '0'));
              $mappedStatus = map_device_status($d['TinhTrang'] ?? 'Sẵn sàng');
              $statusText = htmlspecialchars((string) $mappedStatus);
              $chipClass = admin_device_status_class($mappedStatus);
              $categoryName = htmlspecialchars($d['TenDanhMuc'] ?? $d['DanhMuc'] ?? '');
              $selectedCategory = seb_resolve_category_display($d, $categoryMap)['code'];
              $detailRowId = 'device-' . md5((string) ($d['ID'] ?? $d['IDThietBi'] ?? $ma) . ':' . (string) ($d['MaThietBi'] ?? $d['ID'] ?? ''));
              $img = htmlspecialchars($d['HinhAnh'] ?? $d['Anh'] ?? '');
              $imgPath = $img ? ('../Images/devices/' . $img) : '';
              $editPayload = [
                'id' => (string) ($d['ID'] ?? $d['IDThietBi'] ?? ''),
                'ma' => (string) ($d['MaThietBi'] ?? $d['ID'] ?? ''),
                'ten' => (string) ($d['TenThietBi'] ?? $d['Ten'] ?? ''),
                'soLuong' => (string) ($d['SoLuong'] ?? '0'),
                'tinhTrang' => (string) $mappedStatus,
                  'idActive' => (string) ($d['IDActive'] ?? '2'),
                'danhMuc' => (string) $selectedCategory,
                'hinhAnh' => (string) $img,
                'thongTin' => (string) ($d['ThongTin'] ?? ''),
                'phuKien' => (string) ($d['PhuKien'] ?? ''),
              ];
              $editPayloadJson = htmlspecialchars(json_encode($editPayload, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES), ENT_QUOTES, 'UTF-8');
            ?>
            <?php $visibleFlag = ((int)($d['IDActive'] ?? 2) === 2); ?>
            <article class="admin-device-card admin-device-card-mini<?php echo $visibleFlag ? '' : ' inactive'; ?>" data-code="<?php echo $ma; ?>" data-search="<?php echo htmlspecialchars(mb_strtolower(trim(($ma . ' ' . $ten . ' ' . ($d['TenDanhMuc'] ?? $d['DanhMuc'] ?? '') . ' ' . ($d['ThongTin'] ?? '') . ' ' . ($d['PhuKien'] ?? ''))), 'UTF-8')); ?>" data-status="<?php echo htmlspecialchars(mb_strtolower((string)$mappedStatus, 'UTF-8')); ?>" data-idactive="<?php echo (int)($d['IDActive'] ?? 2); ?>" onclick='openDeviceEditModal(<?php echo $editPayloadJson; ?>)' style="cursor:pointer;">
              <div class="admin-device-cover">
                <?php if ($imgPath): ?>
                  <img src="<?php echo $imgPath; ?>" alt="<?php echo $ten; ?>">
                <?php else: ?>
                  <i class="fas fa-box" style="font-size:36px;color:#7fa6c8"></i>
                <?php endif; ?>
              </div>
              <div class="admin-device-body">
                <h3 class="admin-device-title" style="display:flex;align-items:flex-start;gap:8px;">
                  <input type="checkbox" class="device-bulk-cb" name="items[]" form="deviceBulkForm"
                    value="<?php echo htmlspecialchars((string) ($d['ID'] ?? $d['IDThietBi'] ?? '') . '::' . (string) ($d['MaThietBi'] ?? ''), ENT_QUOTES, 'UTF-8'); ?>"
                    onclick="event.stopPropagation();" style="margin-top:4px;width:16px;height:16px;flex:0 0 auto;cursor:pointer;" title="Chọn thiết bị này">
                  <span><?php echo $ten; ?></span>
                </h3>
                <p class="admin-device-meta">Mã: <?php echo $ma; ?> | Số lượng: <?php echo $sl; ?></p>
                <p class="admin-device-meta">Danh mục: <?php echo $categoryName; ?></p>
                <div style="display:flex;align-items:center;gap:8px;margin-top:8px;">
                  <span class="admin-chip <?php echo $chipClass; ?>"><?php echo $statusText; ?></span>
                  <?php if (!$visibleFlag): ?>
                    <span class="admin-chip admin-chip-muted" style="background:#f3f4f6;color:#6b7280;"><?php echo htmlspecialchars($activeOptions[(int)($d['IDActive'] ?? 1)] ?? 'Inactive'); ?></span>
                  <?php endif; ?>
                  <button type="button" class="admin-btn admin-btn-soft" style="margin-left:auto;padding:4px 9px;font-size:12px;" onclick="event.stopPropagation(); openDeviceQrModal('<?php echo htmlspecialchars($ma, ENT_QUOTES, 'UTF-8'); ?>', '<?php echo htmlspecialchars($ten, ENT_QUOTES, 'UTF-8'); ?>');" title="Tạo & In mã QR thiết bị">
                    <i class="fas fa-qrcode"></i> QR
                  </button>
                  <!-- detail toggle removed; open edit modal by clicking the card -->
                  <?php
                    $statusLower = mb_strtolower((string)($d['TinhTrang'] ?? ''), 'UTF-8');
                    $isInactive = (strpos($statusLower, 'vô hiệu') !== false || strpos($statusLower, 'vo hieu') !== false || strpos($statusLower, 'disable') !== false || strpos($statusLower, 'inactive') !== false);
                  ?>
                </div>
                <div id="<?php echo $detailRowId; ?>" class="device-details-row" style="display:none;margin-top:12px;">
                  <div class="device-details-content">
                    <div style="display:grid;grid-template-columns:1fr 120px;gap:12px;">
                      <div>
                        <p><strong>Thông tin:</strong><br><?php echo htmlspecialchars($d['ThongTin'] ?? 'N/A'); ?></p>
                        <p><strong>Phụ kiện:</strong><br><?php echo htmlspecialchars($d['PhuKien'] ?? 'N/A'); ?></p>
                      </div>
                      <div>
                        <?php if ($imgPath): ?>
                          <img src="<?php echo $imgPath; ?>" alt="<?php echo $ten; ?>" style="width:120px;height:120px;object-fit:cover;border-radius:6px;">
                        <?php else: ?>
                          <div style="width:120px;height:120px;background:#e0e0e0;border-radius:6px;display:flex;align-items:center;justify-content:center;"><i class="fas fa-image" style="font-size:28px;color:#999;"></i></div>
                        <?php endif; ?>
                      </div>
                    </div>
                    <div class="admin-divider" style="margin:12px 0;"></div>
                    <details style="margin-bottom:12px;">
                      <summary style="cursor:pointer;padding:8px;background:#f0f0f0;border-radius:4px;">Chỉnh sửa</summary>
                      <form method="post" enctype="multipart/form-data" class="admin-form-grid admin-form-grid-vertical" style="margin-top:12px;">
                        <input type="hidden" name="action" value="edit">
                        <input type="hidden" name="csrf_token" value="<?php echo htmlspecialchars($csrf_token); ?>">
                        <input type="hidden" name="ID" value="<?php echo htmlspecialchars((string) ($d['ID'] ?? $d['IDThietBi'] ?? '')); ?>">
                        <input type="hidden" name="MaThietBi" value="<?php echo $ma; ?>">
                        <input type="hidden" name="HinhAnhCurrent" value="<?php echo htmlspecialchars((string) ($d['HinhAnh'] ?? $d['Anh'] ?? '')); ?>">
                        <div class="admin-field admin-col-12">
                          <label>Tên thiết bị</label>
                          <input class="admin-input" name="TenThietBi" value="<?php echo $ten; ?>">
                        </div>
                        <div class="admin-field admin-col-3">
                          <label>Số lượng</label>
                          <input class="admin-input" name="SoLuong" type="number" min="0" value="<?php echo $sl; ?>">
                        </div>
                        <div class="admin-field admin-col-3">
                          <label>Trạng thái</label>
                          <select class="admin-input" name="TinhTrang">
                            <option value="Sẵn sàng" <?php echo (isset($d['TinhTrang']) && $d['TinhTrang'] === 'Sẵn sàng') ? 'selected' : ''; ?>>Sẵn sàng</option>
                            <option value="Đang bảo trì" <?php echo (isset($d['TinhTrang']) && $d['TinhTrang'] === 'Đang bảo trì') ? 'selected' : ''; ?>>Đang bảo trì</option>
                            <option value="Hết" <?php echo (isset($d['TinhTrang']) && $d['TinhTrang'] === 'Hết') ? 'selected' : ''; ?>>Hết</option>
                          </select>
                        </div>
                        <div class="admin-field admin-col-12">
                          <label>Phụ kiện</label>
                          <input class="admin-input" name="PhuKien" value="<?php echo htmlspecialchars($d['PhuKien'] ?? ''); ?>">
                        </div>
                        <div class="admin-field admin-col-12">
                          <label>Thông tin</label>
                          <textarea class="admin-textarea" name="ThongTin"><?php echo htmlspecialchars($d['ThongTin'] ?? ''); ?></textarea>
                        </div>
                        <div class="admin-actions" style="margin-top:8px;">
                          <button class="admin-btn admin-btn-soft" type="submit">Lưu chỉnh sửa</button>
                        </div>
                      </form>
                    </details>
                    <form method="post" onsubmit="return confirm('Xóa thiết bị <?php echo htmlspecialchars($ten); ?>?')" class="admin-actions">
                      <input type="hidden" name="action" value="delete">
                      <input type="hidden" name="csrf_token" value="<?php echo htmlspecialchars($csrf_token); ?>">
                      <input type="hidden" name="id" value="<?php echo htmlspecialchars((string) ($d['ID'] ?? $d['IDThietBi'] ?? '')); ?>">
                      <input type="hidden" name="ma" value="<?php echo $ma; ?>">
                      <button class="admin-btn admin-btn-danger" type="submit">Xóa thiết bị</button>
                    </form>
                  </div>
                </div>
              </div>
            </article>
            <?php endforeach; ?>
          </div>
        <?php endif; ?>
      </div>
    </section>

    <section class="admin-card" style="margin:16px;" id="nhap-excel">
      <div class="admin-card-head">
        <div>
          <h2 class="admin-card-title"><i class="fas fa-file-excel" style="color:#16a34a;margin-right:8px;"></i>Nhập thiết bị hàng loạt từ Excel (.xlsx)</h2>
          <p class="admin-card-note">File mẫu <code>.xlsx</code> gồm 2 sheet (<strong>HuongDan</strong> &amp; <strong>NhapThietBi</strong>) có sẵn danh sách chọn Danh mục bằng chữ. Cột <code>Tên hình ảnh</code> chỉ cần nhập tên thuần (không cần đuôi .jpg/.png).</p>
        </div>
        <a class="admin-btn admin-btn-soft" href="admin_thiet_bi.php?action=download_template" style="text-decoration:none;display:inline-flex;align-items:center;gap:6px;">
          <i class="fas fa-download"></i> Tải file mẫu Excel (.xlsx)
        </a>
      </div>
      <div class="admin-card-body">
        <form method="POST" enctype="multipart/form-data" id="excelImportForm">
          <input type="hidden" name="action" value="import_excel">
          <input type="hidden" name="csrf_token" value="<?php echo htmlspecialchars($csrf_token); ?>">
          <input type="hidden" name="batch_images_chunked" id="batchImagesChunkedInput" value="0">
          <div class="admin-form-grid">
            <div class="admin-field admin-col-6">
              <label for="ExcelFile">1. Chọn file Excel danh sách (.xlsx) *</label>
              <input class="admin-input" type="file" name="ExcelFile" id="ExcelFile" accept=".xlsx,.csv" required>
            </div>
            <div class="admin-field admin-col-6">
              <label for="BatchImages">2. Chọn tất cả hình ảnh thiết bị (chọn nhiều ảnh 1 lần)</label>
              <input class="admin-input" type="file" name="BatchImages[]" id="BatchImages" accept="image/*" multiple>
              <small style="color:#64748b;display:block;margin-top:4px;">Chỉ cần ghi tên ảnh không đuôi trong Excel (vd: <code>micro_shure</code>) — hệ thống tự khớp với file ảnh bạn chọn.</small>
            </div>
          </div>
          <div id="batchUploadProgressWrap" style="display:none;margin-top:12px;padding:12px 14px;background:#f8fafc;border:1px solid #cbd5e1;border-radius:8px;">
            <div style="display:flex;justify-content:space-between;align-items:center;font-size:13px;font-weight:600;color:#0f4c81;margin-bottom:6px;">
              <span id="batchUploadProgressText">Đang chuẩn bị tải ảnh...</span>
              <span id="batchUploadProgressPercent">0%</span>
            </div>
            <div style="width:100%;height:10px;background:#e2e8f0;border-radius:999px;overflow:hidden;">
              <div id="batchUploadProgressBar" style="width:0%;height:100%;background:linear-gradient(90deg,#0284c7,#16a34a);transition:width 0.2s ease;"></div>
            </div>
            <div id="batchUploadErrorText" style="display:none;margin-top:8px;font-size:12.5px;color:#dc2626;"></div>
          </div>
          <div class="admin-actions" style="margin-top:14px;">
            <button type="submit" id="excelImportSubmitBtn" class="admin-btn admin-btn-primary"><i class="fas fa-eye"></i> Tải lên &amp; Xem trước danh sách</button>
          </div>
        </form>

        <?php $excelPreview = $_SESSION['excel_import_preview'] ?? []; if (!empty($excelPreview)): ?>
          <div style="margin-top:22px;padding-top:18px;border-top:2px dashed #cbd5e1;">
            <div style="display:flex;justify-content:space-between;align-items:center;flex-wrap:wrap;gap:10px;margin-bottom:12px;">
              <div>
                <h3 style="margin:0;color:#0f4c81;font-size:16px;"><i class="fas fa-list-check" style="margin-right:6px;"></i>Bảng xem trước thiết bị sẽ nhập (<?php echo count($excelPreview); ?> mục)</h3>
                <p style="margin:4px 0 0;font-size:12.5px;color:#64748b;">Kiểm tra kỹ thông tin bên dưới. Bạn có thể bấm <strong>Xóa</strong> để loại bỏ mục không muốn nhập, sau đó nhấn <strong>Xác nhận nhập vào kho</strong> hoặc <strong>Hủy bỏ</strong>.</p>
              </div>
              <div style="display:flex;gap:8px;">
                <form method="POST" style="margin:0;">
                  <input type="hidden" name="csrf_token" value="<?php echo htmlspecialchars($csrf_token); ?>">
                  <input type="hidden" name="action" value="import_confirm">
                  <button type="submit" class="admin-btn admin-btn-primary"><i class="fas fa-check"></i> Xác nhận nhập vào kho</button>
                </form>
                <form method="POST" id="previewBulkForm" style="margin:0;" onsubmit="return confirmBulk(this, '.preview-bulk-cb', 'Xóa {n} mục đã chọn khỏi danh sách xem trước?');">
                  <input type="hidden" name="csrf_token" value="<?php echo htmlspecialchars($csrf_token); ?>">
                  <input type="hidden" name="action" value="import_remove_items">
                  <button type="submit" class="admin-btn admin-btn-soft" id="previewBulkBtn" disabled><i class="fas fa-trash"></i> Xóa mục đã chọn (<span class="bulk-count">0</span>)</button>
                </form>
                <form method="POST" style="margin:0;" onsubmit="return confirm('Hủy bỏ toàn bộ danh sách xem trước này?');">
                  <input type="hidden" name="csrf_token" value="<?php echo htmlspecialchars($csrf_token); ?>">
                  <input type="hidden" name="action" value="import_cancel">
                  <button type="submit" class="admin-btn admin-btn-danger"><i class="fas fa-times"></i> Hủy bỏ</button>
                </form>
              </div>
            </div>

            <div style="overflow-x:auto;">
              <table class="admin-table">
                <thead>
                  <tr>
                    <th style="width:36px;text-align:center;"><input type="checkbox" id="previewCheckAll" title="Chọn tất cả"></th>
                    <th style="width:48px;">STT</th>
                    <th style="width:72px;">Ảnh</th>
                    <th>Tên thiết bị</th>
                    <th>Danh mục (Mã)</th>
                    <th style="width:80px;">SL</th>
                    <th>Tình trạng</th>
                    <th>Thông tin / Phụ kiện</th>
                    <th style="width:86px;text-align:center;">Thao tác</th>
                  </tr>
                </thead>
                <tbody>
                  <?php foreach ($excelPreview as $pIdx => $pItem): ?>
                    <tr>
                      <td style="text-align:center;"><input type="checkbox" class="preview-bulk-cb" name="item_indexes[]" value="<?php echo (int) $pIdx; ?>" form="previewBulkForm"></td>
                      <td><?php echo $pIdx + 1; ?></td>
                      <td>
                        <?php if (!empty($pItem['hinhAnh'])): ?>
                          <img src="../Images/devices/<?php echo htmlspecialchars($pItem['hinhAnh']); ?>" alt="" style="width:48px;height:48px;object-fit:cover;border-radius:6px;border:1px solid #e2e8f0;">
                        <?php else: ?>
                          <span style="font-size:11px;color:#94a3b8;">Chưa có</span>
                        <?php endif; ?>
                      </td>
                      <td style="font-weight:600;color:#0f172a;"><?php echo htmlspecialchars($pItem['ten']); ?></td>
                      <td>
                        <?php echo htmlspecialchars($pItem['tenDanhMuc']); ?>
                        <span class="admin-chip admin-chip-primary" style="font-size:11px;margin-left:4px;"><?php echo htmlspecialchars($pItem['maDanhMuc']); ?></span>
                      </td>
                      <td><strong><?php echo (int) $pItem['soLuong']; ?></strong></td>
                      <td><?php echo htmlspecialchars($pItem['tinhTrang']); ?></td>
                      <td style="font-size:12.5px;color:#475569;">
                        <?php if (!empty($pItem['thongTin'])): ?><div><?php echo htmlspecialchars($pItem['thongTin']); ?></div><?php endif; ?>
                        <?php if (!empty($pItem['phuKien'])): ?><div style="color:#64748b;"><em>PK: <?php echo htmlspecialchars($pItem['phuKien']); ?></em></div><?php endif; ?>
                      </td>
                      <td style="text-align:center;">
                        <form method="POST" style="margin:0;">
                          <input type="hidden" name="csrf_token" value="<?php echo htmlspecialchars($csrf_token); ?>">
                          <input type="hidden" name="action" value="import_remove_item">
                          <input type="hidden" name="item_index" value="<?php echo (int) $pIdx; ?>">
                          <button type="submit" class="admin-btn admin-btn-danger" style="padding:4px 10px;font-size:12px;" title="Xóa mục này"><i class="fas fa-trash"></i> Xóa</button>
                        </form>
                      </td>
                    </tr>
                  <?php endforeach; ?>
                </tbody>
              </table>
            </div>
          </div>
        <?php endif; ?>
      </div>
    </section>

    <section class="admin-card" style="margin:16px;" id="them-moi">
      <div class="admin-card-head">
        <div>
          <h2 class="admin-card-title">Thêm thiết bị mới</h2>
          <p class="admin-card-note">Form thêm mới nằm ngay trong trang thiết bị.</p>
        </div>
      </div>
      <div class="admin-card-body">
        <form method="post" enctype="multipart/form-data">
          <input type="hidden" name="action" value="add">
          <input type="hidden" name="csrf_token" value="<?php echo htmlspecialchars($csrf_token); ?>">
          <div class="admin-form-grid">
            <div class="admin-field admin-col-4">
              <label>Danh mục</label>
              <select class="admin-input" name="DanhMuc" id="addDanhMuc" required>
                <option value="">-- Chọn danh mục --</option>
                <?php foreach ($categoryMap as $categoryCode => $categoryLabel): ?>
                  <option value="<?php echo htmlspecialchars($categoryCode); ?>"><?php echo htmlspecialchars($categoryLabel); ?></option>
                <?php endforeach; ?>
              </select>
            </div>
            <div class="admin-field admin-col-8">
              <label>Mã thiết bị</label>
              <input class="admin-input" name="MaThietBi" id="addMaThietBi" required readonly>
              <div style="font-size:12px; color:#6b7280; margin-top:6px;">Mã được sinh tự động theo danh mục và không thể nhập tay.</div>
            </div>
            <div class="admin-field admin-col-12">
              <label>Tên thiết bị</label>
              <input class="admin-input" name="TenThietBi" required>
            </div>
            <div class="admin-field admin-col-3">
              <label>Số lượng</label>
              <input class="admin-input" name="SoLuong" type="number" min="0" value="1">
            </div>
                <div class="admin-field admin-col-3">
                  <label>Trạng thái</label>
                  <select class="admin-input" name="TinhTrang" id="addTinhTrang">
                    <?php if (!empty($deviceStatusOptions)): ?>
                      <?php foreach ($deviceStatusOptions as $statusValue): ?>
                        <option value="<?php echo htmlspecialchars($statusValue); ?>"><?php echo htmlspecialchars($statusValue); ?></option>
                      <?php endforeach; ?>
                    <?php endif; ?>
                  </select>
                </div>
                <div class="admin-field admin-col-3">
                  <label>Hiển thị</label>
                  <select class="admin-input" name="IDActive" id="addIDActive">
                    <?php if (!empty($activeOptions)): ?>
                      <?php foreach ($activeOptions as $aid => $alabel): ?>
                        <option value="<?php echo (int)$aid; ?>" <?php echo ((int)$aid === 2) ? 'selected' : ''; ?>><?php echo htmlspecialchars($alabel); ?></option>
                      <?php endforeach; ?>
                    <?php endif; ?>
                  </select>
                </div>
            <div class="admin-field admin-col-3">
              <label>Ảnh thiết bị</label>
              <div class="admin-actions" style="align-items:center; padding:8px 10px; border:1px dashed #e6eefc; border-radius:8px; background:#fff;">
                <input class="admin-input" type="file" name="HinhAnhFile" id="addHinhAnhFile" accept="image/*" style="display:none;">
                <label for="addHinhAnhFile" class="admin-btn admin-btn-soft" style="display:inline-flex; align-items:center; cursor:pointer; padding:8px 10px;">Chọn ảnh</label>
                <span id="addHinhAnhFileName" style="font-size:12px; color:#6b7280; margin-left:8px;">Chưa chọn file</span>
              </div>
            </div>
            <div class="admin-field admin-col-3">
              <label>Phụ kiện</label>
              <input class="admin-input" name="PhuKien" placeholder="Cáp, adapter...">
            </div>
            <div class="admin-field admin-col-12">
              <label>Thông tin</label>
              <textarea class="admin-textarea" name="ThongTin" placeholder="Mô tả ngắn thiết bị..."></textarea>
            </div>
          </div>

          <div class="admin-actions" style="margin-top:12px;">
            <button class="admin-btn admin-btn-primary" type="submit">Lưu thiết bị</button>
            <a class="admin-btn admin-btn-soft" href="admin_thiet_bi_them.php" style="text-decoration:none;display:inline-flex;align-items:center;">Lối tắt cũ</a>
          </div>
        </form>
      </div>
    </section>

    <div id="deviceEditModal" class="admin-device-modal" style="display: none;">
      <div class="admin-device-modal-backdrop" onclick="closeDeviceEditModal()"></div>
      <div class="admin-device-modal-panel" role="dialog" aria-modal="true" aria-labelledby="deviceEditModalTitle">
        <div class="admin-device-modal-head">
          <div>
            <h2 id="deviceEditModalTitle" class="admin-card-title">Sửa nhanh thiết bị</h2>
            <p class="admin-card-note">Nhấn vào một thiết bị để mở form sửa nhanh.</p>
          </div>
          <button type="button" class="admin-btn-sm admin-btn-edit" onclick="closeDeviceEditModal()" aria-label="Đóng">&times;</button>
        </div>
        <div class="admin-device-modal-body">
          <form method="post" id="deviceEditForm">
            <input type="hidden" name="action" value="edit">
            <input type="hidden" name="csrf_token" value="<?php echo htmlspecialchars($csrf_token); ?>">
            <input type="hidden" name="ID" id="editID">
            <input type="hidden" name="MaThietBi" id="editMaThietBi">

            <div class="admin-form-grid">
              <div class="admin-field admin-col-4">
                <label>Mã thiết bị</label>
                <input class="admin-input" id="editMaThietBiDisplay" disabled>
              </div>
              <div class="admin-field admin-col-8">
                <label>Tên thiết bị</label>
                <input class="admin-input" name="TenThietBi" id="editTenThietBi" required>
              </div>
              <div class="admin-field admin-col-3">
                <label>Số lượng</label>
                <input class="admin-input" name="SoLuong" id="editSoLuong" type="number" min="0">
              </div>
              <div class="admin-field admin-col-3">
                <label>Trạng thái</label>
                <select class="admin-input" name="TinhTrang" id="editTinhTrang">
                  <?php if (!empty($deviceStatusOptions)): ?>
                    <?php foreach ($deviceStatusOptions as $statusValue): ?>
                      <option value="<?php echo htmlspecialchars($statusValue); ?>"><?php echo htmlspecialchars($statusValue); ?></option>
                    <?php endforeach; ?>
                  <?php endif; ?>
                </select>
              </div>
              <div class="admin-field admin-col-3">
                <label>Hiển thị</label>
                <select class="admin-input" name="IDActive" id="editIDActive">
                  <?php if (!empty($activeOptions)): ?>
                    <?php foreach ($activeOptions as $aid => $alabel): ?>
                      <option value="<?php echo (int)$aid; ?>"><?php echo htmlspecialchars($alabel); ?></option>
                    <?php endforeach; ?>
                  <?php endif; ?>
                </select>
              </div>
              <div class="admin-field admin-col-3">
                <label>Danh mục</label>
                <select class="admin-input" name="DanhMuc" id="editDanhMuc">
                  <option value="">-- Chọn danh mục --</option>
                  <?php foreach ($categoryMap as $categoryCode => $categoryLabel): ?>
                    <option value="<?php echo htmlspecialchars($categoryCode); ?>"><?php echo htmlspecialchars($categoryLabel); ?></option>
                  <?php endforeach; ?>
                </select>
              </div>
              <div class="admin-field admin-col-3">
                <label>Phụ kiện</label>
                <input class="admin-input" name="PhuKien" id="editPhuKien">
              </div>
              <div class="admin-field admin-col-12">
                <label>Thông tin</label>
                <textarea class="admin-textarea" name="ThongTin" id="editThongTin"></textarea>
              </div>
              <div class="admin-field admin-col-12">
                <label>Ảnh thiết bị</label>
                <div class="admin-actions" style="align-items:center; padding:10px 12px; border:1px dashed #93c5fd; border-radius:8px; background:#f8fbff;">
                  <input class="admin-input" type="file" name="HinhAnhFile" id="modalEditHinhAnhFile" accept="image/*" style="display:none;">
                  <label for="modalEditHinhAnhFile" class="admin-btn admin-btn-soft" style="display:inline-flex; align-items:center; cursor:pointer;">
                    Chọn ảnh
                  </label>
                  <span id="modalEditHinhAnhFileName" style="font-size:12px; color:#6b7280;">Chưa chọn file</span>
                </div>
                <div style="font-size:12px; color:#6b7280; margin-top:6px;">Để trống nếu không đổi ảnh. File mới sẽ lưu trong Images/devices/.</div>
              </div>

              <div class="admin-field admin-col-12" id="modalCurrentImageWrapper" style="display:none;">
                <label>Ảnh hiện tại</label>
                <div id="modalCurrentImage" style="display:flex; align-items:center; gap:12px; padding:10px 12px; border:1px solid #cfe0f5; border-radius:8px; background:#f8fbff;"></div>
              </div>

              <div class="admin-field admin-col-12" id="modalSelectedPreviewWrapper" style="display:none; margin-top:8px;">
                <label>Xem trước ảnh mới</label>
                <div style="display:flex; align-items:center; gap:12px; padding:10px 12px; border:1px solid #e6edf8; border-radius:8px; background:#fff;">
                  <img id="modalSelectedPreviewImg" src="" alt="Preview" style="width:72px; height:72px; object-fit:cover; border-radius:8px; border:1px solid #dbe7f3; display:none;">
                  <div style="display:flex; flex-direction:column;">
                    <span id="modalSelectedPreviewName" style="font-size:13px; color:#334155;"></span>
                    <span id="modalFileError" style="font-size:12px; color:#dc2626;"></span>
                  </div>
                </div>
              </div>
            </div>

            <div class="admin-actions" style="margin-top: 14px; justify-content: flex-end;">
              <button type="button" class="admin-btn admin-btn-soft" onclick="closeDeviceEditModal()">Hủy</button>
              <button type="submit" class="admin-btn admin-btn-primary">Lưu thay đổi</button>
            </div>
          </form>
        </div>
      </div>
    </div>

  <script>
    const deviceEditModal = document.getElementById('deviceEditModal');
    const deviceCsrfToken = <?php echo json_encode($csrf_token); ?>;
    const editID = document.getElementById('editID');
    const editMaThietBi = document.getElementById('editMaThietBi');
    const editMaThietBiDisplay = document.getElementById('editMaThietBiDisplay');
    const editTenThietBi = document.getElementById('editTenThietBi');
    const editSoLuong = document.getElementById('editSoLuong');
    const editTinhTrang = document.getElementById('editTinhTrang');
    const editDanhMuc = document.getElementById('editDanhMuc');
    const editHinhAnhFile = document.getElementById('editHinhAnhFile');
    const editHinhAnhFileName = document.getElementById('editHinhAnhFileName');
    const editThongTin = document.getElementById('editThongTin');
    const editPhuKien = document.getElementById('editPhuKien');
    const modalEditHinhAnhFile = document.getElementById('modalEditHinhAnhFile');
    const modalEditHinhAnhFileName = document.getElementById('modalEditHinhAnhFileName');
    const modalCurrentImageWrapper = document.getElementById('modalCurrentImageWrapper');
    const modalCurrentImage = document.getElementById('modalCurrentImage');
    const modalSelectedPreviewWrapper = document.getElementById('modalSelectedPreviewWrapper');
    const modalSelectedPreviewImg = document.getElementById('modalSelectedPreviewImg');
    const modalSelectedPreviewName = document.getElementById('modalSelectedPreviewName');
    const modalFileError = document.getElementById('modalFileError');

    function openDeviceEditModal(device) {
      if (!deviceEditModal || !device) {
        return;
      }

      if (editID) editID.value = device.id || '';
      if (editMaThietBi) editMaThietBi.value = device.ma || '';
      if (editMaThietBiDisplay) editMaThietBiDisplay.value = device.ma || '';
      if (editTenThietBi) editTenThietBi.value = device.ten || '';
      if (editSoLuong) editSoLuong.value = device.soLuong || 0;
      if (editTinhTrang) editTinhTrang.value = device.tinhTrang || 'Sẵn sàng';
        const editIDActive = document.getElementById('editIDActive');
        if (editIDActive) editIDActive.value = device.idActive || '2';
      if (editDanhMuc) editDanhMuc.value = device.danhMuc || '';
      if (editThongTin) editThongTin.value = device.thongTin || '';
      if (editPhuKien) editPhuKien.value = device.phuKien || '';
      if (editHinhAnhFile) editHinhAnhFile.value = '';
      if (editHinhAnhFileName) editHinhAnhFileName.textContent = 'Chưa chọn file';
      if (modalEditHinhAnhFile) modalEditHinhAnhFile.value = '';
      if (modalEditHinhAnhFileName) modalEditHinhAnhFileName.textContent = 'Chưa chọn file';
      if (modalSelectedPreviewWrapper) modalSelectedPreviewWrapper.style.display = 'none';
      if (modalSelectedPreviewImg) { modalSelectedPreviewImg.src = ''; modalSelectedPreviewImg.style.display = 'none'; }
      if (modalSelectedPreviewName) modalSelectedPreviewName.textContent = '';
      if (modalFileError) modalFileError.textContent = '';

      // Populate current image preview in modal if available
      const current = device.hinhAnh || '';
      if (modalCurrentImage && modalCurrentImageWrapper) {
        if (current) {
          modalCurrentImageWrapper.style.display = '';
          modalCurrentImage.innerHTML = `<img src="../Images/devices/${encodeHTML(current)}" alt="" style="width:56px; height:56px; object-fit:cover; border-radius:8px; border:1px solid #dbe7f3; margin-right:12px;">` +
            `<div style="font-size:13px; color:#334155;"><div style="font-weight:700;">${encodeHTML(current)}</div><div style="color:#64748b; font-size:12px;">Chọn file mới nếu muốn thay ảnh này.</div></div>`;
        } else {
          modalCurrentImageWrapper.style.display = 'none';
          modalCurrentImage.innerHTML = '';
        }
      }

      deviceEditModal.style.display = 'flex';
      deviceEditModal.style.pointerEvents = 'auto';
    }

    function closeDeviceEditModal() {
      if (!deviceEditModal) {
        return;
      }

      deviceEditModal.style.display = 'none';
      deviceEditModal.style.pointerEvents = 'none';
    }

    window.openDeviceEditModal = openDeviceEditModal;
    window.closeDeviceEditModal = closeDeviceEditModal;

    if (editHinhAnhFile && editHinhAnhFileName) {
      editHinhAnhFile.addEventListener('change', () => {
        editHinhAnhFileName.textContent = editHinhAnhFile.files && editHinhAnhFile.files.length
          ? editHinhAnhFile.files[0].name
          : 'Chưa chọn file';
      });
    }

    // Modal file input listener with validation and preview
    if (modalEditHinhAnhFile && modalEditHinhAnhFileName) {
      const MAX_UPLOAD_BYTES = 2 * 1024 * 1024; // 2 MB
      modalEditHinhAnhFile.addEventListener('change', () => {
        const f = modalEditHinhAnhFile.files && modalEditHinhAnhFile.files[0];
        if (!f) {
          modalEditHinhAnhFileName.textContent = 'Chưa chọn file';
          if (modalSelectedPreviewWrapper) modalSelectedPreviewWrapper.style.display = 'none';
          if (modalFileError) modalFileError.textContent = '';
          return;
        }

        modalEditHinhAnhFileName.textContent = f.name;

        // Type check
        if (!f.type || !f.type.startsWith('image/')) {
          if (modalFileError) modalFileError.textContent = 'Vui lòng chọn file ảnh (jpg/png/gif).';
          if (modalSelectedPreviewWrapper) modalSelectedPreviewWrapper.style.display = 'none';
          return;
        }

        // Size check
        if (f.size > MAX_UPLOAD_BYTES) {
          if (modalFileError) modalFileError.textContent = 'Kích thước ảnh quá lớn (tối đa 2MB).';
          if (modalSelectedPreviewWrapper) modalSelectedPreviewWrapper.style.display = 'none';
          return;
        }

        // Show preview
        const reader = new FileReader();
        reader.onload = function(e) {
          if (modalSelectedPreviewImg) {
            modalSelectedPreviewImg.src = e.target.result;
            modalSelectedPreviewImg.style.display = '';
          }
          if (modalSelectedPreviewName) modalSelectedPreviewName.textContent = f.name;
          if (modalSelectedPreviewWrapper) modalSelectedPreviewWrapper.style.display = '';
          if (modalFileError) modalFileError.textContent = '';
        };
        reader.readAsDataURL(f);
      });
    }

    // Prevent submit if file invalid
    const deviceEditForm = document.getElementById('deviceEditForm');
    if (deviceEditForm) {
      deviceEditForm.addEventListener('submit', (ev) => {
        if (modalFileError && modalFileError.textContent) {
          ev.preventDefault();
          alert('Vui lòng sửa lỗi file ảnh trước khi lưu.');
        }
      });
    }

    // Basic HTML escape for inserted strings
    function encodeHTML(s) {
      return String(s).replace(/&/g, '&amp;').replace(/</g, '&lt;').replace(/>/g, '&gt;').replace(/"/g, '&quot;');
    }

    // Toggle device details row
    function toggleDeviceDetails(id) {
      const row = document.getElementById(id);
      if (row) {
        const isHidden = row.style.display === 'none';
        row.style.display = isHidden ? '' : 'none';
      }
    }

    // Activation is handled inside the edit form; external toggle removed.

    // Search + filters functionality
    const deviceSearch = document.getElementById('deviceSearch');
    const statusFilter = document.getElementById('filterStatus');
    const activeFilter = document.getElementById('filterActive');
    const deviceItems = Array.from(document.querySelectorAll('.device-item, .admin-device-card'));

    // Add-form file input listener
    const addHinhAnhFile = document.getElementById('addHinhAnhFile');
    const addHinhAnhFileName = document.getElementById('addHinhAnhFileName');
    if (addHinhAnhFile && addHinhAnhFileName) {
      addHinhAnhFile.addEventListener('change', () => {
        addHinhAnhFileName.textContent = addHinhAnhFile.files && addHinhAnhFile.files.length
          ? addHinhAnhFile.files[0].name
          : 'Chưa chọn file';
      });
    }

    function filterDevices() {
      const term = deviceSearch ? deviceSearch.value.trim().toLowerCase() : '';
      const statusVal = statusFilter ? statusFilter.value : 'all';
      const activeVal = activeFilter ? activeFilter.value : 'all';
      deviceItems.forEach((item) => {
        const haystack = String(item.getAttribute('data-search') || '');
        const status = String(item.getAttribute('data-status') || '').toLowerCase();
        const active = String(item.getAttribute('data-idactive') || '');

        const matchesSearch = !term || haystack.includes(term);
        const matchesStatus = (statusVal === 'all') || (status === statusVal);
        const matchesActive = (activeVal === 'all') || (active === activeVal);

        const show = matchesSearch && matchesStatus && matchesActive;
        item.style.display = show ? '' : 'none';

        // Hide details row when parent row is hidden
        const nextRow = item.nextElementSibling;
        if (nextRow && nextRow.classList.contains('device-details-row')) {
          nextRow.style.display = 'none';
        }
      });
    }

    // ===== Chọn nhiều để xóa / vô hiệu hóa (danh sách thiết bị + bảng xem trước Excel) =====
    function confirmBulk(form, selector, text) {
      const n = document.querySelectorAll(selector + ':checked').length;
      if (n === 0) { alert('Chưa chọn mục nào.'); return false; }
      return confirm(text.replace('{n}', n));
    }
    window.confirmBulk = confirmBulk;
    function setupBulk(checkAllId, selector, formId, onlyVisible) {
      const all = document.getElementById(checkAllId);
      const form = document.getElementById(formId);
      const boxes = () => Array.from(document.querySelectorAll(selector));
      const isVisible = (cb) => {
        if (!onlyVisible) return true;
        const card = cb.closest('.admin-device-card');
        return !card || card.style.display !== 'none';
      };
      const refresh = () => {
        const checked = boxes().filter((cb) => cb.checked);
        if (form) {
          form.querySelectorAll('.bulk-count').forEach((el) => { el.textContent = checked.length; });
          form.querySelectorAll('button[type="submit"]').forEach((b) => {
            if (b.classList.contains('bulk-btn') || b.id === 'previewBulkBtn') b.disabled = checked.length === 0;
          });
        }
        if (all) {
          const vis = boxes().filter(isVisible);
          all.checked = vis.length > 0 && vis.every((cb) => cb.checked);
          all.indeterminate = !all.checked && vis.some((cb) => cb.checked);
        }
      };
      if (all) all.addEventListener('change', () => { boxes().forEach((cb) => { cb.checked = all.checked && isVisible(cb); }); refresh(); });
      boxes().forEach((cb) => cb.addEventListener('change', refresh));
      refresh();
      return refresh;
    }
    const refreshDeviceBulk = setupBulk('deviceCheckAll', '.device-bulk-cb', 'deviceBulkForm', true);
    setupBulk('previewCheckAll', '.preview-bulk-cb', 'previewBulkForm', false);
    // Khi lọc/tìm kiếm: bỏ chọn các thiết bị bị ẩn để tránh xóa nhầm thứ không nhìn thấy
    const unselectHidden = () => setTimeout(() => {
      document.querySelectorAll('.device-bulk-cb').forEach((cb) => {
        const card = cb.closest('.admin-device-card');
        if (card && card.style.display === 'none') cb.checked = false;
      });
      refreshDeviceBulk();
    }, 0);
    [deviceSearch, statusFilter, activeFilter].forEach((el) => {
      if (el) { el.addEventListener('input', unselectHidden); el.addEventListener('change', unselectHidden); }
    });

    if (deviceSearch) deviceSearch.addEventListener('input', filterDevices);
    if (statusFilter) statusFilter.addEventListener('change', filterDevices);
    if (activeFilter) activeFilter.addEventListener('change', filterDevices);

    document.addEventListener('keydown', (event) => {
      if (event.key === 'Escape') {
        closeDeviceEditModal();
      }
    });

    // ===== Chia nhỏ ảnh BatchImages[] để upload tuần tự trước khi submit Excel =====
    (function () {
      const excelForm = document.getElementById('excelImportForm');
      const excelFileInput = document.getElementById('ExcelFile');
      const batchImagesInput = document.getElementById('BatchImages');
      const chunkedFlagInput = document.getElementById('batchImagesChunkedInput');
      const submitBtn = document.getElementById('excelImportSubmitBtn');
      const progressWrap = document.getElementById('batchUploadProgressWrap');
      const progressText = document.getElementById('batchUploadProgressText');
      const progressPercent = document.getElementById('batchUploadProgressPercent');
      const progressBar = document.getElementById('batchUploadProgressBar');
      const errorText = document.getElementById('batchUploadErrorText');

      if (!excelForm || !batchImagesInput || !chunkedFlagInput) {
        return;
      }

      const MAX_FILES_PER_CHUNK = 10;
      const MAX_BYTES_PER_CHUNK = 2 * 1024 * 1024; // 2MB

      function buildChunks(fileList) {
        const chunks = [];
        let current = [];
        let currentBytes = 0;

        for (let i = 0; i < fileList.length; i++) {
          const f = fileList[i];
          const fSize = f.size || 0;
          if (current.length > 0 && (current.length >= MAX_FILES_PER_CHUNK || currentBytes + fSize > MAX_BYTES_PER_CHUNK)) {
            chunks.push(current);
            current = [];
            currentBytes = 0;
          }
          current.push(f);
          currentBytes += fSize;
        }
        if (current.length > 0) {
          chunks.push(current);
        }
        return chunks;
      }

      excelForm.addEventListener('submit', async function (ev) {
        if (!excelFileInput || !excelFileInput.files || excelFileInput.files.length === 0) {
          return;
        }

        const files = batchImagesInput.files ? Array.from(batchImagesInput.files) : [];
        if (files.length === 0) {
          chunkedFlagInput.value = '0';
          return;
        }

        ev.preventDefault();

        const totalFiles = files.length;
        const chunks = buildChunks(files);
        let processedCount = 0;
        let failedCount = 0;
        const sampleErrors = [];

        if (submitBtn) submitBtn.disabled = true;
        if (progressWrap) progressWrap.style.display = '';
        if (errorText) {
          errorText.style.display = 'none';
          errorText.textContent = '';
        }

        const updateProgress = (done, label) => {
          const pct = Math.min(100, Math.round((done / totalFiles) * 100));
          if (progressText) progressText.textContent = label || ('Đang tải ảnh ' + done + '/' + totalFiles + '...');
          if (progressPercent) progressPercent.textContent = pct + '%';
          if (progressBar) progressBar.style.width = pct + '%';
        };

        updateProgress(0, 'Đang tải ảnh 0/' + totalFiles + '...');

        try {
          for (let c = 0; c < chunks.length; c++) {
            const chunk = chunks[c];
            const fd = new FormData();
            fd.append('action', 'upload_batch_image_chunk');
            fd.append('csrf_token', deviceCsrfToken);
            fd.append('reset', c === 0 ? '1' : '0');
            chunk.forEach((file) => {
              fd.append('BatchImages[]', file, file.name);
            });

            const res = await fetch('admin_thiet_bi.php', {
              method: 'POST',
              body: fd,
              credentials: 'same-origin',
            });

            if (!res.ok) {
              throw new Error('Máy chủ trả về lỗi HTTP ' + res.status + ' ở đợt ảnh #' + (c + 1));
            }

            let data;
            try {
              data = await res.json();
            } catch (parseErr) {
              throw new Error('Phiên đăng nhập có thể đã hết hạn hoặc máy chủ trả về phản hồi không hợp lệ.');
            }

            if (!data || !data.success) {
              throw new Error((data && data.message) ? data.message : ('Tải đợt ảnh #' + (c + 1) + ' thất bại.'));
            }

            processedCount += chunk.length;
            failedCount += Number(data.failed || 0);
            if (Array.isArray(data.errors) && data.errors.length > 0 && sampleErrors.length < 5) {
              data.errors.forEach((msg) => {
                if (sampleErrors.length < 5) sampleErrors.push(msg);
              });
            }

            updateProgress(processedCount, 'Đang tải ảnh ' + processedCount + '/' + totalFiles + '...');
          }

          if (failedCount > 0 && errorText) {
            errorText.style.display = '';
            errorText.textContent = 'Lưu ý: ' + failedCount + ' ảnh không tải được (' + sampleErrors.join('; ') + '). Hệ thống vẫn tiếp tục đọc file Excel...';
          }

          updateProgress(totalFiles, 'Đã tải xong ' + totalFiles + '/' + totalFiles + ' ảnh. Đang đọc file Excel...');
          chunkedFlagInput.value = '1';
          batchImagesInput.disabled = true;
          HTMLFormElement.prototype.submit.call(excelForm);
        } catch (err) {
          if (errorText) {
            errorText.style.display = '';
            errorText.textContent = 'Lỗi tải ảnh: ' + (err && err.message ? err.message : 'Không xác định') + '. Vui lòng thử lại.';
          }
          if (submitBtn) submitBtn.disabled = false;
        }
      });
    })();
  </script>
  <style>
    .admin-form-grid-vertical {
      grid-template-columns: 1fr;
    }

    .admin-form-grid-vertical .admin-field,
    .admin-form-grid-vertical .admin-actions {
      grid-column: 1 / -1;
    }

    .admin-device-modal {
      position: fixed;
      inset: 0;
      z-index: 14000;
      display: none;
      align-items: center;
      justify-content: center;
      pointer-events: none;
    }

    .admin-device-modal-backdrop {
      position: absolute;
      inset: 0;
      background: rgba(15, 23, 42, 0.55);
      backdrop-filter: blur(3px);
    }

    .admin-device-modal-panel {
      position: relative;
      width: 100%;
      max-width: 920px;
      margin: 20px;
      background: #ffffff;
      border-radius: 14px;
      box-shadow: 0 24px 60px rgba(15, 23, 42, 0.28);
      overflow: hidden;
      pointer-events: auto;
    }

    .admin-device-modal-head {
      display: flex;
      align-items: flex-start;
      justify-content: space-between;
      gap: 16px;
      padding: 18px 20px;
      background: #f8fbff;
      border-bottom: 1px solid #dbe7f3;
    }

    .admin-device-modal-body {
      padding: 20px;
      max-height: 75vh;
      overflow: auto;
    }
  </style>
  <script>
    // Category -> next sequence map and detected prefix map from server
    const CATEGORY_NEXT = <?php echo json_encode($categoryNextMap, JSON_UNESCAPED_UNICODE); ?> || {};
    const CATEGORY_PREFIX = <?php echo json_encode($categoryPrefixMap, JSON_UNESCAPED_UNICODE); ?> || {};
    function padNum(n) {
      return String(n).padStart(3, '0');
    }
    (function () {
      const addDanhMuc = document.getElementById('addDanhMuc');
      const addMa = document.getElementById('addMaThietBi');
      if (addDanhMuc && addMa) {
        addDanhMuc.addEventListener('change', function () {
          const cat = (this.value || '').trim();
          if (!cat) return;
          const next = (CATEGORY_NEXT[cat] !== undefined) ? CATEGORY_NEXT[cat] : 1;
          const prefix = (CATEGORY_PREFIX[cat] || '').trim().replace(/^TB-/i, '');
          const suggestion = prefix ? (prefix + padNum(next)) : (cat + '-' + padNum(next));
          addMa.value = suggestion;
        });
      }
    })();
  </script>
<div id="deviceQrModal" style="display:none;position:fixed;inset:0;background:rgba(15,23,42,0.55);z-index:9999;align-items:center;justify-content:center;padding:16px;" onclick="if(event.target===this)this.style.display='none';">
  <div style="background:#fff;border-radius:14px;max-width:360px;width:100%;padding:22px;text-align:center;box-shadow:0 20px 50px rgba(0,0,0,0.25);">
    <h3 id="qrModalTitle" style="margin:0 0 4px;color:#0f172a;font-size:17px;">Mã QR Thiết bị</h3>
    <p id="qrModalCode" style="margin:0 0 14px;color:#64748b;font-size:13px;"></p>
    <img id="qrModalImg" src="" alt="QR Code" style="width:220px;height:220px;border:1px solid #e2e8f0;border-radius:10px;padding:8px;background:#fff;">
    <p style="font-size:12px;color:#475569;margin:10px 0 16px;">Quét mã bằng camera điện thoại để mở ngay trang mượn nhanh thiết bị.</p>
    <div style="display:flex;gap:8px;justify-content:center;">
      <button type="button" class="admin-btn admin-btn-primary" onclick="printDeviceQrLabel()"><i class="fas fa-print"></i> In nhãn QR</button>
      <button type="button" class="admin-btn admin-btn-soft" onclick="document.getElementById('deviceQrModal').style.display='none';">Đóng</button>
    </div>
  </div>
</div>
<script>
function openDeviceQrModal(code, name) {
  var baseUrl = window.location.origin + (window.location.pathname.indexOf('/SEB/') === 0 ? '/SEB' : '');
  var targetUrl = baseUrl + '/devices?q=' + encodeURIComponent(code) + '&qr=1';
  var qrApi = 'https://api.qrserver.com/v1/create-qr-code/?size=240x240&margin=6&data=' + encodeURIComponent(targetUrl);
  var qrFallback = 'https://quickchart.io/qr?size=240&margin=2&text=' + encodeURIComponent(targetUrl);
  var imgEl = document.getElementById('qrModalImg');
  imgEl.onerror = function () {
    if (this.dataset.fb !== '1') {
      this.dataset.fb = '1';
      this.src = qrFallback;
    }
  };
  imgEl.dataset.fb = '0';
  document.getElementById('qrModalTitle').textContent = name || 'Thiết bị';
  document.getElementById('qrModalCode').textContent = 'Mã: ' + code;
  imgEl.src = qrApi;
  document.getElementById('deviceQrModal').style.display = 'flex';
}
function printDeviceQrLabel() {
  var title = document.getElementById('qrModalTitle').textContent;
  var code = document.getElementById('qrModalCode').textContent;
  var imgSrc = document.getElementById('qrModalImg').src;
  var w = window.open('', '_blank', 'width=400,height=480');
  if (!w) return;
  w.document.write('<html><head><title>In nhãn QR - ' + code + '</title></head><body style="font-family:Arial,sans-serif;text-align:center;padding:24px;">'
    + '<h3 style="margin:0 0 6px;">' + title + '</h3>'
    + '<div style="margin-bottom:10px;font-weight:bold;">' + code + '</div>'
    + '<img src="' + imgSrc + '" style="width:220px;height:220px;" onload="window.print();window.close();">'
    + '<div style="margin-top:8px;font-size:12px;color:#555;">Quét QR để mượn nhanh — SEB THCS BÌNH SƠN</div>'
    + '</body></html>');
  w.document.close();
}
</script>
<?php if (!empty($scrollToExcelSection)): ?>
<script>
window.addEventListener('DOMContentLoaded', function () {
  var sec = document.getElementById('nhap-excel');
  if (sec) {
    setTimeout(function () {
      sec.scrollIntoView({ behavior: 'smooth', block: 'start' });
    }, 150);
  }
});
</script>
<?php endif; ?>
<?php if (!empty($newlyCreatedDeviceCode)): ?>
<script>
window.addEventListener('DOMContentLoaded', function () {
  var targetCode = <?php echo json_encode($newlyCreatedDeviceCode); ?>;
  var card = document.querySelector('.admin-device-card[data-code="' + targetCode.replace(/"/g, '\\"') + '"]');
  if (card) {
    card.classList.add('seb-new-highlight');
    setTimeout(function () {
      card.scrollIntoView({ behavior: 'smooth', block: 'center' });
    }, 250);
  }
});
</script>
<?php endif; ?>
<?php admin_render_shell_close(); ?>
<script>
// Runtime fallback: ensure modal file-picker UI exists and attach listeners
(function(){
  function ensureModalFileUI() {
    const modal = document.getElementById('deviceEditModal');
    if (!modal) return;
    const form = modal.querySelector('form') || document.getElementById('deviceEditForm');
    if (!form) return;

    // If the modal file input already exists, nothing to do
    if (document.getElementById('modalEditHinhAnhFile')) return;

    const insertBefore = form.querySelector('.admin-actions') || null;

    // Build the file input block
    const fileBlock = document.createElement('div');
    fileBlock.className = 'admin-field admin-col-12';
    fileBlock.innerHTML = `
      <label>Ảnh thiết bị</label>
      <div class="admin-actions" style="align-items:center; padding:10px 12px; border:1px dashed #93c5fd; border-radius:8px; background:#f8fbff;">
        <input class="admin-input" type="file" name="HinhAnhFile" id="modalEditHinhAnhFile" accept="image/*" style="display:none;">
        <label for="modalEditHinhAnhFile" class="admin-btn admin-btn-soft" style="display:inline-flex; align-items:center; cursor:pointer;">Chọn ảnh</label>
        <span id="modalEditHinhAnhFileName" style="font-size:12px; color:#6b7280;">Chưa chọn file</span>
      </div>
      <div style="font-size:12px; color:#6b7280; margin-top:6px;">Để trống nếu không đổi ảnh. File mới sẽ lưu trong Images/devices/.</div>
    `;

    // Preview block
    const previewBlock = document.createElement('div');
    previewBlock.className = 'admin-field admin-col-12';
    previewBlock.id = 'modalSelectedPreviewWrapper';
    previewBlock.style.display = 'none';
    previewBlock.style.marginTop = '8px';
    previewBlock.innerHTML = `
      <label>Xem trước ảnh mới</label>
      <div style="display:flex; align-items:center; gap:12px; padding:10px 12px; border:1px solid #e6edf8; border-radius:8px; background:#fff;">
        <img id="modalSelectedPreviewImg" src="" alt="Preview" style="width:72px; height:72px; object-fit:cover; border-radius:8px; border:1px solid #dbe7f3; display:none;">
        <div style="display:flex; flex-direction:column;">
          <span id="modalSelectedPreviewName" style="font-size:13px; color:#334155;"></span>
          <span id="modalFileError" style="font-size:12px; color:#dc2626;"></span>
        </div>
      </div>
    `;

    if (insertBefore) {
      form.insertBefore(fileBlock, insertBefore);
      form.insertBefore(previewBlock, insertBefore);
    } else {
      form.appendChild(fileBlock);
      form.appendChild(previewBlock);
    }

    // Attach listeners similar to main script
    try {
      const fileInput = document.getElementById('modalEditHinhAnhFile');
      const fileNameSpan = document.getElementById('modalEditHinhAnhFileName');
      const selectedWrapper = document.getElementById('modalSelectedPreviewWrapper');
      const selectedImg = document.getElementById('modalSelectedPreviewImg');
      const selectedName = document.getElementById('modalSelectedPreviewName');
      const fileError = document.getElementById('modalFileError');
      const MAX_UPLOAD_BYTES = 2 * 1024 * 1024;

      if (fileInput && fileNameSpan) {
        fileInput.addEventListener('change', function () {
          const f = fileInput.files && fileInput.files[0];
          if (!f) {
            fileNameSpan.textContent = 'Chưa chọn file';
            if (selectedWrapper) selectedWrapper.style.display = 'none';
            if (fileError) fileError.textContent = '';
            return;
          }
          fileNameSpan.textContent = f.name;
          if (!f.type || !f.type.startsWith('image/')) {
            if (fileError) fileError.textContent = 'Vui lòng chọn file ảnh (jpg/png/gif).';
            if (selectedWrapper) selectedWrapper.style.display = 'none';
            return;
          }
          if (f.size > MAX_UPLOAD_BYTES) {
            if (fileError) fileError.textContent = 'Kích thước ảnh quá lớn (tối đa 2MB).';
            if (selectedWrapper) selectedWrapper.style.display = 'none';
            return;
          }
          const reader = new FileReader();
          reader.onload = function(e) {
            if (selectedImg) { selectedImg.src = e.target.result; selectedImg.style.display = ''; }
            if (selectedName) selectedName.textContent = f.name;
            if (selectedWrapper) selectedWrapper.style.display = '';
            if (fileError) fileError.textContent = '';
          };
          reader.readAsDataURL(f);
        });
      }

      // Ensure form submit checks file error
      const deviceEditForm = document.getElementById('deviceEditForm');
      if (deviceEditForm && fileError) {
        deviceEditForm.addEventListener('submit', function(ev){
          if (fileError.textContent) { ev.preventDefault(); alert('Vui lòng sửa lỗi file ảnh trước khi lưu.'); }
        });
      }
    } catch (e) {
      console.warn('ensureModalFileUI error', e);
    }
  }

  const origOpen = window.openDeviceEditModal;
  window.openDeviceEditModal = function(device) {
    try { if (typeof origOpen === 'function') origOpen(device); } catch(e){ console.warn('origOpen failed', e); }
    try { ensureModalFileUI(); } catch(e){ console.warn('ensureModalFileUI failed', e); }
  };
})();
</script>