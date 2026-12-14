<?php
include '../connect.php';
require_once 'admin_auth.php';
require_admin();
seb_require_admin_connection($conn, 'Duyệt mượn / trả');
require_once __DIR__ . '/../components/seb_db.php';

$message = '';
$messageType = 'success';
$csrf_token = generate_csrf_token();

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    if (!verify_csrf_token($_POST['csrf_token'] ?? '')) {
        $message = 'CSRF token không hợp lệ. Vui lòng thử lại.';
        $messageType = 'danger';
    } else {
        $action = $_POST['action'] ?? '';
        $borrow_id = trim((string) ($_POST['borrow_id'] ?? ''));

        // Helper: cập nhật trạng thái phiếu + đồng bộ kho trong MỘT transaction.
        // Từ 14/12/2026 kho được trừ NGAY khi giáo viên gửi yêu cầu (cột PhieuMuon.DaTruKho = 1):
        //   Chờ duyệt → Đã duyệt : không đổi kho (đã trừ lúc gửi); phiếu cũ chưa trừ (DaTruKho = 0) thì trừ lúc này
        //   Chờ duyệt → Từ chối  : CỘNG trả kho nếu phiếu đã trừ
        //   Đã duyệt  → Đã trả   : CỘNG trả kho
        // Khi CSDL chưa có cột DaTruKho: giữ cách cũ (trừ khi duyệt, cộng khi trả).
        // Chống sai lệch tồn khi nhiều thao tác đồng thời:
        //   - khóa các dòng PhieuMuon của phiếu (UPDLOCK) → hai admin không xử lý trùng một phiếu;
        //   - khóa dòng Kho (UPDLOCK) rồi trừ bằng điều kiện "SoLuong >= số cần trừ" trong cùng câu UPDATE.
        // Trạng thái được ghi vào MỌI cột trạng thái (cột chữ TinhTrangMuon + cột số nếu có) để
        // danh sách, thống kê và trang giáo viên luôn thấy cùng một trạng thái.
        if (!function_exists('admin_borrow_set_status')) {
          function admin_borrow_set_status($conn, $borrowId, $newStatus, $hanTra = null)
          {
            if ($borrowId === '') {
              return ['ok' => false, 'error' => 'Thiếu mã phiếu mượn.'];
            }

            $labels = seb_borrow_status_labels();
            $newKey = seb_borrow_status_canonical($newStatus);
            if ($newKey === '') {
              return ['ok' => false, 'error' => 'Trạng thái mới không hợp lệ.'];
            }

            $readCol = seb_phieu_muon_status_read_column($conn);
            if ($readCol === '') {
              return ['ok' => false, 'error' => 'Không xác định được cột trạng thái của PhieuMuon.'];
            }
            $readColSql = '[' . str_replace(']', ']]', $readCol) . ']';
            $setStatus = seb_phieu_muon_status_set_sql($conn, $newKey);
            if (empty($setStatus['ok'])) {
              return ['ok' => false, 'error' => $setStatus['error']];
            }
            $hasFlag = seb_phieu_muon_has_da_tru_kho($conn);
            $flagSel = $hasFlag ? 'CAST(ISNULL(DaTruKho, 0) AS INT)' : '0';

            if (sqlsrv_begin_transaction($conn) === false) {
              return ['ok' => false, 'error' => 'Không mở được transaction.'];
            }
            $fail = function ($msg) use ($conn) {
              sqlsrv_rollback($conn);
              return ['ok' => false, 'error' => $msg];
            };

            // 1. Đọc & khóa các dòng của phiếu (một số phiếu cũ có nhiều dòng cùng SoPhieuMuon)
            $rowsStmt = sqlsrv_query(
              $conn,
              "SELECT MaThietBi, SoLuong, {$readColSql} AS TrangThai, {$flagSel} AS DaTruKho FROM PhieuMuon WITH (UPDLOCK, ROWLOCK) WHERE SoPhieuMuon = ?",
              [$borrowId]
            );
            if ($rowsStmt === false) {
              return $fail(seb_sql_error_message('Không đọc được phiếu mượn.'));
            }
            $rows = [];
            while ($r = sqlsrv_fetch_array($rowsStmt, SQLSRV_FETCH_ASSOC)) {
              $rows[] = $r;
            }
            if (empty($rows)) {
              return $fail('Phiếu mượn không tồn tại.');
            }

            $oldKeys = [];
            foreach ($rows as $r) {
              $k = seb_borrow_status_canonical($r['TrangThai'] ?? '');
              $oldKeys[$k === '' ? 'pending' : $k] = true; // trạng thái trống được xem là Chờ duyệt (như giao diện)
            }
            if (count($oldKeys) > 1) {
              return $fail('Phiếu ' . $borrowId . ' có các dòng ở trạng thái khác nhau, cần kiểm tra lại dữ liệu.');
            }
            $oldKey = array_key_first($oldKeys);

            // Bấm lại lần hai (hoặc F5 gửi lại form) khi phiếu đã ở đúng trạng thái: không báo lỗi.
            // Vẫn ghi lại trạng thái để đồng bộ cột số với cột chữ nếu trước đây bị lệch.
            if ($oldKey === $newKey) {
              sqlsrv_query($conn, "UPDATE PhieuMuon SET {$setStatus['sql']} WHERE SoPhieuMuon = ?", array_merge($setStatus['params'], [$borrowId]));
              sqlsrv_commit($conn);
              return ['ok' => true, 'noop' => true, 'message' => 'Phiếu ' . $borrowId . ' đã ở trạng thái "' . $labels[$newKey] . '".'];
            }

            // 2. Chỉ cho phép các bước chuyển hợp lệ
            $allowed = [
              'pending' => ['approved', 'rejected'],
              'approved' => ['returned'],
            ];
            if (!in_array($newKey, $allowed[$oldKey] ?? [], true)) {
              return $fail('Không thể chuyển phiếu từ "' . $labels[$oldKey] . '" sang "' . $labels[$newKey] . '".');
            }

            // 3. Đồng bộ kho
            $emptied = [];
            $flagAfter = null;
            foreach ($rows as $r) {
              $ma = trim((string) ($r['MaThietBi'] ?? ''));
              $qty = (int) ($r['SoLuong'] ?? 0);
              if ($ma === '' || $qty <= 0) {
                continue;
              }
              $taken = (int) ($r['DaTruKho'] ?? 0) === 1;

              if ($newKey === 'approved') {
                if ($hasFlag && $taken) {
                  continue; // đã trừ khi giáo viên gửi yêu cầu
                }
                $take = seb_kho_take($conn, $ma, $qty);
                if (empty($take['ok'])) {
                  return $fail($take['error']);
                }
                if ((int) $take['remaining'] <= 0) {
                  $emptied[] = $ma;
                }
                $flagAfter = 1;
              } elseif ($newKey === 'rejected') {
                if ($hasFlag && $taken) {
                  $back = seb_kho_give_back($conn, $ma, $qty);
                  if (empty($back['ok'])) {
                    return $fail($back['error']);
                  }
                  $flagAfter = 0;
                }
              } elseif ($newKey === 'returned') {
                // Phiếu cũ khi chưa có cột DaTruKho: phiếu Đã duyệt luôn là đã trừ kho
                if (!$hasFlag || $taken) {
                  $back = seb_kho_give_back($conn, $ma, $qty);
                  if (empty($back['ok'])) {
                    return $fail($back['error']);
                  }
                  $flagAfter = 0;
                }
              }
            }

            // 4. Ghi trạng thái mới (kèm hạn trả khi duyệt, kèm cờ DaTruKho)
            $sqlSet = $setStatus['sql'];
            $params = $setStatus['params'];
            $setHanTra = $newKey === 'approved' && $hanTra !== null && trim((string) $hanTra) !== '' && strtotime((string) $hanTra) !== false;
            if ($setHanTra) {
              $sqlSet .= ', HanTra = ?';
              $params[] = trim((string) $hanTra);
            }
            if ($hasFlag && $flagAfter !== null) {
              $sqlSet .= ', DaTruKho = ?';
              $params[] = $flagAfter;
            }
            $params[] = $borrowId;
            if (sqlsrv_query($conn, "UPDATE PhieuMuon SET {$sqlSet} WHERE SoPhieuMuon = ?", $params) === false) {
              return $fail(seb_sql_error_message('Cập nhật trạng thái thất bại.'));
            }

            if (sqlsrv_commit($conn) === false) {
              return $fail('Lưu thay đổi thất bại.');
            }
            foreach ($emptied as $ma) {
              seb_mark_personal_waiting_if_empty($conn, $ma);
            }

            return ['ok' => true];
          }
        }

        // Admin tạo phiếu mượn thay giáo viên (đã duyệt ngay, trừ kho trong MỘT transaction).
        // $fixed = true → phiếu "Cố định": giao dài hạn, không tính vào số liệu mượn – trả.
        if (!function_exists('admin_borrow_assign')) {
          function admin_borrow_assign($conn, $taiKhoan, $maThietBi, $soLuong, $hanTra, $fixed)
          {
            $taiKhoan = trim((string) $taiKhoan);
            $maThietBi = trim((string) $maThietBi);
            $soLuong = (int) $soLuong;
            $hanTra = trim((string) $hanTra);
            if ($taiKhoan === '' || $maThietBi === '') {
              return ['ok' => false, 'error' => 'Chọn giáo viên và thiết bị.'];
            }
            if ($soLuong < 1) {
              return ['ok' => false, 'error' => 'Số lượng phải từ 1 trở lên.'];
            }
            $hanTs = $hanTra !== '' ? strtotime($hanTra) : false;
            if ($hanTs === false || $hanTs < strtotime(date('Y-m-d'))) {
              return ['ok' => false, 'error' => 'Hạn trả không hợp lệ (phải từ hôm nay trở đi).'];
            }
            $hanTra = date('Y-m-d', $hanTs);
            if ($fixed && !seb_phieu_muon_has_loai_phieu($conn)) {
              return ['ok' => false, 'error' => 'CSDL chưa có cột LoaiPhieu. Hãy chạy sql/2026_12_phieu_muon_co_dinh.sql trước khi giao cố định.'];
            }

            $userStmt = sqlsrv_query($conn, "SELECT TaiKhoan, LoaiTaiKhoan FROM TaiKhoan WHERE TaiKhoan = ?", [$taiKhoan]);
            $userRow = $userStmt ? sqlsrv_fetch_array($userStmt, SQLSRV_FETCH_ASSOC) : null;
            if (!$userRow) {
              return ['ok' => false, 'error' => 'Không tìm thấy tài khoản ' . $taiKhoan . '.'];
            }
            $loaiTk = strtolower(trim((string) ($userRow['LoaiTaiKhoan'] ?? '')));
            if (in_array($loaiTk, ['pending', 'rejected'], true)) {
              return ['ok' => false, 'error' => 'Tài khoản ' . $taiKhoan . ' chưa được duyệt, không giao thiết bị được.'];
            }

            $target = seb_phieu_muon_status_set_sql($conn, 'approved');
            if (empty($target['ok'])) {
              return ['ok' => false, 'error' => $target['error']];
            }

            if (sqlsrv_begin_transaction($conn) === false) {
              return ['ok' => false, 'error' => 'Không mở được transaction.'];
            }
            $fail = function ($msg) use ($conn) {
              sqlsrv_rollback($conn);
              return ['ok' => false, 'error' => $msg];
            };

            // 1. Khóa dòng kho và trừ tồn có điều kiện (giống khi duyệt phiếu)
            $take = seb_kho_take($conn, $maThietBi, $soLuong);
            if (empty($take['ok'])) {
              return $fail($take['error']);
            }

            // 2. Tạo phiếu (hàm chung tạo ở trạng thái Chờ duyệt) rồi chuyển ngay sang Đã duyệt
            $deviceNumericId = isset($take['id']) && $take['id'] !== null ? (int) $take['id'] : null;
            $created = seb_create_borrow_request($conn, $taiKhoan, $deviceNumericId, $maThietBi, (string) $take['name'], $soLuong, $hanTra);
            if (empty($created['ok'])) {
              return $fail($created['error'] ?? 'Không tạo được phiếu.');
            }
            $soPhieu = $created['soPhieuMuon'];
            $set = "{$target['sql']}, HanTra = ?";
            $params = array_merge($target['params'], [$hanTra]);
            if (seb_phieu_muon_has_da_tru_kho($conn)) {
              $set .= ', DaTruKho = 1';
            }
            if (seb_phieu_muon_has_loai_phieu($conn)) {
              $set .= ', LoaiPhieu = ?';
              $params[] = $fixed ? seb_fixed_label() : 'Thường';
            }
            $params[] = $soPhieu;
            $u2 = sqlsrv_query($conn, "UPDATE PhieuMuon SET {$set} WHERE SoPhieuMuon = ?", $params);
            if ($u2 === false || sqlsrv_rows_affected($u2) === 0) {
              return $fail(seb_sql_error_message('Không cập nhật được phiếu vừa tạo.'));
            }

            if (sqlsrv_commit($conn) === false) {
              return $fail('Lưu thay đổi thất bại.');
            }
            if ((int) $take['remaining'] <= 0) {
              seb_mark_personal_waiting_if_empty($conn, $maThietBi);
            }
            return ['ok' => true, 'soPhieuMuon' => $soPhieu];
          }
        }

        // Danh sách phiếu cố định đang giao (Đã duyệt), kèm hạn trả.
        if (!function_exists('admin_borrow_active_fixed')) {
          function admin_borrow_active_fixed($conn)
          {
            $list = [];
            $statusCol = seb_phieu_muon_status_read_column($conn);
            if ($statusCol === '' || !seb_phieu_muon_has_loai_phieu($conn)) {
              return $list;
            }
            $stmt = sqlsrv_query(
              $conn,
              'SELECT SoPhieuMuon, HanTra, [' . str_replace(']', ']]', $statusCol) . '] AS TrangThai FROM PhieuMuon WHERE ' . seb_sql_loai_phieu_filter($conn, true)
            );
            while ($stmt && ($r = sqlsrv_fetch_array($stmt, SQLSRV_FETCH_ASSOC))) {
              if (seb_borrow_status_canonical($r['TrangThai'] ?? '') !== 'approved') {
                continue;
              }
              $id = (string) ($r['SoPhieuMuon'] ?? '');
              $han = $r['HanTra'] ?? null;
              $hanTs = is_object($han) && method_exists($han, 'format') ? (int) $han->format('U') : ($han ? (int) strtotime((string) $han) : 0);
              if ($id !== '' && (!isset($list[$id]) || $hanTs > $list[$id])) {
                $list[$id] = $hanTs;
              }
            }
            return $list; // [SoPhieuMuon => timestamp hạn trả]
          }
        }

        if ($action === 'assign') {
          $isFixed = !empty($_POST['co_dinh']);
          $result = admin_borrow_assign(
            $conn,
            $_POST['tai_khoan'] ?? '',
            $_POST['ma_thiet_bi'] ?? '',
            $_POST['so_luong'] ?? 1,
            $_POST['han_tra'] ?? '',
            $isFixed
          );
          if (empty($result['ok'])) {
            $message = $result['error'] ?? 'Giao thiết bị thất bại.';
            $messageType = 'danger';
          } else {
            $message = ($isFixed ? 'Đã giao cố định' : 'Đã tạo phiếu mượn') . ' #' . $result['soPhieuMuon'] . ' cho ' . trim((string) ($_POST['tai_khoan'] ?? '')) . '.';
            add_admin_notification($conn, 'borrow', $isFixed ? 'Giao thiết bị cố định' : 'Admin tạo phiếu mượn', 'Phiếu #' . $result['soPhieuMuon'] . ' giao cho ' . trim((string) ($_POST['tai_khoan'] ?? '')) . '.', 'admin_borrows.php');
          }
        }

        if ($action === 'fixed_return_all') {
          $done = 0;
          $errors = [];
          foreach (array_keys(admin_borrow_active_fixed($conn)) as $soPhieu) {
            $r = admin_borrow_set_status($conn, $soPhieu, 'returned', null);
            if (!empty($r['ok'])) {
              $done++;
            } else {
              $errors[] = $soPhieu . ': ' . ($r['error'] ?? 'lỗi');
            }
          }
          $message = "Đã thu hồi {$done} phiếu cố định về kho." . (empty($errors) ? '' : ' Lỗi: ' . implode('; ', $errors));
          $messageType = empty($errors) ? 'success' : 'danger';
          if ($done > 0) {
            add_admin_notification($conn, 'borrow', 'Thu hồi thiết bị cố định', "Đã thu hồi {$done} phiếu cố định về kho.", 'admin_borrows.php');
          }
        }

        if ($action === 'fixed_extend') {
          $done = 0;
          foreach (admin_borrow_active_fixed($conn) as $soPhieu => $hanTs) {
            // Hạn mới = ngày kết thúc năm học kế tiếp sau hạn cũ (không lùi về quá khứ)
            $base = max(time(), $hanTs > 0 ? $hanTs + 86400 : 0);
            $newHan = seb_school_year_end($base);
            $u = sqlsrv_query($conn, 'UPDATE PhieuMuon SET HanTra = ? WHERE SoPhieuMuon = ?', [$newHan, (string) $soPhieu]);
            if ($u !== false) {
              $done++;
            }
          }
          $message = "Đã gia hạn {$done} phiếu cố định sang năm học mới.";
        }

        if ($action === 'approve') {
          $ngay_tra_du_kien = $_POST['ngay_tra_du_kien'] ?? '';
          $newStatus = isset($_POST['new_status']) ? trim((string) $_POST['new_status']) : 'approved';
          $result = admin_borrow_set_status($conn, $borrow_id, $newStatus, $ngay_tra_du_kien);
          $ok = !empty($result['ok']);
          if (!$ok) {
            $message = $result['error'] ?? 'Duyệt thất bại.';
            $messageType = 'danger';
          } else {
            $message = !empty($result['noop']) ? $result['message'] : 'Duyệt mượn thành công.';
            if (empty($result['noop'])) add_admin_notification($conn, 'borrow', 'Yêu cầu mượn đã duyệt', 'Đơn mượn #' . $borrow_id . ' đã được xử lý.', 'admin_borrows.php');
          }
        }

        if ($action === 'reject') {
          $newStatus = isset($_POST['new_status']) ? trim((string) $_POST['new_status']) : 'rejected';
          $result = admin_borrow_set_status($conn, $borrow_id, $newStatus, null);
          $ok = !empty($result['ok']);
          if (!$ok) {
            $message = $result['error'] ?? 'Từ chối thất bại.';
            $messageType = 'danger';
          } else {
            $message = !empty($result['noop']) ? $result['message'] : 'Từ chối mượn thành công.';
            if (empty($result['noop'])) add_admin_notification($conn, 'borrow', 'Yêu cầu mượn bị từ chối', 'Đơn mượn #' . $borrow_id . ' đã được xử lý.', 'admin_borrows.php');
          }
        }

        if ($action === 'returned') {
          $result = admin_borrow_set_status($conn, $borrow_id, 'returned', null);
          $ok = !empty($result['ok']);
          if (!$ok) {
            $message = $result['error'] ?? 'Đánh dấu trả thất bại.';
            $messageType = 'danger';
          } else {
            $message = !empty($result['noop']) ? $result['message'] : 'Đánh dấu trả thành công.';
            if (empty($result['noop'])) add_admin_notification($conn, 'borrow', 'Đã trả thiết bị', 'Đơn mượn #' . $borrow_id . ' đã được đánh dấu đã trả.', 'admin_borrows.php');
          }
        }
    }

    // Post/Redirect/Get: sau khi xử lý, chuyển về trang bằng GET để F5 không gửi lại thao tác cũ
    // (trước đây F5 gửi lại lệnh Duyệt → báo "không thể chuyển từ Đã duyệt sang Đã duyệt").
    $_SESSION['admin_borrows_flash'] = ['message' => $message, 'type' => $messageType];
    header('Location: admin_borrows.php', true, 303);
    exit;
}

