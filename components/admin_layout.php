<?php

function admin_render_head(string $pageTitle): void
{
    $title = htmlspecialchars($pageTitle, ENT_QUOTES, 'UTF-8');
    echo <<<HTML
<!doctype html>
<html lang="vi">
<head>
  <meta charset="utf-8">
  <meta name="viewport" content="width=device-width,initial-scale=1">
  <title>{$title} - SEB</title>
  <link rel="preconnect" href="https://fonts.googleapis.com">
  <link rel="preconnect" href="https://fonts.gstatic.com" crossorigin>
  <link href="https://fonts.googleapis.com/css2?family=Inter:wght@400;500;600;700;800&display=swap" rel="stylesheet">
  <link rel="stylesheet" href="https://cdnjs.cloudflare.com/ajax/libs/font-awesome/6.4.0/css/all.min.css">
  <link rel="stylesheet" href="../CSS/main.css">
  <link rel="stylesheet" href="../CSS/admin.css?v=20261214">
</head>
HTML;
}

function admin_render_shell_open(string $username = '', string $containerClass = ''): void
{
    $extraClass = trim($containerClass) !== '' ? ' ' . htmlspecialchars(trim($containerClass), ENT_QUOTES, 'UTF-8') : '';
    $sessionDisplay = trim((string) ($_SESSION['user']['display_name'] ?? $_SESSION['user']['name'] ?? $_SESSION['user']['full_name'] ?? ''));
    $resolvedName = $sessionDisplay !== '' ? $sessionDisplay : trim($username);
    $userBadge = '';
    if ($resolvedName !== '') {
        $userLabel = htmlspecialchars($resolvedName, ENT_QUOTES, 'UTF-8');
        $titleAttr = htmlspecialchars($username !== '' && $username !== $resolvedName ? "Tài khoản quản trị ({$username})" : 'Tài khoản quản trị', ENT_QUOTES, 'UTF-8');
        $userBadge = <<<HTML
      <div class="header-right admin-header-meta">
        <span class="admin-user-badge" title="{$titleAttr}">
          <i class="fas fa-user-shield" aria-hidden="true"></i>
          <span>{$userLabel}</span>
        </span>
      </div>
HTML;
    }
    echo <<<HTML
<body class="admin-theme">
  <div class="system-container admin-container{$extraClass}">
    <header class="header-banner admin-header-banner">
      <div class="header-logo-box">
        <img src="../Images/logo.jpg" alt="Logo BÌNH SƠN">
      </div>
      <div class="header-title-group">
        <h2>TRƯỜNG TRUNG HỌC CƠ SỞ BÌNH SƠN</h2>
        <h1>HỆ THỐNG MƯỢN/TRẢ THIẾT BỊ ( SEB )</h1>
      </div>
{$userBadge}
    </header>
    <div class="admin-mode-strip" role="status">
      <i class="fas fa-shield-halved" aria-hidden="true"></i>
      <span>Chế độ quản trị viên</span>
    </div>
HTML;
}

function admin_render_nav(string $active = ''): void
{
    $items = [
        'panel' => ['admin_panel.php', 'Tổng quan', 'fa-gauge-high'],
        'devices' => ['admin_thiet_bi.php', 'Thiết bị', 'fa-boxes-stacked'],
        'users' => ['admin_users.php', 'Người dùng', 'fa-users'],
        'borrows' => ['admin_borrows.php', 'Duyệt mượn', 'fa-clipboard-check'],
        'reports' => ['admin_bao_cao.php', 'Báo hỏng & Lỗi', 'fa-triangle-exclamation'],
        'maintenance' => ['admin_bao_tri.php', 'Bảo trì', 'fa-tools'],
        'stats' => ['admin_thong_ke.php', 'Thống kê', 'fa-chart-pie'],
        'news' => ['admin_tin_tuc.php', 'Tin tức', 'fa-newspaper'],
    ];

    echo '<div class="admin-workspace-shell">';
    echo '<aside class="admin-sidebar" aria-label="Menu quản trị">';
    echo '<div class="admin-sidebar-title">Quản trị SEB</div>';
    echo '<nav class="admin-sidebar-nav">';

    global $conn;
    $unreadReportBadge = 0;
    if (!empty($conn) && function_exists('seb_count_unread_admin_reports')) {
        $unreadReportBadge = seb_count_unread_admin_reports($conn);
    }

    foreach ($items as $key => $item) {
        $href = htmlspecialchars($item[0], ENT_QUOTES, 'UTF-8');
        $label = htmlspecialchars($item[1], ENT_QUOTES, 'UTF-8');
        $icon = htmlspecialchars($item[2], ENT_QUOTES, 'UTF-8');
        $isActive = ($active === $key) || ($active === 'tin_tuc_page_news' && $key === 'news');
        $class = 'admin-side-link' . ($isActive ? ' active' : '');
        $badgeHtml = '';
        if ($key === 'reports' && $unreadReportBadge > 0) {
            $badgeHtml = '<span style="margin-left:auto;min-width:20px;height:20px;padding:0 6px;border-radius:999px;background:#dc2626;color:#fff;font-size:11px;font-weight:700;display:inline-flex;align-items:center;justify-content:center;">' . $unreadReportBadge . '</span>';
        }
        echo "<a class=\"{$class}\" href=\"{$href}\" aria-label=\"{$label}\" title=\"{$label}\"><i class=\"fas {$icon}\" aria-hidden=\"true\"></i><span>{$label}</span>{$badgeHtml}</a>";
    }

    echo '<div class="admin-sidebar-sep"></div>';
    echo '<a class="admin-side-link" href="../index.php" aria-label="Về trang chủ" title="Về trang chủ"><i class="fas fa-house" aria-hidden="true"></i><span>Về trang chủ</span></a>';
    echo '<a class="admin-side-link admin-side-logout" href="admin_login.php?action=logout" aria-label="Đăng xuất" title="Đăng xuất"><i class="fas fa-right-from-bracket" aria-hidden="true"></i><span>Đăng xuất</span></a>';
    echo '</nav></aside>';
    echo '<main class="admin-main-area">';
}

