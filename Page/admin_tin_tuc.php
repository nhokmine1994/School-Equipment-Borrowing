<?php
include '../connect.php';
require_once 'admin_auth.php';
require_admin();
seb_require_admin_connection($conn, 'Đăng tin tức');

$username = $_SESSION['user']['username'] ?? '';
$authorDisplay = trim((string) ($_SESSION['user']['display_name'] ?? $_SESSION['user']['name'] ?? $username));
if ($authorDisplay === '') {
    $authorDisplay = 'Quản trị viên';
}
$message = '';
$messageTone = 'success';
$csrf_token = generate_csrf_token();

// Các LoaiThongBao hợp lệ theo CHECK constraint CK_LoaiThongBao
$loaiHopsLe = ['Bổ sung', 'Sửa chữa', 'Cập nhật', 'Bảo trì'];

function seb_sanitize_news_html($html)
{
    $html = (string) $html;
    $html = preg_replace('#<(script|style|iframe|object|embed|form)[^>]*>.*?</\1>#is', '', $html);
    $html = preg_replace('#<(script|style|iframe|object|embed)[^>]*?/?>#is', '', $html);
    $allowed = '<p><br><h2><h3><h4><strong><b><em><i><u><s><ul><ol><li><blockquote><a><img><figure><figcaption><hr><div><span>';
    $clean = strip_tags($html, $allowed);
    // Gỡ toàn bộ thuộc tính on* và javascript:
    $clean = preg_replace('/\son[a-z]+\s*=\s*(?:"[^"]*"|\'[^\']*\'|[^\s>]+)/i', '', $clean);
    $clean = preg_replace('/(href|src)\s*=\s*(["\'])\s*javascript:[^"\']*\2/i', '$1=$2#$2', $clean);
    return trim($clean);
}

$action = $_POST['action'] ?? $_GET['action'] ?? '';

