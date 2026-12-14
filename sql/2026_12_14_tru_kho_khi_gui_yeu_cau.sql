/* =====================================================================
   SEB - Trừ kho ngay khi giáo viên gửi yêu cầu mượn (14/12/2026)
   - Thêm cột PhieuMuon.DaTruKho (BIT): 1 = số lượng của phiếu này đang được
     trừ khỏi Kho. Mã nguồn mới dùng cột này để không trừ hai lần và để biết
     phải trả lại kho khi Từ chối / giáo viên tự hủy / Đã trả.
   - Phiếu cũ:
       Đã duyệt (kể cả phiếu Cố định) -> DaTruKho = 1 (kho đã bị trừ lúc duyệt)
       Chờ duyệt / Từ chối / Đã trả   -> DaTruKho = 0
     Phiếu Chờ duyệt cũ CHƯA bị trừ kho; khi admin bấm Duyệt mới trừ.
     Phiếu gửi sau khi chép mã mới sẽ bị trừ ngay lúc gửi.
   - Chạy SAU 2026_12_14_dong_bo_trang_thai.sql. Chạy lại không gây lỗi.
   - Chưa chạy script này thì mã mới vẫn chạy theo cách cũ (trừ kho khi duyệt).
   ===================================================================== */
USE SEB;
GO
SET NOCOUNT ON;
GO

IF COL_LENGTH('dbo.PhieuMuon', 'DaTruKho') IS NULL
BEGIN
    ALTER TABLE dbo.PhieuMuon
        ADD DaTruKho BIT NOT NULL CONSTRAINT DF_PhieuMuon_DaTruKho DEFAULT (0) WITH VALUES;
    PRINT N'Đã thêm cột PhieuMuon.DaTruKho.';

    /* Chỉ đánh dấu một lần, ngay sau khi thêm cột */
    EXEC(N'UPDATE dbo.PhieuMuon SET DaTruKho = 1 WHERE TinhTrangMuon = N''Đã duyệt'';');
    PRINT N'Đã đánh dấu DaTruKho = 1 cho các phiếu Đã duyệt.';
END
ELSE
    PRINT N'Cột PhieuMuon.DaTruKho đã có, bỏ qua.';
GO

/* Kiểm tra */
SELECT TinhTrangMuon, DaTruKho, COUNT(*) AS SoPhieu, SUM(CAST(SoLuong AS INT)) AS TongSoLuong
FROM dbo.PhieuMuon
GROUP BY TinhTrangMuon, DaTruKho
ORDER BY TinhTrangMuon, DaTruKho;
GO

/* Phiếu Chờ duyệt cũ chưa trừ kho: admin nên duyệt hoặc từ chối sớm.
   Nếu kho không còn đủ, bấm Duyệt sẽ báo lỗi "không đủ số lượng". */
SELECT pm.SoPhieuMuon, pm.TaiKhoan, pm.MaThietBi, pm.TenThietBi, pm.SoLuong, k.SoLuong AS ConTrongKho, pm.NgayMuon
FROM dbo.PhieuMuon pm
LEFT JOIN dbo.Kho k ON k.MaThietBi = pm.MaThietBi
WHERE pm.TinhTrangMuon = N'Chờ duyệt' AND pm.DaTruKho = 0
ORDER BY pm.NgayMuon;
GO
