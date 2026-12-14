import { useEffect, useState } from 'react';
import { api } from '../../services/api';

const appBase = window.location.pathname.startsWith('/SEB') ? '/SEB' : '';

export default function FloatingFeedbackWidget() {
  const [mode, setMode] = useState(null); // 'bug' | 'damage' | null
  const [devices, setDevices] = useState([]);
  const [selectedDevice, setSelectedDevice] = useState('');
  const [title, setTitle] = useState('');
  const [detail, setDetail] = useState('');
  const [submitting, setSubmitting] = useState(false);
  const [notice, setNotice] = useState({ tone: '', text: '' });
  const [showTop, setShowTop] = useState(false);
  const [installPrompt, setInstallPrompt] = useState(null);

  useEffect(() => {
    const onScroll = () => setShowTop(window.scrollY > 240);
    window.addEventListener('scroll', onScroll, { passive: true });
    const onBeforeInstall = (e) => {
      e.preventDefault();
      setInstallPrompt(e);
    };
    window.addEventListener('beforeinstallprompt', onBeforeInstall);
    return () => {
      window.removeEventListener('scroll', onScroll);
      window.removeEventListener('beforeinstallprompt', onBeforeInstall);
    };
  }, []);

  const handleInstallApp = async () => {
    if (!installPrompt) return;
    installPrompt.prompt();
    await installPrompt.userChoice.catch(() => {});
    setInstallPrompt(null);
  };

  useEffect(() => {
    if (mode === 'damage' && devices.length === 0) {
      api.getDevices().then((res) => {
        if (res?.success && Array.isArray(res.data)) {
          setDevices(res.data);
        }
      });
    }
  }, [mode, devices.length]);

  const openModal = (nextMode) => {
    setMode(nextMode);
    setNotice({ tone: '', text: '' });
    setTitle('');
    setDetail('');
    setSelectedDevice('');
  };

  const handleSubmit = async (e) => {
    e.preventDefault();
    setNotice({ tone: '', text: '' });
    setSubmitting(true);
    try {
      const action = mode === 'damage' ? 'report_damage' : 'report_bug';
      const payload =
        mode === 'damage'
          ? { device: selectedDevice, description: detail.trim(), page: window.location.pathname }
          : { title: title.trim(), description: detail.trim(), page: window.location.pathname };

      const res = await fetch(`${appBase}/api/seb_api.php?action=${action}`, {
        method: 'POST',
        credentials: 'same-origin',
        headers: { 'Content-Type': 'application/json', Accept: 'application/json' },
        body: JSON.stringify(payload),
      });
      const data = await res.json().catch(() => null);
      if (res.ok && data?.ok) {
        setNotice({
          tone: 'success',
          text: data.message || (mode === 'damage' ? 'Đã gửi báo hỏng thiết bị tới quản trị viên!' : 'Cảm ơn bạn! Phản hồi lỗi đã được ghi nhận.'),
        });
        setTitle('');
        setDetail('');
        setSelectedDevice('');
        setTimeout(() => setMode(null), 1400);
      } else {
        setNotice({ tone: 'error', text: data?.error || 'Gửi không thành công. Vui lòng thử lại.' });
      }
    } catch {
      setNotice({ tone: 'error', text: 'Không kết nối được máy chủ.' });
    } finally {
      setSubmitting(false);
    }
  };

  return (
    <>
      {showTop ? (
        <button
          type="button"
          className="seb-back-to-top"
          onClick={() => window.scrollTo({ top: 0, behavior: 'smooth' })}
          title="Về đầu trang"
          aria-label="Về đầu trang"
          style={{
            position: 'fixed',
            left: '50%',
            bottom: 16,
            transform: 'translateX(-50%)',
            zIndex: 950,
            width: 40,
            height: 40,
            borderRadius: '50%',
            border: '1px solid #cbd5e1',
            background: 'rgba(255, 255, 255, 0.95)',
            color: '#0f4c81',
            fontSize: 15,
            cursor: 'pointer',
            display: 'inline-flex',
            alignItems: 'center',
            justifyContent: 'center',
            boxShadow: '0 6px 18px rgba(15, 23, 42, 0.16)',
          }}
        >
          <i className="fas fa-arrow-up" />
        </button>
      ) : null}

      <div
        className="seb-floating-actions"
        style={{
          position: 'fixed',
          right: 14,
          bottom: 18,
          zIndex: 950,
          display: 'flex',
          flexDirection: 'column',
          gap: 10,
          alignItems: 'center',
        }}
      >
        {installPrompt ? (
          <button
            type="button"
            onClick={handleInstallApp}
            title="Cài đặt App SEB lên màn hình chính"
            aria-label="Tải App SEB"
            style={{
              width: 44,
              height: 44,
              padding: 0,
              borderRadius: '50%',
              border: 0,
              background: 'linear-gradient(135deg, #0284c7 0%, #0369a1 100%)',
              color: '#ffffff',
              fontSize: 17,
              cursor: 'pointer',
              display: 'inline-flex',
              alignItems: 'center',
              justifyContent: 'center',
              boxShadow: '0 8px 20px rgba(2, 132, 199, 0.35)',
            }}
          >
            <i className="fas fa-download" />
          </button>
        ) : null}

        <button
          type="button"
          onClick={() => openModal('damage')}
          title="Báo hỏng thiết bị"
          aria-label="Báo hỏng thiết bị"
          style={{
            width: 44,
            height: 44,
            padding: 0,
            borderRadius: '50%',
            border: 0,
            background: 'linear-gradient(135deg, #f59e0b 0%, #d97706 100%)',
            color: '#ffffff',
            fontSize: 17,
            cursor: 'pointer',
            display: 'inline-flex',
            alignItems: 'center',
            justifyContent: 'center',
            boxShadow: '0 8px 20px rgba(217, 119, 6, 0.35)',
          }}
        >
          <i className="fas fa-screwdriver-wrench" />
        </button>

        <button
          type="button"
          onClick={() => openModal('bug')}
          title="Gửi phản hồi / Báo lỗi hệ thống"
          aria-label="Báo lỗi hệ thống"
          style={{
            width: 44,
            height: 44,
            padding: 0,
            borderRadius: '50%',
            border: 0,
            background: 'linear-gradient(135deg, #ef4444 0%, #dc2626 100%)',
            color: '#ffffff',
            fontSize: 17,
            cursor: 'pointer',
            display: 'inline-flex',
            alignItems: 'center',
            justifyContent: 'center',
            boxShadow: '0 8px 20px rgba(220, 38, 38, 0.35)',
          }}
        >
          <i className="fas fa-bug" />
        </button>
      </div>

      {mode ? (
        <div
          className="maint-modal-overlay"
          role="dialog"
          aria-modal="true"
          onClick={(e) => { if (e.target === e.currentTarget) setMode(null); }}
        >
          <div className="maint-modal-dialog" style={{ maxWidth: 480, width: 'calc(100vw - 24px)', boxSizing: 'border-box', overflowX: 'hidden' }}>
            <div className="maint-modal-head">
              <span
                className="maint-modal-badge"
                style={{ background: mode === 'damage' ? '#fef3c7' : '#fee2e2', color: mode === 'damage' ? '#d97706' : '#dc2626' }}
              >
                <i className={`fas ${mode === 'damage' ? 'fa-screwdriver-wrench' : 'fa-bug'}`} />
              </span>
              <div className="maint-modal-titles">
                <p className="maint-modal-kicker">{mode === 'damage' ? 'Hỗ trợ thiết bị' : 'Phản hồi hệ thống'}</p>
                <h2 className="maint-modal-title">{mode === 'damage' ? 'Báo hỏng thiết bị' : 'Báo lỗi / Góp ý'}</h2>
              </div>
              <button type="button" className="maint-modal-close" aria-label="Đóng" onClick={() => setMode(null)}>
                <i className="fas fa-xmark" />
              </button>
            </div>
            <form className="maint-modal-body" onSubmit={handleSubmit} style={{ display: 'grid', gridTemplateColumns: 'minmax(0, 1fr)', gap: 12, overflowX: 'hidden' }}>
              {notice.text ? (
                <div
                  style={{
                    padding: '10px 12px',
                    borderRadius: 8,
                    fontSize: 13.5,
                    fontWeight: 600,
                    background: notice.tone === 'success' ? '#dcfce7' : '#fee2e2',
                    color: notice.tone === 'success' ? '#166534' : '#991b1b',
                  }}
                >
                  {notice.text}
                </div>
              ) : null}

              {mode === 'damage' ? (
                <div style={{ display: 'grid', gridTemplateColumns: 'minmax(0, 1fr)', gap: 5, minWidth: 0 }}>
                  <label style={{ fontSize: 13, fontWeight: 600, color: '#334155' }}>Thiết bị gặp sự cố *</label>
                  <select
                    value={selectedDevice}
                    onChange={(e) => setSelectedDevice(e.target.value)}
                    required
                    style={{ width: '100%', maxWidth: '100%', minWidth: 0, boxSizing: 'border-box', padding: '9px 11px', borderRadius: 8, border: '1px solid #cbd5e1', fontSize: 14, overflow: 'hidden', textOverflow: 'ellipsis' }}
                  >
                    <option value="">-- Chọn thiết bị bị hỏng --</option>
                    {devices.map((d) => {
                      const code = d.code || d.id || '';
                      const label = `${d.name || 'Thiết bị'} (${code})`;
                      const shortLabel = label.length > 58 ? `${label.slice(0, 55)}…` : label;
                      return (
                        <option key={`${code}-${d.name}`} value={label} title={label}>
                          {shortLabel}
                        </option>
                      );
                    })}
                  </select>
                </div>
              ) : (
                <div style={{ display: 'grid', gridTemplateColumns: 'minmax(0, 1fr)', gap: 5, minWidth: 0 }}>
                  <label style={{ fontSize: 13, fontWeight: 600, color: '#334155' }}>Tiêu đề lỗi / góp ý *</label>
                  <input
                    type="text"
                    value={title}
                    onChange={(e) => setTitle(e.target.value)}
                    placeholder="Ví dụ: Không bấm được nút mượn trên điện thoại..."
                    required
                    style={{ width: '100%', maxWidth: '100%', minWidth: 0, boxSizing: 'border-box', padding: '9px 11px', borderRadius: 8, border: '1px solid #cbd5e1', fontSize: 14 }}
                  />
                </div>
              )}

              <div style={{ display: 'grid', gridTemplateColumns: 'minmax(0, 1fr)', gap: 5, minWidth: 0 }}>
                <label style={{ fontSize: 13, fontWeight: 600, color: '#334155' }}>
                  {mode === 'damage' ? 'Mô tả tình trạng hư hỏng *' : 'Mô tả chi tiết *'}
                </label>
                <textarea
                  value={detail}
                  onChange={(e) => setDetail(e.target.value)}
                  placeholder={mode === 'damage' ? 'Mô tả rõ lỗi hỏng (không lên nguồn, vỡ màn hình, mất tín hiệu...)' : 'Mô tả các bước gặp lỗi hoặc ý kiến đóng góp...'}
                  required
                  rows={4}
                  style={{ width: '100%', maxWidth: '100%', minWidth: 0, boxSizing: 'border-box', padding: '9px 11px', borderRadius: 8, border: '1px solid #cbd5e1', fontSize: 14, resize: 'vertical' }}
                />
              </div>

              <div style={{ display: 'flex', justifyContent: 'flex-end', gap: 8, marginTop: 4 }}>
                <button
                  type="button"
                  onClick={() => setMode(null)}
                  style={{ padding: '9px 14px', borderRadius: 8, border: '1px solid #cbd5e1', background: '#fff', cursor: 'pointer', fontWeight: 600 }}
                >
                  Đóng
                </button>
                <button
                  type="submit"
                  disabled={submitting}
                  style={{
                    padding: '9px 16px',
                    borderRadius: 8,
                    border: 0,
                    background: mode === 'damage' ? '#d97706' : '#dc2626',
                    color: '#fff',
                    cursor: submitting ? 'not-allowed' : 'pointer',
                    fontWeight: 700,
                  }}
                >
                  {submitting ? 'Đang gửi...' : (mode === 'damage' ? 'Gửi báo hỏng' : 'Gửi báo lỗi')}
                </button>
              </div>
            </form>
          </div>
        </div>
      ) : null}
    </>
  );
}
