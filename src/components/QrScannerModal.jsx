import { useEffect, useRef, useState } from 'react';
import jsQR from 'jsqr';

/**
 * Hộp thoại quét mã QR tự động theo thời gian thực (không cần bấm chụp).
 * Hoạt động trên mọi trình duyệt (Android Chrome, iPhone Safari, Desktop) nhờ jsQR.
 */
export default function QrScannerModal({ open, onClose, onDetected }) {
  const videoRef = useRef(null);
  const canvasRef = useRef(null);
  const streamRef = useRef(null);
  const rafRef = useRef(null);
  const [errorMsg, setErrorMsg] = useState('');

  const stopCamera = () => {
    if (rafRef.current) {
      cancelAnimationFrame(rafRef.current);
      rafRef.current = null;
    }
    if (streamRef.current) {
      streamRef.current.getTracks().forEach((t) => t.stop());
      streamRef.current = null;
    }
  };

  useEffect(() => {
    if (!open) {
      stopCamera();
      return;
    }

    let cancelled = false;
    setErrorMsg('');

    if (!navigator.mediaDevices || !navigator.mediaDevices.getUserMedia) {
      setErrorMsg('Trình duyệt không hỗ trợ mở camera trên kết nối này (cần HTTPS hoặc localhost).');
      return;
    }

    navigator.mediaDevices
      .getUserMedia({ video: { facingMode: { ideal: 'environment' }, width: { ideal: 1280 }, height: { ideal: 720 } } })
      .then((stream) => {
        if (cancelled) {
          stream.getTracks().forEach((t) => t.stop());
          return;
        }
        streamRef.current = stream;
        const video = videoRef.current;
        if (!video) return;
        video.srcObject = stream;
        video.play().catch(() => {});

        let lastScan = 0;
        const scanLoop = (ts) => {
          if (cancelled) return;
          if (video.readyState >= 2 && ts - lastScan >= 180) {
            lastScan = ts;
            const canvas = canvasRef.current;
            if (canvas && video.videoWidth > 0 && video.videoHeight > 0) {
              canvas.width = video.videoWidth;
              canvas.height = video.videoHeight;
              const ctx = canvas.getContext('2d', { willReadFrequently: true });
              ctx.drawImage(video, 0, 0, canvas.width, canvas.height);
              const imgData = ctx.getImageData(0, 0, canvas.width, canvas.height);
              const decoded = jsQR(imgData.data, imgData.width, imgData.height, {
                inversionAttempts: 'dontInvert',
              });
              if (decoded && decoded.data) {
                stopCamera();
                onDetected(decoded.data);
                return;
              }
            }
          }
          rafRef.current = requestAnimationFrame(scanLoop);
        };
        rafRef.current = requestAnimationFrame(scanLoop);
      })
      .catch(() => {
        setErrorMsg('Không thể truy cập camera. Vui lòng cấp quyền Camera cho trình duyệt.');
      });

    return () => {
      cancelled = true;
      stopCamera();
    };
  }, [open]);

  if (!open) return null;

  return (
    <div
      className="maint-modal-overlay"
      role="dialog"
      aria-modal="true"
      onClick={onClose}
    >
      <div className="maint-modal-dialog" style={{ maxWidth: 460, padding: 20 }} onClick={(e) => e.stopPropagation()}>
        <div className="maint-modal-head" style={{ marginBottom: 12 }}>
          <span className="maint-modal-badge"><i className="fas fa-qrcode" /></span>
          <div className="maint-modal-titles">
            <p className="maint-modal-kicker">Tự động nhận diện (không cần chụp)</p>
            <h2 className="maint-modal-title">Quét mã QR thiết bị</h2>
          </div>
          <button type="button" className="maint-modal-close" aria-label="Đóng" onClick={onClose}>
            <i className="fas fa-xmark" />
          </button>
        </div>

        {errorMsg ? (
          <div style={{ padding: 12, borderRadius: 8, background: '#fef3c7', color: '#92400e', fontSize: 13, marginBottom: 12 }}>
            {errorMsg}
          </div>
        ) : null}

        <div style={{ position: 'relative', borderRadius: 12, overflow: 'hidden', background: '#0f172a', aspectRatio: '4 / 3' }}>
          <video ref={videoRef} playsInline muted style={{ width: '100%', height: '100%', objectFit: 'cover', display: 'block' }} />
          <div
            style={{
              position: 'absolute',
              inset: '18%',
              border: '2.5px dashed rgba(56, 189, 248, 0.9)',
              borderRadius: 12,
              pointerEvents: 'none',
              boxShadow: '0 0 0 9999px rgba(15, 23, 42, 0.28)',
            }}
          />
          <canvas ref={canvasRef} style={{ display: 'none' }} />
        </div>

        <p style={{ margin: '10px 0 0', fontSize: 12.5, color: '#64748b', textAlign: 'center' }}>
          Đưa mã QR vào khung xanh, hệ thống sẽ tự động quét và mở thiết bị ngay lập tức.
        </p>
      </div>
    </div>
  );
}
