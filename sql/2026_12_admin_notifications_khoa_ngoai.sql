/*
  Liên kết báo hỏng / báo lỗi với người gửi và thiết bị (góp ý #13)
  -----------------------------------------------------------------
  Thêm vào bảng AdminNotifications:
    - NguoiGui  : tài khoản gửi báo cáo  -> khóa ngoại tới TaiKhoan(TaiKhoan)
    - MaThietBi : thiết bị bị báo hỏng   -> khóa ngoại tới Kho(MaThietBi)
  Cả hai cho phép NULL (khách chưa đăng nhập, báo lỗi phần mềm không gắn thiết bị).
  ON DELETE SET NULL: xóa tài khoản / thiết bị không làm mất lịch sử báo cáo.

  Kiểu dữ liệu và collation của cột mới được lấy đúng theo cột được tham chiếu
  (yêu cầu bắt buộc của khóa ngoại trong SQL Server).
  Mã nguồn mới (seb_insert_admin_report) tự nhận ra hai cột này sau khi chạy script.
  Chạy lại nhiều lần không gây lỗi.
*/

SET NOCOUNT ON;
GO

IF OBJECT_ID(N'dbo.AdminNotifications', N'U') IS NULL
BEGIN
    RAISERROR(N'Không tìm thấy bảng dbo.AdminNotifications - dừng script.', 16, 1);
    SET NOEXEC ON;
END
GO

DECLARE @sql NVARCHAR(MAX);

/* Hàm nội bộ: dựng kiểu dữ liệu đầy đủ của một cột, ví dụ VARCHAR(50) COLLATE ... */
DECLARE @tkType NVARCHAR(300), @tbType NVARCHAR(300);

SELECT @tkType =
    UPPER(t.name)
    + CASE
        WHEN t.name IN ('varchar', 'char', 'varbinary', 'binary') THEN '(' + CASE WHEN c.max_length = -1 THEN 'MAX' ELSE CAST(c.max_length AS VARCHAR(10)) END + ')'
        WHEN t.name IN ('nvarchar', 'nchar') THEN '(' + CASE WHEN c.max_length = -1 THEN 'MAX' ELSE CAST(c.max_length / 2 AS VARCHAR(10)) END + ')'
        ELSE ''
      END
    + CASE WHEN c.collation_name IS NOT NULL THEN ' COLLATE ' + c.collation_name ELSE '' END
FROM sys.columns c
JOIN sys.types t ON t.user_type_id = c.user_type_id
WHERE c.object_id = OBJECT_ID('dbo.TaiKhoan') AND c.name = 'TaiKhoan';

SELECT @tbType =
    UPPER(t.name)
    + CASE
        WHEN t.name IN ('varchar', 'char', 'varbinary', 'binary') THEN '(' + CASE WHEN c.max_length = -1 THEN 'MAX' ELSE CAST(c.max_length AS VARCHAR(10)) END + ')'
        WHEN t.name IN ('nvarchar', 'nchar') THEN '(' + CASE WHEN c.max_length = -1 THEN 'MAX' ELSE CAST(c.max_length / 2 AS VARCHAR(10)) END + ')'
        ELSE ''
      END
    + CASE WHEN c.collation_name IS NOT NULL THEN ' COLLATE ' + c.collation_name ELSE '' END
FROM sys.columns c
JOIN sys.types t ON t.user_type_id = c.user_type_id
WHERE c.object_id = OBJECT_ID('dbo.Kho') AND c.name = 'MaThietBi';

/* 1) Cột NguoiGui */
IF @tkType IS NOT NULL AND COL_LENGTH('dbo.AdminNotifications', 'NguoiGui') IS NULL
BEGIN
    SET @sql = N'ALTER TABLE dbo.AdminNotifications ADD NguoiGui ' + @tkType + N' NULL;';
    EXEC (@sql);
    PRINT N'Đã thêm cột NguoiGui (' + @tkType + N').';
END

