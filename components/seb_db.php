<?php
/**
 * Schema & helpers — các hàm helper không tạo/xóa bảng, chỉ làm việc với bảng hiện có.
 */

function seb_ensure_application_schema($conn)
{
    // Bảng đã tồn tại trong database, không can thiệp vào schema
    return;
}

function seb_require_conn()
{
    global $conn;

    if (!isset($conn) || !$conn) {
        require_once dirname(__DIR__) . '/connect.php';
    }

    if (empty($conn)) {
        return null;
    }

    seb_ensure_application_schema($conn);
    return $conn;
}

function seb_json_response($payload, $status = 200)
{
    http_response_code($status);
    header('Content-Type: application/json; charset=utf-8');
    echo json_encode($payload, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
    exit;
}

function seb_current_username()
{
    if (session_status() !== PHP_SESSION_ACTIVE) {
        session_start();
    }

    $user = $_SESSION['user'] ?? null;
    if (!is_array($user)) {
        return '';
    }

    return trim((string) ($user['username'] ?? ''));
}

function seb_require_login_json()
{
    $username = seb_current_username();
    if ($username === '') {
        seb_json_response(['ok' => false, 'error' => 'Vui lòng đăng nhập.'], 401);
    }

    return $username;
}

function seb_datetime_iso($value)
{
    if ($value === null) {
        return null;
    }
    if (is_object($value) && method_exists($value, 'format')) {
        return $value->format('c');
    }
    $ts = strtotime((string) $value);
    return $ts ? date('c', $ts) : (string) $value;
}

function seb_sql_error_message($fallback = 'Lỗi cơ sở dữ liệu.')
{
    $errors = function_exists('sqlsrv_errors') ? sqlsrv_errors() : null;
    if (!is_array($errors) || empty($errors[0]['message'])) {
        return $fallback;
    }

    return trim((string) $errors[0]['message']);
}

function seb_normalize_text($value)
{
    $value = trim((string) $value);
    if ($value === '') {
        return '';
    }

    if (function_exists('mb_strtolower')) {
        return mb_strtolower($value, 'UTF-8');
    }

    return strtolower($value);
}

function seb_get_table_columns_info($conn, $tableName)
{
    static $cache = [];
    $cacheKey = strtolower(trim((string) $tableName));
    if (isset($cache[$cacheKey])) {
        return $cache[$cacheKey];
    }

    $columns = [];
    $stmt = sqlsrv_query(
        $conn,
        "SELECT COLUMN_NAME, DATA_TYPE
         FROM INFORMATION_SCHEMA.COLUMNS
         WHERE TABLE_SCHEMA = 'dbo' AND TABLE_NAME = ?
         ORDER BY ORDINAL_POSITION",
        [$tableName]
    );

    if (!$stmt) {
        return $cache[$cacheKey] = [];
    }

    while ($row = sqlsrv_fetch_array($stmt, SQLSRV_FETCH_ASSOC)) {
        $columnName = strtolower(trim((string) ($row['COLUMN_NAME'] ?? '')));
        if ($columnName === '') {
            continue;
        }

        $columns[$columnName] = [
            'name' => (string) ($row['COLUMN_NAME'] ?? ''),
            'type' => strtolower(trim((string) ($row['DATA_TYPE'] ?? ''))),
        ];
    }

    return $cache[$cacheKey] = $columns;
}

function seb_pick_column_name(array $columns, array $candidates, array $types = [], $strict = false)
{
    $types = array_map('strtolower', $types);

    foreach ($candidates as $candidate) {
        $key = strtolower(trim((string) $candidate));
        if ($key === '' || !isset($columns[$key])) {
            continue;
        }

        if (empty($types) || in_array($columns[$key]['type'], $types, true)) {
            return $columns[$key]['name'];
        }
    }

    // Fuzzy type fallback may accidentally match unrelated columns (e.g. SoLuong on PhieuMuon).
    // Only allowed in non-strict mode for legacy compatibility.
    if (!empty($types) && !$strict) {
        foreach ($columns as $column) {
            if (in_array($column['type'], $types, true)) {
                return $column['name'];
            }
        }
    }

    return '';
}

function seb_get_identity_columns($conn, $tableName)
{
    static $cache = [];

    $table = trim((string) $tableName);
    if ($table === '') {
        return [];
    }

    $cacheKey = strtolower($table);
    if (isset($cache[$cacheKey])) {
        return $cache[$cacheKey];
    }

    $identityColumns = [];
    $sql = "SELECT c.name FROM sys.columns c JOIN sys.tables t ON t.object_id = c.object_id WHERE t.name = ? AND c.is_identity = 1";
    $stmt = @sqlsrv_query($conn, $sql, [$table]);
    if ($stmt) {
        while ($row = sqlsrv_fetch_array($stmt, SQLSRV_FETCH_ASSOC)) {
            $name = strtolower(trim((string) ($row['name'] ?? '')));
            if ($name !== '') {
                $identityColumns[] = $name;
            }
        }
    }

    return $cache[$cacheKey] = $identityColumns;
}

function seb_resolve_column_by_candidates($conn, $tableName, array $candidates, array $types = [], $excludeIdentity = false, $strict = false)
{
    $columns = seb_get_table_columns_info($conn, $tableName);
    if (empty($columns)) {
        return [
            'ok' => false,
            'error' => 'Thiếu bảng ' . $tableName . ' trong SQL Server.',
        ];
    }

    if ($excludeIdentity) {
        $identityColumns = seb_get_identity_columns($conn, $tableName);
        if (!empty($identityColumns)) {
            $candidates = array_values(array_filter($candidates, function ($candidate) use ($identityColumns) {
                $key = strtolower(trim((string) $candidate));
                return $key !== '' && !in_array($key, $identityColumns, true);
            }));
        }
    }

    $column = seb_pick_column_name($columns, $candidates, $types, $strict);
    if ($excludeIdentity && $column !== '') {
        $identityColumns = seb_get_identity_columns($conn, $tableName);
        if (in_array(strtolower(trim((string) $column)), $identityColumns, true)) {
            $column = '';
        }
    }

    if ($column === '') {
        return [
            'ok' => false,
            'error' => 'Không tìm thấy cột phù hợp trong bảng ' . $tableName . '.',
        ];
    }

    return [
        'ok' => true,
        'column' => $column,
    ];
}

function seb_fetch_bo_mon_list($conn)
{
    $list = [];
    if (empty($conn) || !function_exists('sqlsrv_query')) {
        return $list;
    }

    // Nguồn chính: bảng tra cứu dbo.BoMon (master list)
    $stmt = @sqlsrv_query($conn, 'SELECT TenBoMon FROM BoMon ORDER BY TenBoMon COLLATE Vietnamese_CI_AI ASC');
    if ($stmt) {
        while ($row = sqlsrv_fetch_array($stmt, SQLSRV_FETCH_ASSOC)) {
            $ten = trim((string) ($row['TenBoMon'] ?? ''));
            if ($ten !== '') {
                $list[] = $ten;
            }
        }
    }

    if (!empty($list)) {
        return array_values(array_unique($list));
    }

    // Fallback: BoMon đang tồn tại trên TaiKhoan
    $stmt2 = @sqlsrv_query($conn, "SELECT DISTINCT BoMon FROM TaiKhoan WHERE BoMon IS NOT NULL AND LTRIM(RTRIM(BoMon)) <> '' ORDER BY BoMon ASC");
    if ($stmt2) {
        while ($row = sqlsrv_fetch_array($stmt2, SQLSRV_FETCH_ASSOC)) {
            $ten = trim((string) ($row['BoMon'] ?? ''));
            if ($ten !== '') {
                $list[] = $ten;
            }
        }
    }
    return array_values(array_unique($list));
}

function seb_borrow_status_aliases() {
    return [
        'pending' => ['pending', 'pending approval', 'chờ duyệt', 'cho duyet', 'dang cho', 'đang chờ', 'waiting', '3'],
        'approved' => ['approved', 'đã duyệt', 'da duyet', 'đang mượn', 'dang muon', 'dang_muon', 'borrowed', '1'],
        'returned' => ['returned', 'đã trả', 'da tra', '4'],
        'rejected' => ['rejected', 'bị từ chối', 'đã từ chối', 'từ chối', 'tu choi', '2'],
    ];
}

/**
 * Bộ trạng thái chuẩn của phiếu mượn. Mã số khớp bảng TinhTrangDuyet:
 *   1 = Đã duyệt, 2 = Từ chối, 3 = Chờ duyệt, 4 = Đã trả.
 * PhieuMuon.TinhTrangMuon chỉ lưu đúng một trong 4 nhãn dưới đây (xem sql/2026_12_chuan_hoa_trang_thai_phieu_muon.sql).
 */
function seb_borrow_status_labels() {
    return [
        'approved' => 'Đã duyệt',
        'rejected' => 'Từ chối',
        'pending' => 'Chờ duyệt',
        'returned' => 'Đã trả',
    ];
}

function seb_borrow_status_codes() {
    return ['approved' => 1, 'rejected' => 2, 'pending' => 3, 'returned' => 4];
}

/** Quy mọi cách ghi trạng thái cũ (pending, đang mượn, '3', 'Đã trả'...) về một khóa chuẩn; '' nếu không nhận ra. */
function seb_borrow_status_canonical($value) {
    $text = seb_normalize_text($value);
    if ($text === '') {
        return '';
    }
    foreach (seb_borrow_status_aliases() as $key => $group) {
        if ($text === $key || in_array($text, $group, true)) {
            return $key;
        }
    }
    return '';
}

function seb_get_tinh_trang_duyet_meta($conn)
{
    $statusTable = 'TinhTrangDuyet';
    $columns = seb_get_table_columns_info($conn, $statusTable);
    if (empty($columns)) {
        return [
            'ok' => false,
            'error' => 'Thiếu bảng TinhTrangDuyet trong SQL Server.',
        ];
    }

    $idCol = seb_pick_column_name($columns, ['TinhTrangDuyetID', 'MaTinhTrangDuyet', 'MaTinhTrang', 'TinhTrangID', 'ID'], ['int', 'bigint', 'smallint', 'tinyint', 'numeric', 'decimal']);
    $labelCol = seb_pick_column_name($columns, ['TenTinhTrang', 'TenTrangThai', 'TrangThai', 'Ten', 'Name', 'MoTa', 'TenHienThi'], ['nvarchar', 'varchar', 'nchar', 'char', 'text', 'ntext']);
    $codeCol = seb_pick_column_name($columns, ['MaTinhTrangDuyet', 'MaTinhTrang', 'Code', 'Slug', 'TinhTrangCode'], ['nvarchar', 'varchar', 'nchar', 'char']);

    if ($idCol === '' || $labelCol === '') {
        return [
            'ok' => false,
            'error' => 'Bảng TinhTrangDuyet thiếu cột ID hoặc cột tên trạng thái. Hãy bổ sung cột kiểu số (ví dụ MaTinhTrang) và cột tên (ví dụ TenTinhTrang).',
        ];
    }

    return [
        'ok' => true,
        'table' => $statusTable,
        'id_col' => $idCol,
        'label_col' => $labelCol,
        'code_col' => $codeCol,
    ];
}

function seb_fetch_tinh_trang_duyet_rows($conn)
{
    static $cache = null;
    if (is_array($cache)) {
        return $cache;
    }

    $meta = seb_get_tinh_trang_duyet_meta($conn);
    if (empty($meta['ok'])) {
        return $cache = $meta;
    }

    $selectCols = '[' . str_replace(']', ']]', $meta['id_col']) . '] AS status_id, [' . str_replace(']', ']]', $meta['label_col']) . '] AS status_label';
    if (!empty($meta['code_col'])) {
        $selectCols .= ', [' . str_replace(']', ']]', $meta['code_col']) . '] AS status_code';
    }

    $sql = 'SELECT ' . $selectCols . ' FROM [' . str_replace(']', ']]', $meta['table']) . ']';
    $stmt = sqlsrv_query($conn, $sql);
    if (!$stmt) {
        return $cache = [
            'ok' => false,
            'error' => seb_sql_error_message('Không đọc được bảng TinhTrangDuyet.'),
        ];
    }

    $rows = [];
    while ($row = sqlsrv_fetch_array($stmt, SQLSRV_FETCH_ASSOC)) {
        $rows[] = [
            'id' => (int) ($row['status_id'] ?? 0),
            'label' => trim((string) ($row['status_label'] ?? '')),
            'code' => trim((string) ($row['status_code'] ?? '')),
        ];
    }

    if (empty($rows)) {
        return $cache = [
            'ok' => false,
            'error' => 'Bảng TinhTrangDuyet đang rỗng. Hãy thêm ít nhất 3 trạng thái: Đã duyệt, Từ chối, Chờ duyệt.',
        ];
    }

    return $cache = [
        'ok' => true,
        'meta' => $meta,
        'rows' => $rows,
    ];
}

function seb_resolve_borrow_status_id($conn, $statusKey)
{
    $normalizedKey = seb_normalize_text($statusKey);
    if ($normalizedKey === '') {
        return [
            'ok' => false,
            'error' => 'Thiếu trạng thái mượn.',
        ];
    }

    if (ctype_digit($normalizedKey)) {
        return ['ok' => true, 'id' => (int) $normalizedKey];
    }

    $rowsData = seb_fetch_tinh_trang_duyet_rows($conn);
    if (empty($rowsData['ok'])) {
        return [
            'ok' => false,
            'error' => $rowsData['error'] ?? 'Thiếu bảng TinhTrangDuyet trong SQL Server.',
        ];
    }

    $aliases = seb_borrow_status_aliases();
    $possibleKeys = [$normalizedKey];
    foreach ($aliases as $canonical => $group) {
        if ($normalizedKey === $canonical || in_array($normalizedKey, $group, true)) {
            $possibleKeys = array_unique(array_merge($possibleKeys, $group, [$canonical]));
            break;
        }
    }

    foreach ($rowsData['rows'] as $row) {
        $haystacks = [
            seb_normalize_text((string) ($row['label'] ?? '')),
            seb_normalize_text((string) ($row['code'] ?? '')),
            seb_normalize_text((string) ($row['id'] ?? '')),
        ];

        foreach ($possibleKeys as $alias) {
            foreach ($haystacks as $needle) {
                if ($alias !== '' && $needle !== '' && (strpos($needle, $alias) !== false || strpos($alias, $needle) !== false)) {
                    return ['ok' => true, 'id' => (int) $row['id']];
                }
            }
        }
    }

    $labels = array_map(static function ($row) {
        return trim((string) ($row['label'] ?? ''));
    }, $rowsData['rows']);

    return [
        'ok' => false,
        'error' => 'Không tìm thấy trạng thái "' . $statusKey . '" trong bảng TinhTrangDuyet. Đang có: ' . implode(', ', $labels) . '.',
    ];
}

function seb_resolve_borrow_status_label($conn, $statusValue)
{
    $normalized = seb_normalize_text($statusValue);
    if ($normalized === '') {
        return '';
    }

    // Luôn trả về nhãn chuẩn nếu nhận ra trạng thái (tránh lẫn 'pending' / 'Đang mượn' / 'returned'...)
    $canonical = seb_borrow_status_canonical($statusValue);
    if ($canonical !== '') {
        return seb_borrow_status_labels()[$canonical];
    }

    $rowsData = seb_fetch_tinh_trang_duyet_rows($conn);
    if (empty($rowsData['ok'])) {
        return trim((string) $statusValue);
    }

    $numericStatus = ctype_digit($normalized) ? (int) $normalized : null;
    foreach ($rowsData['rows'] as $row) {
        if ($numericStatus !== null && (int) $row['id'] === $numericStatus) {
            return trim((string) ($row['label'] ?? $statusValue));
        }

        $label = seb_normalize_text((string) ($row['label'] ?? ''));
        $code = seb_normalize_text((string) ($row['code'] ?? ''));
        if ($normalized !== '' && ($normalized === $label || $normalized === $code)) {
            return trim((string) ($row['label'] ?? $statusValue));
        }
    }

    return trim((string) $statusValue);
}

function seb_resolve_phieu_muon_status_column($conn)
{
    $columns = seb_get_table_columns_info($conn, 'PhieuMuon');
    if (empty($columns)) {
        return [
            'ok' => false,
            'error' => 'Thiếu bảng PhieuMuon trong SQL Server.',
        ];
    }

    // Try to find a well-known status column name. Do NOT fallback to any numeric column
    // because that may accidentally pick columns like SoLuong and cause duplicate-column SQL errors.
    $candidates = ['TinhTrangDuyetID', 'MaTinhTrangDuyet', 'MaTinhTrang', 'TinhTrangID', 'TinhTrangMuonID', 'TrangThaiID', 'StatusID', 'TinhTrangMuon', 'TinhTrang'];

    // Get identity columns on PhieuMuon and avoid selecting them (they cannot be explicitly inserted)
    $identityColumns = [];
    $idSql = "SELECT c.name FROM sys.columns c JOIN sys.tables t ON t.object_id = c.object_id WHERE t.name = 'PhieuMuon' AND c.is_identity = 1";
    $idStmt = @sqlsrv_query($conn, $idSql);
    if ($idStmt) {
        while ($r = sqlsrv_fetch_array($idStmt, SQLSRV_FETCH_ASSOC)) {
            $identityColumns[] = strtolower(trim((string) ($r['name'] ?? '')));
        }
    }

    $column = '';
    foreach ($candidates as $cand) {
        $key = strtolower(trim((string) $cand));
        if ($key === '' || !isset($columns[$key])) {
            continue;
        }
        if (!in_array($columns[$key]['type'], ['int', 'bigint', 'smallint', 'tinyint'], true)) {
            continue;
        }
        if (in_array($key, $identityColumns, true)) {
            continue;
        }
        $column = $columns[$key]['name'];
        break;
    }

    if ($column === '') {
        return [
            'ok' => false,
            'error' => 'Không tìm thấy cột trạng thái hợp lệ trong PhieuMuon. Vui lòng thêm cột trạng thái (ví dụ MaTinhTrangDuyet) hoặc cập nhật cấu trúc DB. Hiện tại bảng có các cột IDENTITY: ' . implode(', ', $identityColumns),
        ];
    }

    return [
        'ok' => true,
        'column' => $column,
    ];
}

function seb_resolve_phieu_muon_text_status_column($conn)
{
    $columns = seb_get_table_columns_info($conn, 'PhieuMuon');
    if (empty($columns)) {
        return [
            'ok' => false,
            'error' => 'Thiếu bảng PhieuMuon trong SQL Server.',
        ];
    }

    $candidates = ['TinhTrangMuon', 'TinhTrang', 'TrangThai'];
    foreach ($candidates as $cand) {
        $key = strtolower(trim((string) $cand));
        if ($key === '' || !isset($columns[$key])) {
            continue;
        }

        if (!in_array($columns[$key]['type'], ['nvarchar', 'varchar', 'nchar', 'char', 'text', 'ntext'], true)) {
            continue;
        }

        return [
            'ok' => true,
            'column' => $columns[$key]['name'],
        ];
    }

    return [
        'ok' => false,
        'error' => 'Không tìm thấy cột trạng thái text hợp lệ trong PhieuMuon.',
    ];
}

function seb_resolve_phieu_muon_device_column($conn)
{
    return seb_resolve_column_by_candidates(
        $conn,
        'PhieuMuon',
        ['IDThietBi', 'MaThietBi', 'ThietBiID', 'DeviceID', 'ID'],
        ['int', 'bigint', 'smallint', 'tinyint', 'numeric', 'decimal', 'nvarchar', 'varchar', 'nchar', 'char'],
        true,
        true // strict: không fuzzy-match sang cột khác (vd SoLuong)
    );
}

function seb_resolve_kho_ca_nhan_device_column($conn)
{
    return seb_resolve_column_by_candidates(
        $conn,
        'KhoCaNhan',
        ['IDThietBi', 'MaThietBi', 'ThietBiID', 'DeviceID', 'ID'],
        ['int', 'bigint', 'smallint', 'tinyint', 'numeric', 'decimal', 'nvarchar', 'varchar', 'nchar', 'char'],
        false,
        true
    );
}

function seb_normalize_device_status($value)
{
    $text = strtolower(trim((string) $value));
    if ($text === '') {
        return ['code' => 'available', 'label' => 'Sẵn sàng'];
    }

    $unavailable = preg_match('/(bảo trì|bao tri|hết hàng|het hang|unavailable|ngưng|ngung|disabled|đang mượn|dang muon)/u', $text);
    return [
        'code' => $unavailable ? 'unavailable' : 'available',
        'label' => (string) $value,
    ];
}

if (!function_exists('seb_resolve_device_image')) {
    function seb_resolve_device_image($image)
    {
        $image = trim((string) $image);
        if ($image === '') {
            return '';
        }
        if (preg_match('/^(https?:\/\/|\/|\.\.\/|\.\/)/i', $image)) {
            return $image;
        }

        return '../Images/devices/' . ltrim($image, "/\\");
    }
}

/** @return array<string, array<string, mixed>> */
function seb_fetch_devices_map($conn)
{
    $map = [];

    // Danh sách thiết bị "đã thanh lý / ngưng sử dụng" (IDActive=1) — loại khỏi mọi luồng công cộng:
    // không xuất hiện trong danh sách, không thể mượn, không thêm được vào kho cá nhân.
    $liquidatedCodes = [];
    $inactiveStmt = @sqlsrv_query($conn, 'SELECT MaThietBi FROM Kho WHERE IDActive IS NOT NULL AND IDActive <> 2');
    if ($inactiveStmt) {
        while ($row = sqlsrv_fetch_array($inactiveStmt, SQLSRV_FETCH_ASSOC)) {
            $code = trim((string) ($row['MaThietBi'] ?? ''));
            if ($code !== '') {
                $liquidatedCodes[strtolower($code)] = true;
            }
        }
    }

    $stmt = sqlsrv_query($conn, 'EXEC sp_XemKho');
    if (!$stmt) {
        return $map;
    }

    require_once __DIR__ . '/category_helper.php';
    $categoryMap = seb_load_category_map($conn);

    while ($row = sqlsrv_fetch_array($stmt, SQLSRV_FETCH_ASSOC)) {
        $device = seb_map_kho_row_to_device($row, $categoryMap);
        $deviceCode = trim((string) ($row['MaThietBi'] ?? ''));
        if ($deviceCode !== '' && isset($liquidatedCodes[strtolower($deviceCode)])) {
            continue; // thiết bị thanh lý — không đưa vào luồng công cộng
        }
        if ($device['id'] !== '') {
            $map[$device['id']] = $device;
        }
        if (!empty($device['code']) && $device['code'] !== $device['id']) {
            $map[$device['code']] = $device;
        }
    }

    // Số lượng đang giao cố định / đang cho mượn (để card thiết bị hiện tem 🚩 Cố định
    // và phân biệt "Hết" (có người đang mượn) với "Cố định" (toàn bộ đã giao dài hạn)).
    $out = seb_sum_out_of_stock($conn);
    foreach ($map as $key => $device) {
        $code = (string) ($device['code'] ?? $key);
        $id = (string) ($device['id'] ?? '');
        $map[$key]['fixedQuantity'] = (int) ($out['fixed_by_device'][$code] ?? $out['fixed_by_device'][$id] ?? 0);
        $map[$key]['borrowedQuantity'] = (int) ($out['normal_by_device'][$code] ?? $out['normal_by_device'][$id] ?? 0)
            + (int) ($out['reserved_by_device'][$code] ?? $out['reserved_by_device'][$id] ?? 0);
    }

    return $map;
}

function seb_map_kho_row_to_device(array $row, array $categoryMap = [])
{
    require_once __DIR__ . '/category_helper.php';
    $categoryInfo = seb_resolve_category_display($row, $categoryMap);

    $status = seb_normalize_device_status($row['TinhTrang'] ?? $row['TrangThai'] ?? '');
    $rawId = trim((string) ($row['IDThietBi'] ?? $row['ID'] ?? ''));
    $rawCode = trim((string) ($row['MaThietBi'] ?? $row['IDThietBi'] ?? $row['ID'] ?? ''));

    return [
        'id' => $rawId !== '' ? $rawId : $rawCode,
        'code' => $rawCode !== '' ? $rawCode : $rawId,
        'name' => (string) ($row['TenThietBi'] ?? $row['Ten'] ?? 'Thiết bị'),
        'category' => (string) ($categoryInfo['name'] ?? ''),
        'subject' => 'Chung',
        'status' => $status['code'],
        'statusLabel' => $status['label'],
        'quantity' => (int) ($row['SoLuong'] ?? $row['SoLuongTon'] ?? 0),
        'description' => (string) ($row['MoTa'] ?? $row['ThongTin'] ?? $row['GhiChu'] ?? ''),
        'image' => seb_resolve_device_image($row['HinhAnh'] ?? $row['Anh'] ?? ''),
    ];
}

function seb_personal_device_exists($conn, $taiKhoan, $maThietBi)
{
    $deviceColumn = seb_resolve_kho_ca_nhan_device_column($conn);
    if (empty($deviceColumn['ok'])) {
        return false;
    }

    $stmt = sqlsrv_query(
        $conn,
        'SELECT 1 FROM KhoCaNhan WHERE TaiKhoan = ? AND [' . str_replace(']', ']]', $deviceColumn['column']) . '] = ?',
        [$taiKhoan, $maThietBi]
    );

    return $stmt && sqlsrv_fetch_array($stmt, SQLSRV_FETCH_ASSOC);
}

/** Danh sách thiết bị kho cá nhân qua sp_XemKhoCaNhan */
function seb_fetch_personal_devices($conn, $taiKhoan)
{
    $devicesMap = seb_fetch_devices_map($conn);
    $items = [];

    $stmt = sqlsrv_query($conn, 'EXEC sp_XemKhoCaNhan ?', [$taiKhoan]);
    if (!$stmt) {
        return $items;
    }

    while ($row = sqlsrv_fetch_array($stmt, SQLSRV_FETCH_ASSOC)) {
        $ma = (string) ($row['IDThietBi'] ?? $row['MaThietBi'] ?? $row['ID'] ?? '');
        if ($ma === '') {
            continue;
        }

        if (isset($devicesMap[$ma])) {
            $items[] = $devicesMap[$ma];
            continue;
        }

        // Nếu $ma không còn trong devicesMap (vd: thiết bị đã thanh lý — bị loại khỏi map),
        // bỏ thủ tục fallback tay để không khiến thiết bị thanh lý lại hiện trong kho cá nhân.
        $inactiveCheck = @sqlsrv_query($conn, 'SELECT 1 FROM Kho WHERE MaThietBi = ? AND IDActive = 1', [$ma]);
        if ($inactiveCheck && sqlsrv_fetch_array($inactiveCheck, SQLSRV_FETCH_ASSOC)) {
            continue;
        }

        $status = seb_normalize_device_status($row['TinhTrang'] ?? '');
        $items[] = [
            'id' => $ma,
            'name' => (string) ($row['TenThietBi'] ?? 'Thiết bị'),
            'category' => '',
            'subject' => 'Chung',
            'status' => $status['code'],
            'statusLabel' => $status['label'],
            'quantity' => 0,
            'description' => '',
            'image' => seb_resolve_device_image($row['HinhAnh'] ?? ''),
        ];
    }

    return $items;
}

/** Gọi sp_MuonThietBi — ghi PhieuMuon, trừ Kho, thông báo admin */
function seb_exec_muon_thiet_bi($conn, $taiKhoan, $maThietBi, $tenThietBi, $soLuong, $hanTra = null)
{
    $soPhieuMuon = 'PM-' . date('YmdHis') . '-' . substr((string) mt_rand(1000, 9999), -4);
    if ($hanTra === null) {
        $hanTra = date('Y-m-d', strtotime('+7 days'));
    }

    $params = [$soPhieuMuon, $tenThietBi, $maThietBi, $taiKhoan, (int) $soLuong, $hanTra];
    $stmt = sqlsrv_query($conn, '{CALL sp_MuonThietBi(?, ?, ?, ?, ?, ?)}', $params);

    if ($stmt === false) {
        return ['ok' => false, 'error' => seb_sql_error_message('Không mượn được thiết bị.')];
    }

    $deviceColumn = seb_resolve_kho_ca_nhan_device_column($conn);
    if (!empty($deviceColumn['ok'])) {
        sqlsrv_query($conn, 'DELETE FROM KhoCaNhan WHERE TaiKhoan = ? AND [' . str_replace(']', ']]', $deviceColumn['column']) . '] = ?', [$taiKhoan, $maThietBi]);
    }

    return ['ok' => true, 'soPhieuMuon' => $soPhieuMuon];
}

/** Tạo yêu cầu mượn (pending) — không trừ kho, chờ admin duyệt */
function seb_create_borrow_request($conn, $taiKhoan, $deviceId, $deviceCode, $tenThietBi, $soLuong, $hanTra = null)
{
    $soPhieuMuon = 'PM-' . date('YmdHis') . '-' . substr((string) mt_rand(1000, 9999), -4);
    if ($hanTra === null) {
        $hanTra = date('Y-m-d', strtotime('+7 days'));
    }

    $statusColumn = seb_resolve_phieu_muon_status_column($conn);
    $textStatusColumn = seb_resolve_phieu_muon_text_status_column($conn);
    $deviceIdColumn = seb_resolve_column_by_candidates(
        $conn,
        'PhieuMuon',
        ['IDThietBi', 'MaThietBi', 'ThietBiID', 'DeviceID', 'ID'],
        ['int', 'bigint', 'smallint', 'tinyint', 'numeric', 'decimal'],
        true,
        true // strict: tránh nhặt SoLuong làm device-id column
    );
    $deviceCodeColumn = seb_resolve_column_by_candidates(
        $conn,
        'PhieuMuon',
        ['MaThietBi'],
        ['nvarchar', 'varchar', 'nchar', 'char']
    );
    $statusColSql = '';
    $deviceColumnsSql = [];
    $params = [];

    if (empty($deviceIdColumn['ok']) && empty($deviceCodeColumn['ok'])) {
        return ['ok' => false, 'error' => 'Không tìm thấy cột thiết bị hợp lệ trong PhieuMuon.'];
    }

    if (!empty($deviceIdColumn['ok'])) {
        $deviceColumnsSql[] = '[' . str_replace(']', ']]', $deviceIdColumn['column']) . ']';
    }

    if (!empty($deviceCodeColumn['ok'])) {
        $deviceColumnsSql[] = '[' . str_replace(']', ']]', $deviceCodeColumn['column']) . ']';
    }

    if (!empty($statusColumn['ok'])) {
        $pendingStatus = seb_resolve_borrow_status_id($conn, 'pending');
        if (empty($pendingStatus['ok'])) {
            return ['ok' => false, 'error' => $pendingStatus['error'] ?? 'Không xác định được trạng thái chờ duyệt.'];
        }

        $pendingLabel = seb_resolve_borrow_status_label($conn, 'pending');

        $statusColSql = '[' . str_replace(']', ']]', $statusColumn['column']) . ']';
        $sqlColumns = ['SoPhieuMuon', 'TenThietBi'];
        $sqlValues = ['?', '?'];
        $params = [$soPhieuMuon, $tenThietBi];

        if (!empty($deviceIdColumn['ok'])) {
            $sqlColumns[] = '[' . str_replace(']', ']]', $deviceIdColumn['column']) . ']';
            $sqlValues[] = '?';
            $params[] = $deviceId;
        }

        if (!empty($deviceCodeColumn['ok'])) {
            $sqlColumns[] = '[' . str_replace(']', ']]', $deviceCodeColumn['column']) . ']';
            $sqlValues[] = '?';
            $params[] = $deviceCode;
        }

        $sqlColumns[] = 'TaiKhoan';
        $sqlColumns[] = 'SoLuong';
        $sqlColumns[] = 'NgayMuon';
        $sqlColumns[] = 'HanTra';
        $sqlColumns[] = $statusColSql;
        $sqlValues[] = '?';
        $sqlValues[] = '?';
        $sqlValues[] = 'GETDATE()';
        $sqlValues[] = '?';
        $sqlValues[] = '?';
        $params[] = $taiKhoan;
        $params[] = (int) $soLuong;
        $params[] = $hanTra;
        $params[] = (int) $pendingStatus['id'];

        $textSameAsStatus = !empty($textStatusColumn['ok']) && strtolower(trim((string) ($textStatusColumn['column'] ?? ''))) === strtolower(trim((string) ($statusColumn['column'] ?? '')));
        if (!empty($textStatusColumn['ok']) && !$textSameAsStatus) {
            $sqlColumns[] = '[' . str_replace(']', ']]', $textStatusColumn['column']) . ']';
            $sqlValues[] = '?';
            $params[] = $pendingLabel;
        }

        $sql = 'INSERT INTO PhieuMuon (' . implode(', ', $sqlColumns) . ') VALUES (' . implode(', ', $sqlValues) . ')';
    } else {
        // No numeric status-id column available. Try to fallback to textual column 'TinhTrangMuon' if present.
        $columns = seb_get_table_columns_info($conn, 'PhieuMuon');
        $textColKey = '';
        foreach ($columns as $k => $cinfo) {
            if (in_array(strtolower($cinfo['name']), ['tinhtrangmuon', 'tinhtrang', 'trangthai'], true) && in_array($cinfo['type'], ['nvarchar', 'varchar', 'nchar', 'char', 'text', 'ntext'], true)) {
                $textColKey = $cinfo['name'];
                break;
            }
        }

        if ($textColKey === '') {
            return ['ok' => false, 'error' => $statusColumn['error'] ?? 'Thiếu cột trạng thái hợp lệ trong PhieuMuon.'];
        }

        $pendingLabel = seb_resolve_borrow_status_label($conn, 'pending');
        $statusColSql = '[' . str_replace(']', ']]', $textColKey) . ']';
        $sqlColumns = ['SoPhieuMuon', 'TenThietBi'];
        $sqlValues = ['?', '?'];
        $params = [$soPhieuMuon, $tenThietBi];

        if (!empty($deviceIdColumn['ok'])) {
            $sqlColumns[] = '[' . str_replace(']', ']]', $deviceIdColumn['column']) . ']';
            $sqlValues[] = '?';
            $params[] = $deviceId;
        }

        if (!empty($deviceCodeColumn['ok'])) {
            $sqlColumns[] = '[' . str_replace(']', ']]', $deviceCodeColumn['column']) . ']';
            $sqlValues[] = '?';
            $params[] = $deviceCode;
        }

        $sqlColumns[] = 'TaiKhoan';
        $sqlColumns[] = 'SoLuong';
        $sqlColumns[] = 'NgayMuon';
        $sqlColumns[] = 'HanTra';
        $sqlColumns[] = $statusColSql;
        $sqlValues[] = '?';
        $sqlValues[] = '?';
        $sqlValues[] = 'GETDATE()';
        $sqlValues[] = '?';
        $sqlValues[] = '?';
        $params[] = $taiKhoan;
        $params[] = (int) $soLuong;
        $params[] = $hanTra;
        $params[] = $pendingLabel;

        // Me защит tránh duplicate cột text-status (đã thêm qua $statusColSql/$textColKey ở trên).
        $textSameAdded = !empty($textStatusColumn['ok']) && strtolower(trim((string) ($textStatusColumn['column'] ?? ''))) === strtolower(trim((string) $textColKey));
        if (!empty($textStatusColumn['ok']) && !$textSameAdded) {
            $sqlColumns[] = '[' . str_replace(']', ']]', $textStatusColumn['column']) . ']';
            $sqlValues[] = '?';
            $params[] = $pendingLabel;
        }

        $sql = 'INSERT INTO PhieuMuon (' . implode(', ', $sqlColumns) . ') VALUES (' . implode(', ', $sqlValues) . ')';
    }

    // Log the INSERT SQL and parameters for debugging borrow failures
    $debugLog = __DIR__ . '/../logs/borrow_debug.txt';
    $logEntry = date('c') . "\tINSERT_PHIEUMUON\tSQL=" . str_replace("\n", ' ', $sql) . "\tPARAMS=" . json_encode($params, JSON_UNESCAPED_UNICODE) . "\n";
    @file_put_contents($debugLog, $logEntry, FILE_APPEND | LOCK_EX);

    $stmt = sqlsrv_query($conn, $sql, $params);
    if ($stmt === false) {
        $errMsg = seb_sql_error_message('Không tạo được yêu cầu mượn.');
        $errLog = date('c') . "\tINSERT_FAILED\tuser=" . (string)$taiKhoan . "\tmsg=" . str_replace("\n", ' ', $errMsg) . "\n";
        @file_put_contents($debugLog, $errLog, FILE_APPEND | LOCK_EX);

        return ['ok' => false, 'error' => $errMsg];
    }

    return ['ok' => true, 'soPhieuMuon' => $soPhieuMuon];
}

/** Gọi sp_ThemKhoCaNhan */
function seb_exec_them_kho_ca_nhan($conn, $taiKhoan, $maThietBi)
{
    if (seb_personal_device_exists($conn, $taiKhoan, $maThietBi)) {
        return ['ok' => true, 'duplicate' => true];
    }

    $stmt = sqlsrv_query($conn, 'EXEC sp_ThemKhoCaNhan ?, ?', [$taiKhoan, $maThietBi]);
    if ($stmt === false) {
        return ['ok' => false, 'error' => seb_sql_error_message('Không thêm được vào kho cá nhân.')];
    }

    return ['ok' => true, 'duplicate' => false];
}

/** Lịch sử mượn từ bảng PhieuMuon */
function seb_is_kho_maintenance_status($value)
{
    $text = mb_strtolower(trim((string) $value), 'UTF-8');
    if ($text === '') {
        return false;
    }

    return strpos($text, 'bảo trì') !== false
        || strpos($text, 'bao tri') !== false
        || strpos($text, 'hỏng') !== false
        || strpos($text, 'hong') !== false
        || strpos($text, 'hết hàng') !== false
        || strpos($text, 'het hang') !== false;
}

/**
 * Ảnh thiết bị cho trang chủ — ưu tiên cột Kho.HinhAnh, sau đó file theo MaThietBi.
 */
function seb_resolve_index_equipment_image($maThietBi, $hinhAnh = null)
{
    $hinhAnh = trim((string) $hinhAnh);
    if ($hinhAnh !== '') {
        if (preg_match('/^(https?:\/\/|\/|\.\.\/|\.\/)/i', $hinhAnh)) {
            return $hinhAnh;
        }

        return 'Images/devices/' . ltrim(str_replace('\\', '/', $hinhAnh), '/');
    }

    $code = trim((string) $maThietBi);
    if ($code === '') {
        return '';
    }

    $baseDir = dirname(__DIR__) . '/Images/devices/';
    $extensions = ['jpg', 'jpeg', 'png', 'webp', 'gif'];

    foreach ($extensions as $ext) {
        $path = $baseDir . $code . '.' . $ext;
        if (is_file($path)) {
            return 'Images/devices/' . $code . '.' . $ext;
        }
    }

    return '';
}

/**
 * Đếm phiếu mượn theo trạng thái chuẩn (dùng cột chữ TinhTrangMuon).
 * Trả về ['pending' => ['rows' => n, 'quantity' => q], ...] hoặc null nếu không đọc được.
 */
function seb_count_phieu_muon_by_status($conn, $scope = 'all')
{
    $textInfo = seb_resolve_phieu_muon_text_status_column($conn);
    if (empty($textInfo['ok'])) {
        return null;
    }
    $col = '[' . str_replace(']', ']]', $textInfo['column']) . ']';
    // $scope: 'all' | 'normal' (bỏ phiếu cố định) | 'fixed' (chỉ phiếu cố định)
    $where = $scope === 'all' ? '' : (' WHERE ' . seb_sql_loai_phieu_filter($conn, $scope === 'fixed'));
    $stmt = @sqlsrv_query($conn, "SELECT {$col} AS TrangThai, COUNT(*) AS SoDong, ISNULL(SUM(CAST(SoLuong AS INT)), 0) AS SoLuong FROM PhieuMuon{$where} GROUP BY {$col}");
    if ($stmt === false) {
        return null;
    }

    $result = [];
    foreach (array_keys(seb_borrow_status_labels()) as $key) {
        $result[$key] = ['rows' => 0, 'quantity' => 0];
    }
    while ($row = sqlsrv_fetch_array($stmt, SQLSRV_FETCH_ASSOC)) {
        $key = seb_borrow_status_canonical($row['TrangThai'] ?? '');
        if ($key === '') {
            $key = trim((string) ($row['TrangThai'] ?? '')) === '' ? 'pending' : '';
        }
        if ($key === '') {
            continue;
        }
        $result[$key]['rows'] += (int) ($row['SoDong'] ?? 0);
        $result[$key]['quantity'] += (int) ($row['SoLuong'] ?? 0);
    }

    return $result;
}

/** Thống kê panel trang chủ — đọc trực tiếp bảng Kho (sp_XemKho) + PhieuMuon. */
function seb_load_index_dashboard_stats($conn)
{
    $stats = [
        'total_devices' => 0,
        'ready_devices' => 0,
        'maintenance_devices' => 0,
        'borrowed_devices' => 0,
        'pending_requests' => 0,
        'total_users' => 0,
        'fixed_devices' => 0,
    ];

    if (empty($conn) || !function_exists('sqlsrv_query')) {
        return $stats;
    }

    $normalOnly = seb_sql_loai_phieu_filter($conn, false);

    $khoSql = "SELECT
            ISNULL(SUM(CAST(SoLuong AS INT)), 0) AS TongTonKho,
            ISNULL(SUM(CASE WHEN TinhTrang = N'Sẵn sàng' THEN CAST(SoLuong AS INT) ELSE 0 END), 0) AS SanSang,
            ISNULL(SUM(CASE WHEN TinhTrang LIKE N'%bảo trì%' THEN CAST(SoLuong AS INT) ELSE 0 END), 0) AS BaoTri
        FROM Kho";

    $khoStmt = sqlsrv_query($conn, $khoSql);
    if ($khoStmt && ($khoRow = sqlsrv_fetch_array($khoStmt, SQLSRV_FETCH_ASSOC))) {
        $stats['total_devices'] = (int) ($khoRow['TongTonKho'] ?? 0);
        $stats['ready_devices'] = (int) ($khoRow['SanSang'] ?? 0);
        $stats['maintenance_devices'] = (int) ($khoRow['BaoTri'] ?? 0);
    } else {
        $fallbackStmt = sqlsrv_query($conn, 'EXEC sp_XemKho');
        if ($fallbackStmt) {
            while ($row = sqlsrv_fetch_array($fallbackStmt, SQLSRV_FETCH_ASSOC)) {
                $qty = max(0, (int) ($row['SoLuong'] ?? 0));
                $status = trim((string) ($row['TinhTrang'] ?? ''));
                $stats['total_devices'] += $qty;

                // Trang quản trị lưu "Đang bảo trì"; dữ liệu cũ có thể là "Bảo trì" → so khớp theo cụm từ
                if (seb_is_kho_maintenance_status($status)) {
                    $stats['maintenance_devices'] += $qty;
                } elseif ($status === 'Sẵn sàng') {
                    $stats['ready_devices'] += $qty;
                }
            }
        }
    }

    // Ưu tiên cột chữ TinhTrangMuon (cột được thao tác duyệt ghi). Chỉ dùng cột số khi không có cột chữ.
    $statusInfo = seb_resolve_phieu_muon_text_status_column($conn);
    if (!empty($statusInfo['ok'])) {
        $statusInfo = ['ok' => false];
    } else {
        $statusInfo = seb_resolve_phieu_muon_status_column($conn);
    }
    $approvedStatus = seb_resolve_borrow_status_id($conn, 'approved');
    if (!empty($statusInfo['ok']) && !empty($approvedStatus['ok'])) {
        $statusCol = '[' . str_replace(']', ']]', $statusInfo['column']) . ']';
        $borrowSql = "SELECT ISNULL(SUM(CAST(SoLuong AS INT)), 0) AS borrowed_qty
                      FROM PhieuMuon
                      WHERE {$statusCol} = ? AND {$normalOnly}";
        $borrowStmt = sqlsrv_query($conn, $borrowSql, [(int) $approvedStatus['id']]);
        if ($borrowStmt && ($borrowRow = sqlsrv_fetch_array($borrowStmt, SQLSRV_FETCH_ASSOC))) {
            $stats['borrowed_devices'] = (int) ($borrowRow['borrowed_qty'] ?? 0);
        }
    }

    // Schema thực tế lưu trạng thái ở cột chữ TinhTrangMuon → đếm theo nhãn chuẩn.
    $textCounts = null;
    if (empty($statusInfo['ok'])) {
        $textCounts = seb_count_phieu_muon_by_status($conn, 'normal');
        if ($textCounts !== null) {
            $stats['borrowed_devices'] = (int) $textCounts['approved']['quantity'];
            $stats['pending_requests'] = (int) $textCounts['pending']['rows'];
        }
    }

    if ($stats['borrowed_devices'] === 0 && $textCounts === null) {
        $overviewStmt = sqlsrv_query($conn, 'EXEC sp_ThongKeTongQuan');
        if ($overviewStmt && ($overview = sqlsrv_fetch_array($overviewStmt, SQLSRV_FETCH_ASSOC))) {
            $stats['borrowed_devices'] = (int) ($overview['DangMuon'] ?? 0);
        }
    }

    $pendingStatus = seb_resolve_borrow_status_id($conn, 'pending');
    if (!empty($statusInfo['ok']) && !empty($pendingStatus['ok'])) {
        $statusCol = '[' . str_replace(']', ']]', $statusInfo['column']) . ']';
        $pendSql = "SELECT COUNT(*) AS pending_count
                    FROM PhieuMuon
                    WHERE {$statusCol} = ? AND {$normalOnly}";
        $pendStmt = sqlsrv_query($conn, $pendSql, [(int) $pendingStatus['id']]);
        if ($pendStmt && ($pendRow = sqlsrv_fetch_array($pendStmt, SQLSRV_FETCH_ASSOC))) {
            $stats['pending_requests'] = (int) ($pendRow['pending_count'] ?? 0);
        }
    }

    $userSql = "SELECT COUNT(*) AS Total FROM TaiKhoan";
    $userStmt = @sqlsrv_query($conn, $userSql);
    if ($userStmt && ($uRow = sqlsrv_fetch_array($userStmt, SQLSRV_FETCH_ASSOC))) {
        $stats['total_users'] = (int) ($uRow['Total'] ?? 0);
    }

    // Kho.SoLuong chỉ là số còn trong kho. Tổng thiết bị = trong kho + đang ở ngoài kho
    // (phiếu thường đang mượn + phiếu cố định đã giao + phiếu chờ duyệt đang giữ hàng) để kiểm kê luôn đủ.
    $out = seb_sum_out_of_stock($conn);
    $stats['fixed_devices'] = (int) $out['fixed'];
    $stats['pending_devices'] = (int) $out['reserved'];
    $stats['total_devices'] += (int) $out['normal'] + (int) $out['fixed'] + (int) $out['reserved'];

    if ($stats['ready_devices'] === 0 && $stats['total_devices'] > 0) {
        $stats['ready_devices'] = max(0, $stats['total_devices'] - $stats['borrowed_devices'] - $stats['maintenance_devices'] - $stats['fixed_devices']);
    }

    return $stats;
}

/**
 * Phiếu mượn gần đây — PhieuMuon join Kho, sắp xếp theo NgayMuon (mọi trạng thái).
 */
function seb_fetch_recent_phieu_muon($conn, $limit = 9)
{
    $items = [];
    if (empty($conn) || !function_exists('sqlsrv_query')) {
        return $items;
    }

    $limit = max(1, (int) $limit);
    $statusReadCol = seb_phieu_muon_status_read_column($conn);
    $statusSelect = $statusReadCol !== ''
        ? ('pm.[' . str_replace(']', ']]', $statusReadCol) . '] AS TinhTrangMuon')
        : "N'' AS TinhTrangMuon";
    $sql = "SELECT TOP ($limit)
                pm.SoPhieuMuon,
                pm.MaThietBi,
                pm.TenThietBi AS TenThietBiPhieu,
                pm.SoLuong,
                pm.NgayMuon,
                {$statusSelect},
                pm.TaiKhoan,
                k.TenThietBi AS TenThietBiKho,
                k.HinhAnh,
                k.TinhTrang AS TinhTrangKho,
                k.SoLuong AS SoLuongKho
            FROM PhieuMuon pm
            LEFT JOIN Kho k ON k.MaThietBi = pm.MaThietBi
            WHERE " . seb_sql_loai_phieu_filter($conn, false, 'pm') . "
            ORDER BY pm.NgayMuon DESC, pm.SoPhieuMuon DESC";

    $stmt = sqlsrv_query($conn, $sql);
    if (!$stmt) {
        return $items;
    }

    while ($row = sqlsrv_fetch_array($stmt, SQLSRV_FETCH_ASSOC)) {
        $ma = (string) ($row['MaThietBi'] ?? '');
        $tenKho = trim((string) ($row['TenThietBiKho'] ?? ''));
        $tenPhieu = trim((string) ($row['TenThietBiPhieu'] ?? ''));
        $ten = $tenKho !== '' ? $tenKho : $tenPhieu;

        $items[] = [
            'soPhieuMuon' => (string) ($row['SoPhieuMuon'] ?? ''),
            'id' => $ma,
            'name' => $ten !== '' ? $ten : 'Thiết bị',
            'quantity' => max(1, (int) ($row['SoLuong'] ?? 1)),
            'username' => (string) ($row['TaiKhoan'] ?? ''),
            'borrowStatus' => seb_resolve_borrow_status_label($conn, $row['TinhTrangMuon'] ?? ''),
            'khoStatus' => trim((string) ($row['TinhTrangKho'] ?? '')),
            'khoQuantity' => (int) ($row['SoLuongKho'] ?? 0),
            'ngayMuon' => $row['NgayMuon'] ?? null,
            'image' => seb_resolve_index_equipment_image($ma, $row['HinhAnh'] ?? ''),
        ];
    }

    return $items;
}

function seb_fetch_phieu_muon_by_user($conn, $taiKhoan)
{
    $statusReadCol = seb_phieu_muon_status_read_column($conn);
    $statusSelect = $statusReadCol !== ''
        ? ('[' . str_replace(']', ']]', $statusReadCol) . '] AS TinhTrangMuon')
        : "N'' AS TinhTrangMuon";
    $loaiSelect = seb_phieu_muon_has_loai_phieu($conn) ? ", ISNULL(LoaiPhieu, N'Thường') AS LoaiPhieu" : ", N'Thường' AS LoaiPhieu";
    $sql = 'SELECT SoPhieuMuon, TenThietBi, MaThietBi, SoLuong, NgayMuon, HanTra, ' . $statusSelect . $loaiSelect . '
            FROM PhieuMuon
            WHERE TaiKhoan = ?
            ORDER BY NgayMuon DESC';
    $stmt = sqlsrv_query($conn, $sql, [$taiKhoan]);
    $items = [];
    $devicesMap = seb_fetch_devices_map($conn);

    if (!$stmt) {
        return $items;
    }

    while ($row = sqlsrv_fetch_array($stmt, SQLSRV_FETCH_ASSOC)) {
        $ma = (string) ($row['MaThietBi'] ?? '');
        $base = $devicesMap[$ma] ?? [
            'id' => $ma,
            'name' => (string) ($row['TenThietBi'] ?? $ma),
            'category' => '',
            'subject' => 'Chung',
            'status' => 'available',
            'statusLabel' => '',
            'quantity' => (int) ($row['SoLuong'] ?? 1),
            'description' => '',
            'image' => '',
        ];

        $items[] = array_merge($base, [
            'borrowId' => (string) ($row['SoPhieuMuon'] ?? ''),
            'borrowDate' => seb_datetime_iso($row['NgayMuon'] ?? null),
            'borrowStatus' => seb_resolve_borrow_status_label($conn, $row['TinhTrangMuon'] ?? ''),
            'hanTra' => seb_datetime_iso($row['HanTra'] ?? null),
            'soLuong' => (int) ($row['SoLuong'] ?? 1),
            // Phiếu cố định: admin giao dài hạn, không nhắc trả / không tính quá hạn
            'isFixed' => seb_is_fixed_loai($row['LoaiPhieu'] ?? ''),
            'loaiPhieu' => seb_is_fixed_loai($row['LoaiPhieu'] ?? '') ? seb_fixed_label() : 'Thường',
        ]);
    }

    return $items;
}

/**
 * Xác định tên cột thực tế của bảng AdminNotifications (hỗ trợ cả schema tiếng Việt
 * MaThongBao/LoaiThongBao/TieuDe/LoiNhan/ThoiGianTao/TrangThai lẫn schema tiếng Anh).
 */
function seb_admin_notifications_schema($conn)
{
    $columns = seb_get_table_columns_info($conn, 'AdminNotifications');
    $pick = static function (array $candidates, string $fallback) use ($columns) {
        foreach ($candidates as $cand) {
            $lower = strtolower($cand);
            if (isset($columns[$lower])) {
                return $columns[$lower]['name'] ?? $cand;
            }
        }
        return $fallback;
    };

    return [
        'columns' => $columns,
        'id' => $pick(['MaThongBao', 'NotificationID', 'ID'], 'MaThongBao'),
        'type' => $pick(['LoaiThongBao', 'Type'], 'LoaiThongBao'),
        'title' => $pick(['TieuDe', 'Title'], 'TieuDe'),
        'message' => $pick(['LoiNhan', 'Message'], 'LoiNhan'),
        'link' => $pick(['Link'], 'Link'),
        'created' => $pick(['ThoiGianTao', 'CreatedAt'], 'ThoiGianTao'),
        'is_read' => $pick(['TrangThai', 'IsRead'], 'TrangThai'),
    ];
}

function seb_count_unread_admin_reports($conn)
{
    if (empty($conn) || !function_exists('sqlsrv_query')) {
        return 0;
    }
    $sc = seb_admin_notifications_schema($conn);
    if (empty($sc['columns'])) {
        return 0;
    }
    $typeCol = '[' . str_replace(']', ']]', $sc['type']) . ']';
    $readCol = '[' . str_replace(']', ']]', $sc['is_read']) . ']';
    $stmt = @sqlsrv_query(
        $conn,
        "SELECT COUNT(*) AS c FROM AdminNotifications WHERE LOWER(LTRIM(RTRIM(CAST({$typeCol} AS NVARCHAR(50))))) IN (N'damage', N'bug') AND ISNULL(CAST({$readCol} AS INT), 0) = 0"
    );
    if ($stmt && ($row = sqlsrv_fetch_array($stmt, SQLSRV_FETCH_ASSOC))) {
        return (int) ($row['c'] ?? 0);
    }
    return 0;
}

/**
 * Ghi một thông báo quản trị (báo hỏng / báo lỗi) vào AdminNotifications.
 * Hỗ trợ tự nhận diện cột tiếng Việt hoặc tiếng Anh; ghi kèm NguoiGui / MaThietBi nếu tồn tại.
 */
function seb_insert_admin_report($conn, $type, $title, $message, $reporter = null, $maThietBi = null)
{
    if (empty($conn) || !function_exists('sqlsrv_query')) {
        return false;
    }

    $sc = seb_admin_notifications_schema($conn);
    $columns = $sc['columns'];
    $sqlCols = [
        '[' . str_replace(']', ']]', $sc['type']) . ']',
        '[' . str_replace(']', ']]', $sc['title']) . ']',
        '[' . str_replace(']', ']]', $sc['message']) . ']',
        '[' . str_replace(']', ']]', $sc['link']) . ']',
        '[' . str_replace(']', ']]', $sc['created']) . ']',
        '[' . str_replace(']', ']]', $sc['is_read']) . ']',
    ];
    $sqlVals = ['?', '?', '?', "'admin_bao_cao.php'", 'GETDATE()', '0'];
    $params = [(string) $type, (string) $title, (string) $message];

    $reporter = trim((string) $reporter);
    if ($reporter !== '' && isset($columns['nguoigui'])) {
        $exists = @sqlsrv_query($conn, 'SELECT 1 FROM TaiKhoan WHERE TaiKhoan = ?', [$reporter]);
        if ($exists && sqlsrv_fetch_array($exists, SQLSRV_FETCH_ASSOC)) {
            $sqlCols[] = '[NguoiGui]';
            $sqlVals[] = '?';
            $params[] = $reporter;
        }
    }

    $maThietBi = trim((string) $maThietBi);
    if ($maThietBi !== '' && isset($columns['mathietbi'])) {
        $exists = @sqlsrv_query($conn, 'SELECT 1 FROM Kho WHERE MaThietBi = ?', [$maThietBi]);
        if ($exists && sqlsrv_fetch_array($exists, SQLSRV_FETCH_ASSOC)) {
            $sqlCols[] = '[MaThietBi]';
            $sqlVals[] = '?';
            $params[] = $maThietBi;
        }
    }

    $sql = 'INSERT INTO AdminNotifications (' . implode(', ', $sqlCols) . ') VALUES (' . implode(', ', $sqlVals) . ')';
    $ok = @sqlsrv_query($conn, $sql, $params) !== false;

    // Đồng bộ sang bảng ThongBaoAdmin (nếu có) để trang Tổng quan quản trị cũng hiện thông báo mới nhất
    if ($ok && !empty(seb_get_table_columns_info($conn, 'ThongBaoAdmin'))) {
        @sqlsrv_query(
            $conn,
            "INSERT INTO ThongBaoAdmin (LoaiThongBao, TieuDe, LoiNhan, Link) VALUES (?, ?, ?, ?)",
            [(string) $type, (string) $title, (string) $message, 'admin_bao_cao.php']
        );
    }

    return $ok;
}

/* ======================================================================
 * PHIẾU MƯỢN CỐ ĐỊNH (cột PhieuMuon.LoaiPhieu = N'Cố định')
 * Admin giao thiết bị cho giáo viên dùng dài hạn (thường cả năm học).
 * Phiếu cố định vẫn trừ kho như phiếu thường, nhưng KHÔNG tính vào số liệu mượn – trả
 * (đang mượn, chờ duyệt, quá hạn, top mượn nhiều, nhắc trả). Tổng thiết bị vẫn đếm đủ.
 * Khi chưa chạy sql/2026_12_phieu_muon_co_dinh.sql, mọi phiếu được coi là phiếu thường.
 * ==================================================================== */

function seb_fixed_label()
{
    return 'Cố định';
}

function seb_phieu_muon_has_loai_phieu($conn)
{
    $cols = seb_get_table_columns_info($conn, 'PhieuMuon');
    return isset($cols['loaiphieu']);
}

/** Giá trị LoaiPhieu có phải "Cố định" không (chấp nhận cả cách ghi không dấu). */
function seb_is_fixed_loai($value)
{
    $text = seb_normalize_text($value);
    return $text === 'cố định' || $text === 'co dinh' || $text === 'fixed';
}

/**
 * Điều kiện SQL theo loại phiếu: $fixed = false → chỉ phiếu thường, true → chỉ phiếu cố định.
 * $alias: bí danh bảng PhieuMuon trong câu truy vấn (vd 'pm'), để trống nếu không có.
 */
function seb_sql_loai_phieu_filter($conn, $fixed = false, $alias = '')
{
    if (!seb_phieu_muon_has_loai_phieu($conn)) {
        return $fixed ? '1 = 0' : '1 = 1';
    }
    $col = ($alias !== '' ? $alias . '.' : '') . '[LoaiPhieu]';
    return $fixed
        ? "ISNULL({$col}, N'Thường') = N'Cố định'"
        : "ISNULL({$col}, N'Thường') <> N'Cố định'";
}

/** Cột trạng thái của PhieuMuon để đọc: ưu tiên cột chữ TinhTrangMuon, sau đó cột số. '' nếu không có. */
function seb_phieu_muon_status_read_column($conn)
{
    $info = seb_resolve_phieu_muon_text_status_column($conn);
    if (empty($info['ok'])) {
        $info = seb_resolve_phieu_muon_status_column($conn);
    }
    return !empty($info['ok']) ? (string) $info['column'] : '';
}

/**
 * Ngày kết thúc năm học gần nhất tính từ $fromDate (mặc định hôm nay), dạng Y-m-d.
 * Cấu hình bằng biến môi trường SEB_SCHOOL_YEAR_END=MM-DD (mặc định 05-31).
 */
function seb_school_year_end($fromDate = null)
{
    $md = trim((string) getenv('SEB_SCHOOL_YEAR_END'));
    if (!preg_match('/^(\d{2})-(\d{2})$/', $md, $m) || !checkdate((int) $m[1], (int) $m[2], 2001)) {
        $m = [null, '05', '31'];
    }
    $from = $fromDate === null ? time() : (is_numeric($fromDate) ? (int) $fromDate : strtotime((string) $fromDate));
    if ($from === false) {
        $from = time();
    }
    $year = (int) date('Y', $from);
    $candidate = sprintf('%04d-%s-%s', $year, $m[1], $m[2]);
    if (strtotime($candidate . ' 23:59:59') < $from) {
        $candidate = sprintf('%04d-%s-%s', $year + 1, $m[1], $m[2]);
    }
    return $candidate;
}

/**
 * Số lượng thiết bị đang ở ngoài kho (phiếu Đã duyệt, chưa trả), tách phiếu thường và cố định.
 * @return array{normal:int, fixed:int, fixed_by_device: array<string,int>, normal_by_device: array<string,int>}
 */
function seb_sum_out_of_stock($conn)
{
    // reserved = phiếu "Chờ duyệt" đã trừ kho ngay khi gửi yêu cầu (cột DaTruKho = 1)
    $result = ['normal' => 0, 'fixed' => 0, 'reserved' => 0, 'fixed_by_device' => [], 'normal_by_device' => [], 'reserved_by_device' => []];
    if (empty($conn) || !function_exists('sqlsrv_query')) {
        return $result;
    }
    $statusCol = seb_phieu_muon_status_read_column($conn);
    if ($statusCol === '') {
        return $result;
    }
    $statusSql = '[' . str_replace(']', ']]', $statusCol) . ']';
    $loaiSql = seb_phieu_muon_has_loai_phieu($conn) ? "ISNULL([LoaiPhieu], N'Thường')" : "N'Thường'";
    $flagSql = seb_phieu_muon_has_da_tru_kho($conn) ? 'CAST(ISNULL([DaTruKho], 0) AS INT)' : '0';
    $stmt = @sqlsrv_query(
        $conn,
        "SELECT MaThietBi, {$statusSql} AS TrangThai, {$loaiSql} AS LoaiPhieu, {$flagSql} AS DaTruKho, ISNULL(SUM(CAST(SoLuong AS INT)), 0) AS SoLuong
         FROM PhieuMuon
         GROUP BY MaThietBi, {$statusSql}, {$loaiSql}, {$flagSql}"
    );
    if ($stmt === false) {
        return $result;
    }
    while ($row = sqlsrv_fetch_array($stmt, SQLSRV_FETCH_ASSOC)) {
        $st = seb_borrow_status_canonical($row['TrangThai'] ?? '');
        if (trim((string) ($row['TrangThai'] ?? '')) === '') {
            $st = 'pending';
        }
        $qty = max(0, (int) ($row['SoLuong'] ?? 0));
        $ma = trim((string) ($row['MaThietBi'] ?? ''));
        if ($st === 'pending' && (int) ($row['DaTruKho'] ?? 0) === 1) {
            $result['reserved'] += $qty;
            if ($ma !== '') {
                $result['reserved_by_device'][$ma] = ($result['reserved_by_device'][$ma] ?? 0) + $qty;
            }
            continue;
        }
        if ($st !== 'approved') {
            continue;
        }
        $kind = seb_is_fixed_loai($row['LoaiPhieu'] ?? '') ? 'fixed' : 'normal';
        $result[$kind] += $qty;
        if ($ma !== '') {
            $result[$kind . '_by_device'][$ma] = ($result[$kind . '_by_device'][$ma] ?? 0) + $qty;
        }
    }
    return $result;
}

/* ======================================================================
 * TRẠNG THÁI PHIẾU MƯỢN — GHI ĐỒNG BỘ MỌI CỘT (sửa lỗi duyệt 14/12/2026)
 * Một số CSDL có CẢ cột chữ TinhTrangMuon LẪN một cột số (vd MaTinhTrang).
 * Trước đây thao tác duyệt chỉ ghi cột chữ, còn danh sách / thống kê lại đọc cột số
 * → bấm Duyệt xong phiếu vẫn hiện "Chờ duyệt". Từ nay mọi lần ghi đều ghi cả hai cột,
 * mọi lần đọc đều ưu tiên cột chữ (seb_phieu_muon_status_read_column).
 * ==================================================================== */

/** Đoạn "SET ..." để ghi trạng thái $key vào mọi cột trạng thái của PhieuMuon. */
function seb_phieu_muon_status_set_sql($conn, $key)
{
    $key = seb_borrow_status_canonical($key);
    if ($key === '') {
        return ['ok' => false, 'error' => 'Trạng thái mới không hợp lệ.'];
    }

    $sets = [];
    $params = [];
    $textInfo = seb_resolve_phieu_muon_text_status_column($conn);
    $textCol = !empty($textInfo['ok']) ? strtolower((string) $textInfo['column']) : '';
    if ($textCol !== '') {
        $sets[] = '[' . str_replace(']', ']]', $textInfo['column']) . '] = ?';
        $params[] = seb_borrow_status_labels()[$key];
    }

    $numInfo = seb_resolve_phieu_muon_status_column($conn);
    if (!empty($numInfo['ok']) && strtolower((string) $numInfo['column']) !== $textCol) {
        $numId = seb_resolve_borrow_status_id($conn, $key);
        if (empty($numId['ok'])) {
            $numId = ['ok' => true, 'id' => seb_borrow_status_codes()[$key]];
        }
        $sets[] = '[' . str_replace(']', ']]', $numInfo['column']) . '] = ?';
        $params[] = (int) $numId['id'];
    }

    if (empty($sets)) {
        return ['ok' => false, 'error' => 'Không xác định được cột trạng thái của PhieuMuon.'];
    }

    return ['ok' => true, 'sql' => implode(', ', $sets), 'params' => $params];
}

/** CSDL đã có cột PhieuMuon.DaTruKho chưa (sql/2026_12_14_tru_kho_khi_gui_yeu_cau.sql). */
function seb_phieu_muon_has_da_tru_kho($conn)
{
    $cols = seb_get_table_columns_info($conn, 'PhieuMuon');
    return isset($cols['datrukho']);
}

/** CSDL đã có cột KhoCaNhan.ChoCoLai chưa (sql/2026_12_14_thong_bao_co_lai_kho_ca_nhan.sql). */
function seb_kho_ca_nhan_has_cho_co_lai($conn)
{
    $cols = seb_get_table_columns_info($conn, 'KhoCaNhan');
    return isset($cols['chocolai']);
}

/**
 * Khi một thiết bị vừa hết trong kho: đánh dấu "đang chờ có lại" cho mọi người có thiết bị đó
 * trong kho cá nhân, để khi kho có lại họ nhận thông báo. Không làm gì nếu chưa có cột ChoCoLai.
 */
function seb_mark_personal_waiting_if_empty($conn, $maThietBi)
{
    $maThietBi = trim((string) $maThietBi);
    if ($maThietBi === '' || !seb_kho_ca_nhan_has_cho_co_lai($conn)) {
        return;
    }
    $dev = seb_resolve_kho_ca_nhan_device_column($conn);
    if (empty($dev['ok'])) {
        return;
    }
    $col = '[' . str_replace(']', ']]', $dev['column']) . ']';
    @sqlsrv_query(
        $conn,
        "UPDATE KhoCaNhan SET ChoCoLai = 1
         WHERE {$col} = ? AND ISNULL(ChoCoLai, 0) = 0
           AND EXISTS (SELECT 1 FROM Kho WHERE MaThietBi = ? AND ISNULL(SoLuong, 0) <= 0)",
        [$maThietBi, $maThietBi]
    );
}

/**
 * Trừ $qty thiết bị $ma khỏi Kho (đã ở trong transaction). Khóa dòng kho rồi trừ có điều kiện
 * "SoLuong >= qty" trong cùng câu UPDATE để không bao giờ âm kho khi nhiều người mượn cùng lúc.
 */
function seb_kho_take($conn, $ma, $qty)
{
    $khoCols = seb_get_table_columns_info($conn, 'Kho');
    $idExpr = isset($khoCols['id']) ? 'ID' : (isset($khoCols['idthietbi']) ? 'IDThietBi' : 'NULL');
    $khoStmt = sqlsrv_query($conn, "SELECT {$idExpr} AS DeviceNumericId, TenThietBi, SoLuong FROM Kho WITH (UPDLOCK, ROWLOCK) WHERE MaThietBi = ? AND ISNULL(IDActive, 2) = 2", [$ma]);
    $kho = $khoStmt ? sqlsrv_fetch_array($khoStmt, SQLSRV_FETCH_ASSOC) : null;
    if ($khoStmt) {
        sqlsrv_free_stmt($khoStmt);
    }
    if (!$kho) {
        return ['ok' => false, 'error' => 'Không tìm thấy thiết bị ' . $ma . ' đang hoạt động trong kho.'];
    }
    $con = (int) ($kho['SoLuong'] ?? 0);
    if ($con < $qty) {
        return ['ok' => false, 'error' => "Không đủ số lượng {$ma} trong kho (còn {$con}, cần {$qty}).", 'remaining' => $con];
    }
    $upd = sqlsrv_query($conn, 'UPDATE Kho SET SoLuong = SoLuong - ? WHERE MaThietBi = ? AND ISNULL(IDActive, 2) = 2 AND SoLuong >= ?', [$qty, $ma, $qty]);
    if ($upd === false) {
        return ['ok' => false, 'error' => seb_sql_error_message('Trừ kho thất bại.')];
    }
    if (sqlsrv_rows_affected($upd) === 0) {
        return ['ok' => false, 'error' => "Không đủ số lượng {$ma} trong kho."];
    }
    return [
        'ok' => true,
        'id' => isset($kho['DeviceNumericId']) && is_numeric($kho['DeviceNumericId']) ? (int) $kho['DeviceNumericId'] : null,
        'name' => (string) ($kho['TenThietBi'] ?? $ma),
        'remaining' => $con - $qty,
    ];
}

/** Cộng trả $qty thiết bị $ma về Kho (đã ở trong transaction). */
function seb_kho_give_back($conn, $ma, $qty)
{
    $upd = sqlsrv_query($conn, 'UPDATE Kho SET SoLuong = ISNULL(SoLuong, 0) + ? WHERE MaThietBi = ?', [$qty, $ma]);
    if ($upd === false) {
        return ['ok' => false, 'error' => seb_sql_error_message('Cộng lại kho thất bại.')];
    }
    return ['ok' => true];
}

/**
 * Giáo viên gửi yêu cầu mượn: TRỪ KHO NGAY và tạo phiếu "Chờ duyệt" trong MỘT transaction.
 * Phiếu được đánh dấu DaTruKho = 1; khi admin từ chối / giáo viên hủy / trả thì cộng lại kho.
 * Nếu CSDL chưa có cột DaTruKho thì giữ cách cũ (chỉ tạo phiếu, trừ kho khi duyệt).
 */
function seb_create_borrow_request_reserved($conn, $taiKhoan, $deviceId, $deviceCode, $tenThietBi, $soLuong, $hanTra = null)
{
    $soLuong = (int) $soLuong;
    if ($soLuong < 1) {
        return ['ok' => false, 'error' => 'Số lượng phải từ 1 trở lên.'];
    }
    if (!seb_phieu_muon_has_da_tru_kho($conn)) {
        $res = seb_create_borrow_request($conn, $taiKhoan, $deviceId, $deviceCode, $tenThietBi, $soLuong, $hanTra);
        if (!empty($res['ok'])) {
            $res['reserved'] = false;
        }
        return $res;
    }

    $ma = trim((string) ($deviceCode !== '' && $deviceCode !== null ? $deviceCode : $deviceId));
    if (sqlsrv_begin_transaction($conn) === false) {
        return ['ok' => false, 'error' => 'Không mở được transaction.'];
    }
    $take = seb_kho_take($conn, $ma, $soLuong);
    if (empty($take['ok'])) {
        sqlsrv_rollback($conn);
        return $take;
    }
    $created = seb_create_borrow_request($conn, $taiKhoan, $deviceId, $deviceCode, $tenThietBi, $soLuong, $hanTra);
    if (empty($created['ok'])) {
        sqlsrv_rollback($conn);
        return $created;
    }
    $mark = sqlsrv_query($conn, 'UPDATE PhieuMuon SET DaTruKho = 1 WHERE SoPhieuMuon = ?', [$created['soPhieuMuon']]);
    if ($mark === false) {
        $err = seb_sql_error_message('Không đánh dấu được phiếu đã trừ kho.');
        sqlsrv_rollback($conn);
        return ['ok' => false, 'error' => $err];
    }
    if (sqlsrv_commit($conn) === false) {
        sqlsrv_rollback($conn);
        return ['ok' => false, 'error' => 'Lưu yêu cầu mượn thất bại.'];
    }
    if ((int) $take['remaining'] <= 0) {
        seb_mark_personal_waiting_if_empty($conn, $ma);
    }
    $created['reserved'] = true;
    $created['remaining'] = (int) $take['remaining'];
    return $created;
}

/**
 * Giáo viên tự hủy yêu cầu mượn đang "Chờ duyệt" của chính mình: xóa phiếu và trả lại kho
 * (nếu phiếu đã trừ kho). Không hủy được phiếu đã duyệt / đã xử lý.
 */
function seb_cancel_own_borrow_request($conn, $taiKhoan, $soPhieu)
{
    $soPhieu = trim((string) $soPhieu);
    $taiKhoan = trim((string) $taiKhoan);
    if ($soPhieu === '' || $taiKhoan === '') {
        return ['ok' => false, 'error' => 'Thiếu mã phiếu.'];
    }
    $statusCol = seb_phieu_muon_status_read_column($conn);
    if ($statusCol === '') {
        return ['ok' => false, 'error' => 'Không xác định được cột trạng thái.'];
    }
    $hasFlag = seb_phieu_muon_has_da_tru_kho($conn);
    $flagSel = $hasFlag ? 'ISNULL(DaTruKho, 0)' : '0';
    $statusSql = '[' . str_replace(']', ']]', $statusCol) . ']';

    if (sqlsrv_begin_transaction($conn) === false) {
        return ['ok' => false, 'error' => 'Không mở được transaction.'];
    }
    $stmt = sqlsrv_query(
        $conn,
        "SELECT MaThietBi, SoLuong, TaiKhoan, {$statusSql} AS TrangThai, {$flagSel} AS DaTruKho FROM PhieuMuon WITH (UPDLOCK, ROWLOCK) WHERE SoPhieuMuon = ?",
        [$soPhieu]
    );
    $rows = [];
    while ($stmt && ($r = sqlsrv_fetch_array($stmt, SQLSRV_FETCH_ASSOC))) {
        $rows[] = $r;
    }
    if (empty($rows)) {
        sqlsrv_rollback($conn);
        return ['ok' => false, 'error' => 'Không tìm thấy phiếu mượn.'];
    }
    foreach ($rows as $r) {
        if (strcasecmp(trim((string) ($r['TaiKhoan'] ?? '')), $taiKhoan) !== 0) {
            sqlsrv_rollback($conn);
            return ['ok' => false, 'error' => 'Bạn chỉ hủy được phiếu của chính mình.'];
        }
        $k = seb_borrow_status_canonical($r['TrangThai'] ?? '');
        if ($k !== '' && $k !== 'pending') {
            sqlsrv_rollback($conn);
            return ['ok' => false, 'error' => 'Phiếu đã được xử lý, không hủy được nữa.'];
        }
    }
    foreach ($rows as $r) {
        $ma = trim((string) ($r['MaThietBi'] ?? ''));
        $qty = (int) ($r['SoLuong'] ?? 0);
        if ((int) ($r['DaTruKho'] ?? 0) === 1 && $ma !== '' && $qty > 0) {
            $back = seb_kho_give_back($conn, $ma, $qty);
            if (empty($back['ok'])) {
                sqlsrv_rollback($conn);
                return $back;
            }
        }
    }
    if (sqlsrv_query($conn, 'DELETE FROM PhieuMuon WHERE SoPhieuMuon = ? AND TaiKhoan = ?', [$soPhieu, $taiKhoan]) === false) {
        $err = seb_sql_error_message('Không hủy được phiếu.');
        sqlsrv_rollback($conn);
        return ['ok' => false, 'error' => $err];
    }
    if (sqlsrv_commit($conn) === false) {
        sqlsrv_rollback($conn);
        return ['ok' => false, 'error' => 'Lưu thay đổi thất bại.'];
    }
    return ['ok' => true];
}

/* ======================================================================
 * SỐ ĐIỆN THOẠI LÀM TÊN ĐĂNG NHẬP (14/12/2026)
 * ==================================================================== */

/** Chuẩn hóa SĐT Việt Nam: bỏ khoảng trắng / dấu chấm / gạch, +84 hoặc 84 → 0. */
function seb_normalize_phone($value)
{
    $p = preg_replace('/[\s\.\-\(\)]/', '', (string) $value);
    if (strpos($p, '+84') === 0) {
        $p = '0' . substr($p, 3);
    } elseif (strpos($p, '84') === 0 && strlen($p) === 11) {
        $p = '0' . substr($p, 2);
    }
    return $p;
}

/** SĐT di động Việt Nam hợp lệ: 10 số, bắt đầu 03, 05, 07, 08, 09. */
function seb_is_valid_phone($phone)
{
    return (bool) preg_match('/^0(3|5|7|8|9)\d{8}$/', (string) $phone);
}

/**
 * SĐT đã được dùng chưa (làm tên đăng nhập HOẶC làm SĐT của tài khoản khác).
 * $exceptAccount: bỏ qua chính tài khoản đang sửa.
 */
function seb_phone_in_use($conn, $phone, $exceptAccount = '')
{
    $stmt = sqlsrv_query(
        $conn,
        'SELECT TOP 1 TaiKhoan FROM TaiKhoan WHERE (TaiKhoan = ? OR SoDienThoai = ?) AND TaiKhoan <> ?',
        [$phone, $phone, (string) $exceptAccount]
    );
    $row = $stmt ? sqlsrv_fetch_array($stmt, SQLSRV_FETCH_ASSOC) : null;
    return $row ? (string) $row['TaiKhoan'] : '';
}

/* ======================================================================
 * THÔNG BÁO "ĐÃ CÓ LẠI" CHO KHO CÁ NHÂN (14/12/2026) — cột KhoCaNhan.ChoCoLai
 *   ChoCoLai = 1: thiết bị này đã hết hàng khi nằm trong kho cá nhân, người dùng đang chờ có lại.
 *   Khi kho có lại (SoLuong > 0) và ChoCoLai = 1 → báo "Đã có lại" cho người dùng.
 *   Người dùng bấm xem → personal_restock_ack đặt lại ChoCoLai = 0.
 * ==================================================================== */

/** @return array<string,bool> [mã thiết bị viết thường => đang chờ có lại] */
function seb_personal_waiting_map($conn, $taiKhoan, array $items = [])
{
    $map = [];
    if (!seb_kho_ca_nhan_has_cho_co_lai($conn)) {
        return $map;
    }
    $dev = seb_resolve_kho_ca_nhan_device_column($conn);
    if (empty($dev['ok'])) {
        return $map;
    }
    $col = '[' . str_replace(']', ']]', $dev['column']) . ']';

    // Thiết bị đang hết hàng (vd admin sửa số lượng về 0) → bắt đầu chờ
    foreach ($items as $it) {
        $code = trim((string) ($it['code'] ?? $it['id'] ?? ''));
        if ($code !== '' && (int) ($it['quantity'] ?? 0) <= 0) {
            @sqlsrv_query($conn, "UPDATE KhoCaNhan SET ChoCoLai = 1 WHERE TaiKhoan = ? AND {$col} = ? AND ISNULL(ChoCoLai, 0) = 0", [$taiKhoan, $code]);
        }
    }

    $stmt = @sqlsrv_query($conn, "SELECT {$col} AS Ma FROM KhoCaNhan WHERE TaiKhoan = ? AND ISNULL(ChoCoLai, 0) = 1", [$taiKhoan]);
    while ($stmt && ($r = sqlsrv_fetch_array($stmt, SQLSRV_FETCH_ASSOC))) {
        $ma = strtolower(trim((string) ($r['Ma'] ?? '')));
        if ($ma !== '') {
            $map[$ma] = true;
        }
    }
    return $map;
}

/** Tắt thông báo "có lại" của một thiết bị ($maThietBi rỗng = mọi thiết bị đang còn hàng). */
function seb_personal_restock_ack($conn, $taiKhoan, $maThietBi = '')
{
    if (!seb_kho_ca_nhan_has_cho_co_lai($conn)) {
        return;
    }
    $dev = seb_resolve_kho_ca_nhan_device_column($conn);
    if (empty($dev['ok'])) {
        return;
    }
    $col = '[' . str_replace(']', ']]', $dev['column']) . ']';
    $maThietBi = trim((string) $maThietBi);
    if ($maThietBi !== '') {
        @sqlsrv_query($conn, "UPDATE KhoCaNhan SET ChoCoLai = 0 WHERE TaiKhoan = ? AND {$col} = ?", [$taiKhoan, $maThietBi]);
        return;
    }
    @sqlsrv_query(
        $conn,
        "UPDATE kc SET ChoCoLai = 0 FROM KhoCaNhan kc
         WHERE kc.TaiKhoan = ? AND ISNULL(kc.ChoCoLai, 0) = 1
           AND EXISTS (SELECT 1 FROM Kho k WHERE k.MaThietBi = kc.{$col} AND ISNULL(k.SoLuong, 0) > 0)",
        [$taiKhoan]
    );
}

/**
 * Tìm tài khoản để đăng nhập: khớp đúng tên đăng nhập trước (tài khoản cũ như "admin" vẫn dùng được);
 * nếu không có thì coi chuỗi nhập là SĐT: tìm tài khoản có tên đăng nhập = SĐT, rồi tài khoản có
 * SoDienThoai = SĐT (chỉ khi đúng MỘT tài khoản, để không đăng nhập nhầm khi SĐT bị trùng).
 * @return array|null dòng TaiKhoan, hoặc null; false nếu lỗi SQL
 */
function seb_find_login_account($conn, $login)
{
    $login = trim((string) $login);
    if ($login === '') {
        return null;
    }
    $stmt = @sqlsrv_query($conn, 'SELECT * FROM TaiKhoan WHERE TaiKhoan = ?', [$login]);
    if ($stmt === false) {
        return false;
    }
    $row = sqlsrv_fetch_array($stmt, SQLSRV_FETCH_ASSOC);
    if ($row) {
        return $row;
    }

    $phone = seb_normalize_phone($login);
    if (!seb_is_valid_phone($phone)) {
        return null;
    }
    if ($phone !== $login) {
        $stmt = @sqlsrv_query($conn, 'SELECT * FROM TaiKhoan WHERE TaiKhoan = ?', [$phone]);
        $row = $stmt ? sqlsrv_fetch_array($stmt, SQLSRV_FETCH_ASSOC) : null;
        if ($row) {
            return $row;
        }
    }
    $cols = seb_get_table_columns_info($conn, 'TaiKhoan');
    if (!isset($cols['sodienthoai'])) {
        return null;
    }
    $stmt = @sqlsrv_query($conn, 'SELECT TOP 2 * FROM TaiKhoan WHERE SoDienThoai = ?', [$phone]);
    $rows = [];
    while ($stmt && ($r = sqlsrv_fetch_array($stmt, SQLSRV_FETCH_ASSOC))) {
        $rows[] = $r;
    }
    return count($rows) === 1 ? $rows[0] : null;
}
