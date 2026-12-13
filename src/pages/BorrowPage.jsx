import { useEffect, useState } from 'react';
import LegacyPageShell from '../components/legacy/LegacyPageShell';
import { api } from '../services/api';

const fallback = [];

export default function BorrowPage() {
  const [requests, setRequests] = useState(fallback);
  useEffect(() => {
    let active = true;
    api.getBorrowList().then((result) => {
      if (active && result?.success && Array.isArray(result.data)) {
        setRequests(result.data.map((item) => ({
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
  }, []);
  return (
    <LegacyPageShell title="Lịch sử mượn / trả" icon="fas fa-clock-rotate-left">
      <p className="page-intro">Theo dõi các yêu cầu mượn thiết bị và trạng thái xử lý.</p>
      <div className="page-card page-list">
        {requests.length === 0 ? (
          <p style={{ color: '#64748b', padding: '12px 4px', margin: 0 }}>Chưa có yêu cầu mượn thiết bị nào.</p>
        ) : requests.map((request, index) => (
          <div className="page-list-row" key={`${request.user}-${request.item}-${index}`}>
            <div>
              <strong>{request.item}</strong>
              <p>{request.user}{request.isFixed && request.hanTra ? ` · Giao cố định đến ${request.hanTra}` : ''}</p>
            </div>
            <span className="status-pill">
              {request.isFixed ? '🚩 Cố định' : request.status}
            </span>
          </div>
        ))}
      </div>
    </LegacyPageShell>
  );
}