if (!empty($_SESSION['admin_borrows_flash']) && is_array($_SESSION['admin_borrows_flash'])) {
    $message = (string) ($_SESSION['admin_borrows_flash']['message'] ?? '');
    $messageType = (string) ($_SESSION['admin_borrows_flash']['type'] ?? 'success');
    unset($_SESSION['admin_borrows_flash']);
}

$borrows = [];
$borrowLoadError = '';

// Build a tolerant SELECT for PhieuMuon that works with varying column names
$columns = seb_get_table_columns_info($conn, 'PhieuMuon');
// Đọc trạng thái từ cùng cột mà thao tác Duyệt / Từ chối / Trả ghi (ưu tiên cột chữ TinhTrangMuon)
$statusReadColumn = seb_phieu_muon_status_read_column($conn);

$idColSql = '';
$tenColSql = '';
$statusColSql = '';

// Device id column
$deviceCol = seb_resolve_phieu_muon_device_column($conn);
if (!empty($deviceCol['ok'])) {
  $idColSql = 'pm.[' . str_replace(']', ']]', $deviceCol['column']) . '] AS IDThietBi';
} else {
  if (isset($columns['mathietbi'])) {
    $idColSql = 'pm.MaThietBi AS IDThietBi';
  } elseif (isset($columns['idthietbi'])) {
    $idColSql = 'pm.IDThietBi AS IDThietBi';
  } else {
    $idColSql = "'' AS IDThietBi";
  }
}

