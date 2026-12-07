import { useEffect, useMemo, useRef, useState } from 'react';
import LegacyPageShell, { PageNotice } from '../components/legacy/LegacyPageShell';
import { api } from '../services/api';
import { assetPath } from '../utils/assetPath';

const fallback = [
  { id: 'TB-001', name: 'Laptop Dell XPS 13', category: 'CNTT', subject: 'Tin học', quantity: 2, status: 'Sẵn sàng' },
  { id: 'TB-002', name: 'Máy chiếu Epson', category: 'Trình chiếu', subject: 'Chung', quantity: 1, status: 'Đang cho mượn' },
  { id: 'TB-003', name: 'Bảng điện tử', category: 'CNTT', subject: 'Chung', quantity: 0, status: 'Bảo trì' },
  { id: 'TB-004', name: 'Webcam Logitech', category: 'CNTT', subject: 'Tin học', quantity: 4, status: 'Sẵn sàng' },
];

function placeholder(label) {
  return `data:image/svg+xml;charset=UTF-8,${encodeURIComponent(`<svg xmlns="http://www.w3.org/2000/svg" width="320" height="190"><rect width="320" height="190" fill="#f1f5f9"/><text x="50%" y="50%" text-anchor="middle" dominant-baseline="middle" font-family="Arial" fill="#789">${label}</text></svg>`)}`;
}

