import { useEffect, useMemo, useState } from 'react';
import { useSelector } from 'react-redux';
import { Link, useNavigate } from 'react-router-dom';
import LegacyPageShell from '../components/legacy/LegacyPageShell';
import QrScannerModal from '../components/QrScannerModal';
import { api } from '../services/api';
import { assetPath } from '../utils/assetPath';

const highlightBlocks = [
  {
    title: 'Tin văn',
    icon: 'fas fa-newspaper',
    items: [
      'SEB hoàn tất tối ưu giao diện mobile, cải thiện trải nghiệm mượn/trả trên điện thoại.',
      'Thêm bộ lọc theo trạng thái thiết bị và quét mã QR để tra cứu, mượn nhanh trong giờ lên lớp.',
      'Hoàn thiện trang Về dự án và Về chúng tôi với luồng điều hướng trực tiếp.',
    ],
  },
  {
    title: 'Chứng nhận nổi bật',
    icon: 'fas fa-award',
    items: [
      'Top giải pháp ứng dụng CNTT trong quản lý thiết bị nội bộ năm 2026.',
      'Được đánh giá cao về tính thực tiễn và chi phí triển khai thấp.',
      'Đề xuất nhân rộng mô hình sang các phòng bộ môn và các trường lân cận.',
    ],
  },
];

const statCards = [
  { label: 'Tổng thiết bị', key: 'total_devices', icon: 'fas fa-boxes-stacked', color: '#0284c7', bg: '#e0f2fe', link: '/devices', desc: 'Gồm cả thiết bị giao cố định' },
  { label: 'Sẵn sàng', key: 'ready_devices', icon: 'fas fa-circle-check', color: '#059669', bg: '#d1fae5', link: '/devices', desc: 'Có thể mượn ngay' },
  { label: 'Đang cho mượn', key: 'borrowed_devices', icon: 'fas fa-hand-holding', color: '#d97706', bg: '#fef3c7', link: '/borrow', desc: 'Đang được sử dụng' },
  { label: 'Chờ phê duyệt', key: 'pending_devices', icon: 'fas fa-hourglass-half', color: '#7c3aed', bg: '#ede9fe', link: '/borrow', desc: 'Thiết bị đang giữ chờ duyệt' },
  { label: 'Đang bảo trì', key: 'maintenance_devices', icon: 'fas fa-tools', color: '#dc2626', bg: '#fee2e2', link: '/devices', desc: 'Đang sửa chữa' },
  { label: 'Người dùng', key: 'total_users', icon: 'fas fa-users', color: '#0891b2', bg: '#cffafe', desc: 'Tài khoản hệ thống' },
];

function getGreeting() {
  const h = new Date().getHours();
  if (h < 12) return 'Chào buổi sáng';
  if (h < 18) return 'Chào buổi chiều';
  return 'Chào buổi tối';
}

function statusBadgeStyle(statusText) {
  const s = String(statusText || '').toLowerCase();
  if (s.includes('duyệt') && !s.includes('chờ')) return { bg: '#dcfce7', color: '#166534' };
  if (s.includes('chờ')) return { bg: '#fef3c7', color: '#92400e' };
  if (s.includes('trả')) return { bg: '#e0f2fe', color: '#075985' };
  if (s.includes('từ chối')) return { bg: '#fee2e2', color: '#991b1b' };
  return { bg: '#f1f5f9', color: '#475569' };
}