// TenThietBi column
if (isset($columns['tenthietbi'])) {
  $tenColSql = 'pm.TenThietBi';
} elseif (isset($columns['ten'])) {
  $tenColSql = 'pm.Ten';
} else {
  $tenColSql = "pm.TenThietBi";
}

// Status column: cột chữ TinhTrangMuon trước, cột số sau (khớp với cột được ghi khi duyệt)
if ($statusReadColumn !== '') {
  $statusColSql = 'pm.[' . str_replace(']', ']]', $statusReadColumn) . '] AS TrangThai';
} elseif (isset($columns['tinhtrangmuon'])) {
  $statusColSql = 'pm.TinhTrangMuon AS TrangThai';
} elseif (isset($columns['tinhtrang'])) {
  $statusColSql = 'pm.TinhTrang AS TrangThai';
} elseif (isset($columns['trangthai'])) {
  $statusColSql = 'pm.TrangThai AS TrangThai';
} else {
  $statusColSql = "'' AS TrangThai";
}

// Date columns: HanTra (planned return) and actual return (various possible names)
if (isset($columns['hantra'])) {
  $hanTraSql = 'pm.HanTra AS NgayTraDuKien';
} else {
  $hanTraSql = "'' AS NgayTraDuKien";
}

$actualReturnCandidates = ['ngaytrathucte', 'ngaytrathuc', 'ngaytra'];
$actualReturnSql = "'' AS NgayTraThucTe";
foreach ($actualReturnCandidates as $cand) {
  if (isset($columns[$cand])) {
    $actualReturnSql = 'pm.[' . str_replace(']', ']]', $columns[$cand]['name']) . '] AS NgayTraThucTe';
    break;
  }
}

