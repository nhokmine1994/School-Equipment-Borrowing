<?php
include '../connect.php';
require_once 'admin_auth.php';
require_admin();
seb_require_admin_connection($conn, 'Tiếp nhận Báo hỏng & Báo lỗi');
require_once __DIR__ . '/../components/admin_layout.php';

$username = $_SESSION['user']['username'] ?? '';
$message = '';
$messageTone = 'success';
$csrf_token = generate_csrf_token();

$action = $_POST['action'] ?? '';
if ($_SERVER['REQUEST_METHOD'] === 'POST' && $action !== '') {
    if (!verify_csrf_token($_POST['csrf_token'] ?? '')) {
        $message = 'CSRF token không hợp lệ. Vui lòng thử lại.';
        $messageTone = 'danger';
    } else {
        if ($action === 'acknowledge') {
            $id = (int) ($_POST['id'] ?? 0);
            if ($id > 0) {
                $s = @sqlsrv_query($conn, "UPDATE AdminNotifications SET IsRead = 1 WHERE NotificationID = ?", [$id]);
                if (!$s) {
                    $s = @sqlsrv_query($conn, "UPDATE AdminNotifications SET IsRead = 1 WHERE ID = ?", [$id]);
                }
                $message = $s ? 'Đã tiếp nhận báo cáo và tắt thông báo.' : 'Cập nhật thất bại.';
                $messageTone = $s ? 'success' : 'danger';
            }
        } elseif ($action === 'acknowledge_all') {
            $s = @sqlsrv_query($conn, "UPDATE AdminNotifications SET IsRead = 1 WHERE LOWER(CAST(Type AS NVARCHAR(50))) IN (N'damage', N'bug') AND ISNULL(IsRead, 0) = 0");
            $message = $s ? 'Đã tiếp nhận toàn bộ báo hỏng & báo lỗi và tắt thông báo.' : 'Cập nhật thất bại.';
            $messageTone = $s ? 'success' : 'danger';
        } elseif ($action === 'delete') {
            $id = (int) ($_POST['id'] ?? 0);
            if ($id > 0) {
                $s = @sqlsrv_query($conn, "DELETE FROM AdminNotifications WHERE NotificationID = ?", [$id]);
                if (!$s) {
                    $s = @sqlsrv_query($conn, "DELETE FROM AdminNotifications WHERE ID = ?", [$id]);
                }
                $message = $s ? 'Đã xóa báo cáo.' : 'Xóa thất bại.';
                $messageTone = $s ? 'success' : 'danger';
            }
        }
    }
}

$filter = trim((string) ($_GET['filter'] ?? 'all'));
$reports = [];
$stmt = @sqlsrv_query($conn, "SELECT * FROM AdminNotifications WHERE LOWER(CAST(Type AS NVARCHAR(50))) IN (N'damage', N'bug') ORDER BY IsRead ASC, CreatedAt DESC");
if ($stmt) {
    while ($row = sqlsrv_fetch_array($stmt, SQLSRV_FETCH_ASSOC)) {
        $reports[] = $row;
    }
}

$totalCount = count($reports);
$unreadCount = 0;
$damageCount = 0;
$bugCount = 0;
foreach ($reports as $r) {
    $t = strtolower(trim((string) ($r['Type'] ?? '')));
    if (empty($r['IsRead'])) $unreadCount++;
    if ($t === 'damage') $damageCount++;
    if ($t === 'bug') $bugCount++;
}

$filteredReports = array_values(array_filter($reports, function ($r) use ($filter) {
    $t = strtolower(trim((string) ($r['Type'] ?? '')));
    $isRead = !empty($r['IsRead']);
    if ($filter === 'damage') return $t === 'damage';
    if ($filter === 'bug') return $t === 'bug';
    if ($filter === 'unread') return !$isRead;
    if ($filter === 'done') return $isRead;
    return true;
}));

admin_render_head('Báo hỏng & Báo lỗi');
admin_render_shell_open($username);
admin_render_nav('reports');
admin_render_page_intro(
    'Tiếp nhận Báo hỏng & Báo lỗi',
    'fa-triangle-exclamation',
    'Tổng hợp toàn bộ phản hồi báo hỏng thiết bị và báo lỗi hệ thống từ người dùng. Bấm Tiếp nhận để xử lý và tắt thông báo.'
);
?>

<?php if ($message !== ''): ?>
  <div class="admin-flash admin-flash-<?php echo $messageTone; ?>"><?php echo htmlspecialchars($message); ?></div>
<?php endif; ?>

<section class="admin-grid-4" style="margin-bottom: 20px;">
  <article class="admin-card admin-stat">
    <p class="admin-stat-label">Tổng báo cáo</p>
    <p class="admin-stat-value"><?php echo $totalCount; ?></p>
    <p class="admin-stat-desc">Tất cả báo hỏng &amp; báo lỗi</p>
  </article>
  <article class="admin-card admin-stat">
    <p class="admin-stat-label">Chưa tiếp nhận</p>
    <p class="admin-stat-value" style="color:#dc2626;"><?php echo $unreadCount; ?></p>
    <p class="admin-stat-desc">Đang hiển thị thông báo</p>
  </article>
  <article class="admin-card admin-stat">
    <p class="admin-stat-label">Báo hỏng thiết bị</p>
    <p class="admin-stat-value" style="color:#d97706;"><?php echo $damageCount; ?></p>
    <p class="admin-stat-desc">Sự cố hư hỏng cần bảo trì</p>
  </article>
  <article class="admin-card admin-stat">
    <p class="admin-stat-label">Báo lỗi hệ thống</p>
    <p class="admin-stat-value" style="color:#0284c7;"><?php echo $bugCount; ?></p>
    <p class="admin-stat-desc">Phản hồi &amp; góp ý từ người dùng</p>
  </article>
