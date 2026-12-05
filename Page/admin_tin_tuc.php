<?php
include '../connect.php';
require_once 'admin_auth.php';
require_admin();
seb_require_admin_connection($conn, 'Đăng tin tức');

$username = $_SESSION['user']['username'] ?? '';
$message = '';
$messageTone = 'success';
$csrf_token = generate_csrf_token();

// CHỨNG quy định các LoaiThongBao cho CHECK constraint CK_LoaiThongBao
$loaiHopsLe = ['Bổ sung', 'Sửa chữa', 'Cập nhật', 'Bảo trì'];

$action = $_POST['action'] ?? $_GET['action'] ?? '';

// === Lấy nội dung + TẤT CẢ hình ảnh từ link URL bài báo ===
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
            CURLOPT_ENCODING => '', // Tự động giải nén gzip / deflate / br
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
                'header' => "User-Agent: Mozilla/5.0 (Windows NT 10.0; Win64; x64) AppleWebKit/537.36 (KHTML, like Gecko) Chrome/124.0.0.0 Safari/537.36\r\nAccept-Language: vi-VN,vi;q=0.9,en;q=0.8\r\nAccept-Encoding: identity\r\n",
            ],
            'ssl' => [
                'verify_peer' => false,
                'verify_peer_name' => false,
            ],
        ]);
        $html = @file_get_contents($url, false, $ctx);
    }
    if (is_string($html) && substr($html, 0, 2) === "\x1f\x8b" && function_exists('gzdecode')) {
        $decoded = @gzdecode($html);
        if ($decoded !== false) {
            $html = $decoded;
        }
    }
    if ($html === false || trim((string) $html) === '') {
        echo json_encode(['ok' => false, 'error' => 'Không thể tải nội dung từ URL này.']);
        exit;
    }

    $parsedUrl = parse_url($url);
    $scheme = $parsedUrl['scheme'] ?? 'https';
    $host = $parsedUrl['host'] ?? '';
    $baseOrigin = $scheme . '://' . $host;
    $basePath = isset($parsedUrl['path']) ? preg_replace('#/[^/]*$#', '/', $parsedUrl['path']) : '/';

    $resolveUrl = function ($src) use ($baseOrigin, $basePath, $scheme) {
        $src = trim((string) $src);
        if ($src === '' || stripos($src, 'data:') === 0 || stripos($src, 'javascript:') === 0) {
            return '';
        }
        if (strpos($src, '//') === 0) {
            return $scheme . ':' . $src;
        }
        if (preg_match('#^https?://#i', $src)) {
            return $src;
        }
        if (strpos($src, '/') === 0) {
            return $baseOrigin . $src;
        }
        return $baseOrigin . $basePath . $src;
    };

    $dom = new DOMDocument();
    @$dom->loadHTML('<?xml encoding="utf-8" ?>' . $html, LIBXML_NOERROR | LIBXML_NOWARNING);
    $xpath = new DOMXPath($dom);

    $title = '';
    $ogTitle = $xpath->query('//meta[@property="og:title"]/@content');
    if ($ogTitle && $ogTitle->length > 0) {
        $title = trim((string) $ogTitle->item(0)->nodeValue);
    }
    if ($title === '') {
        $tNodes = $xpath->query('//title');
        if ($tNodes && $tNodes->length > 0) {
            $title = trim((string) $tNodes->item(0)->textContent);
        }
    }

    $images = [];
    $seenImages = [];
    $addImage = function ($rawSrc) use (&$images, &$seenImages, $resolveUrl) {
        $abs = $resolveUrl($rawSrc);
        if ($abs === '' || isset($seenImages[$abs])) {
            return;
        }
        $lower = strtolower($abs);
        if (
            strpos($lower, '.svg') !== false ||
            strpos($lower, 'favicon') !== false ||
            strpos($lower, 'logo') !== false ||
            strpos($lower, 'icon') !== false ||
            strpos($lower, 'avatar') !== false ||
            strpos($lower, 'pixel') !== false ||
            strpos($lower, '1x1') !== false
        ) {
            return;
        }
        $seenImages[$abs] = true;
        $images[] = $abs;
    };

    // 1. Lấy tất cả og:image
    $ogImgs = $xpath->query('//meta[@property="og:image"]/@content');
    if ($ogImgs) {
        foreach ($ogImgs as $node) {
            $addImage($node->nodeValue);
        }
    }

    // 2. Lấy toàn bộ ảnh trong bài viết (ưu tiên <article>, <main>, sau đó toàn trang)
    $imgNodes = $xpath->query('//article//img | //main//img | //*[contains(@class,"content") or contains(@class,"detail") or contains(@class,"article") or contains(@class,"post")]//img');
    if (!$imgNodes || $imgNodes->length === 0) {
        $imgNodes = $xpath->query('//img');
    }
    if ($imgNodes) {
        foreach ($imgNodes as $img) {
            /** @var DOMElement $img */
            $w = (int) $img->getAttribute('width');
            $h = (int) $img->getAttribute('height');
            if (($w > 0 && $w < 80) || ($h > 0 && $h < 80)) {
                continue;
            }
            $candidates = [
                $img->getAttribute('data-original'),
                $img->getAttribute('data-src'),
                $img->getAttribute('data-lazy-src'),
                $img->getAttribute('src'),
            ];
            foreach ($candidates as $cand) {
                if (trim($cand) !== '') {
                    $addImage($cand);
                    break;
                }
            }
            if (count($images) >= 15) {
                break;
            }
        }
    }

    // 3. Lấy các đoạn văn bản chính
    $paragraphs = [];
    $pNodes = $xpath->query('//article//p | //main//p | //p');
    if ($pNodes) {
        foreach ($pNodes as $p) {
            $text = trim(preg_replace('/\s+/u', ' ', (string) $p->textContent));
            if (mb_strlen($text, 'UTF-8') >= 35) {
                $paragraphs[] = $text;
                if (count($paragraphs) >= 6) {
                    break;
                }
            }
        }
    }

    $content = ($title !== '' ? $title . "\n\n" : '') . implode("\n\n", $paragraphs);
    echo json_encode([
        'ok' => true,
        'title' => $title,
        'content' => trim($content),
        'images' => $images,
    ], JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
    exit;
}

