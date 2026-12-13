/* =====================================================================
   SEB - Thêm loại phiếu "Cố định" cho PhieuMuon (12/2026)
   - Admin giao thiết bị cho giáo viên dùng dài hạn (thường cả năm học).
   - Phiếu cố định vẫn trừ kho như phiếu thường nhưng KHÔNG tính vào số liệu
     mượn – trả (đang mượn, quá hạn, top mượn nhiều, nhắc trả).
   - Chạy được nhiều lần (idempotent). Database: SEB.
   ===================================================================== */
USE SEB;
GO

IF COL_LENGTH('dbo.PhieuMuon', 'LoaiPhieu') IS NULL
BEGIN
    ALTER TABLE dbo.PhieuMuon
        ADD LoaiPhieu NVARCHAR(20) NOT NULL
            CONSTRAINT DF_PhieuMuon_LoaiPhieu DEFAULT (N'Thường') WITH VALUES;
    PRINT N'Đã thêm cột PhieuMuon.LoaiPhieu (mặc định Thường).';
END
ELSE
    PRINT N'Cột PhieuMuon.LoaiPhieu đã có, bỏ qua.';
GO

IF NOT EXISTS (SELECT 1 FROM sys.check_constraints WHERE name = 'CK_PhieuMuon_LoaiPhieu')
BEGIN
    ALTER TABLE dbo.PhieuMuon WITH CHECK
        ADD CONSTRAINT CK_PhieuMuon_LoaiPhieu CHECK (LoaiPhieu IN (N'Thường', N'Cố định'));
    PRINT N'Đã thêm ràng buộc CK_PhieuMuon_LoaiPhieu.';
END
GO

IF NOT EXISTS (SELECT 1 FROM sys.indexes WHERE name = 'IX_PhieuMuon_LoaiPhieu' AND object_id = OBJECT_ID('dbo.PhieuMuon'))
    CREATE INDEX IX_PhieuMuon_LoaiPhieu ON dbo.PhieuMuon (LoaiPhieu) INCLUDE (MaThietBi, SoLuong);
GO

/* Kiểm tra: số phiếu theo loại */
SELECT LoaiPhieu, COUNT(*) AS SoDong, SUM(CAST(SoLuong AS INT)) AS SoLuong
FROM dbo.PhieuMuon
GROUP BY LoaiPhieu;
GO