</section>

<section class="admin-card">
  <div class="admin-card-head" style="flex-wrap:wrap;gap:10px;">
    <div style="display:flex;gap:8px;flex-wrap:wrap;">
      <a href="admin_bao_cao.php?filter=all" class="admin-btn <?php echo $filter === 'all' ? 'admin-btn-primary' : 'admin-btn-soft'; ?>" style="text-decoration:none;">Tất cả (<?php echo $totalCount; ?>)</a>
      <a href="admin_bao_cao.php?filter=unread" class="admin-btn <?php echo $filter === 'unread' ? 'admin-btn-primary' : 'admin-btn-soft'; ?>" style="text-decoration:none;">Chưa tiếp nhận (<?php echo $unreadCount; ?>)</a>
      <a href="admin_bao_cao.php?filter=damage" class="admin-btn <?php echo $filter === 'damage' ? 'admin-btn-primary' : 'admin-btn-soft'; ?>" style="text-decoration:none;">Báo hỏng (<?php echo $damageCount; ?>)</a>
      <a href="admin_bao_cao.php?filter=bug" class="admin-btn <?php echo $filter === 'bug' ? 'admin-btn-primary' : 'admin-btn-soft'; ?>" style="text-decoration:none;">Báo lỗi (<?php echo $bugCount; ?>)</a>
      <a href="admin_bao_cao.php?filter=done" class="admin-btn <?php echo $filter === 'done' ? 'admin-btn-primary' : 'admin-btn-soft'; ?>" style="text-decoration:none;">Đã tiếp nhận</a>
    </div>
    <?php if ($unreadCount > 0): ?>
      <form method="POST" style="margin:0;">
        <input type="hidden" name="csrf_token" value="<?php echo htmlspecialchars($csrf_token); ?>">
        <input type="hidden" name="action" value="acknowledge_all">
        <button type="submit" class="admin-btn admin-btn-primary"><i class="fas fa-check-double"></i> Tiếp nhận tất cả &amp; Tắt thông báo</button>
      </form>
    <?php endif; ?>
  </div>

  <div class="admin-card-body">
    <?php if (empty($filteredReports)): ?>
      <div class="admin-empty">Không có báo cáo nào trong mục này.</div>
    <?php else: ?>
      <table class="admin-table">
        <thead>
          <tr>
            <th style="width:120px;">Phân loại</th>
            <th>Tiêu đề &amp; Nội dung chi tiết</th>
            <th style="width:140px;">Thời gian</th>
            <th style="width:120px;">Trạng thái</th>
            <th style="width:185px;text-align:right;">Hành động</th>
          </tr>
        </thead>
        <tbody>
          <?php foreach ($filteredReports as $r):
            $rid = (int) ($r['NotificationID'] ?? $r['ID'] ?? 0);
            $isDamage = strtolower(trim((string) ($r['Type'] ?? ''))) === 'damage';
            $isRead = !empty($r['IsRead']);
            $created = $r['CreatedAt'] ?? '';
            $timeStr = (is_object($created) && method_exists($created, 'format')) ? $created->format('d/m/Y H:i') : (string) $created;
          ?>
            <tr style="<?php echo $isRead ? 'opacity:0.7;' : 'background:#fffbeb;'; ?>">
              <td>
                <span class="admin-chip <?php echo $isDamage ? 'admin-chip-warning' : 'admin-chip-danger'; ?>">
                  <i class="fas <?php echo $isDamage ? 'fa-screwdriver-wrench' : 'fa-bug'; ?>" style="margin-right:4px;"></i>
                  <?php echo $isDamage ? 'Báo hỏng' : 'Báo lỗi'; ?>
                </span>
              </td>
              <td>
                <div style="font-weight:700;color:#0f172a;margin-bottom:3px;"><?php echo htmlspecialchars((string) ($r['Title'] ?? '')); ?></div>
                <div style="font-size:13px;color:#475569;white-space:pre-wrap;"><?php echo htmlspecialchars((string) ($r['Message'] ?? '')); ?></div>
              </td>
              <td style="font-size:12.5px;color:#64748b;"><?php echo htmlspecialchars($timeStr); ?></td>
              <td>
                <span class="admin-chip <?php echo $isRead ? 'admin-chip-success' : 'admin-chip-danger'; ?>">
                  <?php echo $isRead ? 'Đã tiếp nhận' : 'Chờ tiếp nhận'; ?>
                </span>
              </td>
              <td style="text-align:right;white-space:nowrap;">
                <?php if (!$isRead): ?>
                  <form method="POST" style="display:inline;margin:0;">
                    <input type="hidden" name="csrf_token" value="<?php echo htmlspecialchars($csrf_token); ?>">
                    <input type="hidden" name="action" value="acknowledge">
                    <input type="hidden" name="id" value="<?php echo $rid; ?>">
                    <button type="submit" class="admin-btn admin-btn-primary" style="padding:5px 10px;font-size:12px;"><i class="fas fa-check"></i> Tiếp nhận</button>
                  </form>
                <?php endif; ?>
                <form method="POST" style="display:inline;margin:0;" onsubmit="return confirm('Xóa báo cáo này?');">
                  <input type="hidden" name="csrf_token" value="<?php echo htmlspecialchars($csrf_token); ?>">
                  <input type="hidden" name="action" value="delete">
                  <input type="hidden" name="id" value="<?php echo $rid; ?>">
                  <button type="submit" class="admin-btn admin-btn-danger" style="padding:5px 9px;font-size:12px;" title="Xóa"><i class="fas fa-trash"></i></button>
                </form>
              </td>
            </tr>
          <?php endforeach; ?>
        </tbody>
      </table>
    <?php endif; ?>
  </div>
</section>
<?php admin_render_shell_close(); ?>
