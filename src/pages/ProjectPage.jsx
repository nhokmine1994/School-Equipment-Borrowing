import { useState } from 'react';
import { Link } from 'react-router-dom';
import LegacyPageShell from '../components/legacy/LegacyPageShell';

const appBase = window.location.pathname.startsWith('/SEB') ? '/SEB' : '';

const heroMetrics = [
  { value: '640+', label: 'Thiết bị được số hóa', icon: 'fas fa-boxes-stacked', color: '#38bdf8' },
  { value: '1 chạm', label: 'Quét mã QR mượn nhanh', icon: 'fas fa-qrcode', color: '#34d399' },
  { value: '24/7', label: 'Tra cứu tồn kho trực tuyến', icon: 'fas fa-clock', color: '#fbbf24' },
  { value: '100%', label: 'Báo cáo Excel .xlsx tự động', icon: 'fas fa-file-excel', color: '#a78bfa' },
];

const featureCards = [
  {
    icon: 'fas fa-shield-halved',
    color: '#0284c7',
    bg: '#e0f2fe',
    title: 'Bảo mật & Phân quyền RBAC',
    desc: 'Bắt buộc đăng nhập toàn cục qua Session an toàn. Phân tách rõ quyền Giáo viên và Quản trị viên, bảo vệ CSRF cho mọi thao tác.',
  },
  {
    icon: 'fas fa-qrcode',
    color: '#059669',
    bg: '#d1fae5',
    title: 'Tạo nhãn & Quét QR mượn nhanh',
    desc: 'Admin tạo và in nhãn QR dán lên từng thiết bị. Giáo viên quét bằng camera điện thoại để mở ngay màn hình mượn 1 chạm.',
  },
  {
    icon: 'fas fa-file-excel',
    color: '#16a34a',
    bg: '#dcfce7',
    title: 'Nhập Excel .xlsx & Khớp ảnh đồng loạt',
    desc: 'File mẫu 2 sheet (HuongDan + NhapThietBi) có sẵn dropdown chọn danh mục, tải nhiều ảnh 1 lần, bảng xem trước trước khi lưu.',
  },
  {
    icon: 'fas fa-bell',
    color: '#d97706',
    bg: '#fef3c7',
    title: 'Chuông thông báo thông minh',
    desc: 'Nhắc trả / cảnh báo quá hạn cho giáo viên; báo phiếu chờ duyệt và báo hỏng/báo lỗi mới cho Admin cho đến khi xử lý xong.',
  },
  {
    icon: 'fas fa-newspaper',
    color: '#7c3aed',
    bg: '#ede9fe',
    title: 'Tin tức đa ảnh từ link URL',
    desc: 'Tự động trích xuất nội dung và toàn bộ hình ảnh từ bài báo (hỗ trợ cả trang nén GZIP), cho phép chọn lọc ảnh hiển thị.',
  },
  {
    icon: 'fas fa-screwdriver-wrench',
    color: '#dc2626',
    bg: '#fee2e2',
    title: 'Báo hỏng & Báo lỗi xuyên suốt',
    desc: 'Cụm nút nổi ở mọi trang giúp giáo viên báo hỏng thiết bị tức thì; Admin tiếp nhận tập trung tại trang quản lý riêng.',
  },
];

const techStack = [
  { name: 'React 18 + Vite', role: 'Giao diện SPA mượt mà', icon: 'fab fa-react', color: '#0284c7' },
  { name: 'Redux Toolkit', role: 'Quản lý phiên & trạng thái', icon: 'fas fa-layer-group', color: '#7c3aed' },
  { name: 'PHP 8.2 REST API', role: 'Xử lý nghiệp vụ & Bảo mật', icon: 'fab fa-php', color: '#4f46e5' },
  { name: 'SQL Server', role: 'CSDL chuẩn 3NF & Stored Proc', icon: 'fas fa-database', color: '#d97706' },
  { name: 'Pure-PHP OpenXML', role: 'Xuất & Đọc Excel .xlsx chuẩn', icon: 'fas fa-table', color: '#16a34a' },
  { name: 'Mobile Responsive', role: 'Tối ưu PC, Tablet & Điện thoại', icon: 'fas fa-mobile-screen', color: '#0891b2' },
];