export default function DevicesPage() {
  const [devices, setDevices] = useState(fallback);
  const [query, setQuery] = useState(() => (new URLSearchParams(window.location.search)).get('q') || '');
  const [isQrMode] = useState(() => (new URLSearchParams(window.location.search)).get('qr') === '1');
  const [category, setCategory] = useState('');
  const [subject, setSubject] = useState('');
  const [message, setMessage] = useState('');
  const [error, setError] = useState('');
  const [activeDevice, setActiveDevice] = useState(null);
  const [borrowQty, setBorrowQty] = useState(1);
  const [borrowStart, setBorrowStart] = useState('');
  const [borrowReturn, setBorrowReturn] = useState('');
  const [popupMsg, setPopupMsg] = useState(null);
  const [qrScanOpen, setQrScanOpen] = useState(false);
  const [qrScanError, setQrScanError] = useState('');
  const videoRef = useRef(null);
  const streamRef = useRef(null);
  const scanTimerRef = useRef(null);

  const stopQrCamera = () => {
    if (scanTimerRef.current) {
      clearInterval(scanTimerRef.current);
      scanTimerRef.current = null;
    }
    if (streamRef.current) {
      streamRef.current.getTracks().forEach((t) => t.stop());
      streamRef.current = null;
    }
  };

  const handleDecodedQr = (rawValue) => {
    const text = String(rawValue || '').trim();
    if (!text) return;
    let code = text;
    try {
      const u = new URL(text);
      const qParam = u.searchParams.get('q');
      if (qParam) code = qParam;
    } catch {
      // raw code string
    }
    setQuery(code);
    stopQrCamera();
    setQrScanOpen(false);
    const matched = devices.find((d) => String(d.id).toLowerCase() === code.toLowerCase());
    if (matched) {
      openDeviceModal(matched);
    }
  };

  useEffect(() => {
    if (!qrScanOpen) {
      stopQrCamera();
      return;
    }
    let cancelled = false;
    setQrScanError('');
    if (!navigator.mediaDevices || !navigator.mediaDevices.getUserMedia) {
      setQrScanError('Trình duyệt không hỗ trợ mở camera trực tiếp. Bạn có thể dùng camera điện thoại quét nhãn QR hoặc nhập mã thiết bị vào ô tìm kiếm.');
      return;
    }
    navigator.mediaDevices.getUserMedia({ video: { facingMode: 'environment' } })
      .then((stream) => {
        if (cancelled) {
          stream.getTracks().forEach((t) => t.stop());
          return;
        }
        streamRef.current = stream;
        if (videoRef.current) {
          videoRef.current.srcObject = stream;
          videoRef.current.play().catch(() => {});
        }
        if ('BarcodeDetector' in window) {
          const detector = new window.BarcodeDetector({ formats: ['qr_code', 'code_128', 'ean_13'] });
          scanTimerRef.current = setInterval(async () => {
            if (!videoRef.current || videoRef.current.readyState < 2) return;
            try {
              const codes = await detector.detect(videoRef.current);
              if (codes && codes.length > 0 && codes[0].rawValue) {
                handleDecodedQr(codes[0].rawValue);
              }
            } catch {
              // ignore frame errors
            }
          }, 350);
        } else {
          setQrScanError('Trình duyệt chưa hỗ trợ giải mã QR trực tiếp trong web (hỗ trợ tốt trên Chrome/Edge/Android). Bạn hãy dùng Camera mặc định của điện thoại quét trực tiếp nhãn QR!');
        }
      })
      .catch(() => {
        setQrScanError('Không thể truy cập camera. Vui lòng cấp quyền camera hoặc dùng camera điện thoại quét nhãn QR.');
      });
    return () => {
      cancelled = true;
      stopQrCamera();
    };
  }, [qrScanOpen]);

  const toLocalDateInput = (date) => {
    const pad = (n) => String(n).padStart(2, '0');
    return `${date.getFullYear()}-${pad(date.getMonth() + 1)}-${pad(date.getDate())}`;
  };

  const openDeviceModal = (device) => {
    const now = new Date();
    const tomorrow = new Date(now.getTime() + 24 * 60 * 60 * 1000);
    setBorrowQty(1);
    setBorrowStart(toLocalDateInput(now));
    setBorrowReturn(toLocalDateInput(tomorrow));
    setActiveDevice(device);
  };

  useEffect(() => {
    if (!popupMsg) return;
    const timer = setTimeout(() => setPopupMsg(null), 5000);
    return () => clearTimeout(timer);
  }, [popupMsg]);

  useEffect(() => {
    let active = true;
    api.getDevices().then((result) => {
      if (active && result?.success && result.data?.length) {
        setDevices(result.data.map((item) => ({
          ...item,
          id: item.code || item.id || 'TB',
          name: item.name || 'Thiết bị',
          category: item.category || 'Khác',
          subject: item.subject || 'Chung',
          quantity: Number(item.quantity ?? 0),
          status: item.statusLabel || item.status || 'Chưa cập nhật',
        })));
      }
    });
    return () => { active = false; };
  }, []);

  const categories = useMemo(() => [...new Set(devices.map((item) => item.category).filter(Boolean))], [devices]);
  const subjects = useMemo(() => [...new Set(devices.map((item) => item.subject).filter(Boolean))], [devices]);
  const isUnavailable = (device) => /hết|het|hết hàng|unavailable|ngưng|ngung|hỏng|hong|bao tri|bảo trì/i.test(device.status) || device.quantity === 0;
  const visible = devices
    .filter((item) => {
      const q = query.trim().toLowerCase();
      const matchText = !q || item.name.toLowerCase().includes(q) || String(item.id || '').toLowerCase().includes(q);
      return matchText && (!category || item.category === category) && (!subject || item.subject === subject);
    })
    .sort((a, b) => Number(isUnavailable(a)) - Number(isUnavailable(b)));
  const qrMatchedDevice = isQrMode && query.trim() ? visible[0] || null : null;

  const borrow = async (device, qty = 1, ngayMuon = '', hanTra = '') => {
    setMessage(''); setError('');
    const result = await api.createBorrowRequest({
      maThietBi: String(device.dbId || device.id),
      soLuong: Math.max(1, Number(qty) || 1),
      ngayMuon: ngayMuon || undefined,
      hanTra: hanTra || undefined,
    });
    if (result.success) {
      setPopupMsg({
        title: 'Đăng ký mượn thành công!',
        text: `Thiết bị "${device.name}" (SL: ${Math.max(1, Number(qty) || 1)}) của bạn đã được đăng ký. Vui lòng chờ quản trị viên phê duyệt.`,
      });
    } else {
      setError(result.error);
    }
  };

  const addPersonal = async (device) => {
    setMessage(''); setError('');
    const result = await api.addPersonalDevice(String(device.dbId || device.id));
    if (result.success) {
      setPopupMsg({
        title: 'Đã thêm vào kho cá nhân',
        text: result.data?.message || `Đã thêm "${device.name}" vào kho cá nhân của bạn.`,
      });
    } else {
      setError(result.error);
    }
  };

  const borrowButtonText = (device) => {
    if (/hết|het|hết hàng|unavailable|ngưng|ngung|hỏng|hong|bao tri|bảo trì/i.test(device.status)) return 'Chờ nhập kho';
    if (device.quantity === 0) return 'HẾT';
    return 'Mượn';
  };

  return (
    <LegacyPageShell title="Kho thiết bị" icon="fas fa-boxes-stacked" extraCss={['/CSS/kho.css', '/CSS/kho-pages.css']}>
      <div className="kho-app device-kho-layout">
        <aside className="sidebar">
          <h3 className="collapsible-title">Danh mục <i className="fas fa-chevron-down toggle-icon" /></h3>
          <div className="collapsible-content" id="category-filters">
            <div className="filter-group kho-filter-group">
              <label className={`kho-filter-label${!category ? ' selected' : ''}`}>
                <input type="checkbox" className="filter-checkbox kho-filter-checkbox" checked={!category} onChange={() => { setCategory(''); setSubject(''); }} />
                Tất cả thiết bị
              </label>
            </div>
            {categories.map((item) => (
              <div className="filter-group kho-filter-group" key={item}>
                <label className="kho-filter-label">
                  <input
                    type="checkbox"
                    className="filter-checkbox kho-filter-checkbox"
                    checked={category === item}
                    onChange={() => setCategory(category === item ? '' : item)}
                  />
                  {item}
                </label>
              </div>
            ))}
          </div>

          <h3 className="kho-subject-title collapsible-title">Môn học <i className="fas fa-chevron-down toggle-icon" /></h3>
          <div className="collapsible-content" id="subject-filters">
            {subjects.map((item) => (
              <div className="filter-group kho-filter-group" key={item}>
                <label className="kho-filter-label">
                  <input
                    type="checkbox"
                    className="filter-checkbox kho-filter-checkbox"
                    checked={subject === item}
                    onChange={() => setSubject(subject === item ? '' : item)}
                  />
                  {item}
                </label>
              </div>
            ))}
          </div>
        </aside>

        <main className="content">
          <h1>Kho Thiết Bị</h1>
          {qrMatchedDevice ? (
            <div style={{ background: '#f0f9ff', border: '2px solid #0d8abc', borderRadius: 12, padding: 16, marginBottom: 16, display: 'flex', justifyContent: 'space-between', alignItems: 'center', gap: 14, flexWrap: 'wrap' }}>
              <div>
                <div style={{ fontSize: 12, fontWeight: 700, color: '#0369a1', textTransform: 'uppercase' }}>
                  <i className="fas fa-qrcode" style={{ marginRight: 6 }} />Quét mã QR thành công — Mượn nhanh 1 chạm
                </div>
                <h3 style={{ margin: '4px 0', color: '#0f172a' }}>{qrMatchedDevice.name} ({qrMatchedDevice.id})</h3>
                <div style={{ fontSize: 13, color: '#475569' }}>
                  Còn lại: <strong>{qrMatchedDevice.quantity}</strong> · Trạng thái: <strong>{qrMatchedDevice.status}</strong>
                </div>
              </div>
              <button
                type="button"
                className="btn-borrow"
                disabled={isUnavailable(qrMatchedDevice)}
                onClick={() => borrow(qrMatchedDevice)}
                style={{ padding: '10px 20px', fontSize: 14, fontWeight: 700 }}
              >
                <i className="fas fa-bolt" style={{ marginRight: 6 }} />
                {isUnavailable(qrMatchedDevice) ? borrowButtonText(qrMatchedDevice) : 'Mượn ngay'}
              </button>
            </div>
          ) : null}
          <div className="search-bar kho-search-wrap" style={{ display: 'flex', gap: 10, alignItems: 'center', flexWrap: 'wrap' }}>
            <input
              type="text"
              value={query}
              onChange={(event) => setQuery(event.target.value)}
              placeholder="Nhập tên hoặc mã thiết bị để tìm kiếm..."
              className="kho-search-input"
              aria-label="Tìm kiếm thiết bị"
              style={{ flex: '1 1 220px' }}
            />
            <button
              type="button"
              className="btn-borrow"
              onClick={() => setQrScanOpen(true)}
              style={{ padding: '10px 16px', whiteSpace: 'nowrap', display: 'inline-flex', alignItems: 'center', gap: 6 }}
            >
              <i className="fas fa-qrcode" /> Quét mã QR
            </button>
          </div>
          {message ? <PageNotice tone="success">{message}</PageNotice> : null}
          {error ? <PageNotice tone="error">{error}</PageNotice> : null}

          <div className="equipment-grid" id="equipment-grid">
            {visible.map((device) => {
              const unavailable = isUnavailable(device);
              return (
                <article
                  className="device-card"
                  key={`${device.id}-${device.name}`}
                  data-name={device.name}
                  data-category={device.category}
                  data-subject={device.subject}
                  data-status={device.status}
                >
                  <div
                    className="device-image"
                    style={{ cursor: 'pointer' }}
                    title="Nhấn để xem cấu hình chi tiết & đăng ký mượn"
                    onClick={() => openDeviceModal(device)}
                  >
                    <img
                      src={assetPath(device.image) || placeholder(device.id)}
                      alt={device.name}
                      style={{ width: '100%', height: '100%', objectFit: 'cover', display: 'block' }}
                      onError={(event) => { event.currentTarget.src = placeholder('No Image'); }}
                    />
                  </div>
                  <div className="device-info">
                    <h3
                      style={{ cursor: 'pointer', color: '#2563eb', transition: 'color 0.2s' }}
                      title="Nhấn để xem thông tin chi tiết & đăng ký mượn"
                      onClick={() => openDeviceModal(device)}
                    >
                      {device.name}
                    </h3>
                    <p><strong>ID thiết bị:</strong> {device.id}</p>
                    <p><strong>Số lượng:</strong> {device.quantity || '---'}</p>
                    <p><strong>Môn học:</strong> {device.subject || 'Chung'}</p>
                    {device.description ? <p><strong>Thông tin:</strong> {device.description}</p> : null}
                    <p>
                      <strong>Trạng thái:</strong>{' '}
                      <span className={`status ${unavailable ? 'unavailable' : 'available'}`}>{device.status}</span>
                    </p>
                  </div>
                  <div className="device-actions">
                    <div className="action-controls">
                      <button type="button" className="btn-borrow" disabled={unavailable} onClick={() => openDeviceModal(device)}>
                        {borrowButtonText(device)}
                      </button>
                      <button type="button" className="btn-add" onClick={() => addPersonal(device)}>Thêm</button>
                    </div>
                  </div>
                </article>
              );
            })}
          </div>
          {!visible.length ? (
            <div className="empty-state">
              <h3>Không tìm thấy thiết bị</h3>
              <p>Vui lòng thử từ khóa hoặc bộ lọc khác.</p>
            </div>
          ) : null}
        </main>
      </div>

      {activeDevice ? (
        <div
          className="maint-modal-overlay"
          role="dialog"
          aria-modal="true"
          onClick={(event) => { if (event.target === event.currentTarget) setActiveDevice(null); }}
        >
          <div className="maint-modal-dialog" style={{ maxWidth: 600 }}>
            <div className="maint-modal-head">
              <span className="maint-modal-badge"><i className="fas fa-box-open" /></span>
              <div className="maint-modal-titles">
                <p className="maint-modal-kicker">Thông tin chi tiết thiết bị</p>
                <h2 className="maint-modal-title">{activeDevice.name}</h2>
              </div>
              <button type="button" className="maint-modal-close" aria-label="Đóng" onClick={() => setActiveDevice(null)}>
                <i className="fas fa-xmark" />
              </button>
            </div>
            <div className="maint-modal-body">
              <div style={{ display: 'flex', gap: 18, flexWrap: 'wrap' }}>
                <img
                  src={assetPath(activeDevice.image) || placeholder(activeDevice.id)}
                  alt={activeDevice.name}
                  style={{ width: 180, height: 180, objectFit: 'cover', borderRadius: 12, border: '1px solid #e2e8f0', backgroundColor: '#f8fafc', flexShrink: 0 }}
                  onError={(event) => { event.currentTarget.src = placeholder('No Image'); }}
                />
                <div style={{ flex: 1, minWidth: 220, display: 'grid', gap: 8, alignContent: 'start', fontSize: 14, color: '#334155' }}>
                  <div><strong>Mã thiết bị:</strong> {activeDevice.id}</div>
                  <div><strong>Danh mục:</strong> {activeDevice.category || 'Khác'}</div>
                  <div><strong>Môn học:</strong> {activeDevice.subject || 'Chung'}</div>
                  <div><strong>Số lượng còn:</strong> {activeDevice.quantity ?? 0}</div>
                  <div>
                    <strong>Trạng thái:</strong>{' '}
                    <span className={`status ${isUnavailable(activeDevice) ? 'unavailable' : 'available'}`}>
                      {activeDevice.status}
                    </span>
                  </div>
                  {activeDevice.description ? (
                    <div><strong>Thông tin kỹ thuật:</strong> {activeDevice.description}</div>
                  ) : null}
                  {activeDevice.accessories || activeDevice.phuKien ? (
                    <div><strong>Phụ kiện đi kèm:</strong> {activeDevice.accessories || activeDevice.phuKien}</div>
                  ) : null}
                </div>
              </div>
              {!isUnavailable(activeDevice) ? (
                <div style={{ marginTop: 16, padding: 14, borderRadius: 10, background: '#f8fafc', border: '1px solid #e2e8f0', display: 'grid', gap: 10 }}>
                  <div style={{ fontSize: 13.5, fontWeight: 700, color: '#0f4c81' }}>
                    Thông tin đăng ký mượn
                  </div>
                  <div style={{ display: 'grid', gridTemplateColumns: 'repeat(auto-fit, minmax(140px, 1fr))', gap: 12 }}>
                    <label style={{ display: 'grid', gap: 5, fontSize: 12.5, fontWeight: 600, color: '#334155', minWidth: 0 }}>
                      <span>Số lượng mượn *</span>
                      <input
                        type="number"
                        min={1}
                        max={Math.max(1, Number(activeDevice.quantity) || 1)}
                        value={borrowQty}
                        onChange={(e) => setBorrowQty(Math.max(1, Math.min(Number(activeDevice.quantity) || 1, Number(e.target.value) || 1)))}
                        style={{ width: '100%', boxSizing: 'border-box', padding: '8px 10px', borderRadius: 8, border: '1px solid #cbd5e1', fontSize: 13.5 }}
                      />
                    </label>
                    <label style={{ display: 'grid', gap: 5, fontSize: 12.5, fontWeight: 600, color: '#334155', minWidth: 0 }}>
                      <span>Ngày mượn *</span>
                      <input
                        type="date"
                        value={borrowStart}
                        onChange={(e) => setBorrowStart(e.target.value)}
                        style={{ width: '100%', boxSizing: 'border-box', padding: '8px 10px', borderRadius: 8, border: '1px solid #cbd5e1', fontSize: 13.5 }}
                      />
                    </label>
                    <label style={{ display: 'grid', gap: 5, fontSize: 12.5, fontWeight: 600, color: '#334155', minWidth: 0 }}>
                      <span>Ngày trả dự kiến *</span>
                      <input
                        type="date"
                        value={borrowReturn}
                        onChange={(e) => setBorrowReturn(e.target.value)}
                        style={{ width: '100%', boxSizing: 'border-box', padding: '8px 10px', borderRadius: 8, border: '1px solid #cbd5e1', fontSize: 13.5 }}
                      />
                    </label>
                  </div>
                </div>
              ) : null}

              <div style={{ display: 'flex', gap: 10, justifyContent: 'flex-end', marginTop: 18, paddingTop: 14, borderTop: '1px solid #e2e8f0' }}>
                <button
                  type="button"
                  className="btn-add"
                  style={{ padding: '10px 16px', fontSize: 13.5 }}
                  onClick={() => { addPersonal(activeDevice); setActiveDevice(null); }}
                >
                  Thêm vào kho cá nhân
                </button>
                <button
                  type="button"
                  className="btn-borrow"
                  style={{ padding: '10px 18px', fontSize: 13.5 }}
                  disabled={isUnavailable(activeDevice)}
                  onClick={() => { borrow(activeDevice, borrowQty, borrowStart, borrowReturn); setActiveDevice(null); }}
                >
                  {isUnavailable(activeDevice) ? borrowButtonText(activeDevice) : 'Xác nhận mượn'}
                </button>
              </div>
            </div>
          </div>
        </div>
      ) : null}

      {qrScanOpen ? (
        <div
          className="maint-modal-overlay"
          role="dialog"
          aria-modal="true"
          onClick={() => setQrScanOpen(false)}
        >
          <div className="maint-modal-dialog" style={{ maxWidth: 460, padding: 20 }} onClick={(e) => e.stopPropagation()}>
            <div className="maint-modal-head" style={{ marginBottom: 12 }}>
              <span className="maint-modal-badge"><i className="fas fa-qrcode" /></span>
              <div className="maint-modal-titles">
                <p className="maint-modal-kicker">Camera quét mã thiết bị</p>
                <h2 className="maint-modal-title">Quét mã QR / Mã vạch</h2>
              </div>
              <button type="button" className="maint-modal-close" aria-label="Đóng" onClick={() => setQrScanOpen(false)}>
                <i className="fas fa-xmark" />
              </button>
            </div>
            {qrScanError ? (
              <div style={{ padding: 12, borderRadius: 8, background: '#fef3c7', color: '#92400e', fontSize: 13, marginBottom: 12 }}>
                {qrScanError}
              </div>
            ) : null}
            <div style={{ borderRadius: 12, overflow: 'hidden', background: '#0f172a', aspectRatio: '4 / 3', display: 'flex', alignItems: 'center', justifyContent: 'center' }}>
              <video ref={videoRef} playsInline muted style={{ width: '100%', height: '100%', objectFit: 'cover' }} />
            </div>
            <p style={{ margin: '10px 0 0', fontSize: 12.5, color: '#64748b', textAlign: 'center' }}>
              Đưa mã QR dán trên thiết bị vào giữa khung hình để mở ngay phiếu mượn.
            </p>
          </div>
        </div>
      ) : null}

      {popupMsg ? (
        <div
          className="maint-modal-overlay"
          role="dialog"
          aria-modal="true"
          onClick={() => setPopupMsg(null)}
        >
          <div className="maint-modal-dialog" style={{ maxWidth: 420, textAlign: 'center', padding: 24 }} onClick={(e) => e.stopPropagation()}>
            <div style={{ width: 56, height: 56, borderRadius: '50%', background: '#dcfce7', color: '#16a34a', display: 'inline-flex', alignItems: 'center', justifyContent: 'center', fontSize: 26, marginBottom: 12 }}>
              <i className="fas fa-check-circle" />
            </div>
            <h3 style={{ margin: '0 0 8px', color: '#0f172a', fontSize: 18 }}>{popupMsg.title}</h3>
            <p style={{ margin: '0 0 16px', color: '#475569', fontSize: 14, lineHeight: 1.5 }}>{popupMsg.text}</p>
            <div style={{ fontSize: 12, color: '#94a3b8', marginBottom: 12 }}>Tự động đóng sau 5 giây hoặc nhấn ra ngoài để đóng</div>
            <button type="button" className="btn-borrow" onClick={() => setPopupMsg(null)} style={{ padding: '8px 22px' }}>
              Đã hiểu
            </button>
          </div>
        </div>
      ) : null}
    </LegacyPageShell>
  );
}
