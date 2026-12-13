import { useEffect, useMemo, useState } from 'react';
import LegacyPageShell, { PageNotice } from '../components/legacy/LegacyPageShell';
import { api } from '../services/api';
import { assetPath } from '../utils/assetPath';

const placeholder = (label) => `data:image/svg+xml;charset=UTF-8,${encodeURIComponent(`<svg xmlns="http://www.w3.org/2000/svg" width="320" height="190"><rect width="320" height="190" fill="#f1f5f9"/><text x="50%" y="50%" text-anchor="middle" dominant-baseline="middle" font-family="Arial" fill="#789">${label}</text></svg>`)}`;

function normalizeDevice(item) {
  return {
    ...item,
    id: item.id ?? item.code ?? 'TB',
    name: item.name || 'Thiết bị',
    category: item.category || 'Khác',
    subject: item.subject || 'Chung',
    image: item.image,
    status: item.statusLabel || item.status || 'Sẵn sàng',
  };
}

export default function PersonalPage() {
  const [personal, setPersonal] = useState([]);
  const [devices, setDevices] = useState([]);
  const [history, setHistory] = useState([]);
  const [selectedId, setSelectedId] = useState('');
  const [category, setCategory] = useState('');
  const [subject, setSubject] = useState('');
  const [message, setMessage] = useState('');
  const [error, setError] = useState('');
  const [busy, setBusy] = useState(false);

  const loadData = async () => {
    const [mine, all, borrowList] = await Promise.all([
      api.getPersonalList(), api.getDevices(), api.getBorrowList(),
    ]);
    if (mine?.success) setPersonal((mine.data || []).map(normalizeDevice));
    if (all?.success) setDevices((all.data || []).map(normalizeDevice));
    if (borrowList?.success) setHistory(borrowList.data || []);
  };

  useEffect(() => { loadData(); }, []);

  const categories = useMemo(() => [...new Set(personal.map((item) => item.category).filter(Boolean))], [personal]);
  const subjects = useMemo(() => [...new Set(personal.map((item) => item.subject).filter(Boolean))], [personal]);
  const available = devices.filter((device) => !personal.some((item) => String(item.id) === String(device.id)));
  const visiblePersonal = personal.filter((device) => (!category || device.category === category) && (!subject || device.subject === subject));

  const runAction = async (action, successText) => {
    setBusy(true); setMessage(''); setError('');
    const result = await action();
    setBusy(false);
    if (!result?.success) { setError(result?.error || 'Thao tác không thành công.'); return false; }
    setMessage(successText(result));
    await loadData();
    return true;
  };

  const addDevice = () => {
    if (!selectedId) { setError('Vui lòng chọn thiết bị cần thêm.'); return; }
    runAction(() => api.addPersonalDevice(selectedId), (result) => result.data?.message || 'Đã thêm thiết bị vào kho cá nhân.').then(() => setSelectedId(''));
  };
  const removeDevice = (device) => runAction(() => api.removePersonalDevice(device.id), () => 'Đã xóa thiết bị khỏi kho cá nhân.');
  const borrowDevice = (device) => runAction(() => api.createBorrowRequest({ maThietBi: String(device.dbId || device.id), soLuong: 1 }), (result) => result.data?.message || `Đã gửi yêu cầu mượn ${device.name}.`);

  return (
    <LegacyPageShell title="Kho cá nhân" icon="fas fa-user-check" extraCss={['/CSS/kho.css', '/CSS/kho-pages.css']}>
      {message ? <PageNotice tone="success">{message}</PageNotice> : null}{error ? <PageNotice tone="error">{error}</PageNotice> : null}
      <div className="personal-kho-layout">
        <aside className="sidebar personal-history"><h3>Lịch sử mượn gần đây</h3>{history.length ? history.slice(0, 5).map((item, index) => <div className="history-item" key={`${item.id || item.borrowId || index}-${item.name}`}><img src={assetPath(item.image) || placeholder('TB')} alt="" /><div><strong>{item.name || item.item || 'Thiết bị'}{item.isFixed ? ' 🚩' : ''}</strong><small>{item.borrowDate ? new Date(item.borrowDate).toLocaleString('vi-VN') : 'Chưa có thời gian'}</small></div></div>) : <p className="borrow-empty">Chưa có lịch sử mượn.</p>}</aside>
        <main className="content">
          <div className="personal-filter-row"><select value={category} onChange={(event) => setCategory(event.target.value)}><option value="">Tất cả danh mục</option>{categories.map((item) => <option key={item} value={item}>{item}</option>)}</select><select value={subject} onChange={(event) => setSubject(event.target.value)}><option value="">Tất cả môn học</option>{subjects.map((item) => <option key={item} value={item}>{item}</option>)}</select><select value={selectedId} onChange={(event) => setSelectedId(event.target.value)}><option value="">Thêm thiết bị từ kho</option>{available.map((item) => <option key={String(item.id)} value={String(item.id)}>{item.name}</option>)}</select><button type="button" className="page-action" onClick={addDevice} disabled={busy}>+ Thêm</button></div>
          <div className="equipment-grid">{visiblePersonal.length ? visiblePersonal.map((device) => <article className="device-card" key={String(device.id)}><div className="device-image"><img src={assetPath(device.image) || placeholder(device.id)} alt={device.name} onError={(event) => { event.currentTarget.src = placeholder('No Image'); }} /></div><div className="device-info"><h3>{device.name}</h3><p><strong>ID:</strong> {device.code || device.id}</p><p><strong>Danh mục:</strong> {device.category}</p><p><strong>Môn học:</strong> {device.subject}</p><p><strong>Trạng thái:</strong> <span className="status available">{device.status}</span></p></div><div className="action-controls"><button type="button" className="btn-borrow" onClick={() => borrowDevice(device)} disabled={busy}>Mượn</button><button type="button" className="btn-add" onClick={() => removeDevice(device)} disabled={busy}>Xóa</button></div></article>) : <div className="page-card"><p>Không tìm thấy thiết bị nào khớp với bộ lọc.</p></div>}</div>
        </main>
      </div>
    </LegacyPageShell>
  );
}