function admin_render_page_intro(string $heading, string $icon = 'fa-user-shield', string $subtitle = ''): void
{
    $headingText = htmlspecialchars($heading, ENT_QUOTES, 'UTF-8');
    $iconClass = preg_match('/^fa-[a-z0-9-]+$/i', $icon) ? $icon : 'fa-user-shield';
    $subtitleHtml = '';

    if ($subtitle !== '') {
        $subtitleText = htmlspecialchars($subtitle, ENT_QUOTES, 'UTF-8');
        $subtitleHtml = "<p class=\"admin-page-subtitle\">{$subtitleText}</p>";
    }

    echo <<<HTML
    <section class="section-wrapper admin-section">
      <div class="section-heading">
        <i class="fas {$iconClass}" aria-hidden="true"></i>
        {$headingText}
      </div>
      <div class="admin-content">
        {$subtitleHtml}
HTML;
}

function admin_render_shell_close(): void
{
    echo <<<HTML
      </div>
    </section>
    </main>
    </div>
  </div>
  <button type="button" id="adminBackToTop" title="Về đầu trang" aria-label="Về đầu trang"
    style="display:none;position:fixed;right:20px;bottom:22px;z-index:900;width:40px;height:40px;border-radius:50%;border:1px solid #cbd5e1;background:#ffffff;color:#0f4c81;font-size:15px;cursor:pointer;box-shadow:0 6px 18px rgba(15,23,42,0.16);align-items:center;justify-content:center;">
    <i class="fas fa-arrow-up"></i>
  </button>
  <script>
  (function () {
    // 1. Nút về đầu trang cho tất cả trang Admin
    var topBtn = document.getElementById('adminBackToTop');
    if (topBtn) {
      window.addEventListener('scroll', function () {
        topBtn.style.display = window.scrollY > 240 ? 'inline-flex' : 'none';
      }, { passive: true });
      topBtn.addEventListener('click', function () {
        window.scrollTo({ top: 0, behavior: 'smooth' });
      });
    }

    // 2. Popup thông báo tự tắt sau 5s (hoặc click ra ngoài) cho mọi thao tác thêm/sửa/xóa/đăng ký
    var flash = document.querySelector('.admin-flash');
    if (flash && flash.textContent.trim() !== '') {
      var isErr = flash.classList.contains('admin-flash-danger');
      var overlay = document.createElement('div');
      overlay.style.cssText = 'position:fixed;inset:0;background:rgba(15,23,42,0.42);backdrop-filter:blur(2px);z-index:9999;display:flex;align-items:center;justify-content:center;padding:16px;';
      overlay.innerHTML =
        '<div style="background:#fff;border-radius:14px;max-width:410px;width:100%;padding:24px;text-align:center;box-shadow:0 22px 55px rgba(15,23,42,0.26);">' +
          '<div style="width:52px;height:52px;border-radius:50%;margin:0 auto 12px;display:flex;align-items:center;justify-content:center;font-size:24px;background:' + (isErr ? '#fee2e2;color:#dc2626;' : '#dcfce7;color:#16a34a;') + '">' +
            '<i class="fas ' + (isErr ? 'fa-circle-exclamation' : 'fa-check-circle') + '"></i>' +
          '</div>' +
          '<h3 style="margin:0 0 8px;font-size:17px;color:#0f172a;">' + (isErr ? 'Thông báo lỗi' : 'Thao tác thành công') + '</h3>' +
          '<p style="margin:0 0 14px;font-size:14px;color:#475569;line-height:1.5;">' + flash.textContent.trim().replace(/</g, '&lt;') + '</p>' +
          '<div style="font-size:11.5px;color:#94a3b8;margin-bottom:12px;">Tự động đóng sau 5 giây hoặc nhấn ra ngoài để đóng</div>' +
          '<button type="button" id="adminPopupOkBtn" class="admin-btn admin-btn-primary" style="padding:8px 22px;">Đã hiểu</button>' +
        '</div>';
      document.body.appendChild(overlay);
      var closePopup = function () { if (overlay.parentNode) overlay.parentNode.removeChild(overlay); };
      overlay.addEventListener('click', function (e) { if (e.target === overlay) closePopup(); });
      var okBtn = document.getElementById('adminPopupOkBtn');
      if (okBtn) okBtn.addEventListener('click', closePopup);
      setTimeout(closePopup, 5000);
    }
  })();
  </script>
</body>
</html>
HTML;
}

function admin_render_footer(): void
{
    echo <<<HTML
  </div>
</body>
</html>
HTML;
}
