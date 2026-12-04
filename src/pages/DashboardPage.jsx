import { useEffect, useState } from 'react';
import { useSelector } from 'react-redux';
import { Link } from 'react-router-dom';
import LegacyPageShell from '../components/legacy/LegacyPageShell';
import { api } from '../services/api';

const statCards = [
  { label: 'Tổng thiết bị', key: 'total_devices', icon: 'fas fa-boxes-stacked', color: '#0284c7', link: '/devices', desc: 'Thiết bị quản lý trong kho' },
  { label: 'Sẵn sàng sử dụng', key: 'ready_devices', icon: 'fas fa-circle-check', color: '#10b981', link: '/devices', desc: 'Có thể mượn ngay' },
  { label: 'Đang cho mượn', key: 'borrowed_devices', icon: 'fas fa-hand-holding', color: '#f59e0b', link: '/borrow', desc: 'Thiết bị đang sử dụng' },
  { label: 'Yêu cầu chờ duyệt', key: 'pending_requests', icon: 'fas fa-hourglass-half', color: '#8b5cf6', link: '/borrow', desc: 'Phiếu mượn cần xử lý' },
  { label: 'Đang bảo trì', key: 'maintenance_devices', icon: 'fas fa-tools', color: '#ef4444', link: '/devices', desc: 'Thiết bị đang sửa chữa' },
  { label: 'Tổng người dùng', key: 'total_users', icon: 'fas fa-users', color: '#06b6d4', desc: 'Tài khoản trong hệ thống' },
];

