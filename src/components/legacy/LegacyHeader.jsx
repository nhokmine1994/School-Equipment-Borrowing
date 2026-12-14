import { useEffect, useMemo, useState } from 'react';
import { useDispatch, useSelector } from 'react-redux';
import { Link, useNavigate } from 'react-router-dom';
import { api } from '../../services/api';
import { setAuthStatus, setUser } from '../../store/slices/appSlice';
import OnboardingTour, { openOnboardingTour } from '../OnboardingTour';

const avatarInitialsStyle = {
  width: '100%',
  height: '100%',
  borderRadius: '50%',
  background: 'linear-gradient(135deg, #0284c7 0%, #0369a1 100%)',
  color: '#ffffff',
  fontWeight: 800,
  fontSize: 14,
  letterSpacing: '0.03em',
  display: 'inline-flex',
  alignItems: 'center',
  justifyContent: 'center',
  userSelect: 'none',
  lineHeight: 1,
};

function getAvatarInitials(name, fallback = 'ND') {
  const clean = String(name || '').trim().replace(/\s+/g, ' ');
  if (!clean) return fallback;
  const parts = clean.split(' ').filter(Boolean);
  if (parts.length >= 2) {
    const first = Array.from(parts[0])[0] || '';
    const last = Array.from(parts[parts.length - 1])[0] || '';
    return (first + last).toLocaleUpperCase('vi-VN');
  }
  const chars = Array.from(parts[0]);
  return (chars.slice(0, 2).join('') || fallback).toLocaleUpperCase('vi-VN');
}

const appBase = window.location.pathname.startsWith('/SEB') ? '/SEB' : '';