const workflowSteps = [
  { step: '01', title: 'Tra cứu hoặc Quét QR', desc: 'Giáo viên tìm thiết bị trong Kho hoặc quét mã QR dán trực tiếp trên máy.', color: '#0284c7' },
  { step: '02', title: 'Chọn số lượng & Ngày trả', desc: 'Mở thẻ chi tiết, chọn số lượng cần mượn và ngày dự kiến hoàn trả.', color: '#0891b2' },
  { step: '03', title: 'Quản trị viên phê duyệt', desc: 'Admin nhận chuông báo, kiểm tra và nhấn Duyệt phiếu chỉ với 1 click.', color: '#059669' },
  { step: '04', title: 'Hoàn trả & Thống kê', desc: 'Xác nhận đã trả để tự động cộng lại tồn kho và xuất báo cáo Excel.', color: '#7c3aed' },
];

const trendCards = [
  {
    tag: 'Giai đoạn 1',
    title: 'Smart QR Borrowing',
    text: 'Hoàn thiện quét mã QR 1 chạm, in nhãn dán thiết bị và tối ưu thao tác mượn trả trên điện thoại.',
    status: 'Đã triển khai',
    color: '#059669',
  },
  {
    tag: 'Giai đoạn 2',
    title: 'Zalo OA / Email Reminder',
    text: 'Tích hợp cron job tự động nhắc lịch trả thiết bị qua Zalo Official Account (ZNS) và Email PHPMailer.',
    status: 'Đang chuẩn bị',
    color: '#0284c7',
  },
  {
    tag: 'Giai đoạn 3',
    title: 'AI Forecasting Assistant',
    text: 'Ứng dụng AI phân tích lịch sử mượn để dự báo nhu cầu thiết bị theo từng tổ bộ môn và lịch bảo trì.',
    status: 'Định hướng',
    color: '#7c3aed',
  },
  {
    tag: 'Giai đoạn 4',
    title: 'PWA Offline & Multi-School',
    text: 'Hỗ trợ kiểm kê kho ngoại tuyến (PWA) và mở rộng mô hình cho nhiều trường học trong địa bàn.',
    status: 'Tầm nhìn',
    color: '#d97706',
  },
];

const faqs = [
  {
    q: 'Giáo viên cần cài đặt ứng dụng gì trên điện thoại để quét mã QR?',
    a: 'Không cần cài đặt thêm ứng dụng. Giáo viên chỉ cần dùng camera mặc định hoặc Zalo quét mã QR trên thiết bị, trình duyệt sẽ mở thẳng trang mượn nhanh 1 chạm.',
  },
  {
    q: 'Thiết bị đã có lịch sử mượn nhưng bị hỏng/thanh lý thì xử lý thế nào?',
    a: 'Để bảo toàn lịch sử đối soát trong CSDL, Quản trị viên chỉ cần chuyển trạng thái thiết bị sang Vô hiệu hóa (Inactive). Thiết bị sẽ ẩn khỏi Kho của giáo viên và tự động xếp xuống cuối danh sách quản lý.',
  },
  {
    q: 'Làm sao để nhập hàng loạt 50–100 thiết bị mới kèm ảnh cùng lúc?',
    a: 'Trong trang Quản lý thiết bị Admin, bạn tải file mẫu .xlsx (có sẵn sheet Hướng dẫn & Dropdown chọn danh mục), điền tên ảnh không cần đuôi, sau đó chọn file Excel và quét chọn toàn bộ thư mục ảnh cùng lúc để xem trước và xác nhận.',
  },
];

