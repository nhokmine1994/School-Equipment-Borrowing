/* =====================================================================
   SEB - Đồng bộ cột trạng thái SỐ theo cột chữ TinhTrangMuon (14/12/2026)
   - Chỉ có tác dụng nếu PhieuMuon có thêm một cột trạng thái dạng số
     (xem bước 2 của 2026_12_14_chan_doan_trang_thai.sql). Không có thì
     script chỉ in thông báo và không đổi gì.
   - Lấy cột chữ TinhTrangMuon làm chuẩn (nút Duyệt cũ chỉ ghi vào cột này):
       Đã duyệt = 1 | Từ chối = 2 | Chờ duyệt = 3 | Đã trả = 4
   - Có sao lưu PhieuMuon_SaoLuu_DongBo_20261214 trước khi sửa.
   - Chạy lại nhiều lần không gây lỗi.
   - Nên chạy sau 2026_12_chuan_hoa_trang_thai_phieu_muon.sql.
   ===================================================================== */
USE SEB;
GO
SET NOCOUNT ON;
GO

DECLARE @soCot INT = (
    SELECT COUNT(*)
    FROM sys.columns c
    JOIN sys.types t ON t.user_type_id = c.user_type_id
    WHERE c.object_id = OBJECT_ID(N'dbo.PhieuMuon')
      AND c.is_identity = 0 AND c.is_computed = 0
      AND c.name IN (N'TinhTrangDuyetID', N'MaTinhTrangDuyet', N'MaTinhTrang', N'TinhTrangID',
                     N'TinhTrangMuonID', N'TrangThaiID', N'StatusID', N'TinhTrang')
      AND t.name IN (N'int', N'bigint', N'smallint', N'tinyint', N'numeric', N'decimal'));

IF @soCot = 0
BEGIN
    PRINT N'PhieuMuon không có cột trạng thái dạng số - không cần đồng bộ.';
    RETURN;
END

IF OBJECT_ID(N'dbo.PhieuMuon_SaoLuu_DongBo_20261214', N'U') IS NULL
BEGIN
    SELECT * INTO dbo.PhieuMuon_SaoLuu_DongBo_20261214 FROM dbo.PhieuMuon;
    PRINT N'Đã sao lưu PhieuMuon vào PhieuMuon_SaoLuu_DongBo_20261214.';
END

DECLARE @cot SYSNAME, @sql NVARCHAR(MAX);
DECLARE cur CURSOR LOCAL FAST_FORWARD FOR
    SELECT c.name
    FROM sys.columns c
    JOIN sys.types t ON t.user_type_id = c.user_type_id
    WHERE c.object_id = OBJECT_ID(N'dbo.PhieuMuon')
      AND c.is_identity = 0 AND c.is_computed = 0
      AND c.name IN (N'TinhTrangDuyetID', N'MaTinhTrangDuyet', N'MaTinhTrang', N'TinhTrangID',
                     N'TinhTrangMuonID', N'TrangThaiID', N'StatusID', N'TinhTrang')
      AND t.name IN (N'int', N'bigint', N'smallint', N'tinyint', N'numeric', N'decimal');
OPEN cur;
FETCH NEXT FROM cur INTO @cot;
WHILE @@FETCH_STATUS = 0
BEGIN
    SET @sql = N'
        UPDATE dbo.PhieuMuon
        SET ' + QUOTENAME(@cot) + N' = CASE TinhTrangMuon
                WHEN N''Đã duyệt'' THEN 1
                WHEN N''Từ chối''  THEN 2
                WHEN N''Chờ duyệt'' THEN 3
                WHEN N''Đã trả''   THEN 4 END
        WHERE TinhTrangMuon IN (N''Đã duyệt'', N''Từ chối'', N''Chờ duyệt'', N''Đã trả'')
          AND (' + QUOTENAME(@cot) + N' IS NULL OR ' + QUOTENAME(@cot) + N' <> CASE TinhTrangMuon
                WHEN N''Đã duyệt'' THEN 1
                WHEN N''Từ chối''  THEN 2
                WHEN N''Chờ duyệt'' THEN 3
                WHEN N''Đã trả''   THEN 4 END);
        PRINT N''Cột ' + REPLACE(@cot, '''', '''''') + N': đã sửa '' + CAST(@@ROWCOUNT AS NVARCHAR(20)) + N'' phiếu.'';';
    EXEC sp_executesql @sql;
    FETCH NEXT FROM cur INTO @cot;
END
CLOSE cur;
DEALLOCATE cur;
GO