/* 2) Cột MaThietBi */
IF @tbType IS NOT NULL AND COL_LENGTH('dbo.AdminNotifications', 'MaThietBi') IS NULL
BEGIN
    SET @sql = N'ALTER TABLE dbo.AdminNotifications ADD MaThietBi ' + @tbType + N' NULL;';
    EXEC (@sql);
    PRINT N'Đã thêm cột MaThietBi (' + @tbType + N').';
END
GO

/* 3) Khóa ngoại (chỉ tạo khi cột được tham chiếu là khóa chính hoặc duy nhất) */
IF COL_LENGTH('dbo.AdminNotifications', 'NguoiGui') IS NOT NULL
   AND NOT EXISTS (SELECT 1 FROM sys.foreign_keys WHERE name = 'FK_AdminNotifications_TaiKhoan')
BEGIN
    IF EXISTS (
        SELECT 1
        FROM sys.indexes i
        JOIN sys.index_columns ic ON ic.object_id = i.object_id AND ic.index_id = i.index_id
        JOIN sys.columns c ON c.object_id = ic.object_id AND c.column_id = ic.column_id
        WHERE i.object_id = OBJECT_ID('dbo.TaiKhoan') AND i.is_unique = 1 AND c.name = 'TaiKhoan'
          AND (SELECT COUNT(*) FROM sys.index_columns x WHERE x.object_id = i.object_id AND x.index_id = i.index_id) = 1
    )
        EXEC(N'ALTER TABLE dbo.AdminNotifications WITH CHECK
               ADD CONSTRAINT FK_AdminNotifications_TaiKhoan
               FOREIGN KEY (NguoiGui) REFERENCES dbo.TaiKhoan (TaiKhoan) ON DELETE SET NULL;');
    ELSE
        PRINT N'TaiKhoan.TaiKhoan chưa là khóa chính/duy nhất - chưa tạo FK_AdminNotifications_TaiKhoan.';
END
GO

IF COL_LENGTH('dbo.AdminNotifications', 'MaThietBi') IS NOT NULL
   AND NOT EXISTS (SELECT 1 FROM sys.foreign_keys WHERE name = 'FK_AdminNotifications_Kho')
BEGIN
    IF EXISTS (
        SELECT 1
        FROM sys.indexes i
        JOIN sys.index_columns ic ON ic.object_id = i.object_id AND ic.index_id = i.index_id
        JOIN sys.columns c ON c.object_id = ic.object_id AND c.column_id = ic.column_id
        WHERE i.object_id = OBJECT_ID('dbo.Kho') AND i.is_unique = 1 AND c.name = 'MaThietBi'
          AND (SELECT COUNT(*) FROM sys.index_columns x WHERE x.object_id = i.object_id AND x.index_id = i.index_id) = 1
    )
        EXEC(N'ALTER TABLE dbo.AdminNotifications WITH CHECK
               ADD CONSTRAINT FK_AdminNotifications_Kho
               FOREIGN KEY (MaThietBi) REFERENCES dbo.Kho (MaThietBi) ON DELETE SET NULL;');
    ELSE
        PRINT N'Kho.MaThietBi chưa là khóa chính/duy nhất - chưa tạo FK_AdminNotifications_Kho.';
END
GO

/* 4) Điền mã thiết bị cho các báo hỏng cũ có tiêu đề dạng "Báo hỏng thiết bị: Tên (MÃ)" */
IF COL_LENGTH('dbo.AdminNotifications', 'MaThietBi') IS NOT NULL
    EXEC(N'
        UPDATE n
        SET n.MaThietBi = k.MaThietBi
        FROM dbo.AdminNotifications n
        JOIN dbo.Kho k ON RIGHT(n.Title, LEN(k.MaThietBi) + 2) = N''('' + k.MaThietBi + N'')''
        WHERE n.MaThietBi IS NULL AND LOWER(CAST(n.Type AS NVARCHAR(50))) = N''damage'';');
GO

SET NOEXEC OFF;
GO
PRINT N'Hoàn tất bổ sung liên kết cho AdminNotifications.';
GO
