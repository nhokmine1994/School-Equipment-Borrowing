/*
  Chuẩn hóa trạng thái phiếu mượn (góp ý #11)
  ---------------------------------------------
  Trước đây cột PhieuMuon.TinhTrangMuon chứa lẫn nhiều cách ghi:
  'pending', 'approved', 'returned', 'Đang mượn', 'đã trả', 'Đã trả', '3'...

  Sau script này:
    - Bảng danh mục TinhTrangDuyet có đủ 4 trạng thái với mã số cố định:
        1 = Đã duyệt | 2 = Từ chối | 3 = Chờ duyệt | 4 = Đã trả
    - PhieuMuon.TinhTrangMuon chỉ còn đúng 4 nhãn trên
      (mặc định 'Chờ duyệt', ràng buộc CHECK CK_PhieuMuon_TinhTrangMuon).

  Cách chạy: mở trong SQL Server Management Studio, chọn database SEB, bấm Execute.
  Chạy SAU KHI đã chép mã nguồn mới (mã mới luôn ghi đúng 4 nhãn chuẩn).
  Script có tạo bảng sao lưu PhieuMuon_SaoLuu_TrangThai_202612 trước khi sửa dữ liệu.
  Chạy lại nhiều lần không gây lỗi.

  Lưu ý: KHÔNG chạy lại file cũ migrate_tinh_trang_duyet.sql (file đó ghi đè trạng thái vào cột ID,
  trong khi cột ID đang chứa số thứ tự dòng).
*/

SET NOCOUNT ON;
GO

IF COL_LENGTH('dbo.PhieuMuon', 'TinhTrangMuon') IS NULL
BEGIN
    RAISERROR(N'Không tìm thấy cột dbo.PhieuMuon.TinhTrangMuon - dừng script.', 16, 1);
    SET NOEXEC ON;
END
GO

/* 0) Sao lưu dữ liệu PhieuMuon trước khi sửa */
IF OBJECT_ID(N'dbo.PhieuMuon_SaoLuu_TrangThai_202612', N'U') IS NULL
    SELECT * INTO dbo.PhieuMuon_SaoLuu_TrangThai_202612 FROM dbo.PhieuMuon;
GO

/* 1) Bảng danh mục trạng thái có mã số */
IF OBJECT_ID(N'dbo.TinhTrangDuyet', N'U') IS NULL
BEGIN
    CREATE TABLE dbo.TinhTrangDuyet
    (
        MaTinhTrang INT NOT NULL,
        TenTinhTrang NVARCHAR(100) NOT NULL,
        ThuTu INT NOT NULL CONSTRAINT DF_TinhTrangDuyet_ThuTu DEFAULT (0),
        CONSTRAINT PK_TinhTrangDuyet PRIMARY KEY (MaTinhTrang)
    );
END
GO

IF COL_LENGTH('dbo.TinhTrangDuyet', 'MaTinhTrang') IS NOT NULL
   AND COL_LENGTH('dbo.TinhTrangDuyet', 'TenTinhTrang') IS NOT NULL
