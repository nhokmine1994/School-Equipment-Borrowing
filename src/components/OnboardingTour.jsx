import { useCallback, useEffect, useLayoutEffect, useState } from 'react';

/**
 * Hướng dẫn sử dụng từng bước cho người mới (14/12/2026).
 * - Tự mở ở lần đầu một tài khoản vào web trên thiết bị này (lưu ở localStorage).
 * - Mở lại bất cứ lúc nào: nút "?" cạnh chuông, hoặc menu avatar → "Hướng dẫn sử dụng"
 *   (cả hai phát sự kiện window 'seb:open-tour').
 * - Mỗi bước tô sáng một vùng trên trang nếu tìm thấy; không có thì hiện giữa màn hình.
 */
const STORAGE_PREFIX = 'seb_tour_seen_v1:';
export const OPEN_TOUR_EVENT = 'seb:open-tour';

export function openOnboardingTour() {
  window.dispatchEvent(new Event(OPEN_TOUR_EVENT));
}

const STEPS = [
  {
    target: '[data-tour="help"]',
    title: 'Chào mừng đến với SEB 👋',
    text: 'Hệ thống mượn/trả thiết bị của Trường THCS Bình Sơn. Bạn có thể bấm "Bỏ qua" bất cứ lúc nào — khi cần xem lại hướng dẫn, chỉ cần bấm nút "?" đang tô sáng cạnh chuông (hoặc ảnh đại diện → "Hướng dẫn sử dụng").',
  },
  {
    target: '#mainNav',
    title: 'Thanh điều hướng',
    text: 'Chuyển giữa Trang chủ, Kho thiết bị, Kho cá nhân, Tin tức và Liên hệ. Trên điện thoại, vuốt (trượt) ngang thanh menu để xem các mục.',
  },
  {
    target: '[data-tour="qr-btn"], .search-icon-right, .kho-search-wrap',
    title: 'Tìm thiết bị hoặc quét QR',
    text: 'Gõ tên hoặc mã thiết bị vào ô tìm kiếm, hoặc bấm nút quét mã QR đang tô sáng để đưa camera vào tem dán trên thiết bị, sau đó chọn số lượng và bấm "Mượn ngay".',
  },
  {
    target: '.equipment-grid .device-card',
    title: 'Mượn thiết bị',
    text: 'Bấm "Mượn" trên thẻ thiết bị, chọn số lượng và ngày trả. Số lượng được giữ cho bạn ngay khi gửi yêu cầu; nếu quản trị viên từ chối hoặc bạn tự hủy, thiết bị được trả lại kho.',
  },
  {
    target: 'a.nav-tab[href$="/personal"]',
    title: 'Kho cá nhân',
    text: 'Lưu những thiết bị bạn hay dùng để mượn nhanh. Khi một thiết bị trong kho cá nhân hết hàng, bạn sẽ được báo khi kho có lại.',
  },
  {
    target: '[data-tour="bell"]',
    title: 'Chuông thông báo',
    text: 'Nhắc trả, báo quá hạn và báo thiết bị trong kho cá nhân đã có lại đều hiện ở đây.',
  },
  {
    target: '[data-tour="avatar"]',
    title: 'Lịch sử mượn và tài khoản',
    text: 'Bấm ảnh đại diện để xem Lịch sử mượn/trả (hủy được yêu cầu đang chờ duyệt), thông tin cá nhân và đăng xuất.',
  },
];

function findVisible(selector) {
  if (!selector) return null;
  const list = Array.from(document.querySelectorAll(selector));
  return list.find((el) => {
    const r = el.getBoundingClientRect();
    return r.width > 0 && r.height > 0;
  }) || null;
}

