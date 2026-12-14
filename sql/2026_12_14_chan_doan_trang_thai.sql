/* =====================================================================
   SEB - CHẨN ĐOÁN lỗi "bấm Duyệt mà phiếu vẫn Chờ duyệt / Chờ trả" (14/12/2026)
   - Script này CHỈ ĐỌC, không sửa dữ liệu. Chạy trước mọi script khác.
   - Chạy trong SSMS, database SEB, bấm Execute, rồi chụp/copy các bảng kết quả.
   - Mục đích: xem PhieuMuon thật sự có những cột trạng thái nào, có trigger
     nào tự sửa lại trạng thái không, và trạng thái chữ / số có khớp nhau không.
   ===================================================================== */
USE SEB;
GO
SET NOCOUNT ON;
GO

/* 1) Toàn bộ cột của PhieuMuon (tên, kiểu, identity, mặc định) */
SELECT c.column_id AS STT, c.name AS TenCot, t.name AS KieuDuLieu, c.max_length AS DoDai,
       c.is_nullable AS ChoPhepNull, c.is_identity AS LaIdentity,
       dc.definition AS MacDinh
FROM sys.columns c
JOIN sys.types t ON t.user_type_id = c.user_type_id
LEFT JOIN sys.default_constraints dc ON dc.parent_object_id = c.object_id AND dc.parent_column_id = c.column_id
WHERE c.object_id = OBJECT_ID(N'dbo.PhieuMuon')
ORDER BY c.column_id;
GO

/* 2) Cột trạng thái dạng SỐ mà mã nguồn có thể đọc (nếu bảng này có dòng
      thì trước đây trang admin đọc cột số, còn nút Duyệt chỉ ghi cột chữ) */
SELECT c.name AS CotTrangThaiSo, t.name AS KieuDuLieu, c.is_identity AS LaIdentity
FROM sys.columns c
JOIN sys.types t ON t.user_type_id = c.user_type_id
WHERE c.object_id = OBJECT_ID(N'dbo.PhieuMuon')
  AND c.name IN (N'TinhTrangDuyetID', N'MaTinhTrangDuyet', N'MaTinhTrang', N'TinhTrangID',
                 N'TinhTrangMuonID', N'TrangThaiID', N'StatusID', N'TinhTrangMuon', N'TinhTrang')
  AND t.name IN (N'int', N'bigint', N'smallint', N'tinyint', N'numeric', N'decimal');
GO

/* 3) Trigger trên PhieuMuon và Kho (trigger có thể tự đổi lại trạng thái hoặc số lượng) */
SELECT OBJECT_NAME(tr.parent_id) AS Bang, tr.name AS TenTrigger, tr.is_disabled AS DaTat,
       OBJECT_DEFINITION(tr.object_id) AS NoiDung
FROM sys.triggers tr
WHERE tr.parent_id IN (OBJECT_ID(N'dbo.PhieuMuon'), OBJECT_ID(N'dbo.Kho'));
GO

/* 4) Ràng buộc CHECK trên PhieuMuon */
SELECT name AS TenRangBuoc, definition AS DieuKien, is_disabled AS DaTat
FROM sys.check_constraints
WHERE parent_object_id = OBJECT_ID(N'dbo.PhieuMuon');
GO

/* 5) Bảng danh mục trạng thái */
IF OBJECT_ID(N'dbo.TinhTrangDuyet', N'U') IS NOT NULL
    SELECT * FROM dbo.TinhTrangDuyet;
GO

/* 6) Số phiếu theo trạng thái chữ */
SELECT ISNULL(TinhTrangMuon, N'(NULL)') AS TinhTrangMuon, COUNT(*) AS SoPhieu
FROM dbo.PhieuMuon
GROUP BY TinhTrangMuon
ORDER BY COUNT(*) DESC;
GO

/* 7) Đối chiếu chữ với từng cột số (chỉ chạy với cột số có thật).
      Dòng nào "Lech" = 1 là chữ và số đang nói hai trạng thái khác nhau. */
DECLARE @cot SYSNAME, @sql NVARCHAR(MAX);
DECLARE cur CURSOR LOCAL FAST_FORWARD FOR
    SELECT c.name
    FROM sys.columns c
    JOIN sys.types t ON t.user_type_id = c.user_type_id
    WHERE c.object_id = OBJECT_ID(N'dbo.PhieuMuon')
      AND c.is_identity = 0
      AND c.name IN (N'TinhTrangDuyetID', N'MaTinhTrangDuyet', N'MaTinhTrang', N'TinhTrangID',
                     N'TinhTrangMuonID', N'TrangThaiID', N'StatusID', N'TinhTrang')
      AND t.name IN (N'int', N'bigint', N'smallint', N'tinyint', N'numeric', N'decimal');
OPEN cur;
FETCH NEXT FROM cur INTO @cot;
WHILE @@FETCH_STATUS = 0
BEGIN
    SET @sql = N'
        SELECT N''' + REPLACE(@cot, '''', '''''') + N''' AS CotSo, TinhTrangMuon, ' + QUOTENAME(@cot) + N' AS GiaTriSo,
               CASE WHEN (TinhTrangMuon = N''Đã duyệt'' AND ' + QUOTENAME(@cot) + N' = 1)
                      OR (TinhTrangMuon = N''Từ chối''  AND ' + QUOTENAME(@cot) + N' = 2)
                      OR (TinhTrangMuon = N''Chờ duyệt'' AND ' + QUOTENAME(@cot) + N' = 3)
                      OR (TinhTrangMuon = N''Đã trả''   AND ' + QUOTENAME(@cot) + N' = 4)
                    THEN 0 ELSE 1 END AS Lech,
               COUNT(*) AS SoPhieu
        FROM dbo.PhieuMuon
        GROUP BY TinhTrangMuon, ' + QUOTENAME(@cot) + N'
        ORDER BY Lech DESC, SoPhieu DESC;';
    EXEC sp_executesql @sql;
    FETCH NEXT FROM cur INTO @cot;
END
CLOSE cur;
DEALLOCATE cur;
GO

/* 8) 20 phiếu gần nhất để xem trực tiếp */
SELECT TOP 20 * FROM dbo.PhieuMuon ORDER BY NgayMuon DESC;
GO
PRINT N'Xong chẩn đoán. Gửi lại kết quả các bước 2, 3 và 7 nếu cần phân tích thêm.';
GO