// Try reading from PhieuMuon first (most installations), but be tolerant to schema variations
$ghiChuSql = "'' AS GhiChu";
if (isset($columns['ghichu'])) {
  $ghiChuSql = 'pm.[' . str_replace(']', ']]', $columns['ghichu']['name']) . '] AS GhiChu';
}

$loaiPhieuSql = seb_phieu_muon_has_loai_phieu($conn) ? "ISNULL(pm.LoaiPhieu, N'Thường') AS LoaiPhieu" : "N'Thường' AS LoaiPhieu";

$sql = "SELECT TOP 300
         pm.SoPhieuMuon AS BorrowID,
         {$idColSql},
         {$tenColSql} AS TenThietBi,
         pm.TaiKhoan AS Username,
         pm.NgayMuon,
         {$hanTraSql},
         {$actualReturnSql},
         pm.SoLuong,
         {$statusColSql},
         {$ghiChuSql},
         {$loaiPhieuSql}
       FROM PhieuMuon pm
       ORDER BY pm.NgayMuon DESC, pm.SoPhieuMuon DESC";

$stmt = sqlsrv_query($conn, $sql);
// Debug: log the query and any errors
$debugPath = __DIR__ . '/../logs/admin_borrows_debug.txt';
@file_put_contents($debugPath, date('c') . "\tPHIEUMUON_QUERY\tSQL=" . str_replace("\n", ' ', $sql) . "\n", FILE_APPEND | LOCK_EX);

if ($stmt) {
  $count = 0;
  while ($row = sqlsrv_fetch_array($stmt, SQLSRV_FETCH_ASSOC)) {
    $borrows[] = $row;
    $count++;
  }
  @file_put_contents($debugPath, date('c') . "\tPHIEUMUON_ROWS\tcount=" . (int)$count . "\n", FILE_APPEND | LOCK_EX);
} else {
  $err = seb_sql_error_message('Lỗi khi đọc PhieuMuon.');
  $borrowLoadError = $err;
  @file_put_contents($debugPath, date('c') . "\tPHIEUMUON_ERROR\tmsg=" . str_replace("\n", ' ', $err) . "\n", FILE_APPEND | LOCK_EX);
}

// Không còn lấy dữ liệu từ bảng cũ Borrows khi đọc PhieuMuon lỗi: các nút Duyệt / Từ chối chỉ
// thao tác trên PhieuMuon, nên hiện bảng Borrows sẽ khiến bấm Duyệt mà danh sách không đổi.
if ($borrowLoadError !== '') {
  $message = trim($message . ' Không đọc được danh sách phiếu mượn: ' . $borrowLoadError);
  $messageType = 'danger';
}

// Load TinhTrangDuyet rows for UI selects
$tinhTrangData = seb_fetch_tinh_trang_duyet_rows($conn);
$tinhTrangRows = [];
if (!empty($tinhTrangData['ok'])) {
  $tinhTrangRows = $tinhTrangData['rows'];
}

// Dữ liệu cho form "Giao thiết bị cho giáo viên / nhân viên" + ánh xạ TaiKhoan => HoVaTen
// Bao gồm cả giáo viên / nhân viên có quyền Admin; chỉ loại trừ pending, rejected và tài khoản gốc 'admin'
$assignTeachers = [];
$userNameMap = [];
$hasChucDanhCol = !empty(seb_get_table_columns_info($conn, 'TaiKhoan')['chucdanh']);
$chucDanhSelect = $hasChucDanhCol ? ", ISNULL(NULLIF(LTRIM(RTRIM(ChucDanh)), N''), N'Giáo viên') AS ChucDanh" : ", N'Giáo viên' AS ChucDanh";
$allUserStmt = @sqlsrv_query($conn, "SELECT TaiKhoan, HoVaTen, LoaiTaiKhoan{$chucDanhSelect} FROM TaiKhoan ORDER BY HoVaTen, TaiKhoan");
while ($allUserStmt && ($r = sqlsrv_fetch_array($allUserStmt, SQLSRV_FETCH_ASSOC))) {
  $tkKey = trim((string) ($r['TaiKhoan'] ?? ''));
  $hoTenVal = trim((string) ($r['HoVaTen'] ?? ''));
  if ($tkKey !== '') {
    $userNameMap[strtolower($tkKey)] = $hoTenVal;
  }
  $roleLower = strtolower(trim((string) ($r['LoaiTaiKhoan'] ?? '')));
  if (!in_array($roleLower, ['pending', 'rejected'], true) && strtolower($tkKey) !== 'admin') {
    $assignTeachers[] = $r;
  }
}
$assignDevices = [];
$dStmt = @sqlsrv_query($conn, "SELECT MaThietBi, TenThietBi, SoLuong FROM Kho WHERE ISNULL(IDActive, 2) = 2 AND SoLuong > 0 ORDER BY TenThietBi");
while ($dStmt && ($r = sqlsrv_fetch_array($dStmt, SQLSRV_FETCH_ASSOC))) {
  $assignDevices[] = $r;
}
$hasLoaiPhieu = seb_phieu_muon_has_loai_phieu($conn);
$schoolYearEnd = seb_school_year_end();

// Defaults for approved/rejected ids
$defaultApproved = seb_resolve_borrow_status_id($conn, 'approved');
$defaultApprovedId = !empty($defaultApproved['ok']) ? $defaultApproved['id'] : 1;
$defaultRejected = seb_resolve_borrow_status_id($conn, 'rejected');
$defaultRejectedId = !empty($defaultRejected['ok']) ? $defaultRejected['id'] : 2;
$defaultReturned = seb_resolve_borrow_status_id($conn, 'returned');
$defaultReturnedId = !empty($defaultReturned['ok']) ? $defaultReturned['id'] : 4;

function admin_borrow_date($date)
{
    if ($date === null) {
        return '-';
    }
    if (is_object($date) && method_exists($date, 'format')) {
        return $date->format('d/m/Y H:i');
    }
    $timestamp = strtotime((string) $date);
    return $timestamp ? date('d/m/Y H:i', $timestamp) : htmlspecialchars((string) $date);
}

function admin_borrow_chip($status)
{
  $status = admin_borrow_status_key($status);
  if (in_array($status, ['approved', 'đã duyệt', 'da duyet', '1'], true)) {
        return 'admin-chip-success';
    }
  if (in_array($status, ['returned', 'đã trả', 'da tra', '4'], true)) {
        return 'admin-chip-primary';
    }
  if (in_array($status, ['rejected', 'từ chối', 'tu choi', '2'], true)) {
        return 'admin-chip-danger';
    }
    return 'admin-chip-warning';
}

function admin_borrow_status_key($status)
{
  $status = trim((string) $status);
  if ($status === '') {
    return '';
  }

  global $conn;
  // Quy mọi cách ghi cũ (số, tiếng Anh, 'Đang mượn'...) về nhãn chuẩn trước khi so sánh
  if (function_exists('seb_resolve_borrow_status_label')) {
    $resolved = seb_resolve_borrow_status_label($conn, $status);
    if ($resolved !== '') {
      $status = $resolved;
    }
  }

  if (function_exists('mb_strtolower')) {
    return mb_strtolower($status, 'UTF-8');
  }
  return strtolower($status);
}

