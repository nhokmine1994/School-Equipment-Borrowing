<?php
/**
 * Băm toàn bộ mật khẩu còn lưu dạng văn bản thô trong TaiKhoan.MatKhau sang bcrypt.
 *
 * Chạy MỘT LẦN bằng dòng lệnh (không chạy qua trình duyệt):
 *   C:\xampp\php\php.exe tools\hash_legacy_passwords.php          (xem trước, không ghi)
 *   C:\xampp\php\php.exe tools\hash_legacy_passwords.php --apply  (ghi vào CSDL)
 *
 * Nên sao lưu CSDL trước khi chạy với --apply.
 * Người dùng vẫn đăng nhập bằng đúng mật khẩu cũ; chỉ cách lưu trong CSDL thay đổi.
 */

if (PHP_SAPI !== 'cli') {
    http_response_code(403);
    echo 'Chỉ chạy bằng dòng lệnh.';
    exit;
}

require dirname(__DIR__) . '/connect.php';
require_once dirname(__DIR__) . '/components/password_helper.php';

if (empty($conn)) {
    fwrite(STDERR, "Không kết nối được SQL Server.\n");
    exit(1);
}

$apply = in_array('--apply', $argv, true);
$stmt = sqlsrv_query($conn, 'SELECT TaiKhoan, MatKhau FROM TaiKhoan');
if ($stmt === false) {
    fwrite(STDERR, "Không đọc được bảng TaiKhoan.\n");
    exit(1);
}

$legacy = [];
$total = 0;
while ($row = sqlsrv_fetch_array($stmt, SQLSRV_FETCH_ASSOC)) {
    $total++;
    $stored = trim((string) ($row['MatKhau'] ?? ''));
    if ($stored !== '' && !seb_password_is_hashed($stored)) {
        $legacy[] = ['user' => (string) $row['TaiKhoan'], 'plain' => $stored];
    }
}

echo "Tổng tài khoản: {$total}\n";
echo 'Tài khoản còn mật khẩu thô: ' . count($legacy) . "\n";
foreach ($legacy as $item) {
    echo '  - ' . $item['user'] . "\n";
}

if (!$apply) {
    echo "\nChế độ xem trước. Thêm tham số --apply để băm và ghi vào CSDL.\n";
    exit(0);
}

$done = 0;
foreach ($legacy as $item) {
    $hash = seb_password_hash($item['plain']);
    $ok = sqlsrv_query($conn, 'UPDATE TaiKhoan SET MatKhau = ? WHERE TaiKhoan = ?', [$hash, $item['user']]);
    if ($ok === false) {
        fwrite(STDERR, 'Lỗi khi cập nhật ' . $item['user'] . "\n");
        continue;
    }
    $done++;
}

echo "\nĐã băm bcrypt cho {$done}/" . count($legacy) . " tài khoản.\n";
