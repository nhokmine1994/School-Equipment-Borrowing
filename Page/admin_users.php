<?php
include '../connect.php';
require_once __DIR__ . '/../components/password_helper.php';
require_once __DIR__ . '/../components/seb_db.php';
require_once 'admin_auth.php';
require_admin();
seb_require_admin_connection($conn, 'Quản lý người dùng');

$message = '';
$messageType = 'success';
$csrf_token = generate_csrf_token();

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    if (!verify_csrf_token($_POST['csrf_token'] ?? '')) {
        $message = 'CSRF token không hợp lệ. Vui lòng thử lại.';
        $messageType = 'danger';
    } else {
        $action = $_POST['action'] ?? '';

        if ($action === 'add') {
            // Từ 14/12/2026: SĐT bắt buộc và chính là tên đăng nhập của tài khoản mới
            $phone = seb_normalize_phone($_POST['phone'] ?? '');
            $username = $phone;
            $password = (string) ($_POST['password'] ?? '');
            $chucDanh = trim((string) ($_POST['chuc_danh'] ?? 'Giáo viên'));
            if (!in_array($chucDanh, ['Giáo viên', 'Nhân viên'], true)) {
                $chucDanh = 'Giáo viên';
            }
            $isAdmin = !empty($_POST['is_admin']);
            $role = $isAdmin ? 'admin' : 'teacher';
            $fullname = trim($_POST['fullname'] ?? '');
            $email = trim($_POST['email'] ?? '');
            $boMon = trim($_POST['boMon'] ?? '');

            $phoneOwner = seb_is_valid_phone($phone) ? seb_phone_in_use($conn, $phone) : '';
            if ($phone === '' || $password === '') {
                $message = 'Vui lòng nhập số điện thoại và mật khẩu.';
                $messageType = 'danger';
            } elseif (!seb_is_valid_phone($phone)) {
                $message = 'Số điện thoại không hợp lệ (10 số, bắt đầu bằng 03, 05, 07, 08 hoặc 09).';
                $messageType = 'danger';
            } elseif ($phoneOwner !== '') {
                $message = 'Số điện thoại ' . $phone . ' đã được dùng cho tài khoản ' . $phoneOwner . '.';
                $messageType = 'danger';
            } else {
                $hash = seb_password_hash($password);
                $hasChucDanh = !empty(seb_get_table_columns_info($conn, 'TaiKhoan')['chucdanh']);
                if ($hasChucDanh) {
                    $sql = "INSERT INTO TaiKhoan (TaiKhoan, MatKhau, LoaiTaiKhoan, ChucDanh, HoVaTen, SoDienThoai, Email, BoMon) VALUES (?, ?, ?, ?, ?, ?, ?, ?)";
                    $params = array(&$username, &$hash, &$role, &$chucDanh, &$fullname, &$phone, &$email, &$boMon);
                } else {
                    $sql = "INSERT INTO TaiKhoan (TaiKhoan, MatKhau, LoaiTaiKhoan, HoVaTen, SoDienThoai, Email, BoMon) VALUES (?, ?, ?, ?, ?, ?, ?)";
                    $params = array(&$username, &$hash, &$role, &$fullname, &$phone, &$email, &$boMon);
                }
                $stmt = sqlsrv_prepare($conn, $sql, $params);
                if ($stmt && sqlsrv_execute($stmt)) {
                    $message = 'Tạo tài khoản thành công.';
                    add_admin_notification($conn, 'new_user', 'Tài khoản mới', 'Đã tạo tài khoản ' . ($fullname ?: $username) . ' (' . $chucDanh . ($isAdmin ? ' · Admin' : '') . ').', 'admin_users.php');
                } else {
                    $message = 'Tạo tài khoản thất bại (có thể số điện thoại đã tồn tại).';
                    $messageType = 'danger';
                }
            }
        }

        if ($action === 'edit') {
            $username = trim($_POST['username'] ?? '');
            $chucDanh = trim((string) ($_POST['chuc_danh'] ?? 'Giáo viên'));
            if (!in_array($chucDanh, ['Giáo viên', 'Nhân viên'], true)) {
                $chucDanh = 'Giáo viên';
            }
            $isAdmin = !empty($_POST['is_admin']);
            $accountStatus = strtolower(trim((string) ($_POST['account_status'] ?? 'active')));
            if ($accountStatus === 'pending') {
                $role = 'pending';
            } elseif ($accountStatus === 'rejected') {
                $role = 'rejected';
            } else {
                $role = $isAdmin ? 'admin' : 'teacher';
            }
            if (strtolower($username) === 'admin') {
                $role = 'admin';
            }
            $fullname = trim($_POST['fullname'] ?? '');
            $phone = seb_normalize_phone($_POST['phone'] ?? '');
            $email = trim($_POST['email'] ?? '');
            $boMon = trim($_POST['boMon'] ?? '');
            $password = trim($_POST['password'] ?? '');
            // Tài khoản đăng nhập bằng SĐT: SĐT luôn trùng tên đăng nhập, không sửa riêng được
            if (seb_is_valid_phone($username)) {
                $phone = $username;
            }
            $phoneOwner = $phone !== '' ? seb_phone_in_use($conn, $phone, $username) : '';

            if ($username === '') {
                $message = 'Thiếu username để cập nhật.';
                $messageType = 'danger';
            } elseif ($phone !== '' && !seb_is_valid_phone($phone)) {
                $message = 'Số điện thoại không hợp lệ (10 số, bắt đầu bằng 03, 05, 07, 08 hoặc 09).';
                $messageType = 'danger';
            } elseif ($phoneOwner !== '') {
                $message = 'Số điện thoại ' . $phone . ' đang thuộc tài khoản ' . $phoneOwner . ', không gán trùng được.';
                $messageType = 'danger';
            } else {
                $hasChucDanh = !empty(seb_get_table_columns_info($conn, 'TaiKhoan')['chucdanh']);
                if ($password !== '') {
                    $hash = seb_password_hash($password);
                    if ($hasChucDanh) {
                        $sql = "UPDATE TaiKhoan SET LoaiTaiKhoan = ?, ChucDanh = ?, HoVaTen = ?, SoDienThoai = ?, Email = ?, BoMon = ?, MatKhau = ? WHERE TaiKhoan = ?";
                        $params = array(&$role, &$chucDanh, &$fullname, &$phone, &$email, &$boMon, &$hash, &$username);
                    } else {
                        $sql = "UPDATE TaiKhoan SET LoaiTaiKhoan = ?, HoVaTen = ?, SoDienThoai = ?, Email = ?, BoMon = ?, MatKhau = ? WHERE TaiKhoan = ?";
                        $params = array(&$role, &$fullname, &$phone, &$email, &$boMon, &$hash, &$username);
                    }
                } else {
                    if ($hasChucDanh) {
                        $sql = "UPDATE TaiKhoan SET LoaiTaiKhoan = ?, ChucDanh = ?, HoVaTen = ?, SoDienThoai = ?, Email = ?, BoMon = ? WHERE TaiKhoan = ?";
                        $params = array(&$role, &$chucDanh, &$fullname, &$phone, &$email, &$boMon, &$username);
                    } else {
                        $sql = "UPDATE TaiKhoan SET LoaiTaiKhoan = ?, HoVaTen = ?, SoDienThoai = ?, Email = ?, BoMon = ? WHERE TaiKhoan = ?";
                        $params = array(&$role, &$fullname, &$phone, &$email, &$boMon, &$username);
                    }
                }

                $stmt = sqlsrv_prepare($conn, $sql, $params);
                if ($stmt && sqlsrv_execute($stmt)) {
                    $message = 'Cập nhật tài khoản thành công.';
                    add_admin_notification($conn, 'user', 'Tài khoản được cập nhật', 'Đã cập nhật tài khoản ' . $username . '.', 'admin_users.php');
                } else {
                    $message = 'Cập nhật tài khoản thất bại.';
                    $messageType = 'danger';
                    $errs = sqlsrv_errors();
                    if ($errs) {
                        $message .= ' SQLERR: ' . htmlspecialchars(print_r($errs, true));
                    }
                }
            }
        }

        if ($action === 'reset_password') {
          $username = trim($_POST['username'] ?? '');
          if ($username === '') {
            $message = 'Thiếu username để reset mật khẩu.';
            $messageType = 'danger';
          } else {
            try {
              $temp = bin2hex(random_bytes(4));
            } catch (Exception $e) {
              $temp = substr(md5(uniqid('', true)), 0, 8);
            }
            $hash = seb_password_hash($temp);
            $sql = "UPDATE TaiKhoan SET MatKhau = ? WHERE TaiKhoan = ?";
            $params = array(&$hash, &$username);
            $stmt = sqlsrv_prepare($conn, $sql, $params);
            if ($stmt && sqlsrv_execute($stmt)) {
              $message = 'Đã reset mật khẩu tạm cho ' . $username . '. Mật khẩu tạm thời: ' . $temp;
              add_admin_notification($conn, 'user', 'Reset mật khẩu', 'Đã reset mật khẩu cho ' . $username . '.', 'admin_users.php');
            } else {
              $message = 'Reset mật khẩu thất bại.';
              $messageType = 'danger';
              $errs = sqlsrv_errors();
              if ($errs) {
                $message .= ' SQLERR: ' . htmlspecialchars(print_r($errs, true));
              }
            }
          }
        }

        if ($action === 'approve_account') {
          $username = trim($_POST['username'] ?? '');
          if ($username === '') {
            $message = 'Thiếu username để duyệt.';
            $messageType = 'danger';
          } else {
            $sql = "UPDATE TaiKhoan SET LoaiTaiKhoan = 'teacher' WHERE TaiKhoan = ? AND LOWER(LTRIM(RTRIM(LoaiTaiKhoan))) = 'pending'";
            $params = array(&$username);
            $stmt = sqlsrv_prepare($conn, $sql, $params);
            if ($stmt && sqlsrv_execute($stmt)) {
              $message = 'Đã duyệt tài khoản thành công.';
              add_admin_notification($conn, 'new_user', 'Tài khoản đã duyệt', 'Đã duyệt tài khoản ' . $username . '.', 'admin_users.php');
            } else {
              $message = 'Duyệt tài khoản thất bại.';
              $messageType = 'danger';
            }
          }
        }

        if ($action === 'reject_account') {
          $username = trim($_POST['username'] ?? '');
          if ($username === '') {
            $message = 'Thiếu username để từ chối.';
            $messageType = 'danger';
          } else {
            $sql = "UPDATE TaiKhoan SET LoaiTaiKhoan = 'rejected' WHERE TaiKhoan = ? AND LOWER(LTRIM(RTRIM(LoaiTaiKhoan))) = 'pending'";
            $params = array(&$username);
            $stmt = sqlsrv_prepare($conn, $sql, $params);
            if ($stmt && sqlsrv_execute($stmt)) {
              $message = 'Đã từ chối tài khoản.';
              add_admin_notification($conn, 'new_user', 'Tài khoản bị từ chối', 'Đã từ chối tài khoản ' . $username . '.', 'admin_users.php');
            } else {
              $message = 'Từ chối tài khoản thất bại.';
              $messageType = 'danger';
            }
          }
        }

        if ($action === 'delete') {
            $username = trim($_POST['username'] ?? '');
            if ($username === 'admin') {
                $message = 'Không thể xóa tài khoản admin.';
                $messageType = 'danger';
            } else {
                $sql = "DELETE FROM TaiKhoan WHERE TaiKhoan = ?";
                $params = array(&$username);
                $stmt = sqlsrv_prepare($conn, $sql, $params);
                if ($stmt && sqlsrv_execute($stmt)) {
                    $message = 'Xóa tài khoản thành công.';
                } else {
                    $message = 'Xóa thất bại.';
                    $messageType = 'danger';
                }
            }
        }
    }
}