export default function DashboardPage() {
  const navigate = useNavigate();
  const user = useSelector((state) => state.app.user);
  const [summary, setSummary] = useState({});
  const [recentBorrows, setRecentBorrows] = useState([]);
  const [maintenance, setMaintenance] = useState([]);
  const [devices, setDevices] = useState([]);
  const [searchText, setSearchText] = useState('');
  const [qrOpen, setQrOpen] = useState(false);

  const handleHomeQrDetected = (rawValue) => {
    const text = String(rawValue || '').trim();
    if (!text) return;
    let code = text;
    try {
      const u = new URL(text);
      const qParam = u.searchParams.get('q');
      if (qParam) code = qParam;
    } catch {
      // raw string
    }
    setQrOpen(false);
    navigate(`/devices?q=${encodeURIComponent(code)}&qr=1`);
  };

  useEffect(() => {
    let active = true;
    Promise.all([
      api.getDashboardSummary(),
      api.getRecentBorrows(),
      api.getMaintenanceList(),
      api.getDevices(),
    ]).then(([sumRes, recRes, maintRes, devRes]) => {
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
      if (devRes?.success) setDevices(Array.isArray(devRes.data) ? devRes.data : []);
    });
    return () => { active = false; };
  }, []);

  const ready = Number(summary.ready_devices || 0);
  const borrowed = Number(summary.borrowed_devices || 0);
  const pendingDev = Number(summary.pending_devices || 0);
  const fixedDev = Number(summary.fixed_devices || 0);
  const maint = Number(summary.maintenance_devices || 0);
  const denom = ready + borrowed + pendingDev + fixedDev + maint;

  const borrowedPct = denom > 0 ? Math.round((borrowed / denom) * 100) : 0;
  const pendingPct = denom > 0 ? Math.round((pendingDev / denom) * 100) : 0;
  const fixedPct = denom > 0 ? Math.round((fixedDev / denom) * 100) : 0;
  const maintPct = denom > 0 ? Math.round((maint / denom) * 100) : 0;
  const readyPct = denom > 0 ? Math.max(0, 100 - borrowedPct - pendingPct - fixedPct - maintPct) : 0;

  // SVG Donut chart geometry
  const radius = 56;
  const circumference = 2 * Math.PI * radius;
  const readyDash = (readyPct / 100) * circumference;
  const borrowedDash = (borrowedPct / 100) * circumference;
  const pendingDash = (pendingPct / 100) * circumference;
  const fixedDash = (fixedPct / 100) * circumference;
  const maintDash = (maintPct / 100) * circumference;

  // Top 5 categories from live devices list
  const topCategories = useMemo(() => {
    const counts = new Map();
    devices.forEach((d) => {
      const cat = d.category || 'Khác';
      const qty = Math.max(1, Number(d.quantity ?? 1));
      counts.set(cat, (counts.get(cat) || 0) + qty);
    });
    return [...counts.entries()]
      .sort((a, b) => b[1] - a[1])
      .slice(0, 5);
  }, [devices]);
  const maxCatVal = topCategories[0]?.[1] || 1;

  const todayStr = new Date().toLocaleDateString('vi-VN', {
    weekday: 'long',
    day: '2-digit',
    month: '2-digit',
    year: 'numeric',
  });

  return (
    <LegacyPageShell noHeading>
      <div className="dashboard-root" style={{ padding: '18px 20px 28px', display: 'grid', gap: 20, width: '100%', minWidth: 0, boxSizing: 'border-box' }}>
        {/* 1. Hero Welcome Banner */}
        <div
          style={{
            background: 'linear-gradient(135deg, #0f172a 0%, #0369a1 58%, #0ea5e9 100%)',
            color: '#ffffff',
            borderRadius: 16,
            padding: '24px 26px',
            display: 'flex',
            justifyContent: 'space-between',
            alignItems: 'center',
            flexWrap: 'wrap',
            gap: 16,
            boxShadow: '0 14px 32px rgba(2, 132, 199, 0.24)',
          }}
        >
          <div>
            <div style={{ fontSize: 12.5, opacity: 0.85, fontWeight: 600, letterSpacing: 0.5, textTransform: 'capitalize' }}>
              <i className="far fa-calendar-check" style={{ marginRight: 6 }} />
              {todayStr}
            </div>
            <h2 style={{ margin: '6px 0 4px', fontSize: 23, fontWeight: 800 }}>
              {getGreeting()}, {user?.name || user?.username || 'Bạn'}!
            </h2>
            <p style={{ margin: 0, fontSize: 13.5, color: '#e0f2fe' }}>
              Tổng quan thời gian thực về kho thiết bị, tỷ lệ sử dụng và các hoạt động mượn/trả tại THCS Bình Sơn.
            </p>
          </div>
        </div>

        {/* 1.5 Thanh tìm kiếm nhanh thiết bị */}
        <div className="search-container" style={{ margin: 0, padding: 0 }}>
          <div className="search-pill" role="search" style={{ width: '100%', maxWidth: '100%', boxSizing: 'border-box' }}>
            <i className="fas fa-search search-icon-left" />
            <input
              type="text"
              placeholder="Tìm kiếm nhanh thiết bị theo tên hoặc mã thiết bị (nhấn Enter)..."
              value={searchText}
              onChange={(e) => setSearchText(e.target.value)}
              onKeyDown={(e) => {
                if (e.key === 'Enter') {
                  navigate(`/devices?q=${encodeURIComponent(searchText)}`);
                }
              }}
            />
            <button
              type="button"
              className="search-icon-right"
              data-tour="qr-btn"
              style={{ background: 'none', border: 0, cursor: 'pointer', color: '#0284c7', fontSize: 18, padding: '0 6px' }}
              title="Quét mã QR thiết bị"
              aria-label="Quét mã QR thiết bị"
              onClick={() => setQrOpen(true)}
            >
              <i className="fas fa-qrcode" />
            </button>
          </div>
        </div>

        <QrScannerModal
          open={qrOpen}
          onClose={() => setQrOpen(false)}
          onDetected={handleHomeQrDetected}
        />

        {/* 2. 6 KPI Stat Cards with Soft-Tinted Icon Badges */}
        <div style={{ display: 'grid', gridTemplateColumns: 'repeat(auto-fit, minmax(min(100%, 155px), 1fr))', gap: 14, minWidth: 0 }}>
          {statCards.map((card) => {
            const val = card.key === 'pending_devices'
              ? (summary.pending_devices ?? summary.pending_requests)
              : summary[card.key];
            const descText = card.key === 'pending_devices'
              ? `${Number(summary.pending_requests || 0).toLocaleString('vi-VN')} phiếu cần xử lý`
              : card.desc;
            const inner = (
              <article
                className="page-card"
                style={{
                  height: '100%',
                  boxSizing: 'border-box',
                  padding: '16px 18px',
                  display: 'flex',
                  alignItems: 'center',
                  gap: 14,
                  borderRadius: 14,
                }}
              >
                <div
                  style={{
                    width: 48,
                    height: 48,
                    borderRadius: 12,
                    background: card.bg,
                    color: card.color,
                    display: 'flex',
                    alignItems: 'center',
                    justifyContent: 'center',
                    fontSize: 20,
                    flexShrink: 0,
                  }}
                >
                  <i className={card.icon} />
                </div>
                <div style={{ minWidth: 0 }}>
                  <div style={{ fontSize: 12.5, fontWeight: 600, color: '#64748b' }}>{card.label}</div>
                  <div style={{ fontSize: 26, fontWeight: 800, color: '#0f172a', lineHeight: 1.2 }}>
                    {val != null ? Number(val).toLocaleString('vi-VN') : '...'}
                  </div>
                  <div style={{ fontSize: 11.5, color: '#94a3b8' }}>{descText}</div>
                </div>
              </article>
            );
            return card.link ? (
              <Link to={card.link} key={card.key} style={{ textDecoration: 'none', color: 'inherit' }}>
                {inner}
              </Link>
            ) : (
              <div key={card.key}>{inner}</div>
            );
          })}
        </div>

        {/* 3. Visual Charts Row: SVG Donut + Top Categories Bar Chart */}
        <div style={{ display: 'grid', gridTemplateColumns: 'repeat(auto-fit, minmax(min(100%, 300px), 1fr))', gap: 18, minWidth: 0 }}>
          {/* Donut Chart */}
          <div className="page-card" style={{ padding: 20, borderRadius: 14 }}>
            <h3 style={{ margin: '0 0 16px', fontSize: 16, color: '#0f172a', display: 'flex', alignItems: 'center', gap: 8 }}>
              <i className="fas fa-chart-pie" style={{ color: '#0284c7' }} />
              Phân bổ trạng thái thiết bị
            </h3>
            <div style={{ display: 'flex', alignItems: 'center', justifyContent: 'space-around', flexWrap: 'wrap', gap: 18 }}>
              <div style={{ position: 'relative', width: 148, height: 148 }}>
                <svg width="148" height="148" viewBox="0 0 148 148" style={{ transform: 'rotate(-90deg)' }}>
                  <circle cx="74" cy="74" r={radius} fill="none" stroke="#e2e8f0" strokeWidth="18" />
                  <circle
                    cx="74"
                    cy="74"
                    r={radius}
                    fill="none"
                    stroke="#10b981"
                    strokeWidth="18"
                    strokeDasharray={`${readyDash} ${circumference}`}
                    strokeDashoffset="0"
                  />
                  <circle
                    cx="74"
                    cy="74"
                    r={radius}
                    fill="none"
                    stroke="#f59e0b"
                    strokeWidth="18"
                    strokeDasharray={`${borrowedDash} ${circumference}`}
                    strokeDashoffset={-readyDash}
                  />
                  <circle
                    cx="74"
                    cy="74"
                    r={radius}
                    fill="none"
                    stroke="#7c3aed"
                    strokeWidth="18"
                    strokeDasharray={`${pendingDash} ${circumference}`}
                    strokeDashoffset={-(readyDash + borrowedDash)}
                  />
                  {fixedDev > 0 ? (
                    <circle
                      cx="74"
                      cy="74"
                      r={radius}
                      fill="none"
                      stroke="#0284c7"
                      strokeWidth="18"
                      strokeDasharray={`${fixedDash} ${circumference}`}
                      strokeDashoffset={-(readyDash + borrowedDash + pendingDash)}
                    />
                  ) : null}
                  <circle
                    cx="74"
                    cy="74"
                    r={radius}
                    fill="none"
                    stroke="#ef4444"
                    strokeWidth="18"
                    strokeDasharray={`${maintDash} ${circumference}`}
                    strokeDashoffset={-(readyDash + borrowedDash + pendingDash + fixedDash)}
                  />
                </svg>
                <div style={{ position: 'absolute', inset: 0, display: 'flex', flexDirection: 'column', alignItems: 'center', justifyContent: 'center' }}>
                  <strong style={{ fontSize: 22, color: '#0f172a' }}>{denom.toLocaleString('vi-VN')}</strong>
                  <span style={{ fontSize: 11, color: '#64748b', fontWeight: 600 }}>Tổng cộng</span>
                </div>
              </div>

              <div style={{ display: 'grid', gap: 10, minWidth: 170 }}>
                <div style={{ display: 'flex', justifyContent: 'space-between', alignItems: 'center', gap: 14, fontSize: 13.5 }}>
                  <span style={{ display: 'flex', alignItems: 'center', gap: 8 }}>
                    <span style={{ width: 10, height: 10, borderRadius: '50%', background: '#10b981' }} />
                    Sẵn sàng
                  </span>
                  <strong>{ready.toLocaleString('vi-VN')} ({readyPct}%)</strong>
                </div>
                <div style={{ display: 'flex', justifyContent: 'space-between', alignItems: 'center', gap: 14, fontSize: 13.5 }}>
                  <span style={{ display: 'flex', alignItems: 'center', gap: 8 }}>
                    <span style={{ width: 10, height: 10, borderRadius: '50%', background: '#f59e0b' }} />
                    Đang mượn
                  </span>
                  <strong>{borrowed.toLocaleString('vi-VN')} ({borrowedPct}%)</strong>
                </div>
                <div style={{ display: 'flex', justifyContent: 'space-between', alignItems: 'center', gap: 14, fontSize: 13.5 }}>
                  <span style={{ display: 'flex', alignItems: 'center', gap: 8 }}>
                    <span style={{ width: 10, height: 10, borderRadius: '50%', background: '#7c3aed' }} />
                    Chờ duyệt
                  </span>
                  <strong>{pendingDev.toLocaleString('vi-VN')} ({pendingPct}%)</strong>
                </div>
                {fixedDev > 0 ? (
                  <div style={{ display: 'flex', justifyContent: 'space-between', alignItems: 'center', gap: 14, fontSize: 13.5 }}>
                    <span style={{ display: 'flex', alignItems: 'center', gap: 8 }}>
                      <span style={{ width: 10, height: 10, borderRadius: '50%', background: '#0284c7' }} />
                      Giao cố định
                    </span>
                    <strong>{fixedDev.toLocaleString('vi-VN')} ({fixedPct}%)</strong>
                  </div>
                ) : null}
                <div style={{ display: 'flex', justifyContent: 'space-between', alignItems: 'center', gap: 14, fontSize: 13.5 }}>
                  <span style={{ display: 'flex', alignItems: 'center', gap: 8 }}>
                    <span style={{ width: 10, height: 10, borderRadius: '50%', background: '#ef4444' }} />
                    Bảo trì
                  </span>
                  <strong>{maint.toLocaleString('vi-VN')} ({maintPct}%)</strong>
                </div>
              </div>
            </div>
          </div>

          {/* Top Categories Horizontal Bar Chart */}
          <div className="page-card" style={{ padding: 20, borderRadius: 14 }}>
            <h3 style={{ margin: '0 0 16px', fontSize: 16, color: '#0f172a', display: 'flex', alignItems: 'center', gap: 8 }}>
              <i className="fas fa-chart-bar" style={{ color: '#7c3aed' }} />
              Phân bổ theo danh mục thiết bị
            </h3>
            {topCategories.length === 0 ? (
              <p style={{ color: '#94a3b8', fontSize: 13.5 }}>Chưa có dữ liệu danh mục thiết bị.</p>
            ) : (
              <div style={{ display: 'grid', gap: 12 }}>
                {topCategories.map(([catName, qty], idx) => {
                  const pct = Math.max(6, Math.round((qty / maxCatVal) * 100));
                  const barColors = ['#0284c7', '#10b981', '#8b5cf6', '#f59e0b', '#06b6d4'];
                  return (
                    <div key={catName} style={{ display: 'grid', gap: 5 }}>
                      <div style={{ display: 'flex', justifyContent: 'space-between', fontSize: 13 }}>
                        <span style={{ fontWeight: 600, color: '#334155' }}>{catName}</span>
                        <span style={{ fontWeight: 700, color: '#0f172a' }}>{qty.toLocaleString('vi-VN')}</span>
                      </div>
                      <div style={{ height: 9, borderRadius: 999, background: '#f1f5f9', overflow: 'hidden' }}>
                        <div style={{ width: `${pct}%`, height: '100%', borderRadius: 999, background: barColors[idx % barColors.length], transition: 'width 0.4s ease' }} />
                      </div>
                    </div>
                  );
                })}
              </div>
            )}
          </div>
        </div>

        {/* 4. Bottom Row: Recent Borrows with Thumbnails + Maintenance Notices */}
        <div style={{ display: 'grid', gridTemplateColumns: 'repeat(auto-fit, minmax(min(100%, 300px), 1fr))', gap: 18, minWidth: 0 }}>
          <div className="page-card" style={{ padding: 20, borderRadius: 14 }}>
            <div style={{ display: 'flex', justifyContent: 'space-between', alignItems: 'center', marginBottom: 14 }}>
              <h3 style={{ margin: 0, fontSize: 16, color: '#0f172a' }}>
                <i className="far fa-clock" style={{ color: '#0284c7', marginRight: 8 }} />
                Hoạt động mượn gần đây
              </h3>
              <Link to="/borrow" style={{ fontSize: 12.5, color: '#0284c7', fontWeight: 700, textDecoration: 'none' }}>Xem tất cả →</Link>
            </div>
            {recentBorrows.length === 0 ? (
              <p style={{ color: '#94a3b8', fontSize: 13.5 }}>Chưa có hoạt động mượn gần đây.</p>
            ) : (
              <div style={{ display: 'grid', gap: 10 }}>
                {recentBorrows.map((item, idx) => {
                  const badge = statusBadgeStyle(item.borrowStatus);
                  return (
                    <div key={`${item.id}-${idx}`} style={{ display: 'flex', justifyContent: 'space-between', alignItems: 'center', gap: 12, padding: '10px 12px', borderRadius: 10, background: '#f8fafc', border: '1px solid #e2e8f0' }}>
                      <div style={{ display: 'flex', alignItems: 'center', gap: 10, minWidth: 0 }}>
                        {item.image ? (
                          <img src={assetPath(item.image)} alt="" style={{ width: 40, height: 40, borderRadius: 8, objectFit: 'cover', border: '1px solid #e2e8f0', flexShrink: 0 }} onError={(e) => { e.currentTarget.style.display = 'none'; }} />
                        ) : (
                          <div style={{ width: 40, height: 40, borderRadius: 8, background: '#e0f2fe', color: '#0284c7', display: 'flex', alignItems: 'center', justifyContent: 'center', flexShrink: 0 }}>
                            <i className="fas fa-box" />
                          </div>
                        )}
                        <div style={{ minWidth: 0 }}>
                          <div style={{ fontWeight: 600, fontSize: 13.5, color: '#0f172a', whiteSpace: 'nowrap', overflow: 'hidden', textOverflow: 'ellipsis' }}>{item.name}</div>
                          <div style={{ fontSize: 12, color: '#64748b' }}>Mã: {item.id} {item.timeAgo ? `· ${item.timeAgo}` : ''}</div>
                        </div>
                      </div>
                      {item.borrowStatus ? (
                        <span style={{ fontSize: 11.5, fontWeight: 700, padding: '4px 10px', borderRadius: 999, background: badge.bg, color: badge.color, whiteSpace: 'nowrap' }}>
                          {item.borrowStatus}
                        </span>
                      ) : null}
                    </div>
                  );
                })}
              </div>
            )}
          </div>

          <div className="page-card" style={{ padding: 20, borderRadius: 14 }}>
            <div style={{ display: 'flex', justifyContent: 'space-between', alignItems: 'center', marginBottom: 14 }}>
              <h3 style={{ margin: 0, fontSize: 16, color: '#0f172a' }}>
                <i className="fas fa-tools" style={{ color: '#d97706', marginRight: 8 }} />
                Thông báo bảo trì &amp; cập nhật
              </h3>
              <Link to="/news" style={{ fontSize: 12.5, color: '#0284c7', fontWeight: 700, textDecoration: 'none' }}>Tin tức →</Link>
            </div>
            {maintenance.length === 0 ? (
              <p style={{ color: '#94a3b8', fontSize: 13.5 }}>Hiện không có thông báo bảo trì nào.</p>
            ) : (
              <div style={{ display: 'grid', gap: 10 }}>
                {maintenance.map((m) => (
                  <div key={m.id} style={{ padding: '12px 14px', borderRadius: 10, background: '#fffbeb', borderLeft: '4px solid #f59e0b', borderTop: '1px solid #fde68a', borderRight: '1px solid #fde68a', borderBottom: '1px solid #fde68a' }}>
                    <div style={{ fontWeight: 700, fontSize: 13.5, color: '#92400e' }}>{m.title}</div>
                    {m.date ? <div style={{ fontSize: 12, color: '#b45309', marginTop: 3 }}><i className="far fa-calendar" style={{ marginRight: 5 }} />{m.date}</div> : null}
                  </div>
                ))}
              </div>
            )}
          </div>
        </div>
        {/* 5. Tin văn & Thành tựu (kéo từ Trang chủ cũ) */}
        <div className="page-card" style={{ padding: 20, borderRadius: 14 }}>
          <h3 style={{ margin: '0 0 14px', fontSize: 16, color: '#0f172a', display: 'flex', alignItems: 'center', gap: 8 }}>
            <i className="fas fa-bullhorn" style={{ color: '#0284c7' }} />
            Tin văn &amp; Thành tựu
          </h3>
          <div className="highlight-grid">
            {highlightBlocks.map((block) => (
              <article className="highlight-card" key={block.title}>
                <h4><i className={block.icon} /> {block.title}</h4>
                <ul className="highlight-list">
                  {block.items.map((text) => (
                    <li key={text}>{text}</li>
                  ))}
                </ul>
              </article>
            ))}
          </div>
        </div>
      </div>
    </LegacyPageShell>
  );
}