function admin_borrow_is_pending($status)
{
  $s = admin_borrow_status_key($status);
  return in_array($s, ['pending', 'pending approval', 'dang cho', 'đang chờ', 'chờ duyệt', 'waiting', '3'], true) || $s === '';
}

function admin_borrow_is_approved($status)
{
  $s = admin_borrow_status_key($status);
  return in_array($s, ['approved', 'đã duyệt', 'da duyet', '1'], true);
}

function admin_borrow_is_rejected($status)
{
  $s = admin_borrow_status_key($status);
  return in_array($s, ['rejected', 'bị từ chối', 'từ chối', 'tu choi', '2'], true);
}

function admin_borrow_is_returned($status)
{
  $s = admin_borrow_status_key($status);
  return in_array($s, ['returned', 'đã trả', 'da tra', '4'], true);
}


// Sort borrows: pending (0) -> approved (1) -> completed (returned/rejected) (2)
if (!empty($borrows) && is_array($borrows)) {
  $get_time = function ($row) {
    $v = $row['NgayMuon'] ?? null;
    if ($v === null) return 0;
    if (is_object($v) && method_exists($v, 'format')) {
      try { return (int) $v->format('U'); } catch (
 Exception $e) { /* fallthrough */ }
    }
    $ts = @strtotime((string)$v);
    return $ts ? (int)$ts : 0;
  };

  $priority_of = function ($status) {
    if (admin_borrow_is_pending($status)) return 0;
    if (admin_borrow_is_approved($status)) return 1;
    if (admin_borrow_is_returned($status) || admin_borrow_is_rejected($status)) return 2;
    return 3;
  };

  usort($borrows, function ($a, $b) use ($get_time, $priority_of) {
    $sa = (string) ($a['TrangThai'] ?? $a['TinhTrang'] ?? '');
    $sb = (string) ($b['TrangThai'] ?? $b['TinhTrang'] ?? '');
    $pa = $priority_of($sa);
    $pb = $priority_of($sb);
    if ($pa !== $pb) return $pa - $pb;

    $ta = $get_time($a);
    $tb = $get_time($b);
    if ($ta !== $tb) return $tb <=> $ta; // newer first

    $ida = (string) ($a['BorrowID'] ?? '');
    $idb = (string) ($b['BorrowID'] ?? '');
    return strcmp($idb, $ida);
  });
}


$pendingCount = count(array_filter($borrows, function ($item) {
  $s = admin_borrow_status_key($item['TrangThai'] ?? '');
  return in_array($s, ['pending', 'pending approval', 'dang cho', 'đang chờ', 'chờ duyệt', 'waiting', '3'], true) || $s === '';
}));
$approvedCount = count(array_filter($borrows, function ($item) {
  $s = admin_borrow_status_key($item['TrangThai'] ?? '');
  return in_array($s, ['approved', 'đã duyệt', 'da duyet', '1'], true) && !seb_is_fixed_loai($item['LoaiPhieu'] ?? '');
}));
$fixedCount = count(array_filter($borrows, function ($item) {
  return admin_borrow_is_approved($item['TrangThai'] ?? '') && seb_is_fixed_loai($item['LoaiPhieu'] ?? '');
}));
$returnedCount = count(array_filter($borrows, function ($item) {
  $s = admin_borrow_status_key($item['TrangThai'] ?? '');
  return in_array($s, ['returned', 'đã trả', 'da tra', '4'], true);
}));
$rejectedCount = count(array_filter($borrows, function ($item) {
  $s = admin_borrow_status_key($item['TrangThai'] ?? '');
  return in_array($s, ['rejected', 'bị từ chối', 'từ chối', 'tu choi', '2'], true);
}));

