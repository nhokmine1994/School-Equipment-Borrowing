import { useEffect, useMemo, useState } from 'react';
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

  const borrow = async (device) => {
    setMessage(''); setError('');
    const result = await api.createBorrowRequest({ maThietBi: String(device.dbId || device.id), soLuong: 1 });
    if (result.success) setMessage(result.data?.message || `Đã gửi yêu cầu mượn ${device.name}.`);
    else setError(result.error);
  };

  const addPersonal = async (device) => {
    setMessage(''); setError('');
    const result = await api.addPersonalDevice(String(device.dbId || device.id));
    if (result.success) setMessage(result.data?.message || 'Đã thêm thiết bị vào kho cá nhân.');
    else setError(result.error);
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
          <div className="search-bar kho-search-wrap">
            <input
              type="text"
              value={query}
              onChange={(event) => setQuery(event.target.value)}
              placeholder="Nhập tên thiết bị để tìm kiếm..."
              className="kho-search-input"
              aria-label="Tìm kiếm thiết bị"
            />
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
                    title="Nhấn để xem cấu hình chi tiết"
                    onClick={() => setActiveDevice(device)}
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
                      title="Nhấn để xem thông tin chi tiết"
                      onClick={() => setActiveDevice(device)}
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
                      <button type="button" className="btn-borrow" disabled={unavailable} onClick={() => borrow(device)}>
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
              <div style={{ display: 'flex', gap: 10, justifyContent: 'flex-end', marginTop: 18, paddingTop: 14, borderTop: '1px solid #e2e8f0' }}>
                <button
                  type="button"
                  className="btn-add"
                  onClick={() => { addPersonal(activeDevice); setActiveDevice(null); }}
                >
                  <i className="fas fa-plus" style={{ marginRight: 6 }} />Thêm vào kho cá nhân
                </button>
                <button
                  type="button"
                  className="btn-borrow"
                  disabled={isUnavailable(activeDevice)}
                  onClick={() => { borrow(activeDevice); setActiveDevice(null); }}
                >
                  <i className="fas fa-hand-holding" style={{ marginRight: 6 }} />{borrowButtonText(activeDevice)}
                </button>
              </div>
            </div>
          </div>
        </div>
      ) : null}
    </LegacyPageShell>
  );
}