$users = [];
$hasChucDanh = !empty(seb_get_table_columns_info($conn, 'TaiKhoan')['chucdanh']);
$chucDanhCol = $hasChucDanh ? ", ISNULL(NULLIF(LTRIM(RTRIM(ChucDanh)), N''), N'Giáo viên') AS ChucDanh" : ", N'Giáo viên' AS ChucDanh";
$sql = "SELECT TaiKhoan, LoaiTaiKhoan, HoVaTen, SoDienThoai, Email, BoMon{$chucDanhCol}
  FROM TaiKhoan
  ORDER BY CASE WHEN LOWER(LTRIM(RTRIM(LoaiTaiKhoan))) = 'pending' THEN 0 ELSE 1 END,
     CASE WHEN LOWER(LTRIM(RTRIM(LoaiTaiKhoan))) = 'rejected' THEN 2 ELSE 1 END,
     TaiKhoan ASC";
$stmt = sqlsrv_query($conn, $sql);
if ($stmt) {
    while ($row = sqlsrv_fetch_array($stmt, SQLSRV_FETCH_ASSOC)) {
        $users[] = $row;
    }
}

// Load subjects list from bảng tra cứu dbo.BoMon (nguồn trung tâm, fallback TaiKhoan.BoMon trong helper)
require_once __DIR__ . '/../components/seb_db.php';
$subjects = function_exists('seb_fetch_bo_mon_list') ? seb_fetch_bo_mon_list($conn) : [];
if (empty($subjects)) {
  $subjects = ['Tin học', 'Toán', 'Vật lý', 'Hóa học', 'Sinh học', 'Ngữ văn'];
}

