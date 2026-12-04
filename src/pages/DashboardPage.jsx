import { useEffect, useState } from 'react';
import { Link } from 'react-router-dom';
import LegacyPageShell from '../components/legacy/LegacyPageShell';
import { api } from '../services/api';

const statCards = [
  { label: 'Tổng thiết bị', key: 'total_devices', icon: 'fas fa-boxes-stacked', color: '#0d8abc', link: '/devices', desc: 'Thiết bị quản lý trong kho' },
  { label: 'Sẵn sàng sử dụng', key: 'ready_devices', icon: 'fas fa-circle-check', color: '#10b981', link: '/devices', desc: 'Có thể mượn ngay' },
  { label: 'Đang cho mượn', key: 'borrowed_devices', icon: 'fas fa-hand-holding', color: '#f59e0b', link: '/borrow', desc: 'Thiết bị đang được sử dụng' },
  { label: 'Yêu cầu chờ duyệt', key: 'pending_requests', icon: 'fas fa-hourglass-half', color: '#8b5cf6', link: '/borrow', desc: 'Phiếu mượn cần xử lý' },
  { label: 'Đang bảo trì', key: 'maintenance_devices', icon: 'fas fa-tools', color: '#ef4444', link: '/devices', desc: 'Thiết bị đang sửa chữa' },
  { label: 'Tổng người dùng', key: 'total_users', icon: 'fas fa-users', color: '#06b6d4', desc: 'Tài khoản trong hệ thống' },
];

export default function DashboardPage() {
  const [summary, setSummary] = useState({});

  useEffect(() => {
    api.getDashboardSummary().then((result) => {
      if (result?.success) {
        const d = result.data || {};
        const total = Number(d.total_devices ?? 0);
        const maint = Number(d.maintenance_devices ?? 0);
        const borrowed = Number(d.borrowed_devices ?? 0);
        const ready = Number(d.ready_devices ?? Math.max(0, total - maint - borrowed));
        setSummary({
          ...d,
          ready_devices: ready,
        });
      }
    });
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
      <p className="page-intro">Tình hình sử dụng thiết bị và các số liệu thống kê được cập nhật tập trung theo thời gian thực.</p>
      
      <div className="page-grid" style={{ marginBottom: 24 }}>
        {statCards.map((card) => {
          const val = summary[card.key];
          const content = (
            <article className="page-card" key={card.key} style={{ height: '100%', boxSizing: 'border-box' }}>
              <div style={{ display: 'flex', alignItems: 'center', justifyContent: 'space-between', marginBottom: 8 }}>
                <h3 style={{ margin: 0, fontSize: 16 }}>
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

      <div className="page-card" style={{ padding: 20 }}>
        <h3 style={{ margin: '0 0 16px', display: 'flex', alignItems: 'center', gap: 8 }}>
          <i className="fas fa-chart-pie" style={{ color: '#0d8abc' }} />
          Tỷ lệ trạng thái thiết bị
        </h3>
        <div style={{ display: 'flex', height: 14, borderRadius: 7, overflow: 'hidden', backgroundColor: '#e2e8f0', marginBottom: 16 }}>
          <div style={{ width: `${readyPct}%`, backgroundColor: '#10b981' }} title={`Sẵn sàng: ${readyPct}%`} />
          <div style={{ width: `${borrowedPct}%`, backgroundColor: '#f59e0b' }} title={`Đang mượn: ${borrowedPct}%`} />
          <div style={{ width: `${maintPct}%`, backgroundColor: '#ef4444' }} title={`Bảo trì: ${maintPct}%`} />
        </div>
        <div style={{ display: 'flex', flexWrap: 'wrap', gap: 24, fontSize: 14 }}>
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
    </LegacyPageShell>
  );
}