export default function ProjectPage() {
  const [openFaq, setOpenFaq] = useState(0);

  return (
    <LegacyPageShell noHeading>
      <div style={{ padding: '18px 20px 32px', display: 'grid', gap: 22 }}>
        {/* 1. Hero Banner */}
        <section
          style={{
            background: 'linear-gradient(135deg, #0f172a 0%, #0c4a6e 55%, #0284c7 100%)',
            borderRadius: 18,
            padding: '28px 28px 24px',
            color: '#ffffff',
            boxShadow: '0 16px 36px rgba(2, 132, 199, 0.24)',
          }}
        >
          <div style={{ display: 'flex', justifyContent: 'space-between', alignItems: 'flex-start', flexWrap: 'wrap', gap: 18 }}>
            <div style={{ maxWidth: 680 }}>
              <span
                style={{
                  display: 'inline-block',
                  padding: '4px 12px',
                  borderRadius: 999,
                  background: 'rgba(56, 189, 248, 0.2)',
                  border: '1px solid rgba(56, 189, 248, 0.45)',
                  color: '#7dd3fc',
                  fontSize: 12,
                  fontWeight: 700,
                  marginBottom: 10,
                }}
              >
                <i className="fas fa-graduation-cap" style={{ marginRight: 6 }} />
                ĐỒ ÁN TỐT NGHIỆP — ĐẠI HỌC LẠC HỒNG · TRIỂN KHAI TẠI THCS BÌNH SƠN
              </span>
              <h1 style={{ margin: '0 0 10px', fontSize: 26, fontWeight: 800, lineHeight: 1.3 }}>
                SEB — Hệ thống Mượn/Trả &amp; Quản lý Thiết bị Dạy học
              </h1>
              <p style={{ margin: 0, fontSize: 14.5, lineHeight: 1.65, color: '#e0f2fe' }}>
                Giải pháp chuyển đổi số toàn diện thay thế sổ giấy và bảng tính thủ công, giúp giáo viên tra cứu tồn kho
                thời gian thực, quét mã QR mượn nhanh 1 chạm và hỗ trợ cán bộ thiết bị quản lý, thống kê chính xác.
              </p>
            </div>
            <div style={{ display: 'flex', gap: 10, flexWrap: 'wrap', alignSelf: 'center' }}>
              <Link
                to="/devices"
                style={{ padding: '10px 18px', borderRadius: 10, background: '#ffffff', color: '#0369a1', fontWeight: 700, textDecoration: 'none', fontSize: 13.5 }}
              >
                <i className="fas fa-boxes-stacked" style={{ marginRight: 6 }} />Khám phá Kho thiết bị
              </Link>
              <Link
                to="/ve-chung-toi"
                style={{ padding: '10px 16px', borderRadius: 10, background: 'rgba(255,255,255,0.15)', color: '#ffffff', fontWeight: 600, textDecoration: 'none', fontSize: 13.5, border: '1px solid rgba(255,255,255,0.32)' }}
              >
                <i className="fas fa-users" style={{ marginRight: 6 }} />Đội ngũ phát triển
              </Link>
            </div>
          </div>

          {/* 4 Metric Tiles */}
          <div style={{ display: 'grid', gridTemplateColumns: 'repeat(auto-fit, minmax(170px, 1fr))', gap: 12, marginTop: 22 }}>
            {heroMetrics.map((m) => (
              <div
                key={m.label}
                style={{
                  background: 'rgba(255, 255, 255, 0.1)',
                  border: '1px solid rgba(255, 255, 255, 0.18)',
                  borderRadius: 12,
                  padding: '14px 16px',
                  display: 'flex',
                  alignItems: 'center',
                  gap: 12,
                }}
              >
                <i className={m.icon} style={{ fontSize: 22, color: m.color }} />
                <div>
                  <div style={{ fontSize: 20, fontWeight: 800, lineHeight: 1.15 }}>{m.value}</div>
                  <div style={{ fontSize: 12, color: '#cbd5e1', marginTop: 2 }}>{m.label}</div>
                </div>
              </div>
            ))}
          </div>
        </section>

        {/* 2. Bài toán & Giải pháp (Before vs After) */}
        <section className="page-card" style={{ padding: 22, borderRadius: 16 }}>
          <h2 style={{ margin: '0 0 16px', fontSize: 18, color: '#0f172a', display: 'flex', alignItems: 'center', gap: 8 }}>
            <i className="fas fa-bullseye" style={{ color: '#0284c7' }} />
            Bài toán thực tế &amp; Giá trị giải pháp mang lại
          </h2>
          <div style={{ display: 'grid', gridTemplateColumns: 'repeat(auto-fit, minmax(280px, 1fr))', gap: 16 }}>
            <div style={{ padding: 18, borderRadius: 12, background: '#fef2f2', border: '1px solid #fecaca' }}>
              <h3 style={{ margin: '0 0 10px', fontSize: 15.5, color: '#991b1b', display: 'flex', alignItems: 'center', gap: 8 }}>
                <i className="fas fa-times-circle" /> Trước khi có SEB (Thủ công)
              </h3>
              <ul style={{ margin: 0, paddingLeft: 18, color: '#7f1d1d', fontSize: 13.5, lineHeight: 1.7 }}>
                <li>Ghi chép sổ giấy hoặc nhắn tin rời rạc, dễ thất lạc thông tin.</li>
                <li>Giáo viên không biết thiết bị còn hay hết trước khi xuống phòng kho.</li>
                <li>Khó kiểm soát các phiếu mượn quá hạn hoặc thiết bị đang hỏng/bảo trì.</li>
                <li>Tổng hợp số liệu báo cáo cuối kỳ mất hàng giờ làm thủ công.</li>
              </ul>
            </div>

            <div style={{ padding: 18, borderRadius: 12, background: '#ecfdf5', border: '1px solid #a7f3d0' }}>
              <h3 style={{ margin: '0 0 10px', fontSize: 15.5, color: '#065f46', display: 'flex', alignItems: 'center', gap: 8 }}>
                <i className="fas fa-check-circle" /> Sau khi triển khai SEB (Số hóa)
              </h3>
              <ul style={{ margin: 0, paddingLeft: 18, color: '#064e3b', fontSize: 13.5, lineHeight: 1.7 }}>
                <li>Tồn kho cập nhật thời gian thực, tự động đẩy thiết bị hết xuống cuối.</li>
                <li>Quét mã QR dán trên thiết bị để mở màn hình mượn trong 1 chạm.</li>
                <li>Chuông thông báo tự động nhắc trả, báo quá hạn và báo hỏng tức thì.</li>
                <li>Nhập hàng loạt từ Excel .xlsx kèm ảnh &amp; xuất 5 mẫu báo cáo .xlsx 1 click.</li>
              </ul>
            </div>
          </div>

          <div style={{ textAlign: 'center', marginTop: 20 }}>
            <img
              src={`${appBase}/Images/bieu-do.png`}
              alt="Biểu đồ khảo sát quy trình mượn thiết bị"
              style={{ maxWidth: 620, width: '100%', height: 'auto', borderRadius: 12, border: '1px solid #e2e8f0', boxShadow: '0 8px 22px rgba(15,23,42,0.08)' }}
              onError={(e) => { e.currentTarget.style.display = 'none'; }}
            />
          </div>
        </section>

        {/* 3. 6 Tính năng cốt lõi */}
        <section className="page-card" style={{ padding: 22, borderRadius: 16 }}>
          <h2 style={{ margin: '0 0 16px', fontSize: 18, color: '#0f172a', display: 'flex', alignItems: 'center', gap: 8 }}>
            <i className="fas fa-cubes" style={{ color: '#0284c7' }} />
            Các phân hệ &amp; Tính năng nổi bật
          </h2>
          <div style={{ display: 'grid', gridTemplateColumns: 'repeat(auto-fit, minmax(260px, 1fr))', gap: 14 }}>
            {featureCards.map((f) => (
              <article
                key={f.title}
                style={{
                  padding: 18,
                  borderRadius: 12,
                  background: '#ffffff',
                  border: '1px solid #e2e8f0',
                  boxShadow: '0 4px 12px rgba(15, 23, 42, 0.04)',
                  display: 'grid',
                  gap: 8,
                  alignContent: 'start',
                }}
              >
                <div style={{ width: 42, height: 42, borderRadius: 10, background: f.bg, color: f.color, display: 'flex', alignItems: 'center', justifyContent: 'center', fontSize: 18 }}>
                  <i className={f.icon} />
                </div>
                <h3 style={{ margin: '2px 0 0', fontSize: 15, color: '#0f172a' }}>{f.title}</h3>
                <p style={{ margin: 0, fontSize: 13.5, color: '#475569', lineHeight: 1.55 }}>{f.desc}</p>
              </article>
            ))}
          </div>
        </section>

        {/* 4. Quy trình vận hành 4 bước */}
        <section className="page-card" style={{ padding: 22, borderRadius: 16 }}>
          <h2 style={{ margin: '0 0 16px', fontSize: 18, color: '#0f172a', display: 'flex', alignItems: 'center', gap: 8 }}>
            <i className="fas fa-route" style={{ color: '#059669' }} />
            Quy trình Mượn – Duyệt – Trả khép kín
          </h2>
          <div style={{ display: 'grid', gridTemplateColumns: 'repeat(auto-fit, minmax(200px, 1fr))', gap: 14 }}>
            {workflowSteps.map((w) => (
              <div key={w.step} style={{ padding: 16, borderRadius: 12, background: '#f8fafc', border: '1px solid #e2e8f0', borderTop: `4px solid ${w.color}` }}>
                <div style={{ fontSize: 12, fontWeight: 800, color: w.color, marginBottom: 4 }}>BƯỚC {w.step}</div>
                <h4 style={{ margin: '0 0 6px', fontSize: 14.5, color: '#0f172a' }}>{w.title}</h4>
                <p style={{ margin: 0, fontSize: 13, color: '#475569', lineHeight: 1.5 }}>{w.desc}</p>
              </div>
            ))}
          </div>
        </section>

        {/* 5. Kiến trúc công nghệ */}
        <section className="page-card" style={{ padding: 22, borderRadius: 16 }}>
          <h2 style={{ margin: '0 0 16px', fontSize: 18, color: '#0f172a', display: 'flex', alignItems: 'center', gap: 8 }}>
            <i className="fas fa-microchip" style={{ color: '#7c3aed' }} />
            Nền tảng công nghệ sử dụng
          </h2>
          <div style={{ display: 'grid', gridTemplateColumns: 'repeat(auto-fit, minmax(210px, 1fr))', gap: 12 }}>
            {techStack.map((t) => (
              <div key={t.name} style={{ display: 'flex', alignItems: 'center', gap: 12, padding: '12px 14px', borderRadius: 10, background: '#f8fafc', border: '1px solid #e2e8f0' }}>
                <i className={t.icon} style={{ fontSize: 22, color: t.color, width: 28, textAlign: 'center' }} />
                <div>
                  <div style={{ fontWeight: 700, fontSize: 14, color: '#0f172a' }}>{t.name}</div>
                  <div style={{ fontSize: 12, color: '#64748b' }}>{t.role}</div>
                </div>
              </div>
            ))}
          </div>
        </section>

        {/* 6. Lộ trình phát triển */}
        <section className="page-card" style={{ padding: 22, borderRadius: 16 }}>
          <h2 style={{ margin: '0 0 16px', fontSize: 18, color: '#0f172a', display: 'flex', alignItems: 'center', gap: 8 }}>
            <i className="fas fa-rocket" style={{ color: '#d97706' }} />
            Lộ trình phát triển tương lai
          </h2>
          <div style={{ display: 'grid', gridTemplateColumns: 'repeat(auto-fit, minmax(220px, 1fr))', gap: 14 }}>
            {trendCards.map((item) => (
              <article key={item.title} style={{ padding: 16, borderRadius: 12, background: '#ffffff', border: '1px solid #e2e8f0', borderLeft: `4px solid ${item.color}`, display: 'grid', gap: 6 }}>
                <div style={{ display: 'flex', justifyContent: 'space-between', alignItems: 'center', gap: 8 }}>
                  <span style={{ fontSize: 11.5, fontWeight: 700, color: item.color }}>{item.tag}</span>
                  <span style={{ fontSize: 11, fontWeight: 600, padding: '2px 8px', borderRadius: 999, background: '#f1f5f9', color: '#475569' }}>{item.status}</span>
                </div>
                <h4 style={{ margin: 0, fontSize: 15, color: '#0f172a' }}>{item.title}</h4>
                <p style={{ margin: 0, fontSize: 13, color: '#475569', lineHeight: 1.5 }}>{item.text}</p>
              </article>
            ))}
          </div>
        </section>

        {/* 7. Câu hỏi thường gặp (FAQ Accordion) */}
        <section className="page-card" style={{ padding: 22, borderRadius: 16 }}>
          <h2 style={{ margin: '0 0 14px', fontSize: 18, color: '#0f172a', display: 'flex', alignItems: 'center', gap: 8 }}>
            <i className="fas fa-circle-question" style={{ color: '#0284c7' }} />
            Câu hỏi thường gặp (FAQ)
          </h2>
          <div style={{ display: 'grid', gap: 10 }}>
            {faqs.map((item, idx) => {
              const isOpen = openFaq === idx;
              return (
                <div key={item.q} style={{ border: '1px solid #e2e8f0', borderRadius: 10, overflow: 'hidden', background: '#ffffff' }}>
                  <button
                    type="button"
                    onClick={() => setOpenFaq(isOpen ? -1 : idx)}
                    style={{
                      width: '100%',
                      textAlign: 'left',
                      padding: '12px 16px',
                      background: isOpen ? '#f0f9ff' : '#f8fafc',
                      border: 0,
                      cursor: 'pointer',
                      display: 'flex',
                      justifyContent: 'space-between',
                      alignItems: 'center',
                      fontWeight: 700,
                      fontSize: 14,
                      color: '#0f172a',
                    }}
                  >
                    <span>{item.q}</span>
                    <i className={`fas fa-chevron-${isOpen ? 'up' : 'down'}`} style={{ color: '#0284c7', fontSize: 12 }} />
                  </button>
                  {isOpen ? (
                    <div style={{ padding: '12px 16px', fontSize: 13.5, color: '#475569', lineHeight: 1.6, borderTop: '1px solid #e2e8f0' }}>
                      {item.a}
                    </div>
                  ) : null}
                </div>
              );
            })}
          </div>
        </section>
      </div>
    </LegacyPageShell>
  );
}
