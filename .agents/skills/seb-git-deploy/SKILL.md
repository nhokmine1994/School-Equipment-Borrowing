---
name: seb-git-deploy
description: >-
  Quy trình chuẩn làm việc với Git branch, backup phiên bản cũ bằng tag/branch,
  build production React + kiểm tra cú pháp PHP, và đẩy code an toàn lên server SEB (seb.io.vn).
  Dùng skill này khi người dùng muốn bắt đầu tính năng mới, backup bản cũ, merge vào main,
  deploy/cập nhật web lên server, hoặc rollback về bản trước.
---

# Quy trình Git Branch, Backup & Deploy cho dự án SEB

## 1. Quy ước nhánh (Branching Strategy)
- `main`: Luôn là bản ổn định đang chạy trên server thật (`seb.io.vn`). **Không code trực tiếp lên `main`**.
- `feature/<ten-tinh-nang>` hoặc `fix/<ten-loi>`: Nhánh làm việc cho từng yêu cầu mới (ví dụ: `feature/qr-code`, `fix/admin-table`).
- `backup/<ngay>` hoặc Git Tag `v<so>-<ngay>`: Đánh dấu bản cũ trước mỗi đợt deploy để có thể quay lại trong 1 lệnh.

## 2. Bắt đầu tính năng / chỉnh sửa mới
Luôn tách nhánh mới từ `main` trước khi sửa code:
```bash
git checkout main
git pull origin main
git checkout -b feature/<ten-ngan-gon>
```

## 3. Kiểm tra & Build trước khi Merge
Trước khi commit/merge vào `main`, bắt buộc thực hiện đủ 3 bước:
1. **Build frontend React và đồng bộ assets**:
   ```powershell
   npm run build
   Copy-Item -Path "dist\assets\*" -Destination "assets\" -Force
   ```
2. **Kiểm tra cú pháp PHP** cho tất cả file `.php` vừa chỉnh sửa:
   ```powershell
   C:\xampp\php\php.exe -l <file.php>
   ```
3. **Không commit thông tin nhạy cảm / cấu hình riêng / file rác**:
   - Kiểm tra `git status` để chắc chắn không đẩy nhầm file `connect.php` có thông số local, thư mục `backups/`, `logs/`, hoặc các script debug/test (`*probe*.php`, `reset_admin.php`, `debug_db.php`).
   - Đảm bảo `connect.php` không bật cứng `SEB_DEBUG=true` / `display_errors=1` và `.htaccess` chặn truy cập trực tiếp vào `backups/`, `logs/`, `sql/`, `tools/`, `docs/`, `components/`, `src/`, `vendor/`, `.git/`.

## 4. Backup bản cũ & Merge lên `main`
1. Đánh dấu (tag) bản hiện tại trên `main` trước khi gộp code mới:
   ```bash
   git checkout main
   git tag backup-YYYY-MM-DD
   git push origin backup-YYYY-MM-DD
   ```
2. Gộp nhánh tính năng vào `main` và đẩy lên remote:
   ```bash
   git merge feature/<ten-ngan-gon>
   git push origin main
   ```

## 5. Cập nhật lên máy Server (`seb.io.vn`)
Trên máy server, chạy tại thư mục web (ví dụ `C:\xampp\htdocs\SEB`):
```bash
git pull origin main
```
- **Không cần** chạy `npm install` hay `npm run build` trên server vì `dist/` và `assets/` đã được build sẵn.
- Sau khi pull, mở `https://seb.io.vn` và bấm `Ctrl + F5` để tải bundle mới.

## 6. Quay lại bản cũ (Rollback) khi cần
Nếu bản mới phát sinh sự cố trên server:
```bash
git checkout backup-YYYY-MM-DD
```
Hoặc khôi phục lại từ bản copy thư mục/database backup đã lưu trước đó.
