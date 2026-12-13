# Thư mục SQL — đã vô hiệu hóa file chạy tay

Các script schema cũ đã chuyển sang **`sql/_disabled/*.sql.disabled`** và **không còn dùng** trong quy trình triển khai.

Schema và dữ liệu nghiệp vụ được quản lý qua:

- **`connect.php`** — kết nối SQL Server (database `SEB`)
- **`components/seb_db.php`** — tự tạo bảng thiếu khi ứng dụng chạy (`Borrows`, `KhoCaNhan`, `DangKyPhong`, `BaoTriThongBao`, `Users`, …)
- **`api/seb_api.php`** — mượn thiết bị, kho cá nhân, đăng ký phòng, đăng ký tài khoản

Bạn chỉ cần đảm bảo SQL Server đang chạy. Các SP chính cho kho thiết bị:

- `sp_XemKho` — danh sách thiết bị
- `sp_DangNhap` — đăng nhập
- `sp_ThemKhoCaNhan` / `sp_XemKhoCaNhan` — kho cá nhân
- `sp_MuonThietBi` — mượn (ghi `PhieuMuon`, trừ `Kho`)

## Script cập nhật tháng 12/2026 (theo góp ý GVHD)

Chạy trong SQL Server Management Studio, database `SEB`, **sau khi** đã chép mã nguồn mới:

1. `2026_12_chuan_hoa_trang_thai_phieu_muon.sql` — đưa `PhieuMuon.TinhTrangMuon` về đúng 4 nhãn
   (`Chờ duyệt`, `Đã duyệt`, `Từ chối`, `Đã trả`; mã số 3, 1, 2, 4 trong bảng `TinhTrangDuyet`),
   thêm giá trị mặc định và ràng buộc CHECK. Có tạo bảng sao lưu trước khi sửa.
2. `2026_12_admin_notifications_khoa_ngoai.sql` — thêm cột `NguoiGui`, `MaThietBi` và khóa ngoại
   cho `AdminNotifications` (biết báo hỏng do ai gửi, cho thiết bị nào).
3. `2026_12_phieu_muon_co_dinh.sql` — thêm cột `PhieuMuon.LoaiPhieu` (`Thường` / `Cố định`).
   Admin giao thiết bị dài hạn cho giáo viên ở trang **Duyệt mượn → Giao thiết bị cho giáo viên**
   (tick 🚩 Cố định). Phiếu cố định trừ kho nhưng không tính vào số liệu mượn – trả;
   tổng thiết bị = trong kho + đang mượn + giao cố định. Ngày kết thúc năm học mặc định 31/05,
   đổi bằng biến môi trường `SEB_SCHOOL_YEAR_END=MM-DD`.

Băm mật khẩu cũ (chạy bằng dòng lệnh, không qua trình duyệt):

```
C:\xampp\php\php.exe tools\hash_legacy_passwords.php          (xem trước)
C:\xampp\php\php.exe tools\hash_legacy_passwords.php --apply  (ghi vào CSDL)
```

> `migrate_tinh_trang_duyet.sql` là script cũ, **không chạy lại** (nó ghi đè trạng thái vào cột `ID`, trong khi cột này đang chứa số thứ tự dòng).

