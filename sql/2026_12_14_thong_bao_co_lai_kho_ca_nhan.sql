/* =====================================================================
   SEB - Báo "Đã có lại" cho thiết bị trong kho cá nhân (14/12/2026)
   - Thêm cột KhoCaNhan.ChoCoLai (BIT): 1 = giáo viên đang chờ thiết bị này
     có hàng lại. Mã nguồn tự bật cờ khi thiết bị về 0, và hiện thông báo
     "Đã có lại" ở chuông + trang Kho cá nhân khi kho có hàng.
   - Đánh dấu luôn các thiết bị đang hết hàng trong kho cá nhân hiện có.
   - Chạy lại không gây lỗi.
   ===================================================================== */
USE SEB;
GO
SET NOCOUNT ON;
GO

IF OBJECT_ID(N'dbo.KhoCaNhan', N'U') IS NULL
BEGIN
    PRINT N'Chưa có bảng KhoCaNhan (ứng dụng sẽ tự tạo khi chạy) - chạy lại script này sau.';
    SET NOEXEC ON;
END
GO

IF COL_LENGTH('dbo.KhoCaNhan', 'ChoCoLai') IS NULL
BEGIN
    ALTER TABLE dbo.KhoCaNhan
        ADD ChoCoLai BIT NOT NULL CONSTRAINT DF_KhoCaNhan_ChoCoLai DEFAULT (0) WITH VALUES;
    PRINT N'Đã thêm cột KhoCaNhan.ChoCoLai.';
END
ELSE
    PRINT N'Cột KhoCaNhan.ChoCoLai đã có, bỏ qua.';
GO

IF COL_LENGTH('dbo.KhoCaNhan', 'MaThietBi') IS NOT NULL
    EXEC(N'
        UPDATE kc SET ChoCoLai = 1
        FROM dbo.KhoCaNhan kc
        JOIN dbo.Kho k ON k.MaThietBi = kc.MaThietBi
        WHERE ISNULL(k.SoLuong, 0) <= 0 AND kc.ChoCoLai = 0;
        PRINT N''Đã đánh dấu chờ có lại: '' + CAST(@@ROWCOUNT AS NVARCHAR(20)) + N'' dòng.'';');
ELSE
    PRINT N'KhoCaNhan không có cột MaThietBi - bỏ qua bước đánh dấu (cờ sẽ được bật khi thiết bị về 0).';
GO

SET NOEXEC OFF;
GO
