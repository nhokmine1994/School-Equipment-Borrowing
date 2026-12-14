import { useState } from 'react';
import { useLocation, useNavigate } from 'react-router-dom';
import { useDispatch } from 'react-redux';
import { api } from '../services/api';
import { setAuthStatus, setUser } from '../store/slices/appSlice';
import { PageNotice } from '../components/legacy/LegacyPageShell';

const appBase = window.location.pathname.startsWith('/SEB') ? '/SEB' : '';

export default function LoginPage() {
  const navigate = useNavigate();
  const location = useLocation();
  const dispatch = useDispatch();
  const [username, setUsername] = useState('');
  const [password, setPassword] = useState('');
  const [showPass, setShowPass] = useState(false);
  const [error, setError] = useState('');
  const [loading, setLoading] = useState(false);

  const fromPath = location.state?.from
    ? `${location.state.from.pathname || '/'}${location.state.from.search || ''}`
    : '/';

  const handleSubmit = async (event) => {
    event.preventDefault();
    setError('');
    setLoading(true);

    try {
      const result = await api.loginUser(username.trim(), password);
      if (!result.success) {
        setError(result.error || 'Số điện thoại hoặc mật khẩu không đúng.');
        return;
      }

      dispatch(
        setUser(
          result.data ?? {
            name: username.trim(),
            role: 'user',
            username: username.trim(),
          },
        ),
      );
      dispatch(setAuthStatus('authenticated'));
      navigate(fromPath === '/login' ? '/' : fromPath, { replace: true });
    } finally {
      setLoading(false);
    }
  };

  return (
    <div
      style={{
        minHeight: '100vh',
        display: 'flex',
        alignItems: 'center',
        justifyContent: 'center',
        padding: '24px 16px',
        background: 'linear-gradient(135deg, #0d47a1 0%, #0d8abc 55%, #38bdf8 100%)',
        fontFamily: 'Inter, system-ui, -apple-system, sans-serif',
      }}
    >
      <div
        style={{
          width: '100%',
          maxWidth: 440,
          background: '#ffffff',
          borderRadius: 18,
          boxShadow: '0 24px 60px rgba(15, 23, 42, 0.25)',
          overflow: 'hidden',
        }}
      >
        <div
          style={{
            background: 'linear-gradient(135deg, #0f172a 0%, #1e3a5f 100%)',
            color: '#ffffff',
            padding: '28px 28px 24px',
            textAlign: 'center',
          }}
        >
          <img
            src={`${appBase}/Images/logo.jpg`}
            alt="Logo Trường THCS BÌNH SƠN"
            style={{
              width: 72,
              height: 72,
              objectFit: 'contain',
              background: '#ffffff',
              borderRadius: '50%',
              padding: 6,
              marginBottom: 12,
              boxShadow: '0 6px 18px rgba(0, 0, 0, 0.2)',
            }}
          />
          <div style={{ fontSize: 12, letterSpacing: 1.2, opacity: 0.85, fontWeight: 600 }}>
            TRƯỜNG TRUNG HỌC CƠ SỞ BÌNH SƠN
          </div>
          <h1 style={{ margin: '6px 0 4px', fontSize: 20, fontWeight: 700 }}>
            HỆ THỐNG MƯỢN / TRẢ THIẾT BỊ (SEB)
          </h1>
          <p style={{ margin: 0, fontSize: 13, color: '#cbd5e1' }}>
            Vui lòng đăng nhập để truy cập hệ thống
          </p>
        </div>

        <form onSubmit={handleSubmit} style={{ padding: '26px 28px 28px', display: 'grid', gap: 16 }}>
          {error ? <PageNotice tone="error">{error}</PageNotice> : null}

          <div style={{ display: 'grid', gap: 6 }}>
            <label htmlFor="username" style={{ fontSize: 13.5, fontWeight: 600, color: '#334155' }}>
              <i className="fas fa-phone" style={{ marginRight: 6, color: '#0d8abc' }} />
              Số điện thoại
            </label>
            <input
              id="username"
              type="text"
              autoComplete="username"
              placeholder="Nhập số điện thoại..."
              value={username}
              onChange={(event) => setUsername(event.target.value)}
              required
              style={{
                width: '100%',
                boxSizing: 'border-box',
                padding: '11px 14px',
                borderRadius: 10,
                border: '1.5px solid #cbd5e1',
                fontSize: 14.5,
                outline: 'none',
              }}
            />
          </div>

          <div style={{ display: 'grid', gap: 6 }}>
            <label htmlFor="password" style={{ fontSize: 13.5, fontWeight: 600, color: '#334155' }}>
              <i className="fas fa-lock" style={{ marginRight: 6, color: '#0d8abc' }} />
              Mật khẩu
            </label>
            <div style={{ position: 'relative' }}>
              <input
                id="password"
                type={showPass ? 'text' : 'password'}
                autoComplete="current-password"
                placeholder="Nhập mật khẩu..."
                value={password}
                onChange={(event) => setPassword(event.target.value)}
                required
                style={{
                  width: '100%',
                  boxSizing: 'border-box',
                  padding: '11px 42px 11px 14px',
                  borderRadius: 10,
                  border: '1.5px solid #cbd5e1',
                  fontSize: 14.5,
                  outline: 'none',
                }}
              />
              <button
                type="button"
                onClick={() => setShowPass((v) => !v)}
                aria-label={showPass ? 'Ẩn mật khẩu' : 'Hiện mật khẩu'}
                style={{
                  position: 'absolute',
                  right: 10,
                  top: '50%',
                  transform: 'translateY(-50%)',
                  background: 'none',
                  border: 0,
                  cursor: 'pointer',
                  color: '#64748b',
                  padding: '4px 6px',
                  fontSize: 13,
                  fontWeight: 600,
                }}
              >
                {showPass ? 'Ẩn' : 'Hiện'}
              </button>
            </div>
          </div>

          <button
            type="submit"
            disabled={loading}
            style={{
              marginTop: 4,
              padding: '12px 16px',
              borderRadius: 10,
              border: 0,
              background: loading ? '#94a3b8' : 'linear-gradient(135deg, #0d8abc 0%, #0369a1 100%)',
              color: '#ffffff',
              fontSize: 15,
              fontWeight: 700,
              cursor: loading ? 'not-allowed' : 'pointer',
              boxShadow: '0 8px 20px rgba(13, 138, 188, 0.28)',
              transition: 'transform 0.15s ease',
            }}
          >
            {loading ? (
              <>
                <i className="fas fa-spinner fa-spin" style={{ marginRight: 8 }} />
                Đang xác thực...
              </>
            ) : (
              <>
                <i className="fas fa-right-to-bracket" style={{ marginRight: 8 }} />
                Đăng nhập hệ thống
              </>
            )}
          </button>

          <div
            style={{
              borderTop: '1px solid #e2e8f0',
              paddingTop: 14,
              display: 'flex',
              justifyContent: 'space-between',
              alignItems: 'center',
              fontSize: 12.5,
              color: '#64748b',
            }}
          >
            <span>Cần hỗ trợ? Liên hệ quản trị viên</span>
            <a
              href={`${appBase}/Page/admin_login.php`}
              style={{ color: '#0d8abc', fontWeight: 600, textDecoration: 'none' }}
            >
              <i className="fas fa-user-shield" style={{ marginRight: 4 }} />
              Quản trị viên
            </a>
          </div>
        </form>
      </div>
    </div>
  );
}
