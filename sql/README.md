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

## Script cập nhật 14/12/2026 (sửa lỗi duyệt phiếu, trừ kho khi gửi yêu cầu)

Chạy theo đúng thứ tự, trong SSMS, database `SEB`:

1. `2026_12_14_chan_doan_trang_thai.sql` — **chỉ đọc**. Liệt kê cột trạng thái thật của `PhieuMuon`,
   trigger trên `PhieuMuon`/`Kho`, và chỗ cột chữ / cột số đang lệch nhau.
2. `2026_12_14_dong_bo_trang_thai.sql` — nếu `PhieuMuon` có cột trạng thái dạng số, ghi lại cột đó theo
   `TinhTrangMuon` (có sao lưu `PhieuMuon_SaoLuu_DongBo_20261214`). Không có cột số thì không làm gì.
3. `2026_12_14_tru_kho_khi_gui_yeu_cau.sql` — thêm `PhieuMuon.DaTruKho`; phiếu `Đã duyệt` cũ được đánh dấu 1.
   Từ đây kho bị trừ ngay khi giáo viên gửi yêu cầu, trả lại khi Từ chối, giáo viên tự hủy hoặc Đã trả.
4. `2026_12_14_thong_bao_co_lai_kho_ca_nhan.sql` — thêm `KhoCaNhan.ChoCoLai` để báo "Đã có lại".
5. `2026_12_14_bao_cao_tai_khoan_khong_phai_sdt.sql` — **chỉ đọc**. Tài khoản có tên không phải SĐT
   và các SĐT bị trùng.

Mã nguồn mới vẫn chạy được khi chưa chạy bước 3, 4 (giữ cách cũ: trừ kho lúc duyệt, không báo có lại).

Băm mật khẩu cũ (chạy bằng dòng lệnh, không qua trình duyệt):

```
C:\xampp\php\php.exe tools\hash_legacy_passwords.php          (xem trước)
C:\xampp\php\php.exe tools\hash_legacy_passwords.php --apply  (ghi vào CSDL)
```

> `migrate_tinh_trang_duyet.sql` là script cũ, **không chạy lại** (nó ghi đè trạng thái vào cột `ID`, trong khi cột này đang chứa số thứ tự dòng).