BEGIN
    IF COL_LENGTH('dbo.TinhTrangDuyet', 'ThuTu') IS NOT NULL
        EXEC(N'
            MERGE dbo.TinhTrangDuyet AS t
            USING (VALUES (1, N''Đã duyệt''), (2, N''Từ chối''), (3, N''Chờ duyệt''), (4, N''Đã trả'')) AS s(Ma, Ten)
              ON t.MaTinhTrang = s.Ma
            WHEN MATCHED THEN UPDATE SET TenTinhTrang = s.Ten
            WHEN NOT MATCHED THEN INSERT (MaTinhTrang, TenTinhTrang, ThuTu) VALUES (s.Ma, s.Ten, s.Ma);');
    ELSE
        EXEC(N'
            MERGE dbo.TinhTrangDuyet AS t
            USING (VALUES (1, N''Đã duyệt''), (2, N''Từ chối''), (3, N''Chờ duyệt''), (4, N''Đã trả'')) AS s(Ma, Ten)
              ON t.MaTinhTrang = s.Ma
            WHEN MATCHED THEN UPDATE SET TenTinhTrang = s.Ten
            WHEN NOT MATCHED THEN INSERT (MaTinhTrang, TenTinhTrang) VALUES (s.Ma, s.Ten);');
END
ELSE
    PRINT N'Bảng TinhTrangDuyet dùng tên cột khác MaTinhTrang/TenTinhTrang - hãy thêm 4 trạng thái bằng tay.';
GO

/* 1b) Gỡ ràng buộc CHECK cũ trên TinhTrangMuon (nếu có) để không chặn việc chuẩn hóa */
DECLARE @oldCheck SYSNAME;
DECLARE checkCursor CURSOR LOCAL FAST_FORWARD FOR
    SELECT cc.name
    FROM sys.check_constraints cc
    WHERE cc.parent_object_id = OBJECT_ID('dbo.PhieuMuon')
      AND cc.definition LIKE '%TinhTrangMuon%'
      AND cc.name <> 'CK_PhieuMuon_TinhTrangMuon';
OPEN checkCursor;
FETCH NEXT FROM checkCursor INTO @oldCheck;
WHILE @@FETCH_STATUS = 0
BEGIN
    EXEC(N'ALTER TABLE dbo.PhieuMuon DROP CONSTRAINT [' + @oldCheck + N']');
    PRINT N'Đã gỡ ràng buộc cũ: ' + @oldCheck;
    FETCH NEXT FROM checkCursor INTO @oldCheck;
END
CLOSE checkCursor;
DEALLOCATE checkCursor;
GO

/* 2) Quy mọi cách ghi cũ về 4 nhãn chuẩn */
UPDATE dbo.PhieuMuon
SET TinhTrangMuon = CASE
    WHEN TinhTrangMuon IS NULL OR LTRIM(RTRIM(TinhTrangMuon)) = N'' THEN N'Chờ duyệt'
    WHEN LOWER(LTRIM(RTRIM(TinhTrangMuon))) IN (N'pending', N'pending approval', N'chờ duyệt', N'cho duyet', N'dang cho', N'đang chờ', N'waiting', N'3') THEN N'Chờ duyệt'
    WHEN LOWER(LTRIM(RTRIM(TinhTrangMuon))) IN (N'approved', N'đã duyệt', N'da duyet', N'đang mượn', N'dang muon', N'dang_muon', N'borrowed', N'1') THEN N'Đã duyệt'
    WHEN LOWER(LTRIM(RTRIM(TinhTrangMuon))) IN (N'returned', N'đã trả', N'da tra', N'4') THEN N'Đã trả'
    WHEN LOWER(LTRIM(RTRIM(TinhTrangMuon))) IN (N'rejected', N'bị từ chối', N'đã từ chối', N'từ chối', N'tu choi', N'2') THEN N'Từ chối'
    ELSE TinhTrangMuon
END;
GO

/* 3) Liệt kê giá trị lạ còn sót (nếu có) để xử lý bằng tay */
SELECT TinhTrangMuon AS GiaTriChuaChuanHoa, COUNT(*) AS SoDong
FROM dbo.PhieuMuon
WHERE TinhTrangMuon IS NULL
   OR TinhTrangMuon NOT IN (N'Chờ duyệt', N'Đã duyệt', N'Từ chối', N'Đã trả')
GROUP BY TinhTrangMuon;
GO

/* 4) Giá trị mặc định 'Chờ duyệt' cho phiếu mới */
IF NOT EXISTS (
    SELECT 1
    FROM sys.default_constraints dc
    JOIN sys.columns c ON c.object_id = dc.parent_object_id AND c.column_id = dc.parent_column_id
    WHERE dc.parent_object_id = OBJECT_ID('dbo.PhieuMuon') AND c.name = 'TinhTrangMuon'
)
    ALTER TABLE dbo.PhieuMuon ADD CONSTRAINT DF_PhieuMuon_TinhTrangMuon DEFAULT (N'Chờ duyệt') FOR TinhTrangMuon;
GO

/* 5) Ràng buộc CHECK: chỉ cho phép 4 nhãn chuẩn (chỉ thêm khi dữ liệu đã sạch) */
IF NOT EXISTS (SELECT 1 FROM sys.check_constraints WHERE name = 'CK_PhieuMuon_TinhTrangMuon')
BEGIN
    IF EXISTS (SELECT 1 FROM dbo.PhieuMuon WHERE TinhTrangMuon NOT IN (N'Chờ duyệt', N'Đã duyệt', N'Từ chối', N'Đã trả'))
        PRINT N'Còn giá trị chưa chuẩn hóa (xem bước 3) - chưa thêm ràng buộc CHECK.';
    ELSE
        ALTER TABLE dbo.PhieuMuon WITH CHECK
        ADD CONSTRAINT CK_PhieuMuon_TinhTrangMuon
        CHECK (TinhTrangMuon IN (N'Chờ duyệt', N'Đã duyệt', N'Từ chối', N'Đã trả'));
END
GO

SET NOEXEC OFF;
GO
PRINT N'Hoàn tất chuẩn hóa trạng thái phiếu mượn.';
GO
