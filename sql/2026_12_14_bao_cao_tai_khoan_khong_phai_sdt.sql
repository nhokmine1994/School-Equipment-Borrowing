/* =====================================================================
   SEB - Báo cáo tài khoản chưa theo chuẩn "số điện thoại là tài khoản" (14/12/2026)
   - CHỈ ĐỌC, không sửa gì. Dùng để quyết định có đổi tài khoản cũ hay không.
   - Đăng nhập bằng số điện thoại vẫn được cho tài khoản cũ (tên tài khoản
     khác SĐT) nếu cột SoDienThoai của họ có số và số đó chỉ thuộc 1 người.
   ===================================================================== */
USE SEB;
GO
SET NOCOUNT ON;
GO

/* 1) Tài khoản có tên KHÔNG phải số điện thoại (ví dụ admin) */
SELECT TaiKhoan, HoVaTen, SoDienThoai, LoaiTaiKhoan,
       CASE WHEN SoDienThoai IS NULL OR LTRIM(RTRIM(SoDienThoai)) = N'' THEN N'Chưa có SĐT - chỉ đăng nhập được bằng tên tài khoản'
            ELSE N'Đăng nhập được bằng SĐT nếu SĐT không trùng' END AS GhiChu
FROM dbo.TaiKhoan
WHERE TaiKhoan NOT LIKE N'0[35789][0-9][0-9][0-9][0-9][0-9][0-9][0-9][0-9]'
   OR LEN(TaiKhoan) <> 10
ORDER BY LoaiTaiKhoan, TaiKhoan;
GO

/* 2) SĐT bị trùng: nhiều tài khoản cùng 1 số, hoặc SĐT của người này là tên tài khoản của người khác.
      Những số này KHÔNG dùng để đăng nhập thay tên được (tên tài khoản khớp chính xác luôn được ưu tiên). */
SELECT a.SoDienThoai, a.TaiKhoan AS TaiKhoanCoSoNay, b.TaiKhoan AS TrungVoi, N'SĐT trùng tên tài khoản khác' AS Loai
FROM dbo.TaiKhoan a
JOIN dbo.TaiKhoan b ON b.TaiKhoan = a.SoDienThoai AND b.TaiKhoan <> a.TaiKhoan
UNION ALL
SELECT a.SoDienThoai, a.TaiKhoan, b.TaiKhoan, N'Hai tài khoản cùng SĐT'
FROM dbo.TaiKhoan a
JOIN dbo.TaiKhoan b ON b.SoDienThoai = a.SoDienThoai AND b.TaiKhoan > a.TaiKhoan
WHERE a.SoDienThoai IS NOT NULL AND LTRIM(RTRIM(a.SoDienThoai)) <> N'';
GO