if ($_SERVER['REQUEST_METHOD'] === 'POST' && $action !== '') {
    if (!verify_csrf_token($_POST['csrf_token'] ?? '')) {
        $message = 'CSRF token không hợp lệ. Vui lòng thử lại!';
        $messageTone = 'danger';
    } else {
        $maTin = (int) ($_POST['ma_tin'] ?? 0);
        if ($action === 'add') {
            $loaiTin = trim((string) ($_POST['loai_tin'] ?? 'Bổ sung'));
            $noiDung = trim((string) ($_POST['noi_dung'] ?? ''));
            $trangThai = trim((string) ($_POST['trang_thai'] ?? 'Hiển thị'));
            $selectedImages = $_POST['selected_images'] ?? [];
            $extraImageUrls = trim((string) ($_POST['extra_images'] ?? ''));

            $imageLines = [];
            if (is_array($selectedImages)) {
                foreach ($selectedImages as $imgUrl) {
                    $imgUrl = trim((string) $imgUrl);
                    if ($imgUrl !== '' && preg_match('#^https?://#i', $imgUrl)) {
                        $imageLines[] = '[IMG:' . $imgUrl . ']';
                    }
                }
            }
            if ($extraImageUrls !== '') {
                foreach (preg_split('/\r?\n/', $extraImageUrls) as $line) {
                    $line = trim($line);
                    if ($line !== '' && preg_match('#^https?://#i', $line)) {
                        $tag = '[IMG:' . $line . ']';
                        if (!in_array($tag, $imageLines, true)) {
                            $imageLines[] = $tag;
                        }
                    }
                }
            }
            if (!empty($imageLines) && $noiDung !== '') {
                $noiDung .= "\n\n" . implode("\n", $imageLines);
            }

            if (!in_array($loaiTin, $loaiHopsLe, true)) {
                $message = "Loại tin không hợp lệ. Chọn một trong: " . implode(', ', $loaiHopsLe);
                $messageTone = 'danger';
            } elseif ($noiDung === '') {
                $message = 'Nội dung không được bỏ trống!';
                $messageTone = 'danger';
            } else {
                $stmt = @sqlsrv_query(
                    $conn,
                    "INSERT INTO ThongBao (LoaiThongBao, NoiDung, NgayDang, NguoiDang, TrangThai) VALUES (?, ?, GETDATE(), ?, ?)",
                    [$loaiTin, $noiDung, $username, $trangThai]
                );
                if ($stmt) {
                    $message = 'Đăng tin tức thành công!';
                    add_admin_notification($conn, 'news', 'Tin tức mới đã đăng', 'Bài tin [' . $loaiTin . '] đã được đăng lên trang chủ.', 'admin_tin_tuc.php');
                } else {
                    $message = 'Đăng tin thất bại (lỗi database).';
                    $messageTone = 'danger';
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
                // Đảo trạng thái: Hiển thị <-> Ẩn
                $stmt = @sqlsrv_query($conn, "UPDATE ThongBao SET TrangThai = CASE WHEN LOWER(TrangThai) = N'hiển thị' THEN N'Ẩn' ELSE N'Hiển thị' END WHERE MaThongBao = ?", [$maTin]);
                $message = $stmt ? 'Đổi trạng thái thành công.' : 'Cập nhật thất bại.';
                $messageTone = $stmt ? 'success' : 'danger';
            }
        }
    }
}

$news = [];
$newsStmt = @sqlsrv_query($conn, "SELECT MaThongBao, LoaiThongBao, NoiDung, NgayDang, NguoiDang, TrangThai FROM ThongBao ORDER BY NgayDang DESC, MaThongBao DESC");
if ($newsStmt) {
    while ($row = sqlsrv_fetch_array($newsStmt, SQLSRV_FETCH_ASSOC)) {
        $news[] = $row;
    }
}

require_once __DIR__ . '/../components/admin_layout.php';
admin_render_head('Đăng tin tức');
admin_render_shell_open($username);
admin_render_nav('tin_tuc_page_news');
admin_render_page_intro(
    'Đăng tin tức',
    'fa-newspaper',
    'Thêm thông báo, bảo trì, sửa chữa hay cập nhật tin tức cho trang chủ.'
);
?>
<?php if (!empty($message)): ?>
  <div class="admin-flash admin-flash-<?php echo $messageTone; ?>"><?php echo htmlspecialchars($message); ?></div>
<?php endif; ?>

<section class="admin-card" style="margin-bottom: 16px;">
  <div class="admin-card-head">
    <div>
      <h2 class="admin-card-title"><i class="fas fa-feather"></i> Soạn bài tin tức</h2>
      <p class="admin-card-note">Cấu hình trạng thái là <code>Hiển thị</code> để tin xuất hiện trên trang chủ. Xuống dòng để tách từng đoạn.</p>
    </div>
  </div>
  <div class="admin-card-body">
    <form method="POST">
      <input type="hidden" name="action" value="add">
      <input type="hidden" name="csrf_token" value="<?php echo htmlspecialchars($csrf_token); ?>">
      <div class="admin-form-grid">
        <div class="admin-field admin-col-4">
          <label for="loai_tin">Loại tin *</label>
          <select class="admin-input" name="loai_tin" required>
            <?php foreach ($loaiHopsLe as $loaiCoSan): ?>
              <option value="<?php echo htmlspecialchars($loaiCoSan); ?>"><?php echo htmlspecialchars($loaiCoSan); ?></option>
            <?php endforeach; ?>
          </select>
        </div>
        <div class="admin-field admin-col-3">
          <label for="trang_thai">Trạng thái *</label>
          <select class="admin-input" name="trang_thai" required>
            <option value="Hiển thị">Hiển thị</option>
            <option value="Ẩn">Ẩn</option>
          </select>
        </div>
        <div class="admin-field admin-col-5">
          <label for="nguoi_dang">Người đăng</label>
          <input class="admin-input" value="<?php echo htmlspecialchars($username); ?>" disabled>
        </div>
        <div class="admin-field admin-col-12" style="background:#f8fafc;border:1px dashed #cbd5e1;border-radius:10px;padding:12px;">
          <label for="news_source_url"><i class="fas fa-link" style="color:#0d8abc;"></i> Lấy bài viết &amp; toàn bộ hình ảnh từ link URL</label>
          <div style="display:flex;gap:8px;flex-wrap:wrap;margin-top:6px;">
            <input class="admin-input" type="url" id="news_source_url" placeholder="Dán link bài viết (https://...) để tự động lấy nội dung và nhiều ảnh" style="flex:1;min-width:240px;">
            <button type="button" class="admin-btn admin-btn-primary" id="btnFetchNewsUrl"><i class="fas fa-cloud-download-alt"></i> Lấy nội dung &amp; ảnh</button>
          </div>
          <div id="urlFetchStatus" style="font-size:12.5px;margin-top:6px;color:#475569;"></div>
          <div id="urlImagesPreview" style="display:grid;grid-template-columns:repeat(auto-fill,minmax(130px,1fr));gap:10px;margin-top:10px;"></div>
        </div>
        <div class="admin-field admin-col-12">
          <label for="noi_dung">Nội dung bài tin *</label>
          <textarea class="admin-input admin-textarea" name="noi_dung" id="noi_dung" style="min-height: 120px;" placeholder="Nhập nội dung tin tức. Xuống dòng để tạo đoạn..." required></textarea>
        </div>
        <div class="admin-field admin-col-12">
          <label for="extra_images">Link ảnh bổ sung (mỗi dòng 1 URL, tùy chọn)</label>
          <textarea class="admin-input" name="extra_images" id="extra_images" style="min-height: 60px;" placeholder="https://example.com/anh-1.jpg&#10;https://example.com/anh-2.jpg"></textarea>
        </div>
      </div>
      <div class="admin-actions" style="margin-top: 14px;">
        <button type="submit" class="admin-btn admin-btn-primary"><i class="fas fa-paper-plane"></i> Đăng tin tức</button>
        <button type="reset" class="admin-btn admin-btn-soft"><i class="fas fa-rotate-left"></i> Xóa form</button>
      </div>
    </form>
  </div>
</section>

<section class="admin-card">
  <div class="admin-card-head">
    <div>
      <h2 class="admin-card-title"><i class="fas fa-list"></i> Danh sách tin tức (<?php echo count($news); ?>)</h2>
      <p class="admin-card-note">Tin 'Hiển thị' sẽ xuất hiện trên trang Tin tức; tin 'Ẩn' chỉ dành cho quản trị.</p>
    </div>
  </div>
  <div class="admin-card-body">
    <?php if (empty($news)): ?>
      <div class="admin-empty"><i class="fas fa-inbox" style="font-size: 30px; display: block; margin-bottom: 10px; color: #94a3b8;"></i>Chưa có tin tức nào.</div>
    <?php else: ?>
      <div class="admin-notification-feed">
      <?php foreach ($news as $tin): $id = (int) $tin['MaThongBao']; $isShow = strtolower(trim((string) $tin['TrangThai'])) === 'hiển thị'; ?>
        <article class="admin-notification-item" style="flex-wrap: wrap;">
          <div class="admin-notification-dot warn"><i class="fas fa-newspaper"></i></div>
          <div style="min-width: 0; flex: 1;">
            <div style="margin-bottom: 5px; display: flex; align-items: center; gap: 8px; flex-wrap: wrap;">
              <span class="admin-chip admin-chip-primary" style="padding: 3px 10px; font-size: 12px;">
                <i class="fas fa-tag"></i> <?php echo htmlspecialchars($tin['LoaiThongBao']); ?>
              </span>
              <span class="admin-chip <?php echo $isShow ? 'admin-chip-success' : 'admin-chip-muted'; ?>" style="padding: 3px 9px; font-size: 12px;">
                <?php echo $isShow ? 'Hiển thị' : 'Ẩn'; ?>
              </span>
              <small style="color: #64748b; font-size: 12px;"><?php echo htmlspecialchars($tin['NguoiDang']); ?> · <?php echo is_object($tin['NgayDang']) ? $tin['NgayDang']->format('d/m/Y') : ''; ?></small>
            </div>
            <div style="white-space: pre-wrap; word-break: break-word; font-size: 13.5px; color: #334155; max-height: 86px; overflow-y: auto;">
              <?php echo htmlspecialchars((string) $tin['NoiDung']); ?>
            </div>
          </div>
          <div style="display: flex; gap: 8px; flex-shrink: 0;">
            <form method="POST" style="margin: 0;">
              <input type="hidden" name="csrf_token" value="<?php echo htmlspecialchars($csrf_token); ?>">
              <input type="hidden" name="action" value="toggle">
              <input type="hidden" name="ma_tin" value="<?php echo $id; ?>">
              <button type="submit" class="admin-btn admin-btn-soft" title="<?php echo $isShow ? 'Ẩn tin' : 'Hiện tin'; ?>"><i class="fas fa-eye<?php echo $isShow ? '-slash' : ''; ?>"></i></button>
            </form>
            <form method="POST" style="margin: 0;" onsubmit="return confirm('Xóa tin tức này?');">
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
(function () {
  const btn = document.getElementById('btnFetchNewsUrl');
  const urlInput = document.getElementById('news_source_url');
  const statusEl = document.getElementById('urlFetchStatus');
  const previewEl = document.getElementById('urlImagesPreview');
  const contentEl = document.getElementById('noi_dung');

  if (!btn) return;
  btn.addEventListener('click', async function () {
    const url = (urlInput.value || '').trim();
    if (!url) {
      statusEl.textContent = 'Vui lòng dán link URL bài viết.';
      statusEl.style.color = '#dc2626';
      return;
    }
    statusEl.textContent = 'Đang trích xuất nội dung và toàn bộ hình ảnh...';
    statusEl.style.color = '#0369a1';
    previewEl.innerHTML = '';
    btn.disabled = true;

    try {
      const res = await fetch('admin_tin_tuc.php?action=fetch_url&url=' + encodeURIComponent(url));
      const data = await res.json();
      if (!data.ok) {
        statusEl.textContent = data.error || 'Không lấy được dữ liệu từ URL.';
        statusEl.style.color = '#dc2626';
        return;
      }
      if (data.content) {
        contentEl.value = data.content;
      }
      const imgs = Array.isArray(data.images) ? data.images : [];
      statusEl.textContent = 'Đã lấy thành công! Tìm thấy ' + imgs.length + ' hình ảnh (bỏ tick ảnh không muốn hiển thị).';
      statusEl.style.color = '#15803d';

      imgs.forEach(function (imgUrl, idx) {
        const label = document.createElement('label');
        label.style.cssText = 'display:flex;flex-direction:column;gap:4px;border:1px solid #cbd5e1;border-radius:8px;padding:6px;background:#fff;cursor:pointer;font-size:11.5px;';
        label.innerHTML =
          '<img src="' + imgUrl.replace(/"/g, '&quot;') + '" alt="Ảnh ' + (idx + 1) + '" style="width:100%;height:84px;object-fit:cover;border-radius:6px;background:#f1f5f9;">' +
          '<span style="display:flex;align-items:center;gap:5px;"><input type="checkbox" name="selected_images[]" value="' + imgUrl.replace(/"/g, '&quot;') + '" checked> Ảnh #' + (idx + 1) + '</span>';
        previewEl.appendChild(label);
      });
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