// === AJAX upload ảnh bìa hoặc ảnh chèn trong bài viết (lưu vào Images/news/) ===
if ($_SERVER['REQUEST_METHOD'] === 'POST' && $action === 'upload_news_image') {
    header('Content-Type: application/json; charset=UTF-8');
    if (!verify_csrf_token($_POST['csrf_token'] ?? '')) {
        http_response_code(403);
        echo json_encode(['ok' => false, 'error' => 'CSRF token không hợp lệ.'], JSON_UNESCAPED_UNICODE);
        exit;
    }
    $file = $_FILES['image'] ?? null;
    $newsDir = __DIR__ . '/../Images/news/';
    $res = validate_and_upload_file($file, ['jpg', 'jpeg', 'png', 'gif', 'webp'], $newsDir);
    if (empty($res['success']) || empty($res['filename'])) {
        echo json_encode(['ok' => false, 'error' => $res['message'] ?? 'Không thể tải ảnh lên.'], JSON_UNESCAPED_UNICODE);
        exit;
    }
    $relPath = 'Images/news/' . $res['filename'];
    echo json_encode([
        'ok' => true,
        'filename' => $res['filename'],
        'path' => $relPath,
        'previewUrl' => '../' . $relPath,
    ], JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
    exit;
}

// === Lấy THÔNG TIN TRÍCH DẪN từ link URL bài báo ===
if ($action === 'fetch_url') {
    header('Content-Type: application/json; charset=UTF-8');
    $url = trim((string) ($_GET['url'] ?? $_POST['url'] ?? ''));
    if ($url === '' || !preg_match('#^https?://#i', $url)) {
        echo json_encode(['ok' => false, 'error' => 'URL không hợp lệ (cần bắt đầu bằng http:// hoặc https://).']);
        exit;
    }

    $html = false;
    if (function_exists('curl_init')) {
        $ch = curl_init($url);
        curl_setopt_array($ch, [
            CURLOPT_RETURNTRANSFER => true,
            CURLOPT_FOLLOWLOCATION => true,
            CURLOPT_MAXREDIRS => 5,
            CURLOPT_TIMEOUT => 12,
            CURLOPT_ENCODING => '',
            CURLOPT_SSL_VERIFYPEER => false,
            CURLOPT_SSL_VERIFYHOST => false,
            CURLOPT_HTTPHEADER => [
                'User-Agent: Mozilla/5.0 (Windows NT 10.0; Win64; x64) AppleWebKit/537.36 (KHTML, like Gecko) Chrome/124.0.0.0 Safari/537.36',
                'Accept-Language: vi-VN,vi;q=0.9,en;q=0.8',
            ],
        ]);
        $html = curl_exec($ch);
        curl_close($ch);
    } else {
        $ctx = stream_context_create([
            'http' => [
                'method' => 'GET',
                'timeout' => 12,
                'follow_location' => 1,
                'header' => "User-Agent: Mozilla/5.0\r\nAccept-Language: vi-VN,vi;q=0.9\r\nAccept-Encoding: identity\r\n",
            ],
            'ssl' => ['verify_peer' => false, 'verify_peer_name' => false],
        ]);
        $html = @file_get_contents($url, false, $ctx);
    }
    if (is_string($html) && substr($html, 0, 2) === "\x1f\x8b" && function_exists('gzdecode')) {
        $decoded = @gzdecode($html);
        if ($decoded !== false) $html = $decoded;
    }
    if ($html === false || trim((string) $html) === '') {
        echo json_encode(['ok' => false, 'error' => 'Không thể tải nội dung từ URL này.']);
        exit;
    }

    $parsedUrl = parse_url($url);
    $host = $parsedUrl['host'] ?? '';
    $dom = new DOMDocument();
    @$dom->loadHTML('<?xml encoding="utf-8" ?>' . $html, LIBXML_NOERROR | LIBXML_NOWARNING);
    $xpath = new DOMXPath($dom);

    $title = '';
    $ogTitle = $xpath->query('//meta[@property="og:title"]/@content');
    if ($ogTitle && $ogTitle->length > 0) $title = trim((string) $ogTitle->item(0)->nodeValue);
    if ($title === '') {
        $tNodes = $xpath->query('//title');
        if ($tNodes && $tNodes->length > 0) $title = trim((string) $tNodes->item(0)->textContent);
    }

    $summary = '';
    foreach (['//meta[@property="og:description"]/@content', '//meta[@name="description"]/@content'] as $q) {
        $nodes = $xpath->query($q);
        if ($nodes && $nodes->length > 0) {
            $summary = trim(preg_replace('/\s+/u', ' ', (string) $nodes->item(0)->nodeValue));
            if ($summary !== '') break;
        }
    }
    if ($summary === '') {
        $pNodes = $xpath->query('//article//p | //main//p | //p');
        if ($pNodes) {
            foreach ($pNodes as $p) {
                $text = trim(preg_replace('/\s+/u', ' ', (string) $p->textContent));
                if (mb_strlen($text, 'UTF-8') >= 35) { $summary = $text; break; }
            }
        }
    }
    if (mb_strlen($summary, 'UTF-8') > 320) {
        $summary = rtrim(mb_substr($summary, 0, 320, 'UTF-8')) . '…';
    }

    $siteName = '';
    $siteNodes = $xpath->query('//meta[@property="og:site_name"]/@content');
    if ($siteNodes && $siteNodes->length > 0) $siteName = trim((string) $siteNodes->item(0)->nodeValue);
    if ($siteName === '') $siteName = preg_replace('/^www\./i', '', $host);

    echo json_encode([
        'ok' => true,
        'title' => $title,
        'summary' => $summary,
        'source' => $siteName,
        'sourceUrl' => $url,
    ], JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
    exit;
}

if ($_SERVER['REQUEST_METHOD'] === 'POST' && $action !== '') {
    if (!verify_csrf_token($_POST['csrf_token'] ?? '')) {
        $message = 'CSRF token không hợp lệ. Vui lòng thử lại!';
        $messageTone = 'danger';
    } else {
        $maTin = (int) ($_POST['ma_tin'] ?? 0);
        if ($action === 'add' || $action === 'edit') {
            $loaiTin = trim((string) ($_POST['loai_tin'] ?? 'Bổ sung'));
            $tieuDe = trim((string) ($_POST['tieu_de'] ?? ''));
            $noiDungRaw = (string) ($_POST['noi_dung'] ?? '');
            $noiDung = seb_sanitize_news_html($noiDungRaw);
            $plainCheck = trim(html_entity_decode(strip_tags($noiDung), ENT_QUOTES, 'UTF-8'));
            $trangThai = trim((string) ($_POST['trang_thai'] ?? 'Hiển thị'));
            $hinhAnh = trim((string) ($_POST['hinh_anh'] ?? ''));
            $nguonLink = trim((string) ($_POST['nguon_link'] ?? ''));

            // Hỗ trợ upload trực tiếp file ảnh bìa nếu người dùng chọn file mà chưa bấm upload AJAX
            if (!empty($_FILES['cover_file']) && ($_FILES['cover_file']['error'] ?? UPLOAD_ERR_NO_FILE) === UPLOAD_ERR_OK) {
                $upRes = validate_and_upload_file($_FILES['cover_file'], ['jpg', 'jpeg', 'png', 'gif', 'webp'], __DIR__ . '/../Images/news/');
                if (!empty($upRes['success']) && !empty($upRes['filename'])) {
                    $hinhAnh = 'Images/news/' . $upRes['filename'];
                }
            }

            if (!in_array($loaiTin, $loaiHopsLe, true)) {
                $message = 'Loại tin không hợp lệ. Chọn một trong: ' . implode(', ', $loaiHopsLe);
                $messageTone = 'danger';
            } elseif ($tieuDe === '') {
                $message = 'Tiêu đề bài viết không được bỏ trống!';
                $messageTone = 'danger';
            } elseif ($plainCheck === '' && stripos($noiDung, '<img') === false) {
                $message = 'Nội dung bài viết không được bỏ trống!';
                $messageTone = 'danger';
            } else {
                if ($action === 'edit' && $maTin > 0) {
                    $stmt = @sqlsrv_query(
                        $conn,
                        "UPDATE ThongBao SET LoaiThongBao = ?, TieuDe = ?, NoiDung = ?, HinhAnh = ?, NguonLink = ?, TrangThai = ? WHERE MaThongBao = ?",
                        [$loaiTin, $tieuDe, $noiDung, $hinhAnh !== '' ? $hinhAnh : null, $nguonLink !== '' ? $nguonLink : null, $trangThai, $maTin]
                    );
                    $message = $stmt ? 'Đã cập nhật bài viết thành công!' : 'Cập nhật bài viết thất bại.';
                    $messageTone = $stmt ? 'success' : 'danger';
                } else {
                    $stmt = @sqlsrv_query(
                        $conn,
                        "INSERT INTO ThongBao (LoaiThongBao, TieuDe, NoiDung, HinhAnh, NguonLink, NgayDang, NguoiDang, TrangThai) VALUES (?, ?, ?, ?, ?, GETDATE(), ?, ?)",
                        [$loaiTin, $tieuDe, $noiDung, $hinhAnh !== '' ? $hinhAnh : null, $nguonLink !== '' ? $nguonLink : null, $authorDisplay, $trangThai]
                    );
                    if ($stmt) {
                        $message = 'Xuất bản bài tin tức thành công!';
                        add_admin_notification($conn, 'news', 'Tin tức mới đã đăng', 'Bài viết "' . $tieuDe . '" [' . $loaiTin . '] đã được đăng.', 'admin_tin_tuc.php');
                    } else {
                        $message = 'Đăng tin thất bại (lỗi database).';
                        $messageTone = 'danger';
                    }
                }
            }
        } elseif ($action === 'delete') {
            if ($maTin <= 0) {
                $message = 'ID tin không hợp lệ!';
                $messageTone = 'danger';
            } else {
                $stmt = @sqlsrv_query($conn, "DELETE FROM ThongBao WHERE MaThongBao = ?", [$maTin]);
                $message = $stmt ? 'Xóa tin thành công.' : 'Xóa thất bại.';
                $messageTone = $stmt ? 'success' : 'danger';
            }
        } elseif ($action === 'toggle') {
            if ($maTin <= 0) {
                $message = 'ID tin không hợp lệ!';
                $messageTone = 'danger';
            } else {
                $stmt = @sqlsrv_query($conn, "UPDATE ThongBao SET TrangThai = CASE WHEN LOWER(TrangThai) = N'hiển thị' THEN N'Ẩn' ELSE N'Hiển thị' END WHERE MaThongBao = ?", [$maTin]);
                $message = $stmt ? 'Đổi trạng thái thành công.' : 'Cập nhật thất bại.';
                $messageTone = $stmt ? 'success' : 'danger';
            }
        }
    }
}

$news = [];
$newsStmt = @sqlsrv_query($conn, "SELECT MaThongBao, LoaiThongBao, TieuDe, NoiDung, HinhAnh, NguonLink, NgayDang, NguoiDang, TrangThai FROM ThongBao ORDER BY NgayDang DESC, MaThongBao DESC");
if ($newsStmt) {
    while ($row = sqlsrv_fetch_array($newsStmt, SQLSRV_FETCH_ASSOC)) {
        $news[] = $row;
    }
}

require_once __DIR__ . '/../components/admin_layout.php';
admin_render_head('Tòa soạn tin tức');
admin_render_shell_open($username);
admin_render_nav('tin_tuc_page_news');
admin_render_page_intro(
    'Tòa soạn & Đăng tin tức',
    'fa-newspaper',
    'Giao diện biên tập báo chí trực quan: tiêu đề lớn, trình soạn thảo định dạng, chèn ảnh trong bài, ảnh bìa 16:9 và xem trước ngay.'
);
?>
<style>
  .cms-grid { display: grid; grid-template-columns: minmax(0, 1fr) 310px; gap: 18px; align-items: start; }
  @media (max-width: 980px) { .cms-grid { grid-template-columns: 1fr; } }
  .cms-headline { width: 100%; font-size: 20px; font-weight: 700; padding: 12px 14px; border: 1.5px solid #cbd5e1; border-radius: 10px; color: #0f172a; box-sizing: border-box; }
  .cms-headline:focus { outline: none; border-color: #0284c7; box-shadow: 0 0 0 3px rgba(2,132,199,0.14); }
  .cms-editor-shell { border: 1.5px solid #cbd5e1; border-radius: 12px; overflow: hidden; background: #fff; }
  .cms-toolbar { display: flex; flex-wrap: wrap; align-items: center; gap: 4px; padding: 8px 10px; background: #f8fafc; border-bottom: 1px solid #e2e8f0; }
  .cms-tb-btn { border: 1px solid transparent; background: transparent; color: #334155; padding: 6px 9px; border-radius: 6px; cursor: pointer; font-size: 13px; font-weight: 600; display: inline-flex; align-items: center; gap: 4px; }
  .cms-tb-btn:hover { background: #e2e8f0; color: #0f172a; }
  .cms-tb-sep { width: 1px; height: 20px; background: #cbd5e1; margin: 0 4px; }
  .cms-tabs { margin-left: auto; display: inline-flex; background: #e2e8f0; border-radius: 8px; padding: 2px; gap: 2px; }
  .cms-tab-btn { border: 0; background: transparent; color: #475569; padding: 5px 10px; border-radius: 6px; font-size: 12.5px; font-weight: 600; cursor: pointer; }
  .cms-tab-btn.active { background: #fff; color: #0369a1; box-shadow: 0 1px 3px rgba(15,23,42,0.12); }
  .cms-canvas { min-height: 320px; max-height: 560px; overflow-y: auto; padding: 18px 20px; font-size: 15px; line-height: 1.75; color: #1e293b; outline: none; }
  .cms-canvas:empty::before { content: attr(data-placeholder); color: #94a3b8; pointer-events: none; }
  .cms-canvas h2 { font-size: 20px; margin: 16px 0 8px; color: #0f172a; }
  .cms-canvas h3 { font-size: 17px; margin: 14px 0 6px; color: #0f172a; }
  .cms-canvas blockquote { border-left: 4px solid #0284c7; margin: 12px 0; padding: 8px 14px; background: #f0f9ff; color: #334155; font-style: italic; border-radius: 0 8px 8px 0; }
  .cms-canvas figure { margin: 14px 0; text-align: center; }
  .cms-canvas img { max-width: 100%; height: auto; border-radius: 8px; border: 1px solid #e2e8f0; }
  .cms-canvas figcaption { font-size: 12.5px; color: #64748b; margin-top: 6px; font-style: italic; }
  .cms-preview-pane { display: none; min-height: 320px; padding: 22px 24px; background: #fff; }
  .cms-sidebar-box { background: #f8fafc; border: 1px solid #e2e8f0; border-radius: 12px; padding: 14px; margin-bottom: 14px; }
  .cms-sidebar-title { font-size: 13px; font-weight: 700; color: #0f4c81; text-transform: uppercase; letter-spacing: 0.04em; margin: 0 0 10px; display: flex; align-items: center; gap: 6px; }
  .cms-cover-drop { border: 2px dashed #cbd5e1; border-radius: 10px; background: #fff; aspect-ratio: 16/9; display: flex; flex-direction: column; align-items: center; justify-content: center; text-align: center; cursor: pointer; overflow: hidden; position: relative; padding: 10px; }
  .cms-cover-drop:hover { border-color: #0284c7; background: #f0f9ff; }
  .cms-cover-drop img { width: 100%; height: 100%; object-fit: cover; position: absolute; inset: 0; }
</style>

<?php if (!empty($message)): ?>
  <div class="admin-flash admin-flash-<?php echo $messageTone; ?>"><?php echo htmlspecialchars($message); ?></div>
<?php endif; ?>

<section class="admin-card" style="margin-bottom: 18px;">
  <div class="admin-card-head" style="flex-wrap:wrap;gap:10px;">
    <div>
      <h2 class="admin-card-title" id="cmsFormHeading"><i class="fas fa-pen-nib" style="color:#0284c7;"></i> Soạn bài viết mới</h2>
      <p class="admin-card-note">Định dạng bài báo trực quan, chèn ảnh minh họa ngay trong bài và xem trước trước khi xuất bản.</p>
    </div>
    <button type="button" id="cmsCancelEditBtn" class="admin-btn admin-btn-soft" style="display:none;" onclick="resetCmsForm()"><i class="fas fa-plus"></i> Chuyển sang viết bài mới</button>
  </div>
  <div class="admin-card-body">
    <form method="POST" enctype="multipart/form-data" id="cmsNewsForm">
      <input type="hidden" name="action" id="cmsAction" value="add">
      <input type="hidden" name="ma_tin" id="cmsMaTin" value="0">
      <input type="hidden" name="csrf_token" value="<?php echo htmlspecialchars($csrf_token); ?>">

      <div class="cms-grid">
        <!-- Cột trái: Biên tập nội dung chính -->
        <div style="min-width:0;display:grid;gap:14px;">
          <div>
            <label for="tieu_de" style="display:block;font-weight:700;font-size:13px;color:#334155;margin-bottom:6px;">Tiêu đề bài viết *</label>
            <input class="cms-headline" type="text" name="tieu_de" id="tieu_de" placeholder="Nhập tiêu đề bài viết (VD: Thông báo bảo trì hệ thống máy chiếu phòng học...)" required>
          </div>

          <div class="cms-editor-shell">
            <div class="cms-toolbar" role="toolbar" aria-label="Công cụ định dạng bài viết">
              <button type="button" class="cms-tb-btn" title="Tiêu đề mục lớn (H2)" onclick="cmsCmd('formatBlock','H2')">H2</button>
              <button type="button" class="cms-tb-btn" title="Tiêu đề mục nhỏ (H3)" onclick="cmsCmd('formatBlock','H3')">H3</button>
              <button type="button" class="cms-tb-btn" title="Đoạn văn thường" onclick="cmsCmd('formatBlock','P')">P</button>
              <span class="cms-tb-sep"></span>
              <button type="button" class="cms-tb-btn" title="In đậm (Ctrl+B)" onclick="cmsCmd('bold')"><i class="fas fa-bold"></i></button>
              <button type="button" class="cms-tb-btn" title="In nghiêng (Ctrl+I)" onclick="cmsCmd('italic')"><i class="fas fa-italic"></i></button>
              <button type="button" class="cms-tb-btn" title="Gạch chân (Ctrl+U)" onclick="cmsCmd('underline')"><i class="fas fa-underline"></i></button>
              <span class="cms-tb-sep"></span>
              <button type="button" class="cms-tb-btn" title="Danh sách chấm" onclick="cmsCmd('insertUnorderedList')"><i class="fas fa-list-ul"></i></button>
              <button type="button" class="cms-tb-btn" title="Danh sách số" onclick="cmsCmd('insertOrderedList')"><i class="fas fa-list-ol"></i></button>
              <button type="button" class="cms-tb-btn" title="Trích dẫn nổi bật" onclick="cmsCmd('formatBlock','BLOCKQUOTE')"><i class="fas fa-quote-left"></i></button>
              <button type="button" class="cms-tb-btn" title="Đường kẻ phân cách" onclick="cmsCmd('insertHorizontalRule')"><i class="fas fa-minus"></i></button>
              <span class="cms-tb-sep"></span>
              <button type="button" class="cms-tb-btn" title="Chèn liên kết" onclick="cmsInsertLink()"><i class="fas fa-link"></i></button>
              <button type="button" class="cms-tb-btn" title="Chèn ảnh vào bài viết" onclick="document.getElementById('cmsInlineImageInput').click()" style="color:#0369a1;"><i class="fas fa-image"></i> Chèn ảnh</button>
              <input type="file" id="cmsInlineImageInput" accept="image/*" style="display:none;">
              <button type="button" class="cms-tb-btn" title="Xóa định dạng" onclick="cmsCmd('removeFormat')"><i class="fas fa-eraser"></i></button>
              <div class="cms-tabs">
                <button type="button" class="cms-tab-btn active" id="tabEditBtn" onclick="cmsSwitchTab('edit')">Soạn thảo</button>
                <button type="button" class="cms-tab-btn" id="tabPreviewBtn" onclick="cmsSwitchTab('preview')">Xem trước</button>
              </div>
            </div>

            <div id="cmsEditorCanvas" class="cms-canvas" contenteditable="true" data-placeholder="Bắt đầu viết nội dung bài báo tại đây... Bạn có thể bôi đen chữ để in đậm/nghiêng, tạo mục H2/H3, trích dẫn hoặc bấm 'Chèn ảnh' để thêm hình ảnh minh họa."></div>
            <div id="cmsPreviewPane" class="cms-preview-pane"></div>
            <textarea name="noi_dung" id="noi_dung" style="display:none;"></textarea>
          </div>
          <div style="display:flex;justify-content:space-between;align-items:center;font-size:12px;color:#64748b;">
            <span id="cmsWordCount">0 từ · ~1 phút đọc</span>
            <span id="cmsInlineUploadStatus" style="color:#0369a1;"></span>
          </div>

          <details style="background:#f8fafc;border:1px dashed #cbd5e1;border-radius:10px;padding:10px 14px;">
            <summary style="cursor:pointer;font-weight:600;font-size:13px;color:#0f4c81;"><i class="fas fa-link" style="margin-right:6px;"></i>Lấy nhanh tiêu đề &amp; tóm tắt trích dẫn từ link báo (tùy chọn)</summary>
            <div style="display:flex;gap:8px;flex-wrap:wrap;margin-top:10px;">
              <input class="admin-input" type="url" id="news_source_url" placeholder="Dán link bài báo (https://...)" style="flex:1;min-width:220px;">
              <button type="button" class="admin-btn admin-btn-soft" id="btnFetchNewsUrl"><i class="fas fa-cloud-download-alt"></i> Lấy trích dẫn</button>
            </div>
            <div id="urlFetchStatus" style="font-size:12.5px;margin-top:6px;color:#475569;"></div>
          </details>
        </div>

        <!-- Cột phải: Thông tin xuất bản & Ảnh đại diện -->
        <aside>
          <div class="cms-sidebar-box">
            <h3 class="cms-sidebar-title"><i class="fas fa-paper-plane"></i> Xuất bản</h3>
            <div style="display:grid;gap:10px;">
              <div class="admin-field">
                <label for="loai_tin">Chuyên mục *</label>
                <select class="admin-input" name="loai_tin" id="loai_tin" required>
                  <?php foreach ($loaiHopsLe as $loaiCoSan): ?>
                    <option value="<?php echo htmlspecialchars($loaiCoSan); ?>"><?php echo htmlspecialchars($loaiCoSan); ?></option>
                  <?php endforeach; ?>
                </select>
              </div>
              <div class="admin-field">
                <label for="trang_thai">Trạng thái *</label>
                <select class="admin-input" name="trang_thai" id="trang_thai" required>
                  <option value="Hiển thị">Hiển thị (Công khai)</option>
                  <option value="Ẩn">Ẩn (Bản nháp)</option>
                </select>
              </div>
              <div class="admin-field">
                <label>Tác giả</label>
                <input class="admin-input" value="<?php echo htmlspecialchars($authorDisplay); ?>" disabled>
              </div>
              <div style="display:grid;gap:8px;margin-top:4px;">
                <button type="submit" id="cmsSubmitBtn" class="admin-btn admin-btn-primary" style="width:100%;justify-content:center;"><i class="fas fa-paper-plane"></i> Xuất bản bài viết</button>
                <button type="button" class="admin-btn admin-btn-soft" style="width:100%;justify-content:center;" onclick="resetCmsForm()"><i class="fas fa-rotate-left"></i> Làm mới khung soạn</button>
              </div>
            </div>
          </div>

          <div class="cms-sidebar-box">
            <h3 class="cms-sidebar-title"><i class="fas fa-image"></i> Ảnh đại diện (16:9)</h3>
            <label class="cms-cover-drop" for="cover_file" id="cmsCoverDrop">
              <img id="cmsCoverPreview" src="" alt="" style="display:none;">
              <div id="cmsCoverPlaceholder" style="color:#64748b;font-size:12.5px;">
                <i class="fas fa-cloud-arrow-up" style="font-size:24px;color:#0284c7;display:block;margin-bottom:6px;"></i>
                <strong>Chọn ảnh bìa từ máy</strong>
                <div style="font-size:11.5px;margin-top:2px;">JPG, PNG, WEBP (tối đa 5MB)</div>
              </div>
            </label>
            <input type="file" name="cover_file" id="cover_file" accept="image/*" style="display:none;">
            <input type="hidden" name="hinh_anh" id="hinh_anh" value="">
            <div style="display:flex;gap:6px;margin-top:8px;">
              <input class="admin-input" type="text" id="cmsCoverUrlInput" placeholder="Hoặc dán URL ảnh bìa..." style="font-size:12.5px;padding:7px 9px;">
              <button type="button" class="admin-btn admin-btn-soft" style="padding:6px 10px;font-size:12px;" title="Xóa ảnh bìa" onclick="clearCoverImage()"><i class="fas fa-times"></i></button>
            </div>
            <div id="cmsCoverStatus" style="font-size:12px;color:#0369a1;margin-top:4px;"></div>
          </div>

          <div class="cms-sidebar-box">
            <h3 class="cms-sidebar-title"><i class="fas fa-globe"></i> Nguồn tham khảo</h3>
            <input class="admin-input" type="url" name="nguon_link" id="nguon_link" placeholder="https://... (nếu trích dẫn)" style="font-size:13px;">
          </div>
        </aside>
      </div>
    </form>
  </div>
</section>

<section class="admin-card">
  <div class="admin-card-head">
    <div>
      <h2 class="admin-card-title"><i class="fas fa-list"></i> Danh sách bài viết (<?php echo count($news); ?>)</h2>
      <p class="admin-card-note">Bài viết ở trạng thái 'Hiển thị' sẽ xuất hiện ngay trên trang Tin tức của giáo viên.</p>
    </div>
  </div>
  <div class="admin-card-body">
    <?php if (empty($news)): ?>
      <div class="admin-empty"><i class="fas fa-inbox" style="font-size: 30px; display: block; margin-bottom: 10px; color: #94a3b8;"></i>Chưa có bài viết nào.</div>
    <?php else: ?>
      <div class="admin-notification-feed">
      <?php foreach ($news as $tin):
        $id = (int) $tin['MaThongBao'];
        $isShow = strtolower(trim((string) $tin['TrangThai'])) === 'hiển thị';
        $tieuDeRow = trim((string) ($tin['TieuDe'] ?? ''));
        $rawBody = (string) ($tin['NoiDung'] ?? '');
        $plainExcerpt = trim(preg_replace('/\s+/u', ' ', html_entity_decode(strip_tags($rawBody), ENT_QUOTES, 'UTF-8')));
        if ($tieuDeRow === '') {
            $tieuDeRow = mb_substr($plainExcerpt !== '' ? $plainExcerpt : (string) $tin['LoaiThongBao'], 0, 90, 'UTF-8');
        }
        $coverRaw = trim((string) ($tin['HinhAnh'] ?? ''));
        $coverSrc = '';
        if ($coverRaw !== '') {
            $coverSrc = preg_match('#^https?://#i', $coverRaw) ? $coverRaw : ('../' . ltrim($coverRaw, '/'));
        }
        $editData = [
            'id' => $id,
            'loai' => (string) ($tin['LoaiThongBao'] ?? 'Bổ sung'),
            'trangThai' => (string) ($tin['TrangThai'] ?? 'Hiển thị'),
            'tieuDe' => $tieuDeRow,
            'noiDung' => $rawBody,
            'hinhAnh' => $coverRaw,
            'nguonLink' => (string) ($tin['NguonLink'] ?? ''),
        ];
        $editJson = htmlspecialchars(json_encode($editData, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES), ENT_QUOTES, 'UTF-8');
      ?>
        <article class="admin-notification-item" style="flex-wrap: wrap; align-items: flex-start; gap: 12px;">
          <?php if ($coverSrc !== ''): ?>
            <img src="<?php echo htmlspecialchars($coverSrc); ?>" alt="" style="width:92px;height:62px;object-fit:cover;border-radius:8px;border:1px solid #e2e8f0;flex-shrink:0;">
          <?php else: ?>
            <div class="admin-notification-dot warn" style="flex-shrink:0;"><i class="fas fa-newspaper"></i></div>
          <?php endif; ?>
          <div style="min-width: 0; flex: 1;">
            <div style="margin-bottom: 4px; display: flex; align-items: center; gap: 8px; flex-wrap: wrap;">
              <span class="admin-chip admin-chip-primary" style="padding: 3px 10px; font-size: 12px;">
                <i class="fas fa-tag"></i> <?php echo htmlspecialchars($tin['LoaiThongBao']); ?>
              </span>
              <span class="admin-chip <?php echo $isShow ? 'admin-chip-success' : 'admin-chip-muted'; ?>" style="padding: 3px 9px; font-size: 12px;">
                <?php echo $isShow ? 'Hiển thị' : 'Bản nháp'; ?>
              </span>
              <small style="color: #64748b; font-size: 12px;"><?php echo htmlspecialchars((string) $tin['NguoiDang']); ?> · <?php echo is_object($tin['NgayDang']) ? $tin['NgayDang']->format('d/m/Y H:i') : ''; ?></small>
            </div>
            <div style="font-weight: 700; font-size: 15px; color: #0f172a; margin-bottom: 3px;"><?php echo htmlspecialchars($tieuDeRow); ?></div>
            <div style="font-size: 13px; color: #475569; display: -webkit-box; -webkit-line-clamp: 2; -webkit-box-orient: vertical; overflow: hidden;">
              <?php echo htmlspecialchars(mb_substr($plainExcerpt, 0, 220, 'UTF-8')); ?>
            </div>
          </div>
          <div style="display: flex; gap: 6px; flex-shrink: 0;">
            <button type="button" class="admin-btn admin-btn-soft" title="Chỉnh sửa bài viết" onclick='loadCmsArticleForEdit(<?php echo $editJson; ?>)'><i class="fas fa-pen"></i></button>
            <form method="POST" style="margin: 0;">
              <input type="hidden" name="csrf_token" value="<?php echo htmlspecialchars($csrf_token); ?>">
              <input type="hidden" name="action" value="toggle">
              <input type="hidden" name="ma_tin" value="<?php echo $id; ?>">
              <button type="submit" class="admin-btn admin-btn-soft" title="<?php echo $isShow ? 'Ẩn tin' : 'Hiện tin'; ?>"><i class="fas fa-eye<?php echo $isShow ? '-slash' : ''; ?>"></i></button>
            </form>
            <form method="POST" style="margin: 0;" onsubmit="return confirm('Xóa bài viết này?');">
              <input type="hidden" name="csrf_token" value="<?php echo htmlspecialchars($csrf_token); ?>">
              <input type="hidden" name="action" value="delete">
              <input type="hidden" name="ma_tin" value="<?php echo $id; ?>">
              <button type="submit" class="admin-btn admin-btn-danger" title="Xóa"><i class="fas fa-trash"></i></button>
            </form>
          </div>
        </article>
      <?php endforeach; ?>
      </div>
    <?php endif; ?>
  </div>
</section>

<script>
const CMS_CSRF = <?php echo json_encode($csrf_token); ?>;
const CMS_AUTHOR = <?php echo json_encode($authorDisplay, JSON_UNESCAPED_UNICODE); ?>;
const cmsCanvas = document.getElementById('cmsEditorCanvas');
const cmsPreview = document.getElementById('cmsPreviewPane');
const cmsHiddenBody = document.getElementById('noi_dung');
const cmsHeadline = document.getElementById('tieu_de');
const cmsCoverInput = document.getElementById('hinh_anh');
const cmsCoverUrlInput = document.getElementById('cmsCoverUrlInput');
const cmsCoverPreview = document.getElementById('cmsCoverPreview');
const cmsCoverPlaceholder = document.getElementById('cmsCoverPlaceholder');
const cmsCoverStatus = document.getElementById('cmsCoverStatus');
const cmsWordCount = document.getElementById('cmsWordCount');

function cmsCmd(cmd, value) {
  cmsCanvas.focus();
  document.execCommand(cmd, false, value || null);
  updateWordCount();
}

function cmsInsertLink() {
  const url = prompt('Nhập địa chỉ liên kết (https://...):', 'https://');
  if (url && /^https?:\/\//i.test(url.trim())) {
    cmsCmd('createLink', url.trim());
  }
}

function updateWordCount() {
  const txt = (cmsCanvas.innerText || '').trim();
  const words = txt ? txt.split(/\s+/).length : 0;
  const mins = Math.max(1, Math.ceil(words / 200));
  if (cmsWordCount) cmsWordCount.textContent = words + ' từ · ~' + mins + ' phút đọc';
}
cmsCanvas.addEventListener('input', updateWordCount);

function cmsSwitchTab(mode) {
  const tabEdit = document.getElementById('tabEditBtn');
  const tabPrev = document.getElementById('tabPreviewBtn');
  if (mode === 'preview') {
    tabEdit.classList.remove('active');
    tabPrev.classList.add('active');
    cmsCanvas.style.display = 'none';
    cmsPreview.style.display = 'block';
    const title = (cmsHeadline.value || 'Tiêu đề bài viết').replace(/</g, '&lt;');
    const cat = (document.getElementById('loai_tin').value || '').replace(/</g, '&lt;');
    const coverSrc = cmsCoverPreview.style.display !== 'none' ? cmsCoverPreview.src : '';
    const coverHtml = coverSrc ? '<img src="' + coverSrc + '" style="width:100%;max-height:320px;object-fit:cover;border-radius:10px;margin:12px 0;">' : '';
    cmsPreview.innerHTML =
      '<div style="font-size:12px;font-weight:700;color:#0284c7;text-transform:uppercase;margin-bottom:6px;">' + cat + '</div>' +
      '<h1 style="margin:0 0 8px;font-size:24px;color:#0f172a;line-height:1.3;">' + title + '</h1>' +
      '<div style="font-size:12.5px;color:#64748b;margin-bottom:14px;">' + CMS_AUTHOR.replace(/</g, '&lt;') + ' · Hôm nay</div>' +
      coverHtml +
      '<div class="cms-canvas" style="padding:0;max-height:none;min-height:auto;">' + (cmsCanvas.innerHTML || '<p style="color:#94a3b8;">Chưa có nội dung.</p>') + '</div>';
  } else {
    tabPrev.classList.remove('active');
    tabEdit.classList.add('active');
    cmsPreview.style.display = 'none';
    cmsCanvas.style.display = 'block';
  }
}

async function uploadNewsImageAjax(file) {
  const fd = new FormData();
  fd.append('action', 'upload_news_image');
  fd.append('csrf_token', CMS_CSRF);
  fd.append('image', file, file.name);
  const res = await fetch('admin_tin_tuc.php', { method: 'POST', body: fd, credentials: 'same-origin' });
  return await res.json();
}

function setCoverPreview(pathValue) {
  const val = (pathValue || '').trim();
  cmsCoverInput.value = val;
  if (!val) {
    cmsCoverPreview.src = '';
    cmsCoverPreview.style.display = 'none';
    cmsCoverPlaceholder.style.display = '';
    return;
  }
  const src = /^https?:\/\//i.test(val) ? val : ('../' + val.replace(/^\/+/, ''));
  cmsCoverPreview.src = src;
  cmsCoverPreview.style.display = 'block';
  cmsCoverPlaceholder.style.display = 'none';
}

function clearCoverImage() {
  setCoverPreview('');
  cmsCoverUrlInput.value = '';
  document.getElementById('cover_file').value = '';
  cmsCoverStatus.textContent = '';
}

document.getElementById('cover_file').addEventListener('change', async function () {
  const f = this.files && this.files[0];
  if (!f) return;
  cmsCoverStatus.textContent = 'Đang tải ảnh bìa...';
  try {
    const data = await uploadNewsImageAjax(f);
    if (data && data.ok) {
      setCoverPreview(data.path);
      cmsCoverUrlInput.value = data.path;
      cmsCoverStatus.textContent = 'Đã tải ảnh bìa thành công.';
    } else {
      cmsCoverStatus.textContent = (data && data.error) || 'Tải ảnh thất bại.';
    }
  } catch (e) {
    cmsCoverStatus.textContent = 'Lỗi kết nối khi tải ảnh bìa.';
  }
});

cmsCoverUrlInput.addEventListener('change', function () {
  setCoverPreview(this.value);
});

document.getElementById('cmsInlineImageInput').addEventListener('change', async function () {
  const f = this.files && this.files[0];
  if (!f) return;
  const st = document.getElementById('cmsInlineUploadStatus');
  st.textContent = 'Đang chèn ảnh vào bài...';
  try {
    const data = await uploadNewsImageAjax(f);
    if (data && data.ok) {
      const caption = prompt('Nhập chú thích ảnh (bỏ trống nếu không cần):', '') || '';
      const figHtml = '<figure><img src="' + data.previewUrl + '" alt="' + caption.replace(/"/g, '&quot;') + '">' +
        (caption ? '<figcaption>' + caption.replace(/</g, '&lt;') + '</figcaption>' : '') +
        '</figure><p><br></p>';
      cmsCanvas.focus();
      document.execCommand('insertHTML', false, figHtml);
      st.textContent = 'Đã chèn ảnh vào bài.';
      updateWordCount();
    } else {
      st.textContent = (data && data.error) || 'Không tải được ảnh.';
    }
  } catch (e) {
    st.textContent = 'Lỗi kết nối khi tải ảnh.';
  } finally {
    this.value = '';
  }
});

document.getElementById('cmsNewsForm').addEventListener('submit', function (ev) {
  cmsHiddenBody.value = cmsCanvas.innerHTML.trim();
  const plain = (cmsCanvas.innerText || '').trim();
  if (!cmsHeadline.value.trim()) {
    ev.preventDefault();
    alert('Vui lòng nhập tiêu đề bài viết.');
    return;
  }
  if (!plain && !/<img/i.test(cmsHiddenBody.value)) {
    ev.preventDefault();
    alert('Vui lòng nhập nội dung bài viết.');
  }
});

function loadCmsArticleForEdit(art) {
  document.getElementById('cmsAction').value = 'edit';
  document.getElementById('cmsMaTin').value = art.id || 0;
  document.getElementById('loai_tin').value = art.loai || 'Bổ sung';
  document.getElementById('trang_thai').value = art.trangThai || 'Hiển thị';
  cmsHeadline.value = art.tieuDe || '';
  const body = art.noiDung || '';
  cmsCanvas.innerHTML = /<[a-z][\s\S]*>/i.test(body)
    ? body
    : body.split(/\n\s*\n/).map(p => '<p>' + p.replace(/</g, '&lt;').replace(/\n/g, '<br>') + '</p>').join('');
  document.getElementById('nguon_link').value = art.nguonLink || '';
  setCoverPreview(art.hinhAnh || '');
  cmsCoverUrlInput.value = art.hinhAnh || '';
  document.getElementById('cmsFormHeading').innerHTML = '<i class="fas fa-pen" style="color:#d97706;"></i> Đang chỉnh sửa bài viết #' + art.id;
  document.getElementById('cmsSubmitBtn').innerHTML = '<i class="fas fa-save"></i> Lưu thay đổi bài viết';
  document.getElementById('cmsCancelEditBtn').style.display = '';
  cmsSwitchTab('edit');
  updateWordCount();
  window.scrollTo({ top: 0, behavior: 'smooth' });
}

function resetCmsForm() {
  document.getElementById('cmsNewsForm').reset();
  document.getElementById('cmsAction').value = 'add';
  document.getElementById('cmsMaTin').value = '0';
  cmsCanvas.innerHTML = '';
  clearCoverImage();
  document.getElementById('cmsFormHeading').innerHTML = '<i class="fas fa-pen-nib" style="color:#0284c7;"></i> Soạn bài viết mới';
  document.getElementById('cmsSubmitBtn').innerHTML = '<i class="fas fa-paper-plane"></i> Xuất bản bài viết';
  document.getElementById('cmsCancelEditBtn').style.display = 'none';
  cmsSwitchTab('edit');
  updateWordCount();
}

(function () {
  const btn = document.getElementById('btnFetchNewsUrl');
  const urlInput = document.getElementById('news_source_url');
  const statusEl = document.getElementById('urlFetchStatus');
  if (!btn) return;
  btn.addEventListener('click', async function () {
    const url = (urlInput.value || '').trim();
    if (!url) { statusEl.textContent = 'Vui lòng dán link URL bài viết.'; statusEl.style.color = '#dc2626'; return; }
    statusEl.textContent = 'Đang lấy tiêu đề và tóm tắt...';
    statusEl.style.color = '#0369a1';
    btn.disabled = true;
    try {
      const res = await fetch('admin_tin_tuc.php?action=fetch_url&url=' + encodeURIComponent(url));
      const data = await res.json();
      if (!data.ok) { statusEl.textContent = data.error || 'Không lấy được dữ liệu.'; statusEl.style.color = '#dc2626'; return; }
      if (data.title && !cmsHeadline.value.trim()) cmsHeadline.value = data.title;
      if (data.summary) {
        cmsCanvas.innerHTML = '<p><strong>' + data.summary.replace(/</g, '&lt;') + '</strong></p>' +
          '<blockquote>Nguồn: ' + (data.source || '').replace(/</g, '&lt;') + ' — <a href="' + url.replace(/"/g, '&quot;') + '" target="_blank">Đọc bài gốc tại đây</a></blockquote>';
        updateWordCount();
      }
      document.getElementById('nguon_link').value = url;
      statusEl.textContent = 'Đã điền tiêu đề, tóm tắt và link nguồn. Bạn có thể biên tập thêm trước khi xuất bản.';
      statusEl.style.color = '#15803d';
    } catch (e) {
      statusEl.textContent = 'Lỗi kết nối khi lấy dữ liệu từ URL.';
      statusEl.style.color = '#dc2626';
    } finally {
      btn.disabled = false;
    }
  });
})();
</script>
<?php admin_render_shell_close(); ?>
