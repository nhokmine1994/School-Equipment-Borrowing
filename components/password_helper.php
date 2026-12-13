<?php
/**
 * Xử lý mật khẩu tập trung cho SEB.
 *
 * - Thuật toán: bcrypt (PASSWORD_BCRYPT, cost 12) qua password_hash()/password_verify() của PHP.
 * - Mật khẩu cũ lưu dạng văn bản thô (legacy) KHÔNG còn được chấp nhận lâu dài:
 *   nếu người dùng đăng nhập đúng bằng mật khẩu thô, hệ thống băm lại ngay bằng bcrypt và ghi đè vào CSDL.
 *   Chạy thêm tools/hash_legacy_passwords.php một lần để băm toàn bộ tài khoản còn lại.
 */

if (!defined('SEB_PASSWORD_ALGO')) {
    define('SEB_PASSWORD_ALGO', PASSWORD_BCRYPT);
}
if (!defined('SEB_PASSWORD_OPTIONS')) {
    define('SEB_PASSWORD_OPTIONS', ['cost' => 12]);
}

/** Băm mật khẩu mới bằng bcrypt. */
function seb_password_hash($plain)
{
    return password_hash((string) $plain, SEB_PASSWORD_ALGO, SEB_PASSWORD_OPTIONS);
}

/** Chuỗi lưu trong CSDL đã là hash (bcrypt/argon) hay còn là văn bản thô. */
function seb_password_is_hashed($stored)
{
    $info = password_get_info((string) $stored);
    return !empty($info['algo']);
}

/**
 * Kiểm tra mật khẩu người dùng nhập với giá trị lưu trong TaiKhoan.MatKhau.
 * Đúng mật khẩu thô (legacy) hoặc hash cũ cần nâng cấp → tự băm lại bằng bcrypt và cập nhật CSDL.
 *
 * @return bool true nếu đăng nhập hợp lệ.
 */
function seb_password_check_and_upgrade($conn, $username, $plain, $stored)
{
    $plain = (string) $plain;
    $stored = trim((string) $stored);
    if ($stored === '' || $plain === '') {
        return false;
    }

    $valid = false;
    $needsRehash = false;

    if (seb_password_is_hashed($stored)) {
        $valid = password_verify($plain, $stored);
        $needsRehash = $valid && password_needs_rehash($stored, SEB_PASSWORD_ALGO, SEB_PASSWORD_OPTIONS);
    } else {
        // Mật khẩu thô còn sót lại: so sánh an toàn thời gian, sau đó băm ngay.
        $valid = hash_equals($stored, $plain);
        $needsRehash = $valid;
    }

    if ($valid && $needsRehash && !empty($conn) && function_exists('sqlsrv_query')) {
        $newHash = seb_password_hash($plain);
        $ok = @sqlsrv_query($conn, 'UPDATE TaiKhoan SET MatKhau = ? WHERE TaiKhoan = ?', [$newHash, (string) $username]);
        if ($ok === false) {
            error_log('SEB: không nâng cấp được mật khẩu sang bcrypt cho tài khoản ' . (string) $username);
        }
    }

    return $valid;
}