export default function OnboardingTour({ username }) {
  const [open, setOpen] = useState(false);
  const [index, setIndex] = useState(0);
  const [rect, setRect] = useState(null);

  const storageKey = `${STORAGE_PREFIX}${username || 'guest'}`;

  const markSeen = useCallback(() => {
    try { window.localStorage.setItem(storageKey, String(Date.now())); } catch { /* bỏ qua */ }
  }, [storageKey]);

  // Lần đầu vào web (trên thiết bị này) → tự mở
  useEffect(() => {
    if (!username) return undefined;
    let seen = false;
    try { seen = Boolean(window.localStorage.getItem(storageKey)); } catch { seen = true; }
    if (seen) return undefined;
    const timer = setTimeout(() => { setIndex(0); setOpen(true); }, 900);
    return () => clearTimeout(timer);
  }, [username, storageKey]);

  // Mở lại từ nút "?" hoặc menu
  useEffect(() => {
    const handler = () => { setIndex(0); setOpen(true); };
    window.addEventListener(OPEN_TOUR_EVENT, handler);
    return () => window.removeEventListener(OPEN_TOUR_EVENT, handler);
  }, []);

  const step = STEPS[index];

  const measure = useCallback(() => {
    if (!open) return;
    const el = findVisible(step?.target);
    if (!el) { setRect(null); return; }
    const r = el.getBoundingClientRect();
    setRect({ top: r.top, left: r.left, width: r.width, height: r.height });
  }, [open, step]);

  useLayoutEffect(() => {
    if (!open) return undefined;
    const el = findVisible(step?.target);
    if (el && typeof el.scrollIntoView === 'function') {
      el.scrollIntoView({ block: 'center', behavior: 'smooth' });
    }
    measure();
    const t = setTimeout(measure, 350);
    window.addEventListener('resize', measure);
    window.addEventListener('scroll', measure, true);
    return () => {
      clearTimeout(t);
      window.removeEventListener('resize', measure);
      window.removeEventListener('scroll', measure, true);
    };
  }, [open, step, measure]);

  const close = useCallback(() => {
    markSeen();
    setOpen(false);
  }, [markSeen]);

  const next = useCallback(() => {
    if (index >= STEPS.length - 1) { close(); return; }
    setIndex((i) => i + 1);
  }, [index, close]);

  const prev = useCallback(() => setIndex((i) => Math.max(0, i - 1)), []);

  useEffect(() => {
    if (!open) return undefined;
    const onKey = (e) => {
      if (e.key === 'Escape') close();
      else if (e.key === 'ArrowRight') next();
      else if (e.key === 'ArrowLeft') prev();
    };
    window.addEventListener('keydown', onKey);
    return () => window.removeEventListener('keydown', onKey);
  }, [open, close, next, prev]);

  if (!open || !step) return null;

  const pad = 6;
  const vw = window.innerWidth;
  const vh = window.innerHeight;
  const cardWidth = Math.min(340, vw - 24);
  let cardStyle;
  if (rect) {
    const below = rect.top + rect.height + pad + 12;
    const fitsBelow = below + 190 < vh;
    const top = fitsBelow ? below : Math.max(12, rect.top - pad - 12 - 190);
    const left = Math.min(Math.max(12, rect.left + rect.width / 2 - cardWidth / 2), vw - cardWidth - 12);
    cardStyle = { top, left };
  } else {
    cardStyle = { top: '50%', left: '50%', transform: 'translate(-50%, -50%)' };
  }

  return (
    <div className="seb-tour" role="dialog" aria-modal="true" aria-labelledby="sebTourTitle" style={{ position: 'fixed', inset: 0, zIndex: 20000 }}>
      {rect ? (
        <div
          aria-hidden="true"
          style={{
            position: 'fixed',
            top: rect.top - pad,
            left: rect.left - pad,
            width: rect.width + pad * 2,
            height: rect.height + pad * 2,
            borderRadius: 10,
            boxShadow: '0 0 0 9999px rgba(15, 23, 42, 0.6)',
            border: '2px solid #38bdf8',
            pointerEvents: 'none',
            transition: 'all 0.2s ease',
          }}
        />
      ) : (
        <div aria-hidden="true" style={{ position: 'fixed', inset: 0, background: 'rgba(15, 23, 42, 0.6)' }} />
      )}
      <div
        style={{
          position: 'fixed',
          width: cardWidth,
          background: '#ffffff',
          borderRadius: 14,
          boxShadow: '0 20px 50px rgba(15, 23, 42, 0.35)',
          padding: '16px 18px 14px',
          color: '#0f172a',
          textAlign: 'left',
          ...cardStyle,
        }}
      >
        <div style={{ fontSize: 12, color: '#0369a1', fontWeight: 700, marginBottom: 4 }}>
          Hướng dẫn · {index + 1}/{STEPS.length}
        </div>
        <h3 id="sebTourTitle" style={{ margin: '0 0 6px', fontSize: 17 }}>{step.title}</h3>
        <p style={{ margin: 0, fontSize: 14, lineHeight: 1.5, color: '#334155' }}>{step.text}</p>
        <div style={{ display: 'flex', justifyContent: 'space-between', alignItems: 'center', marginTop: 14, gap: 8 }}>
          <button type="button" onClick={close} style={{ border: 'none', background: 'none', color: '#64748b', cursor: 'pointer', fontSize: 13, padding: 4 }}>
            Bỏ qua
          </button>
          <div style={{ display: 'flex', gap: 8 }}>
            {index > 0 ? (
              <button type="button" onClick={prev} style={{ border: '1px solid #cbd5e1', background: '#fff', borderRadius: 8, padding: '7px 12px', cursor: 'pointer', fontSize: 13 }}>
                Trước
              </button>
            ) : null}
            <button type="button" onClick={next} style={{ border: 'none', background: '#0d8abc', color: '#fff', borderRadius: 8, padding: '7px 14px', cursor: 'pointer', fontSize: 13, fontWeight: 700 }}>
              {index >= STEPS.length - 1 ? 'Xong' : 'Tiếp'}
            </button>
          </div>
        </div>
      </div>
    </div>
  );
}