export default function LegacyHeader() {
  const navigate = useNavigate();
  const dispatch = useDispatch();
  const user = useSelector((state) => state.app.user);
  const [menuOpen, setMenuOpen] = useState(false);
  const [bellOpen, setBellOpen] = useState(false);
  const [bellViewedInSession, setBellViewedInSession] = useState(false);
  const [notifications, setNotifications] = useState([]);
  const [reloadTick, setReloadTick] = useState(0);

  // Tải lại chuông khi người dùng đã xem thông báo "có lại" ở trang Kho cá nhân
  useEffect(() => {
    const onAck = () => setReloadTick((t) => t + 1);
    window.addEventListener('seb:restock-ack', onAck);
    return () => window.removeEventListener('seb:restock-ack', onAck);
  }, []);

  const displayName = useMemo(
    () => user?.name || user?.display_name || user?.username || '',
    [user],
  );
  const avatarInitials = useMemo(
    () => getAvatarInitials(displayName, 'ND'),
    [displayName],
  );
  const isLoggedIn = Boolean(user?.username);
  const userRole = String(user?.role || '').toLowerCase();

  useEffect(() => {
    if (!isLoggedIn) {
      setNotifications([]);
      return;
    }
    let active = true;

    Promise.all([api.getBorrowList(), api.getDashboardSummary(), api.getPersonalList()]).then(([borrowRes, summaryRes, personalRes]) => {
      if (!active) return;
      const items = [];

      // Thiết bị trong kho cá nhân đã từng hết và nay có lại
      const personal = Array.isArray(personalRes?.data) ? personalRes.data : [];
      personal.filter((d) => d.backInStock).forEach((d) => {
        items.push({
          id: `restock-${d.code || d.id}`,
          title: `Đã có lại: ${d.name || 'Thiết bị'}`,
          desc: `Kho hiện còn ${Number(d.quantity ?? 0)}. Bấm để mở Kho cá nhân và mượn.`,
          type: 'success',
          actionRequired: true,
          to: '/personal',
        });
      });
      const borrows = Array.isArray(borrowRes?.data) ? borrowRes.data : [];
      const now = Date.now();

      // Thông báo bàn giao thiết bị 🚩 Cố định mới cho người nhận (tắt sau khi bấm xem)
      const fixedAckKey = `seb_fixed_ack_v1:${user?.username || ''}`;
      let ackedFixedIds = [];
      try {
        const parsed = JSON.parse(window.localStorage.getItem(fixedAckKey) || '[]');
        if (Array.isArray(parsed)) ackedFixedIds = parsed.map(String);
      } catch {
        ackedFixedIds = [];
      }
      const activeFixedBorrows = borrows.filter((b) =>
        b.isFixed && /^(đã duyệt|approved|đang mượn|borrowed)$/i.test(String(b.borrowStatus || '').trim()),
      );
      activeFixedBorrows.forEach((b) => {
        const fid = String(b.id || b.borrowId || b.soPhieuMuon || '');
        if (fid && ackedFixedIds.includes(fid)) return;
        const qty = Number(b.quantity ?? b.soLuong ?? 1);
        const dueRaw = b.expectedReturn || b.hanTra || b.returnDate;
        let dueLabel = '';
        if (dueRaw) {
          const dObj = new Date(dueRaw);
          if (!Number.isNaN(dObj.getTime())) {
            dueLabel = dObj.toLocaleDateString('vi-VN');
          }
        }
        items.push({
          id: `fixed-${fid || b.name}`,
          fixedAckId: fid,
          title: `🚩 Bàn giao cố định: ${b.name || b.item || 'Thiết bị'}${qty > 1 ? ` (SL: ${qty})` : ''}`,
          desc: `Quản trị viên đã bàn giao thiết bị dài hạn cho bạn${dueLabel ? ` (hạn đến ${dueLabel})` : ''}. Bấm để xem chi tiết.`,
          type: 'info',
          actionRequired: true,
          to: '/borrow',
        });
      });

      // Thông báo nhắc trả / quá hạn cho người dùng (và cả admin nếu có mượn)
      // Chỉ phiếu đang mượn thật (trạng thái PHIẾU = Đã duyệt), bỏ phiếu 🚩 Cố định (giao dài hạn, không nhắc trả).
      // Lưu ý: b.status / b.statusLabel là trạng thái THIẾT BỊ trong kho, không dùng để xét phiếu.
      const activeBorrows = borrows.filter((b) =>
        !b.isFixed && /^(đã duyệt|approved|đang mượn|borrowed)$/i.test(String(b.borrowStatus || '').trim()),
      );
      activeBorrows.forEach((b) => {
        const dueRaw = b.expectedReturn || b.hanTra || b.returnDate;
        const dueMs = dueRaw ? Date.parse(dueRaw) : NaN;
        if (!Number.isNaN(dueMs) && dueMs < now) {
          items.push({
            id: `overdue-${b.id || b.borrowId || b.name}`,
            title: `Quá hạn trả: ${b.name || b.item || 'Thiết bị'}`,
            desc: 'Vui lòng trả thiết bị sớm để hoàn tất phiếu mượn.',
            type: 'danger',
            actionRequired: true,
            to: '/borrow',
          });
        } else {
          items.push({
            id: `remind-${b.id || b.borrowId || b.name}`,
            title: `Nhắc trả: ${b.name || b.item || 'Thiết bị'}`,
            desc: 'Thiết bị đang trong thời gian mượn của bạn.',
            type: 'warn',
            actionRequired: true,
            to: '/borrow',
          });
        }
      });

      // Thông báo dành riêng cho quản trị viên: báo duyệt, báo hỏng & báo lỗi chưa tiếp nhận
      if (userRole === 'admin') {
        const unreadReports = Number(summaryRes?.data?.unread_reports ?? 0);
        if (unreadReports > 0) {
          items.unshift({
            id: 'admin-reports',
            title: `Có ${unreadReports} báo hỏng / báo lỗi mới`,
            desc: 'Bấm để mở trang Tiếp nhận Báo hỏng & Lỗi và xác nhận.',
            type: 'danger',
            actionRequired: true,
            href: `${appBase}/Page/admin_bao_cao.php`,
          });
        }
        const pending = Number(summaryRes?.data?.pending_requests ?? 0);
        if (pending > 0) {
          items.unshift({
            id: 'admin-pending',
            title: `Có ${pending} phiếu mượn chờ duyệt`,
            desc: 'Bấm để mở trang Duyệt mượn và xử lý ngay.',
            type: 'info',
            actionRequired: true,
            href: `${appBase}/Page/admin_borrows.php`,
          });
        }
      }

      setNotifications(items);
    });

    return () => { active = false; };
  }, [isLoggedIn, userRole, reloadTick]);

  const badgeCount = bellViewedInSession ? 0 : notifications.length;

  const ackFixedHandover = (fixedAckId) => {
    if (!fixedAckId || !user?.username) return;
    const fixedAckKey = `seb_fixed_ack_v1:${user.username}`;
    try {
      const parsed = JSON.parse(window.localStorage.getItem(fixedAckKey) || '[]');
      const next = Array.isArray(parsed) ? Array.from(new Set([...parsed.map(String), String(fixedAckId)])) : [String(fixedAckId)];
      window.localStorage.setItem(fixedAckKey, JSON.stringify(next));
    } catch {
      // ignore storage errors
    }
    setNotifications((prev) => prev.filter((item) => item.fixedAckId !== fixedAckId));
  };

  const handleToggleBell = () => {
    setMenuOpen(false);
    setBellOpen((open) => {
      const next = !open;
      if (next) {
        // Ẩn badge ngay khi người dùng mở xem trong phiên hiện tại;
        // Các mục actionRequired (nhắc trả, báo duyệt, quá hạn) sẽ tự hiện lại khi refresh trang
        // cho đến khi người dùng thực sự xử lý xong.
        setBellViewedInSession(true);
      }
      return next;
    });
  };

  const handleLogout = async () => {
    await api.logoutUser();
    dispatch(setUser({ name: 'Khách', role: 'Guest', username: '' }));
    dispatch(setAuthStatus('guest'));
    navigate('/login', { replace: true });
  };

  return (
    <header className="header-banner">
      <div className="header-logo-box">
        <Link to="/" aria-label="Trang chủ">
          <img src={`${appBase}/Images/logo.jpg`} alt="Logo BÌNH SƠN" />
        </Link>
      </div>
      <div className="header-title-group">
        <h2>TRƯỜNG TRUNG HỌC CƠ SỞ BÌNH SƠN</h2>
        <h1>HỆ THỐNG MƯỢN/TRẢ THIẾT BỊ ( SEB )</h1>
      </div>
      <div className="header-right">
        {!isLoggedIn ? (
          <>
            <button type="button" className="icon-btn" aria-label="Đăng nhập" onClick={() => navigate('/login')}>
              <i className="far fa-user" />
            </button>
            <button type="button" className="icon-btn" aria-label="Đăng ký" onClick={() => navigate('/login')}>
              <i className="fas fa-pencil-alt" />
            </button>
          </>
        ) : (
          <div
            className="user-profile-menu"
            id="userProfileMenu"
            style={{ display: 'flex', alignItems: 'center', gap: 10, position: 'relative' }}
          >
            <OnboardingTour username={user?.username} />
            {/* Nút mở lại hướng dẫn sử dụng */}
            <button
              type="button"
              className="icon-btn"
              aria-label="Hướng dẫn sử dụng"
              title="Hướng dẫn sử dụng"
              data-tour="help"
              onClick={() => { setMenuOpen(false); setBellOpen(false); openOnboardingTour(); }}
            >
              <i className="fas fa-question" />
            </button>
            {/* Chuông thông báo cá nhân & quản trị */}
            <div style={{ position: 'relative' }}>
              <button
                type="button"
                className="icon-btn"
                aria-label="Thông báo"
                title="Thông báo"
                data-tour="bell"
                onClick={handleToggleBell}
                style={{ position: 'relative' }}
              >
                <i className="fas fa-bell" />
                {badgeCount > 0 ? (
                  <span
                    style={{
                      position: 'absolute',
                      top: -4,
                      right: -4,
                      minWidth: 19,
                      height: 19,
                      borderRadius: 999,
                      background: '#dc2626',
                      color: '#ffffff',
                      fontSize: 11,
                      fontWeight: 700,
                      display: 'inline-flex',
                      alignItems: 'center',
                      justifyContent: 'center',
                      padding: '0 5px',
                      border: '2px solid #ffffff',
                      lineHeight: 1,
                    }}
                  >
                    {badgeCount}
                  </span>
                ) : null}
              </button>

              {bellOpen ? (
                <div
                  style={{
                    position: 'absolute',
                    right: 0,
                    top: '120%',
                    width: 320,
                    maxWidth: '88vw',
                    backgroundColor: '#ffffff',
                    boxShadow: '0 12px 32px rgba(15,23,42,0.18)',
                    borderRadius: 12,
                    zIndex: 120,
                    overflow: 'hidden',
                    border: '1px solid #e2e8f0',
                    textAlign: 'left',
                  }}
                >
                  <div
                    style={{
                      padding: '10px 14px',
                      background: '#f8fafc',
                      borderBottom: '1px solid #e2e8f0',
                      fontWeight: 700,
                      fontSize: 13.5,
                      color: '#0f172a',
                      display: 'flex',
                      justifyContent: 'space-between',
                      alignItems: 'center',
                    }}
                  >
                    <span><i className="fas fa-bell" style={{ color: '#0d8abc', marginRight: 6 }} />Thông báo cần xử lý</span>
                    <span style={{ fontSize: 11.5, color: '#64748b', fontWeight: 500 }}>{notifications.length} mục</span>
                  </div>
                  <div style={{ maxHeight: 320, overflowY: 'auto' }}>
                    {notifications.length === 0 ? (
                      <div style={{ padding: 18, textAlign: 'center', fontSize: 13, color: '#64748b' }}>
                        Không có thông báo nào cần xử lý.
                      </div>
                    ) : (
                      notifications.map((n) => {
                        const color = n.type === 'danger' ? '#dc2626' : n.type === 'warn' ? '#d97706' : n.type === 'success' ? '#16a34a' : '#0284c7';
                        const inner = (
                          <div
                            style={{
                              padding: '11px 14px',
                              borderBottom: '1px solid #f1f5f9',
                              display: 'grid',
                              gap: 3,
                            }}
                          >
                            <strong style={{ fontSize: 13, color }}>{n.title}</strong>
                            <span style={{ fontSize: 12, color: '#475569' }}>{n.desc}</span>
                          </div>
                        );
                        return n.href ? (
                          <a
                            key={n.id}
                            href={n.href}
                            style={{ textDecoration: 'none', display: 'block' }}
                            onClick={() => setBellOpen(false)}
                          >
                            {inner}
                          </a>
                        ) : (
                          <Link
                            key={n.id}
                            to={n.to || '/borrow'}
                            style={{ textDecoration: 'none', display: 'block' }}
                            onClick={() => {
                              if (n.fixedAckId) ackFixedHandover(n.fixedAckId);
                              setBellOpen(false);
                            }}
                          >
                            {inner}
                          </Link>
                        );
                      })
                    )}
                  </div>
                </div>
              ) : null}
            </div>

            <button
              type="button"
              className="icon-btn avatar-btn"
              id="avatarBtn"
              data-tour="avatar"
              title={displayName}
              aria-label={displayName || 'Tài khoản'}
              style={{ padding: 0, overflow: 'hidden' }}
              onClick={() => { setBellOpen(false); setMenuOpen((value) => !value); }}
            >
              <span style={avatarInitialsStyle}>{avatarInitials}</span>
            </button>
            {menuOpen ? (
              <div
                className="dropdown-content"
                id="avatarDropdown"
                style={{
                  display: 'flex',
                  position: 'absolute',
                  right: 0,
                  top: '120%',
                  minWidth: 220,
                  backgroundColor: '#fff',
                  boxShadow: '0 8px 24px rgba(0,0,0,0.15)',
                  borderRadius: 8,
                  zIndex: 100,
                  overflow: 'hidden',
                  border: '1px solid #e0e0e0',
                  flexDirection: 'column',
                  textAlign: 'left',
                }}
              >
                <div
                  style={{
                    padding: '10px 16px',
                    background: '#f5f5f5',
                    borderBottom: '1px solid #e0e0e0',
                    fontWeight: 600,
                    color: '#333',
                  }}
                >
                  {displayName}
                </div>
                <Link to="/profile" className="dropdown-item" onClick={() => setMenuOpen(false)}>
                  <i className="fas fa-id-card" /> Thông tin cá nhân
                </Link>
                <Link to="/borrow" className="dropdown-item" onClick={() => setMenuOpen(false)}>
                  <i className="fas fa-history" /> Lịch sử mượn/trả
                </Link>
                <button
                  type="button"
                  className="dropdown-item"
                  style={{ border: 'none', background: 'none', textAlign: 'left', cursor: 'pointer', width: '100%' }}
                  onClick={() => { setMenuOpen(false); openOnboardingTour(); }}
                >
                  <i className="fas fa-circle-question" /> Hướng dẫn sử dụng
                </button>
                <a href="#settings" className="dropdown-item">
                  <i className="fas fa-cog" /> Cài đặt
                </a>
                {userRole === 'admin' ? (
                  <a href={`${appBase}/Page/admin_panel.php`} className="dropdown-item">
                    <i className="fas fa-user-shield" /> Chế độ quản trị viên
                  </a>
                ) : null}
                <div style={{ borderTop: '1px solid #eee', margin: '4px 0' }} />
                <button
                  type="button"
                  className="dropdown-item"
                  id="logoutBtn"
                  style={{ color: '#dc3545', border: 'none', background: 'none', textAlign: 'left', cursor: 'pointer' }}
                  onClick={handleLogout}
                >
                  <i className="fas fa-sign-out-alt" /> Đăng xuất
                </button>
              </div>
            ) : null}
          </div>
        )}
      </div>
    </header>
  );
}