$totalUsers = count($users);
$pendingUsers = count(array_filter($users, function ($item) {
  return strtolower(trim((string) ($item['LoaiTaiKhoan'] ?? ''))) === 'pending';
}));
$rejectedUsers = count(array_filter($users, function ($item) {
  return strtolower(trim((string) ($item['LoaiTaiKhoan'] ?? ''))) === 'rejected';
}));
$adminCount = count(array_filter($users, function ($item) {
    return strtolower(trim((string) ($item['LoaiTaiKhoan'] ?? ''))) === 'admin';
}));
$teacherCount = count(array_filter($users, function ($item) {
    $r = strtolower(trim((string) ($item['LoaiTaiKhoan'] ?? '')));
    return $r === 'teacher' || $r === 'user' || $r === '';
}));

require_once __DIR__ . '/../components/admin_layout.php';
$adminUsername = $_SESSION['user']['username'] ?? '';
admin_render_head('Quản lý người dùng');
admin_render_shell_open($adminUsername);
admin_render_nav('users');
admin_render_page_intro(
    'Quản lý người dùng',
    'fa-users',
    'Xem toàn bộ tài khoản hiện có, tạo mới ở mục riêng bên phải.'
);
?>
    <section class="admin-grid-4">
      <article class="admin-card admin-stat">
        <p class="admin-stat-label">Tổng tài khoản</p>
        <p class="admin-stat-value"><?php echo $totalUsers; ?></p>
        <p class="admin-stat-desc">Tất cả người dùng hiện có trong hệ thống.</p>
      </article>
      <article class="admin-card admin-stat">
        <p class="admin-stat-label">Quản trị viên</p>
        <p class="admin-stat-value"><?php echo $adminCount; ?></p>
        <p class="admin-stat-desc">Tài khoản có quyền admin.</p>
      </article>
      <article class="admin-card admin-stat">
        <p class="admin-stat-label">Giáo viên</p>
        <p class="admin-stat-value"><?php echo $teacherCount; ?></p>
        <p class="admin-stat-desc">Tài khoản giáo viên (teacher).</p>
      </article>
      <article class="admin-card admin-stat">
        <p class="admin-stat-label">Chờ duyệt</p>
        <p class="admin-stat-value"><?php echo $pendingUsers; ?></p>
        <p class="admin-stat-desc">Tài khoản mới đăng ký chưa được duyệt.</p>
      </article>
      <article class="admin-card admin-stat">
        <p class="admin-stat-label">Bị từ chối</p>
        <p class="admin-stat-value"><?php echo $rejectedUsers; ?></p>
        <p class="admin-stat-desc">Tài khoản mới không được chấp thuận.</p>
      </article>
    </section>

    <?php if ($message): ?>
      <div class="admin-flash <?php echo $messageType === 'danger' ? 'admin-flash-danger' : ''; ?>"><?php echo htmlspecialchars($message); ?></div>
    <?php endif; ?>

        <style>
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
            max-width: 760px;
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

    <div class="admin-layout" style="margin-top:16px;">
      <section class="admin-card">
        <div class="admin-card-head">
          <div>
            <h2 class="admin-card-title">Danh sách người dùng</h2>
            <p class="admin-card-note">Xem toàn bộ tài khoản hiện có và xóa nếu cần.</p>
          </div>
        </div>
        <div class="admin-card-body">
          <?php if (empty($users)): ?>
            <div class="admin-empty">Chưa có người dùng nào.</div>
          <?php else: ?>
            <div class="admin-table-wrap">
              <table class="admin-table">
                <thead>
                  <tr>
                    <th>Tài khoản / SĐT</th>
                    <th>Họ tên</th>
                    <th>SĐT</th>
                    <th>Email</th>
                    <th>Môn học</th>
                    <th>Role</th>
                    <th>Hành động</th>
                  </tr>
                </thead>
                <tbody>
                  <?php foreach ($users as $u):
                    $username = htmlspecialchars($u['TaiKhoan'] ?? '');
                    $fullname = htmlspecialchars($u['HoVaTen'] ?? '');
                    $phone = htmlspecialchars($u['SoDienThoai'] ?? '');
                    $email = htmlspecialchars($u['Email'] ?? '');
                    $subject = htmlspecialchars($u['BoMon'] ?? '');
                    $role = strtolower(trim((string) ($u['LoaiTaiKhoan'] ?? 'teacher')));
                    if ($role === '' || $role === 'user') {
                        $role = 'teacher';
                    }
                    $chucDanhVal = trim((string) ($u['ChucDanh'] ?? 'Giáo viên'));
                    if ($chucDanhVal === '') {
                        $chucDanhVal = 'Giáo viên';
                    }
                    $isAdminRole = ($role === 'admin');
                    $accountStatusVal = in_array($role, ['pending', 'rejected'], true) ? $role : 'active';
                    $editPayload = [
                        'username' => (string) ($u['TaiKhoan'] ?? ''),
                        'fullname' => (string) ($u['HoVaTen'] ?? ''),
                        'phone' => (string) ($u['SoDienThoai'] ?? ''),
                        'email' => (string) ($u['Email'] ?? ''),
                        'boMon' => (string) ($u['BoMon'] ?? ''),
                        'role' => $role,
                        'chucDanh' => $chucDanhVal,
                        'isAdmin' => $isAdminRole,
                        'accountStatus' => $accountStatusVal,
                    ];
                    $editPayloadJson = htmlspecialchars(json_encode($editPayload, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES), ENT_QUOTES, 'UTF-8');
                  ?>
                  <tr class="user-item" onclick='openUserEditModal(<?php echo $editPayloadJson; ?>)' style="cursor:pointer;">
                    <td data-label="TÀI KHOẢN"><strong><?php echo $username; ?></strong></td>
                    <td data-label="HỌ TÊN"><?php echo $fullname ?: '<span style="color:#7890a6">Chưa có</span>'; ?></td>
                    <td data-label="SĐT"><?php echo $phone ?: '<span style="color:#7890a6">Chưa có</span>'; ?></td>
                    <td data-label="EMAIL"><?php echo $email ?: '<span style="color:#7890a6">Chưa có</span>'; ?></td>
                    <td data-label="MÔN HỌC"><?php echo $subject ?: '<span style="color:#7890a6">Chưa có</span>'; ?></td>
                    <td data-label="VAI TRÒ">
                      <span class="admin-chip admin-chip-success"><?php echo htmlspecialchars($chucDanhVal); ?></span>
                      <?php if ($isAdminRole): ?>
                        <span class="admin-chip admin-chip-danger" style="margin-left:4px;"><i class="fas fa-shield-halved" style="margin-right:3px;"></i>Admin</span>
                      <?php elseif ($role === 'pending'): ?>
                        <span class="admin-chip admin-chip-warning" style="margin-left:4px;">Chờ duyệt</span>
                      <?php elseif ($role === 'rejected'): ?>
                        <span class="admin-chip admin-chip-danger" style="margin-left:4px;">Từ chối</span>
                      <?php endif; ?>
                    </td>
                    <td data-label="HÀNH ĐỘNG" class="admin-cell-actions">
                      <button class="admin-btn admin-btn-soft" type="button" onclick="event.stopPropagation(); openUserEditModal(<?php echo $editPayloadJson; ?>)">Sửa</button>
                      <?php if ($role === 'pending'): ?>
                        <form method="post" onsubmit="return confirm('Duyệt tài khoản này?')" class="admin-inline-form">
                          <input type="hidden" name="action" value="approve_account">
                          <input type="hidden" name="csrf_token" value="<?php echo htmlspecialchars($csrf_token); ?>">
                          <input type="hidden" name="username" value="<?php echo $username; ?>">
                          <button class="admin-btn admin-btn-success" type="submit">Duyệt</button>
                        </form>
                        <form method="post" onsubmit="return confirm('Từ chối tài khoản này?')" class="admin-inline-form">
                          <input type="hidden" name="action" value="reject_account">
                          <input type="hidden" name="csrf_token" value="<?php echo htmlspecialchars($csrf_token); ?>">
                          <input type="hidden" name="username" value="<?php echo $username; ?>">
                          <button class="admin-btn admin-btn-danger" type="submit">Từ chối</button>
                        </form>
                      <?php endif; ?>
                      <?php if ($username !== 'admin'): ?>
                        <form method="post" onsubmit="return confirm('Reset mật khẩu cho tài khoản này?')" class="admin-inline-form">
                          <input type="hidden" name="action" value="reset_password">
                          <input type="hidden" name="csrf_token" value="<?php echo htmlspecialchars($csrf_token); ?>">
                          <input type="hidden" name="username" value="<?php echo $username; ?>">
                          <button class="admin-btn admin-btn-warning" type="submit">Reset mật khẩu</button>
                        </form>
                        <form method="post" onsubmit="return confirm('Xóa tài khoản này?')" class="admin-inline-form">
                          <input type="hidden" name="action" value="delete">
                          <input type="hidden" name="csrf_token" value="<?php echo htmlspecialchars($csrf_token); ?>">
                          <input type="hidden" name="username" value="<?php echo $username; ?>">
                          <button class="admin-btn admin-btn-danger" type="submit">Xóa</button>
                        </form>
                      <?php else: ?>
                        <span class="admin-chip admin-chip-primary">Tài khoản gốc</span>
                      <?php endif; ?>
                    </td>
                  </tr>
                  <?php endforeach; ?>
                </tbody>
              </table>
            </div>
          <?php endif; ?>
        </div>
      </section>

      <aside>
        <section class="admin-card">
          <div class="admin-card-head">
            <div>
              <h2 class="admin-card-title">Tạo tài khoản mới</h2>
              <p class="admin-card-note">Phần tạo tài khoản nằm riêng, không lẫn với danh sách.</p>
            </div>
          </div>
          <div class="admin-card-body">
            <form method="post">
              <input type="hidden" name="action" value="add">
              <input type="hidden" name="csrf_token" value="<?php echo htmlspecialchars($csrf_token); ?>">

              <div class="admin-form-grid">
                <div class="admin-field admin-col-12">
                  <label>Số điện thoại (dùng làm tên đăng nhập)</label>
                  <input class="admin-input" name="phone" type="tel" inputmode="tel" pattern="(\+?84|0)[35789][0-9]{8}" placeholder="VD: 0912345678" title="10 số, bắt đầu 03, 05, 07, 08 hoặc 09" required>
                </div>
                <div class="admin-field admin-col-12">
                  <label>Password</label>
                  <input class="admin-input" name="password" type="password" required>
                </div>
                <div class="admin-field admin-col-12">
                  <label>Họ tên</label>
                  <input class="admin-input" name="fullname">
                </div>
                <div class="admin-field admin-col-12">
                  <label>Email</label>
                  <input class="admin-input" name="email" type="email">
                </div>
                <div class="admin-field admin-col-12">
                  <label>Môn học</label>
                  <select class="admin-select" name="boMon">
                    <option value="">-- Chọn môn học --</option>
                    <?php foreach ($subjects as $s): ?>
                      <option value="<?php echo htmlspecialchars($s); ?>"><?php echo htmlspecialchars($s); ?></option>
                    <?php endforeach; ?>
                  </select>
                </div>
                <div class="admin-field admin-col-12">
                  <label>Đối tượng (Chức danh)</label>
                  <div style="display:flex;gap:16px;align-items:center;padding:6px 0;">
                    <label style="display:inline-flex;align-items:center;gap:6px;cursor:pointer;font-weight:500;">
                      <input type="radio" name="chuc_danh" value="Giáo viên" checked> Giáo viên
                    </label>
                    <label style="display:inline-flex;align-items:center;gap:6px;cursor:pointer;font-weight:500;">
                      <input type="radio" name="chuc_danh" value="Nhân viên"> Nhân viên
                    </label>
                  </div>
                </div>
                <div class="admin-field admin-col-12">
                  <label style="display:inline-flex;align-items:center;gap:8px;cursor:pointer;padding:8px 12px;border:1px solid #fecaca;background:#fef2f2;border-radius:8px;color:#991b1b;font-weight:600;">
                    <input type="checkbox" name="is_admin" value="1">
                    <i class="fas fa-user-shield"></i> Cấp quyền Quản trị viên (Admin)
                  </label>
                </div>
              </div>

              <div class="admin-actions" style="margin-top:12px;">
                <button class="admin-btn admin-btn-primary" type="submit">Tạo tài khoản</button>
              </div>
            </form>
          </div>
        </section>
      </aside>
    </div>

    <div id="userEditModal" class="admin-device-modal" style="display:none;">
      <div class="admin-device-modal-backdrop" onclick="closeUserEditModal()"></div>
      <div class="admin-device-modal-panel" role="dialog" aria-modal="true" aria-labelledby="userEditModalTitle" style="max-width:760px;">
        <div class="admin-device-modal-head">
          <div>
            <h2 id="userEditModalTitle" class="admin-card-title">Sửa nhanh người dùng</h2>
            <p class="admin-card-note">Nhấn vào một người dùng để chỉnh sửa nhanh.</p>
          </div>
          <button type="button" class="admin-btn-sm admin-btn-edit" onclick="closeUserEditModal()" aria-label="Đóng">&times;</button>
        </div>
        <div class="admin-device-modal-body">
          <form method="post" id="userEditForm">
            <input type="hidden" name="action" value="edit">
            <input type="hidden" name="csrf_token" value="<?php echo htmlspecialchars($csrf_token); ?>">
            <input type="hidden" name="username" id="editUsername">

            <div class="admin-form-grid">
              <div class="admin-field admin-col-4">
                <label>Username</label>
                <input class="admin-input" id="editUsernameDisplay" disabled>
              </div>
              <div class="admin-field admin-col-8">
                <label>Họ tên</label>
                <input class="admin-input" name="fullname" id="editFullname">
              </div>
              <div class="admin-field admin-col-4">
                <label>SĐT</label>
                <input class="admin-input" name="phone" id="editPhone" type="tel" inputmode="tel">
                <small id="editPhoneNote" style="color:#64748b;display:none;">SĐT là tên đăng nhập nên không sửa được.</small>
              </div>
                <div class="admin-field admin-col-4">
                  <label>Email</label>
                  <input class="admin-input" name="email" id="editEmail" type="email">
                </div>
                <div class="admin-field admin-col-4">
                  <label>Môn học</label>
                  <select class="admin-input" name="boMon" id="editBoMon">
                    <option value="">-- Chọn môn học --</option>
                    <?php foreach ($subjects as $s): ?>
                      <option value="<?php echo htmlspecialchars($s); ?>"><?php echo htmlspecialchars($s); ?></option>
                    <?php endforeach; ?>
                  </select>
                </div>
                <div class="admin-field admin-col-4">
                  <label>Chức danh</label>
                  <select class="admin-input" name="chuc_danh" id="editChucDanh">
                    <option value="Giáo viên">Giáo viên</option>
                    <option value="Nhân viên">Nhân viên</option>
                  </select>
                </div>
                <div class="admin-field admin-col-4">
                  <label>Trạng thái tài khoản</label>
                  <select class="admin-input" name="account_status" id="editAccountStatus">
                    <option value="active">Hoạt động</option>
                    <option value="pending">Chờ duyệt</option>
                    <option value="rejected">Bị từ chối</option>
                  </select>
                </div>
                <div class="admin-field admin-col-4" style="display:flex;align-items:flex-end;">
                  <label style="display:inline-flex;align-items:center;gap:8px;cursor:pointer;padding:9px 12px;border:1px solid #fecaca;background:#fef2f2;border-radius:8px;color:#991b1b;font-weight:600;width:100%;">
                    <input type="checkbox" name="is_admin" id="editIsAdmin" value="1">
                    Quyền Admin
                  </label>
                </div>
                <div class="admin-field admin-col-12">
                  <label>Mật khẩu mới</label>
                  <input class="admin-input" type="password" name="password" id="editPassword" placeholder="Để trống nếu không đổi mật khẩu">
                </div>
            </div>

            <div class="admin-actions" style="margin-top: 14px; justify-content: flex-end;">
              <button type="button" class="admin-btn admin-btn-soft" onclick="closeUserEditModal()">Hủy</button>
              <button type="submit" class="admin-btn admin-btn-primary">Lưu thay đổi</button>
            </div>
          </form>
        </div>
      </div>
    </div>

    <script>
      const userEditModal = document.getElementById('userEditModal');
      const editUsername = document.getElementById('editUsername');
      const editUsernameDisplay = document.getElementById('editUsernameDisplay');
      const editFullname = document.getElementById('editFullname');
      const editPhone = document.getElementById('editPhone');
      const editEmail = document.getElementById('editEmail');
      const editBoMon = document.getElementById('editBoMon');
      const editChucDanh = document.getElementById('editChucDanh');
      const editAccountStatus = document.getElementById('editAccountStatus');
      const editIsAdmin = document.getElementById('editIsAdmin');
      const editPassword = document.getElementById('editPassword');

      function openUserEditModal(user) {
        if (!userEditModal || !user) {
          return;
        }

        if (editUsername) editUsername.value = user.username || '';
        if (editUsernameDisplay) editUsernameDisplay.value = user.username || '';
        if (editFullname) editFullname.value = user.fullname || '';
        if (editPhone) {
          const loginIsPhone = /^0[35789]\d{8}$/.test(user.username || '');
          editPhone.value = loginIsPhone ? user.username : (user.phone || '');
          editPhone.readOnly = loginIsPhone;
          const note = document.getElementById('editPhoneNote');
          if (note) note.style.display = loginIsPhone ? 'block' : 'none';
        }
        if (editEmail) editEmail.value = user.email || '';
        if (editBoMon) editBoMon.value = user.boMon || '';
        if (editChucDanh) editChucDanh.value = user.chucDanh || 'Giáo viên';
        if (editAccountStatus) editAccountStatus.value = user.accountStatus || 'active';
        if (editIsAdmin) editIsAdmin.checked = Boolean(user.isAdmin);
        if (editPassword) editPassword.value = '';

        userEditModal.style.display = 'flex';
        userEditModal.style.pointerEvents = 'auto';
      }

      function closeUserEditModal() {
        if (!userEditModal) {
          return;
        }

        userEditModal.style.display = 'none';
        userEditModal.style.pointerEvents = 'none';
      }

      window.openUserEditModal = openUserEditModal;
      window.closeUserEditModal = closeUserEditModal;

      document.addEventListener('keydown', (event) => {
        if (event.key === 'Escape') {
          closeUserEditModal();
        }
      });
    </script>
<?php admin_render_shell_close(); ?>