export default function DashboardPage() {
  const user = useSelector((state) => state.app.user);
  const [summary, setSummary] = useState({});
  const [recentBorrows, setRecentBorrows] = useState([]);
  const [maintenance, setMaintenance] = useState([]);

  useEffect(() => {
    let active = true;
    Promise.all([
      api.getDashboardSummary(),
      api.getRecentBorrows(),
      api.getMaintenanceList(),
    ]).then(([sumRes, recRes, maintRes]) => {
      if (!active) return;
      if (sumRes?.success) {
        const d = sumRes.data || {};
        const total = Number(d.total_devices ?? 0);
        const maint = Number(d.maintenance_devices ?? 0);
        const borrowed = Number(d.borrowed_devices ?? 0);
        const ready = Number(d.ready_devices ?? Math.max(0, total - maint - borrowed));
        setSummary({ ...d, ready_devices: ready });
      }
      if (recRes?.success) setRecentBorrows(Array.isArray(recRes.data) ? recRes.data.slice(0, 6) : []);
      if (maintRes?.success) setMaintenance(Array.isArray(maintRes.data) ? maintRes.data.slice(0, 5) : []);
    });
    return () => { active = false; };
  }, []);

  const total = Number(summary.total_devices || 0);
  const ready = Number(summary.ready_devices || 0);
  const borrowed = Number(summary.borrowed_devices || 0);
  const maint = Number(summary.maintenance_devices || 0);

  const readyPct = total > 0 ? Math.round((ready / total) * 100) : 0;
  const borrowedPct = total > 0 ? Math.round((borrowed / total) * 100) : 0;
  const maintPct = total > 0 ? Math.round((maint / total) * 100) : 0;

  return (
    <LegacyPageShell title="Tổng quan hệ thống (Dashboard)" icon="fas fa-chart-line">
      {/* Banner chào mừng + lối tắt thao tác nhanh */}
      <div
        style={{
          background: 'linear-gradient(135deg, #0c4a6e 0%, #0284c7 65%, #38bdf8 100%)',
          color: '#ffffff',
          borderRadius: 14,
          padding: '20px 24px',
          marginBottom: 20,
          display: 'flex',
          justifyContent: 'space-between',
          alignItems: 'center',
          flexWrap: 'wrap',
          gap: 14,
          boxShadow: '0 10px 26px rgba(2, 132, 199, 0.22)',
        }}
      >
        <div>
          <div style={{ fontSize: 12.5, opacity: 0.88, fontWeight: 600 }}>XIN CHÀO, {String(user?.name || user?.username || 'NGƯỜI DÙNG').toUpperCase()}</div>
          <h2 style={{ margin: '4px 0 4px', fontSize: 21 }}>Bảng điều khiển quản lý thiết bị SEB</h2>
          <p style={{ margin: 0, fontSize: 13.5, opacity: 0.9 }}>Theo dõi nhanh tình trạng kho, phiếu mượn gần đây và thông báo bảo trì.</p>
        </div>
        <div style={{ display: 'flex', gap: 10, flexWrap: 'wrap' }}>
          <Link to="/devices" style={{ padding: '9px 16px', borderRadius: 9, background: '#ffffff', color: '#0369a1', fontWeight: 700, textDecoration: 'none', fontSize: 13.5 }}>
            <i className="fas fa-plus-circle" style={{ marginRight: 6 }} />Mượn thiết bị
          </Link>
          <Link to="/personal" style={{ padding: '9px 16px', borderRadius: 9, background: 'rgba(255,255,255,0.18)', color: '#ffffff', fontWeight: 600, textDecoration: 'none', fontSize: 13.5, border: '1px solid rgba(255,255,255,0.35)' }}>
            <i className="fas fa-user-check" style={{ marginRight: 6 }} />Kho cá nhân
          </Link>
          <Link to="/borrow" style={{ padding: '9px 16px', borderRadius: 9, background: 'rgba(255,255,255,0.18)', color: '#ffffff', fontWeight: 600, textDecoration: 'none', fontSize: 13.5, border: '1px solid rgba(255,255,255,0.35)' }}>
            <i className="fas fa-history" style={{ marginRight: 6 }} />Lịch sử mượn
          </Link>
        </div>
      </div>

      {/* 6 thẻ KPI */}
      <div className="page-grid" style={{ marginBottom: 22 }}>
        {statCards.map((card) => {
          const val = summary[card.key];
          const content = (
            <article className="page-card" key={card.key} style={{ height: '100%', boxSizing: 'border-box', borderTop: `3px solid ${card.color}` }}>
              <div style={{ display: 'flex', alignItems: 'center', justifyContent: 'space-between', marginBottom: 8 }}>
                <h3 style={{ margin: 0, fontSize: 15 }}>
                  <i className={card.icon} style={{ color: card.color, marginRight: 8 }} />
                  {card.label}
                </h3>
                {card.link ? <i className="fas fa-arrow-up-right-from-square" style={{ fontSize: 11, color: '#94a3b8' }} /> : null}
              </div>
              <strong style={{ fontSize: 32, color: card.color, display: 'block', margin: '4px 0 6px' }}>
                {val != null ? Number(val).toLocaleString('vi-VN') : '...'}
              </strong>
              <p style={{ margin: 0, fontSize: 12, color: '#64748b' }}>{card.desc}</p>
            </article>
          );
          return card.link ? (
            <Link to={card.link} key={card.key} style={{ textDecoration: 'none', color: 'inherit' }}>
              {content}
            </Link>
          ) : (
            <div key={card.key}>{content}</div>
          );
        })}
      </div>

      {/* Thanh tỷ lệ trạng thái */}
      <div className="page-card" style={{ padding: 20, marginBottom: 22 }}>
        <h3 style={{ margin: '0 0 14px', display: 'flex', alignItems: 'center', gap: 8 }}>
          <i className="fas fa-chart-pie" style={{ color: '#0284c7' }} />
          Tỷ lệ phân bổ trạng thái thiết bị
        </h3>
        <div style={{ display: 'flex', height: 14, borderRadius: 999, overflow: 'hidden', backgroundColor: '#e2e8f0', marginBottom: 14 }}>
          <div style={{ width: `${readyPct}%`, backgroundColor: '#10b981' }} title={`Sẵn sàng: ${readyPct}%`} />
          <div style={{ width: `${borrowedPct}%`, backgroundColor: '#f59e0b' }} title={`Đang mượn: ${borrowedPct}%`} />
          <div style={{ width: `${maintPct}%`, backgroundColor: '#ef4444' }} title={`Bảo trì: ${maintPct}%`} />
        </div>
        <div style={{ display: 'flex', flexWrap: 'wrap', gap: 24, fontSize: 13.5 }}>
          <span style={{ display: 'flex', alignItems: 'center', gap: 6 }}>
            <span style={{ width: 12, height: 12, borderRadius: 3, backgroundColor: '#10b981', display: 'inline-block' }} />
            Sẵn sàng: <strong>{ready.toLocaleString('vi-VN')} ({readyPct}%)</strong>
          </span>
          <span style={{ display: 'flex', alignItems: 'center', gap: 6 }}>
            <span style={{ width: 12, height: 12, borderRadius: 3, backgroundColor: '#f59e0b', display: 'inline-block' }} />
            Đang mượn: <strong>{borrowed.toLocaleString('vi-VN')} ({borrowedPct}%)</strong>
          </span>
          <span style={{ display: 'flex', alignItems: 'center', gap: 6 }}>
            <span style={{ width: 12, height: 12, borderRadius: 3, backgroundColor: '#ef4444', display: 'inline-block' }} />
            Bảo trì: <strong>{maint.toLocaleString('vi-VN')} ({maintPct}%)</strong>
          </span>
        </div>
      </div>

      {/* 2 cột: Hoạt động mượn gần đây + Thông báo bảo trì */}
      <div style={{ display: 'grid', gridTemplateColumns: 'repeat(auto-fit, minmax(300px, 1fr))', gap: 18 }}>
        <div className="page-card" style={{ padding: 18 }}>
          <div style={{ display: 'flex', justifyContent: 'space-between', alignItems: 'center', marginBottom: 12 }}>
            <h3 style={{ margin: 0, fontSize: 16 }}><i className="far fa-clock" style={{ color: '#0284c7', marginRight: 8 }} />Hoạt động mượn gần đây</h3>
            <Link to="/borrow" style={{ fontSize: 12.5, color: '#0284c7', fontWeight: 600, textDecoration: 'none' }}>Xem tất cả →</Link>
          </div>
          {recentBorrows.length === 0 ? (
            <p style={{ color: '#94a3b8', fontSize: 13.5 }}>Chưa có hoạt động mượn gần đây.</p>
          ) : (
            <div style={{ display: 'grid', gap: 10 }}>
              {recentBorrows.map((item, idx) => (
                <div key={`${item.id}-${idx}`} style={{ display: 'flex', justifyContent: 'space-between', alignItems: 'center', gap: 10, padding: '10px 12px', borderRadius: 10, background: '#f8fafc', border: '1px solid #e2e8f0' }}>
                  <div style={{ minWidth: 0 }}>
                    <div style={{ fontWeight: 600, fontSize: 13.5, color: '#0f172a', whiteSpace: 'nowrap', overflow: 'hidden', textOverflow: 'ellipsis' }}>{item.name}</div>
                    <div style={{ fontSize: 12, color: '#64748b' }}>Mã: {item.id} {item.timeAgo ? `· ${item.timeAgo}` : ''}</div>
                  </div>
                  {item.borrowStatus ? (
                    <span style={{ fontSize: 11.5, fontWeight: 600, padding: '3px 9px', borderRadius: 999, background: '#e0f2fe', color: '#0369a1', whiteSpace: 'nowrap' }}>
                      {item.borrowStatus}
                    </span>
                  ) : null}
                </div>
              ))}
            </div>
          )}
        </div>

        <div className="page-card" style={{ padding: 18 }}>
          <div style={{ display: 'flex', justifyContent: 'space-between', alignItems: 'center', marginBottom: 12 }}>
            <h3 style={{ margin: 0, fontSize: 16 }}><i className="fas fa-tools" style={{ color: '#d97706', marginRight: 8 }} />Thông báo bảo trì &amp; cập nhật</h3>
            <Link to="/news" style={{ fontSize: 12.5, color: '#0284c7', fontWeight: 600, textDecoration: 'none' }}>Tin tức →</Link>
          </div>
          {maintenance.length === 0 ? (
            <p style={{ color: '#94a3b8', fontSize: 13.5 }}>Hiện không có thông báo bảo trì nào.</p>
          ) : (
            <div style={{ display: 'grid', gap: 10 }}>
              {maintenance.map((m) => (
                <div key={m.id} style={{ padding: '10px 12px', borderRadius: 10, background: '#fffbeb', border: '1px solid #fde68a' }}>
                  <div style={{ fontWeight: 600, fontSize: 13.5, color: '#92400e' }}>{m.title}</div>
                  {m.date ? <div style={{ fontSize: 12, color: '#b45309', marginTop: 2 }}>{m.date}</div> : null}
                </div>
              ))}
            </div>
          )}
        </div>
      </div>
    </LegacyPageShell>
  );
}
