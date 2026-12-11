import { useState } from 'react';
import { Link, useLocation, useNavigate } from 'react-router-dom';
import { FiCalendar, FiCpu, FiLock, FiMail, FiMessageSquare, FiMoon, FiSun } from 'react-icons/fi';
import Logo from '../components/Logo';
import AuthDecorations from '../components/AuthDecorations';
import { useAuth } from '../context/AuthContext';
import { useTheme } from '../context/ThemeContext';
import { getAuthErrorMessage } from '../utils/authError';

export default function Login() {
  const { login } = useAuth();
  const { theme, toggleTheme } = useTheme();
  const navigate = useNavigate();
  const location = useLocation();
  const [form, setForm] = useState({ email: '', password: '' });
  const [errors, setErrors] = useState({});
  const [loading, setLoading] = useState(false);

  const handleChange = (e) => {
    setForm({ ...form, [e.target.name]: e.target.value });
    setErrors({ ...errors, [e.target.name]: null });
  };

  const handleSubmit = async (e) => {
    e.preventDefault();
    setLoading(true);
    setErrors({});

    try {
      await login(form);
      navigate('/dashboard');
    } catch (err) {
      const apiErrors = err.response?.data?.errors;
      if (apiErrors) {
        const mapped = {};
        Object.keys(apiErrors).forEach((key) => {
          mapped[key] = apiErrors[key][0];
        });
        setErrors(mapped);
      } else {
        setErrors({ general: getAuthErrorMessage(err, 'login') });
      }
    } finally {
      setLoading(false);
    }
  };

  return (
    <div className="auth-stage min-h-screen flex items-center justify-center p-4 sm:p-6">
      <AuthDecorations />
      {/* Theme Toggle in Corner */}
      <button
        type="button"
        onClick={toggleTheme}
        className="fixed top-4 right-4 btn btn-ghost btn-icon w-9 h-9 rounded-xl z-20"
        aria-label="Toggle theme"
      >
        {theme === 'dark' ? <FiSun size={18} /> : <FiMoon size={18} />}
      </button>

      {/* Main Container */}
      <div className="auth-card w-full max-w-5xl grid md:grid-cols-2 rounded-[28px] overflow-hidden animate-fade-in">
        {/* Left Brand Panel (Desktop) */}
        <div className="auth-brand-panel hidden md:flex flex-col justify-between p-10 lg:p-12">
          <div>
            <Logo size="lg" variant={theme === 'dark' ? 'dark' : 'light'} />
            <div className="mt-12 space-y-4">
              <div className="auth-pill"><span aria-hidden="true">◎</span> WORKSPACE PRIORITY</div>
              <h2 className="auth-headline text-3xl font-extrabold tracking-tight leading-snug">
                Focus on what<br /><span>matters most.</span>
              </h2>
              <p className="auth-description text-sm leading-relaxed">
                Experience explainable, multi-factor contextual ranking designed to resolve task ambiguity and workload overload.
              </p>
            </div>
          </div>

          <div className="space-y-3 text-xs auth-features">
            <div className="auth-feature-row flex items-center gap-2">
              <span className="auth-feature-icon auth-feature-icon-blue"><FiCpu size={15} /></span>
              <span>Deterministic mathematical scoring</span>
            </div>
            <div className="auth-feature-row flex items-center gap-2">
              <span className="auth-feature-icon auth-feature-icon-purple"><FiCalendar size={15} /></span>
              <span>Automated calendar context derivation</span>
            </div>
            <div className="auth-feature-row flex items-center gap-2">
              <span className="auth-feature-icon auth-feature-icon-indigo"><FiMessageSquare size={15} /></span>
              <span>Explainable AI natural justifications</span>
            </div>
          </div>
        </div>

        {/* Right Form Panel */}
        <div className="auth-form-panel p-8 sm:p-10 lg:p-14 flex flex-col justify-center">
          <div className="mb-6 md:hidden">
            <Logo size="md" variant={theme === 'dark' ? 'dark' : 'light'} className="mb-2" />
          </div>

          <div className="mb-7">
            <h1 className="auth-form-heading text-3xl font-bold tracking-tight text-[var(--app-text)]">
              Welcome Back
            </h1>
            <p className="text-xs sm:text-sm text-[var(--app-text-secondary)] mt-1">
              Enter your credentials to access your prioritized workspace
            </p>
          </div>

          <form onSubmit={handleSubmit} className="space-y-4">
            {location.state?.verified && (
              <p role="status" className="rounded-xl border border-emerald-500/20 bg-emerald-500/10 p-3 text-xs font-medium text-emerald-700 dark:text-emerald-300">
                {location.state.message || 'Email verified. You can now sign in.'}
              </p>
            )}
            {errors.general && (
              <div className="p-3 rounded-xl bg-red-500/10 border border-red-500/20 text-[#EF4444] text-xs font-medium leading-relaxed">
                {errors.general}
              </div>
            )}

            <div className="space-y-1.5">
              <label className="label text-xs font-semibold" htmlFor="email">
                Email Address
              </label>
              <div className="leading-icon-field">
                <FiMail
                  className="input-leading-icon"
                  size={15}
                />
                <input
                  id="email"
                  type="email"
                  name="email"
                  value={form.email}
                  onChange={handleChange}
                  className="input input-with-leading-icon text-xs sm:text-sm"
                  placeholder="name@organization.com"
                  required
                />
              </div>
              {errors.email && <p className="form-error text-xs">{errors.email}</p>}
            </div>

            <div className="space-y-1.5">
              <div className="flex items-center justify-between">
                <label className="label text-xs font-semibold" htmlFor="password">
                  Password
                </label>
                <Link to="/forgot-password" className="text-xs auth-link hover:underline">Forgot password?</Link>
              </div>
              <div className="leading-icon-field">
                <FiLock
                  className="input-leading-icon"
                  size={15}
                />
                <input
                  id="password"
                  type="password"
                  name="password"
                  value={form.password}
                  onChange={handleChange}
                  className="input input-with-leading-icon text-xs sm:text-sm"
                  placeholder="••••••••"
                  required
                />
              </div>
              {errors.password && <p className="form-error text-xs">{errors.password}</p>}
            </div>

            <button
              type="submit"
              disabled={loading}
              className="btn btn-primary auth-submit w-full py-3 text-xs sm:text-sm font-semibold shadow-sm mt-2"
            >
              {loading ? 'Authenticating...' : 'Sign In to Workspace'}
            </button>

            <div className="pt-4 border-t border-[var(--app-border)] text-center text-xs text-[var(--app-text-secondary)]">
              Don&apos;t have an account?{' '}
              <Link to="/register" className="auth-link hover:underline font-bold">
                Create Account
              </Link>
            </div>
            <p className="text-center text-xs text-[var(--app-text-secondary)]">
              Recently registered?{' '}
              <Link to="/verify-email" className="auth-link hover:underline font-bold">Verify your email</Link>
            </p>
          </form>
        </div>
      </div>
    </div>
  );
}
