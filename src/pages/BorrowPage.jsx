import { useEffect, useState } from 'react';
import LegacyPageShell from '../components/legacy/LegacyPageShell';
import { api } from '../services/api';

const fallback = [];

export default function BorrowPage() {
  const [requests, setRequests] = useState(fallback);
  const [reloadKey, setReloadKey] = useState(0);
  const [cancellingId, setCancellingId] = useState('');
  const [notice, setNotice] = useState(null);

  // Hủy yêu cầu đang "Chờ duyệt": máy chủ trả số lượng đã giữ về kho rồi xóa phiếu
  const cancelRequest = async (request) => {
    if (!request.borrowId || cancellingId) return;
    if (!window.confirm(`Hủy yêu cầu mượn "${request.item}" (${request.soLuong})? Số lượng đã giữ sẽ được trả lại kho.`)) return;
    setCancellingId(request.borrowId);
    setNotice(null);
    const result = await api.cancelBorrowRequest(request.borrowId);
    setCancellingId('');
    setNotice(result?.success
      ? { tone: 'ok', text: result.data?.message || 'Đã hủy yêu cầu mượn.' }
      : { tone: 'error', text: result?.error || 'Không hủy được yêu cầu. Có thể phiếu vừa được duyệt.' });
    setReloadKey((k) => k + 1);
  };

  useEffect(() => {
    let active = true;
    api.getBorrowList().then((result) => {
      if (active && result?.success && Array.isArray(result.data)) {
        setRequests(result.data.map((item) => ({
          borrowId: String(item.borrowId || ''),
          soLuong: Number(item.soLuong || item.quantity || 1),
          user: item.username || item.userNameLabel || item.user || 'Người dùng',
          item: item.name || item.item || item.tenThietBi || 'Thiết bị',
          status: item.borrowStatus || item.status || 'Chưa cập nhật',
          // Phiếu 🚩 Cố định: admin giao dài hạn (cả năm học), không bị nhắc trả
          isFixed: Boolean(item.isFixed),
          hanTra: String(item.hanTra || '').slice(0, 10).split('-').reverse().join('/'),
        })));
      }
    });
    return () => { active = false; };
  }, [reloadKey]);
  return (
    <LegacyPageShell title="Lịch sử mượn / trả" icon="fas fa-clock-rotate-left">
      <p className="page-intro">Theo dõi các yêu cầu mượn thiết bị và trạng thái xử lý.</p>
      {notice ? (
        <p style={{ margin: '0 0 12px', padding: '10px 12px', borderRadius: 8, fontSize: 14, background: notice.tone === 'ok' ? '#dcfce7' : '#fee2e2', color: notice.tone === 'ok' ? '#166534' : '#991b1b' }}>
          {notice.text}
        </p>
      ) : null}
      <div className="page-card page-list">
        {requests.length === 0 ? (
          <p style={{ color: '#64748b', padding: '12px 4px', margin: 0 }}>Chưa có yêu cầu mượn thiết bị nào.</p>
        ) : requests.map((request, index) => (
          <div className="page-list-row" key={`${request.borrowId || request.user}-${request.item}-${index}`}>
            <div>
              <strong>{request.item}</strong>
              <p>{request.user}{request.isFixed && request.hanTra ? ` · Giao cố định đến ${request.hanTra}` : ''}</p>
            </div>
            <div style={{ display: 'flex', alignItems: 'center', gap: 8, flexWrap: 'wrap', justifyContent: 'flex-end' }}>
              <span className="status-pill">
                {request.isFixed ? '🚩 Cố định' : request.status}
              </span>
              {!request.isFixed && request.borrowId && String(request.status).trim().toLowerCase() === 'chờ duyệt' ? (
                <button
                  type="button"
                  onClick={() => cancelRequest(request)}
                  disabled={Boolean(cancellingId)}
                  style={{ border: '1px solid #fca5a5', background: '#fff', color: '#b91c1c', borderRadius: 999, padding: '4px 12px', fontSize: 13, cursor: 'pointer', whiteSpace: 'nowrap' }}
                >
                  {cancellingId === request.borrowId ? 'Đang hủy...' : 'Hủy yêu cầu'}
                </button>
              ) : null}
            </div>
          </div>
        ))}
      </div>
    </LegacyPageShell>
  );
}