require_once __DIR__ . '/../components/admin_layout.php';
$adminUsername = $_SESSION['user']['username'] ?? '';
admin_render_head('Duyệt mượn');
admin_render_shell_open($adminUsername);
admin_render_nav('borrows');
admin_render_page_intro(
    'Duyệt yêu cầu mượn',
    'fa-clipboard-check',
    'Xử lý yêu cầu, đánh dấu trả và tạo thông báo tự động cho dashboard.'
);
?>
    <section class="admin-grid-4" style="grid-template-columns:repeat(auto-fit,minmax(170px,1fr));">
      <article class="admin-card admin-stat">
        <p class="admin-stat-label">Chờ duyệt</p>
        <p class="admin-stat-value"><?php echo $pendingCount; ?></p>
        <p class="admin-stat-desc">Đơn mượn mới chưa xử lý.</p>
      </article>
      <article class="admin-card admin-stat">
        <p class="admin-stat-label">Đã duyệt</p>
        <p class="admin-stat-value"><?php echo $approvedCount; ?></p>
        <p class="admin-stat-desc">Đang chờ trả hoặc xác nhận hoàn tất.</p>
      </article>
      <article class="admin-card admin-stat">
        <p class="admin-stat-label">Đã trả</p>
        <p class="admin-stat-value"><?php echo $returnedCount; ?></p>
        <p class="admin-stat-desc">Các đơn đã hoàn tất.</p>
      </article>
      <article class="admin-card admin-stat">
        <p class="admin-stat-label">Từ chối</p>
        <p class="admin-stat-value"><?php echo $rejectedCount; ?></p>
        <p class="admin-stat-desc">Các đơn không được chấp thuận.</p>
      </article>
      <article class="admin-card admin-stat">
        <p class="admin-stat-label">🚩 Đang giao cố định</p>
        <p class="admin-stat-value"><?php echo $fixedCount; ?></p>
        <p class="admin-stat-desc">Phiếu dài hạn, không tính vào mượn – trả.</p>
      </article>
    </section>

    <?php if ($message): ?>
      <div class="admin-flash <?php echo $messageType === 'danger' ? 'admin-flash-danger' : ''; ?>"><?php echo htmlspecialchars($message); ?></div>
    <?php endif; ?>

    <section class="admin-card" style="margin-top:16px;">
      <div class="admin-card-head">
        <div>
          <h2 class="admin-card-title"><i class="fas fa-hand-holding" style="color:#0d8abc;margin-right:8px;"></i>Giao thiết bị cho giáo viên</h2>
          <p class="admin-card-note">Admin chọn giáo viên, thiết bị, số lượng và thời hạn. Phiếu được duyệt và trừ kho ngay. Đánh dấu 🚩 Cố định nếu giao dài hạn (không tính vào mượn – trả, không nhắc trả).</p>
        </div>
      </div>
      <div class="admin-card-body">
        <form method="post" id="assignForm" style="display:grid;grid-template-columns:repeat(auto-fit,minmax(180px,1fr));gap:10px;align-items:end;">
          <input type="hidden" name="action" value="assign">
          <input type="hidden" name="csrf_token" value="<?php echo htmlspecialchars($csrf_token); ?>">
          <div class="admin-field">
            <label for="assignTeacher">Giáo viên / Nhân viên</label>
            <select class="admin-input" id="assignTeacher" name="tai_khoan" required>
              <option value="">-- Chọn giáo viên / nhân viên --</option>
              <?php foreach ($assignTeachers as $t): $tk = (string) ($t['TaiKhoan'] ?? ''); $ten = trim((string) ($t['HoVaTen'] ?? '')); $cd = trim((string) ($t['ChucDanh'] ?? 'Giáo viên')); ?>
                <option value="<?php echo htmlspecialchars($tk); ?>"><?php echo htmlspecialchars(($ten !== '' ? $ten . ' (' . $cd . ') - ' : '') . $tk); ?></option>
              <?php endforeach; ?>
            </select>
          </div>
          <div class="admin-field">
            <label for="assignDevice">Thiết bị (còn trong kho)</label>
            <select class="admin-input" id="assignDevice" name="ma_thiet_bi" required>
              <option value="">-- Chọn thiết bị --</option>
              <?php foreach ($assignDevices as $d): $sl = (int) ($d['SoLuong'] ?? 0); ?>
                <option value="<?php echo htmlspecialchars((string) $d['MaThietBi']); ?>" data-max="<?php echo $sl; ?>"><?php echo htmlspecialchars((string) $d['TenThietBi'] . ' (' . $d['MaThietBi'] . ') – còn ' . $sl); ?></option>
              <?php endforeach; ?>
            </select>
          </div>
          <div class="admin-field">
            <label for="assignQty">Số lượng</label>
            <input class="admin-input" type="number" id="assignQty" name="so_luong" min="1" value="1" required>
          </div>
          <div class="admin-field">
            <label for="assignHanTra">Hạn trả</label>
            <input class="admin-input" type="date" id="assignHanTra" name="han_tra" min="<?php echo date('Y-m-d'); ?>" value="<?php echo date('Y-m-d', strtotime('+7 days')); ?>" required>
          </div>
          <div class="admin-field">
            <label style="display:flex;gap:6px;align-items:center;cursor:pointer;">
              <input type="checkbox" id="assignFixed" name="co_dinh" value="1" <?php echo $hasLoaiPhieu ? '' : 'disabled'; ?>>
              🚩 Cố định (hạn mặc định đến <?php echo date('d/m/Y', strtotime($schoolYearEnd)); ?>)
            </label>
            <?php if (!$hasLoaiPhieu): ?><small style="color:#b45309;">Cần chạy sql/2026_12_phieu_muon_co_dinh.sql</small><?php endif; ?>
          </div>
          <div class="admin-actions">
            <button type="submit" class="admin-btn admin-btn-success"><i class="fas fa-check"></i> Giao thiết bị</button>
          </div>
        </form>
        <?php if ($hasLoaiPhieu): ?>
        <div class="admin-actions" style="margin-top:14px;border-top:1px dashed #cbd5e1;padding-top:12px;flex-wrap:wrap;">
          <span style="font-weight:600;color:#334155;">Cuối năm học (<?php echo $fixedCount; ?> phiếu cố định):</span>
          <form method="post" onsubmit="return confirm('Gia hạn tất cả phiếu cố định đang giao sang năm học mới?');" style="display:inline;">
            <input type="hidden" name="action" value="fixed_extend">
            <input type="hidden" name="csrf_token" value="<?php echo htmlspecialchars($csrf_token); ?>">
            <button type="submit" class="admin-btn admin-btn-soft" <?php echo $fixedCount ? '' : 'disabled'; ?>><i class="fas fa-calendar-plus"></i> Gia hạn sang năm học mới</button>
          </form>
          <form method="post" onsubmit="return confirm('Thu hồi TẤT CẢ thiết bị cố định về kho? Số lượng sẽ được cộng lại vào kho.');" style="display:inline;">
            <input type="hidden" name="action" value="fixed_return_all">
            <input type="hidden" name="csrf_token" value="<?php echo htmlspecialchars($csrf_token); ?>">
            <button type="submit" class="admin-btn admin-btn-danger" <?php echo $fixedCount ? '' : 'disabled'; ?>><i class="fas fa-box-archive"></i> Thu hồi tất cả về kho (kiểm kê)</button>
          </form>
        </div>
        <?php endif; ?>
      </div>
    </section>

    <section class="admin-card" style="margin-top:16px;">
      <div class="admin-card-head">
        <div>
          <h2 class="admin-card-title">Danh sách yêu cầu mượn</h2>
          <p class="admin-card-note">Duyệt, từ chối hoặc đánh dấu trả trực tiếp trên từng dòng.</p>
        </div>
      </div>
      <div class="admin-card-body">
        <div class="admin-toolbar" style="display:flex;gap:8px;align-items:center;margin-bottom:12px;">
          <input id="borrowSearch" class="admin-input" placeholder="Tìm số phiếu, tài khoản, thiết bị, ngày..." style="flex:1" aria-label="Tìm kiếm">
          <select id="borrowStatusFilter" class="admin-input" style="width:220px;" aria-label="Bộ lọc trạng thái">
            <option value="">Tất cả trạng thái</option>
            <option value="cố định">🚩 Cố định</option>
            <?php if (!empty($tinhTrangRows)): foreach ($tinhTrangRows as $st): ?>
              <option value="<?php echo htmlspecialchars($st['label'] ?? (string)($st['id'] ?? '')); ?>"><?php echo htmlspecialchars($st['label'] ?? (string)($st['id'] ?? '')); ?></option>
            <?php endforeach; else: ?>
              <option value="pending">Chờ duyệt</option>
              <option value="approved">Đã duyệt</option>
              <option value="returned">Đã trả</option>
              <option value="rejected">Từ chối</option>
            <?php endif; ?>
          </select>
        </div>
        <div class="admin-table-wrap">
          <table class="admin-table">
            <thead>
              <tr>
                <th>ID</th>
                <th>ID thiết bị</th>
                <th>Tên thiết bị</th>
                <th>Người mượn</th>
                <th>Ngày mượn</th>
                <th>Ngày trả dự kiến</th>
                <th>SL</th>
                <th>Trạng thái</th>
                <th>Hành động</th>
              </tr>
            </thead>
            <tbody>
              <?php foreach ($borrows as $b):
                $idRaw = $b['BorrowID'] ?? '';
                $id = htmlspecialchars((string) $idRaw);
                $ma = htmlspecialchars($b['IDThietBi'] ?? $b['MaThietBi'] ?? '');
                $ten = htmlspecialchars($b['TenThietBi'] ?? '');
                $userRaw = trim((string) ($b['Username'] ?? ''));
                $user = htmlspecialchars($userRaw);
                $borrowerFullName = trim((string) ($userNameMap[strtolower($userRaw)] ?? ''));
                $borrowerNameHtml = $borrowerFullName !== '' && strcasecmp($borrowerFullName, $userRaw) !== 0
                  ? '<div style="font-weight:600;color:#0f172a;">' . htmlspecialchars($borrowerFullName) . '</div><div style="font-size:12px;color:#64748b;">' . $user . '</div>'
                  : '<span style="font-weight:600;color:#0f172a;">' . $user . '</span>';
                $ngay_muon = admin_borrow_date($b['NgayMuon'] ?? null);
                $ngay_tra = admin_borrow_date($b['NgayTraDuKien'] ?? null);
                $sl = (int) ($b['SoLuong'] ?? 1);
                $statusRaw = (string) ($b['TrangThai'] ?? 'pending');
                $statusKey = admin_borrow_status_key($statusRaw);
                $statusLabel = seb_resolve_borrow_status_label($conn, $statusRaw);
                $status = htmlspecialchars($statusLabel);
                $chipClass = admin_borrow_chip($statusRaw);
                $isFixedRow = seb_is_fixed_loai($b['LoaiPhieu'] ?? '');
                $hanRaw = $b['NgayTraDuKien'] ?? null;
                $hanTs = is_object($hanRaw) && method_exists($hanRaw, 'format') ? (int) $hanRaw->format('U') : ($hanRaw ? (int) strtotime((string) $hanRaw) : 0);
                $hanIso = is_object($hanRaw) && method_exists($hanRaw, 'format') ? $hanRaw->format('Y-m-d') : ($hanTs > 0 ? date('Y-m-d', $hanTs) : '');
                $fixedExpired = $isFixedRow && admin_borrow_is_approved($statusRaw) && $hanTs > 0 && $hanTs < strtotime(date('Y-m-d'));
              ?>
              <tr>
                <td data-label="ID"><?php echo $id; ?></td>
                <td data-label="ID THIẾT BỊ"><?php echo $ma; ?></td>
                <td data-label="TÊN THIẾT BỊ"><?php echo $ten; ?></td>
                <td data-label="NGƯỜI MƯỢN"><?php echo $borrowerNameHtml; ?></td>
                <td data-label="NGÀY MƯỢN"><?php echo $ngay_muon; ?></td>
                <td data-label="NGÀY TRẢ DỰ KIẾN"><?php echo $ngay_tra; ?></td>
                <td data-label="SL"><?php echo $sl; ?></td>
                <td data-label="TRẠNG THÁI">
                  <span class="admin-chip <?php echo $chipClass; ?>"><?php echo $status; ?></span>
                  <?php if ($isFixedRow): ?><span class="admin-chip" style="background:#fef3c7;color:#92400e;margin-left:4px;" title="Giao cố định, không tính vào mượn – trả">🚩 Cố định</span><?php endif; ?>
                  <?php if ($fixedExpired): ?><span class="admin-chip admin-chip-danger" style="margin-left:4px;">Hết hạn giao</span><?php endif; ?>
                </td>
                <td data-label="HÀNH ĐỘNG" class="admin-cell-actions">
                  <?php if (in_array($statusKey, ['pending','dang cho','đang chờ','chờ duyệt','pending approval','3'], true)): ?>
                    <div class="admin-actions">
                      <button class="admin-btn admin-btn-primary" type="button" onclick="showModal('approve', '<?php echo $id; ?>', '<?php echo htmlspecialchars($hanIso, ENT_QUOTES, 'UTF-8'); ?>')"><i class="fas fa-clipboard-check"></i> Xử lý</button>
                    </div>
                  <?php elseif (in_array($statusKey, ['approved','đã duyệt','da duyet','1'], true)): ?>
                    <button class="admin-btn admin-btn-primary" type="button" onclick="markReturned('<?php echo $id; ?>', <?php echo $isFixedRow ? 'true' : 'false'; ?>)"><?php echo $isFixedRow ? 'Thu hồi' : 'Đã trả'; ?></button>
                  <?php else: ?>
                    <span class="admin-chip admin-chip-primary">Hoàn tất</span>
                  <?php endif; ?>
                </td>
              </tr>
              <?php endforeach; ?>
            </tbody>
          </table>
        </div>
      </div>
    </section>
  </div>

  <div id="approveModal" class="modal" style="display:none;position:fixed;inset:0;background:rgba(13,22,36,0.56);z-index:9999;align-items:center;justify-content:center;">
    <div class="admin-card" style="width:min(480px, calc(100vw - 24px));">
      <div class="admin-card-head">
        <div>
          <h2 class="admin-card-title">Xử lý yêu cầu mượn thiết bị</h2>
          <p class="admin-card-note">Kiểm tra ngày trả người mượn đã chọn (có thể điều chỉnh) rồi chọn Duyệt hoặc Từ chối.</p>
        </div>
      </div>
      <div class="admin-card-body">
        <form method="post" id="processBorrowForm" onsubmit="submitApprove(event)">
          <input type="hidden" id="processAction" name="action" value="approve">
          <input type="hidden" name="csrf_token" value="<?php echo htmlspecialchars($csrf_token); ?>">
          <input type="hidden" id="approveId" name="borrow_id">
          <div class="admin-field">
            <label>Trạng thái xử lý</label>
            <select class="admin-input" id="approveStatus" name="new_status" onchange="syncProcessModalMode()">
              <option value="<?php echo (int) $defaultApprovedId; ?>" selected>Đã duyệt</option>
              <option value="<?php echo (int) $defaultRejectedId; ?>">Từ chối</option>
            </select>
          </div>
          <div class="admin-field" id="approveDateWrap" style="margin-top:10px;">
            <label>Ngày trả dự kiến (theo đề xuất của người mượn)</label>
            <input class="admin-input" type="date" id="ngayTraDuKien" name="ngay_tra_du_kien" required>
            <small id="approveDateHint" style="color:#64748b;display:block;margin-top:4px;"></small>
          </div>
          <div class="admin-field" id="approveRejectNoteWrap" style="display:none;margin-top:10px;">
            <label>Ghi chú (lý do từ chối)</label>
            <textarea class="admin-textarea" id="approveRejectNote" name="ghi_chu" rows="3" placeholder="Nhập lý do từ chối (tùy chọn)..."></textarea>
          </div>
          <div class="admin-actions" style="margin-top:14px;">
            <button type="submit" id="processSubmitBtn" class="admin-btn admin-btn-success">Xác nhận duyệt</button>
            <button type="button" class="admin-btn admin-btn-soft" onclick="closeModal()">Hủy</button>
          </div>
        </form>
      </div>
    </div>
  </div>

  <div id="rejectModal" class="modal" style="display:none;position:fixed;inset:0;background:rgba(13,22,36,0.56);z-index:9999;align-items:center;justify-content:center;">
    <div class="admin-card" style="width:min(480px, calc(100vw - 24px));">
      <div class="admin-card-head">
        <div>
          <h2 class="admin-card-title">Từ chối yêu cầu mượn</h2>
          <p class="admin-card-note">Nhập lý do từ chối nếu cần.</p>
        </div>
      </div>
      <div class="admin-card-body">
        <form method="post" onsubmit="submitReject(event)">
          <input type="hidden" name="action" value="reject">
          <input type="hidden" name="csrf_token" value="<?php echo htmlspecialchars($csrf_token); ?>">
          <input type="hidden" id="rejectId" name="borrow_id">
          <div class="admin-field">
            <label>Trạng thái</label>
            <select class="admin-input" id="rejectStatus" name="new_status">
              <?php if (!empty($tinhTrangRows)): foreach ($tinhTrangRows as $st): ?>
                <option value="<?php echo (int)($st['id'] ?? 0); ?>" <?php echo ((int)($st['id'] ?? 0) === (int)$defaultRejectedId) ? 'selected' : ''; ?>><?php echo htmlspecialchars($st['label'] ?? ''); ?></option>
              <?php endforeach; else: ?>
                <option value="2">Từ chối</option>
              <?php endif; ?>
            </select>
          </div>
          <div class="admin-field">
            <label>Ghi chú (lý do)</label>
            <textarea class="admin-textarea" id="ghiChu" name="ghi_chu" rows="3"></textarea>
          </div>
          <div class="admin-actions" style="margin-top:12px;">
            <button type="submit" class="admin-btn admin-btn-danger">Từ chối</button>
            <button type="button" class="admin-btn admin-btn-soft" onclick="closeModal()">Hủy</button>
          </div>
        </form>
      </div>
    </div>

    <script src="../Javascript/toast.js?v=20260522"></script>
    <script src="../Javascript/seb_api.js?v=20260520"></script>
    <script src="../Javascript/Java.js?v=20261214"></script>

    <script>
    const csrfToken = <?php echo json_encode($csrf_token); ?>;
    const DEFAULT_APPROVED_STATUS = <?php echo json_encode((int)$defaultApprovedId); ?>;
    const DEFAULT_REJECTED_STATUS = <?php echo json_encode((int)$defaultRejectedId); ?>;
    const DEFAULT_RETURNED_STATUS = <?php echo json_encode((int)$defaultReturnedId); ?>;

    // Live search + status filter (no submit button). Filters table rows as user types/selects.
    (function() {
      const input = document.getElementById('borrowSearch');
      const select = document.getElementById('borrowStatusFilter');
      let debounce = null;

      function normalize(s) {
        return String(s || '').toLowerCase().trim();
      }

      function rowMatches(row, q, statusFilter) {
        const tds = Array.from(row.querySelectorAll('td'));
        const text = tds.map(td => normalize(td.innerText)).join(' ');
        const matchesQuery = q === '' || text.indexOf(q) !== -1;
        if (!matchesQuery) return false;
        if (!statusFilter) return true;
        // try to match status cell specifically
        const statusCell = tds.find(td => (td.getAttribute('data-label') || '').toLowerCase().indexOf('trạng') !== -1 || (td.getAttribute('data-label') || '').toLowerCase().indexOf('status') !== -1);
        if (statusCell) {
          return normalize(statusCell.innerText).indexOf(statusFilter) !== -1;
        }
        return normalize(text).indexOf(statusFilter) !== -1;
      }

      function filterNow() {
        const q = normalize(input.value);
        const status = normalize(select.value);
        const rows = document.querySelectorAll('.admin-table tbody tr');
        rows.forEach(r => {
          try {
            if (rowMatches(r, q, status)) r.style.display = '';
            else r.style.display = 'none';
          } catch (e) { /* ignore */ }
        });
      }

      if (input) {
        input.addEventListener('input', () => {
          clearTimeout(debounce);
          debounce = setTimeout(filterNow, 180);
        });
        input.addEventListener('keydown', (ev) => {
          if (ev.key === 'Enter') {
            ev.preventDefault();
            clearTimeout(debounce);
            filterNow();
          }
        });
      }
      if (select) {
        select.addEventListener('change', filterNow);
      }
    })();

    // Form giao thiết bị: giới hạn số lượng theo tồn kho; tick Cố định → hạn trả mặc định = cuối năm học
    (function () {
      const dev = document.getElementById('assignDevice');
      const qty = document.getElementById('assignQty');
      const fixed = document.getElementById('assignFixed');
      const han = document.getElementById('assignHanTra');
      const YEAR_END = <?php echo json_encode($schoolYearEnd); ?>;
      const WEEK = <?php echo json_encode(date('Y-m-d', strtotime('+7 days'))); ?>;
      if (dev && qty) {
        dev.addEventListener('change', function () {
          const opt = dev.options[dev.selectedIndex];
          const max = parseInt(opt && opt.dataset.max, 10);
          if (max > 0) { qty.max = max; if (parseInt(qty.value, 10) > max) qty.value = max; } else { qty.removeAttribute('max'); }
        });
      }
      if (fixed && han) {
        fixed.addEventListener('change', function () { han.value = fixed.checked ? YEAR_END : WEEK; });
      }
    })();

    function syncProcessModalMode() {
      const statusSel = document.getElementById('approveStatus');
      const actionInput = document.getElementById('processAction');
      const dateWrap = document.getElementById('approveDateWrap');
      const dateInput = document.getElementById('ngayTraDuKien');
      const noteWrap = document.getElementById('approveRejectNoteWrap');
      const submitBtn = document.getElementById('processSubmitBtn');
      const isReject = statusSel && Number(statusSel.value) === Number(DEFAULT_REJECTED_STATUS);

      if (actionInput) actionInput.value = isReject ? 'reject' : 'approve';
      if (dateWrap) dateWrap.style.display = isReject ? 'none' : '';
      if (dateInput) dateInput.required = !isReject;
      if (noteWrap) noteWrap.style.display = isReject ? '' : 'none';
      if (submitBtn) {
        submitBtn.textContent = isReject ? 'Xác nhận từ chối' : 'Xác nhận duyệt';
        submitBtn.className = isReject ? 'admin-btn admin-btn-danger' : 'admin-btn admin-btn-success';
      }
    }

    function showModal(type, id, hanIso) {
      const approveModal = document.getElementById('approveModal');
      const rejectModal = document.getElementById('rejectModal');

      if (type === 'approve') {
        document.getElementById('approveId').value = id;
        const fallbackDate = new Date(Date.now() + 7 * 24 * 60 * 60 * 1000).toISOString().split('T')[0];
        const chosenDate = (hanIso && /^\d{4}-\d{2}-\d{2}$/.test(hanIso)) ? hanIso : fallbackDate;
        document.getElementById('ngayTraDuKien').value = chosenDate;
        const hint = document.getElementById('approveDateHint');
        if (hint) {
          hint.textContent = (hanIso && /^\d{4}-\d{2}-\d{2}$/.test(hanIso))
            ? 'Ngày trả này do người mượn chọn khi gửi phiếu. Admin có thể sửa lại nếu cần.'
            : 'Phiếu chưa có ngày trả, đang gợi ý mặc định +7 ngày.';
        }
        const noteEl = document.getElementById('approveRejectNote');
        if (noteEl) noteEl.value = '';
        const apr = document.getElementById('approveStatus'); if (apr) apr.value = DEFAULT_APPROVED_STATUS;
        syncProcessModalMode();
        approveModal.style.display = 'flex';
        if (rejectModal) rejectModal.style.display = 'none';
      } else if (type === 'reject') {
        document.getElementById('rejectId').value = id;
        document.getElementById('ghiChu').value = '';
        const rej = document.getElementById('rejectStatus'); if (rej) rej.value = DEFAULT_REJECTED_STATUS;
        if (rejectModal) rejectModal.style.display = 'flex';
        approveModal.style.display = 'none';
      }
    }

    function closeModal() {
      document.getElementById('approveModal').style.display = 'none';
      document.getElementById('rejectModal').style.display = 'none';
    }

    // Chặn bấm hai lần: khóa nút ngay khi gửi
    function lockAndSubmit(form) {
      if (form.dataset.sending === '1') return;
      form.dataset.sending = '1';
      form.querySelectorAll('button[type="submit"]').forEach(function (b) { b.disabled = true; b.textContent = 'Đang xử lý...'; });
      form.submit();
    }

    function submitApprove(event) {
      event.preventDefault();
      lockAndSubmit(event.target);
    }

    function submitReject(event) {
      event.preventDefault();
      lockAndSubmit(event.target);
    }

    async function markReturned(id, isFixed) {
      const message = isFixed ? 'Thu hồi thiết bị cố định này về kho?' : 'Đánh dấu thiết bị này đã được trả?';
      let accepted = false;
      if (typeof window.sebConfirm === 'function') {
        try {
          accepted = await window.sebConfirm(message, 'Xác nhận');
        } catch (e) {
          accepted = false;
        }
      } else {
        accepted = confirm(message);
      }

      if (accepted) {
        const form = document.createElement('form');
        form.method = 'POST';
        form.innerHTML = '<input name="action" value="returned">'
          + '<input name="csrf_token" value="' + csrfToken + '">'
          + '<input name="borrow_id" value="' + id + '">'
          + '<input name="new_status" value="' + DEFAULT_RETURNED_STATUS + '">';
        document.body.appendChild(form);
        form.submit();
      }
    }

    document.addEventListener('keydown', function (event) {
      if (event.key !== 'Escape') {
        return;
      }

      const approveModal = document.getElementById('approveModal');
      const rejectModal = document.getElementById('rejectModal');
      const isApproveOpen = approveModal && approveModal.style.display === 'flex';
      const isRejectOpen = rejectModal && rejectModal.style.display === 'flex';

      if (isApproveOpen || isRejectOpen) {
        closeModal();
      }
    });
  </script>
<?php admin_render_shell_close(); ?>