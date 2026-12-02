import { lazy, Suspense, useEffect, useMemo, useState } from 'react';
import { FluentProvider, createDarkTheme, createLightTheme, type BrandVariants } from '@fluentui/react-components';
import { Navigate, Route, Routes } from 'react-router-dom';
import { AuthProvider, useAuth } from './auth/AuthContext';
import { AppShell } from './components/AppShell';
import { FullPageLoader } from './components/FullPageLoader';
import { ThemeContext } from './theme/ThemeContext';


const SimpleExpensesPage = lazy(() => import('./pages/SimpleFinancePages').then((module) => ({ default: module.SimpleExpensesPage })));
const CreateAccountPage = lazy(() => import('./pages/AuthPages').then((module) => ({ default: module.CreateAccountPage })));
const LoginPage = lazy(() => import('./pages/AuthPages').then((module) => ({ default: module.LoginPage })));
const PiggyBankPage = lazy(() => import('./pages/PiggyBankPage').then((module) => ({ default: module.PiggyBankPage })));
const IncomePage = lazy(() => import('./pages/IncomePage').then((module) => ({ default: module.IncomePage })));
const DashboardPage = lazy(() => import('./pages/DashboardPage').then((module) => ({ default: module.DashboardPage })));
const RecordsPage = lazy(() => import('./pages/RecordsPage').then((module) => ({ default: module.RecordsPage })));
const SettingsPage = lazy(() => import('./pages/SettingsPage').then((module) => ({ default: module.SettingsPage })));
const ReportsPage = lazy(() => import('./pages/ReportsPage').then((module) => ({ default: module.ReportsPage })));
const InterestCutPage = lazy(() => import('./pages/InterestCutPage').then((module) => ({ default: module.InterestCutPage })));


const brandRamp: BrandVariants = {
  10: '#073b83', 20: '#08499f', 30: '#0754c5', 40: '#0c67e9', 50: '#1c78f0', 60: '#3187f4',
  70: '#4896f6', 80: '#61a5f8', 90: '#7bb4f9', 100: '#95c2fa', 110: '#acd0fb',
  120: '#c0dcfc', 130: '#d2e7fd', 140: '#e1effe', 150: '#edf6ff', 160: '#f7fbff',
};

export default function App() {
  localStorage.removeItem('ghost-finance-hide-amounts');
  const [appearance, setAppearanceState] = useState<'light' | 'dark' | 'system'>(() => {
    const saved = localStorage.getItem('ghost-finance-appearance');
    return saved === 'light' || saved === 'dark' || saved === 'system' ? saved : 'light';
  });
  const [systemDark, setSystemDark] = useState(() => window.matchMedia('(prefers-color-scheme: dark)').matches);

  useEffect(() => {
    const media = window.matchMedia('(prefers-color-scheme: dark)');
    const listener = () => setSystemDark(media.matches);
    media.addEventListener('change', listener);
    return () => media.removeEventListener('change', listener);
  }, []);

  const isDark = appearance === 'dark' || (appearance === 'system' && systemDark);
  const theme = useMemo(() => {
    if (isDark) return createDarkTheme(brandRamp);

    return {
      ...createLightTheme(brandRamp),
      colorNeutralForeground1: '#102039',
      colorNeutralForeground1Static: '#102039',
      colorNeutralForeground2: '#526176',
      colorNeutralForeground3: '#65758a',
      colorNeutralForeground4: '#77869a',
      colorNeutralForegroundDisabled: '#98a4b4',
      colorNeutralBackground1: '#ffffff',
      colorNeutralBackground2: '#f7f9fc',
      colorNeutralBackground3: '#edf2f8',
      colorNeutralStroke1: '#d6e0ec',
      colorNeutralStroke2: '#e4ebf4',
      colorNeutralStrokeAccessible: '#75849a',
      colorBrandForegroundLink: '#0754c5',
      colorBrandForegroundLinkHover: '#08499f',
      colorBrandForegroundLinkPressed: '#073b83',
    };
  }, [isDark]);
  const setAppearance = (next: 'light' | 'dark' | 'system') => {
    setAppearanceState(next);
    localStorage.setItem('ghost-finance-appearance', next);
  };
  const themeValue = useMemo(() => ({ isDark, setAppearance }), [isDark]);

  useEffect(() => {
    document.documentElement.dataset.theme = isDark ? 'dark' : 'light';
    document.querySelector('meta[name="theme-color"]')?.setAttribute('content', isDark ? '#0e1e36' : '#ffffff');
  }, [isDark]);

  return <FluentProvider theme={theme} className="fluent-root">
    <ThemeContext.Provider value={themeValue}><AuthProvider><AuthRoutes /></AuthProvider></ThemeContext.Provider>
  </FluentProvider>;
}

function AuthRoutes() {
  const { user, ready, sessionRestoreFailed, retrySessionRestore } = useAuth();

  if (!ready) {
    return <FullPageLoader message="Cargando tu espacio de trabajo seguro…" />;
  }

  if (sessionRestoreFailed) {
    return (
      <FullPageLoader
        error="No se pudo verificar tu sesión guardada. Tu inicio de sesión no se ha borrado."
        onRetry={retrySessionRestore}
      />
    );
  }

  return <Suspense fallback={<FullPageLoader message="Cargando módulo…" />}><Routes>
    <Route path="/login" element={user ? <Navigate to="/" replace /> : <LoginPage />} />
    <Route path="/create-account" element={user ? <Navigate to="/" replace /> : <CreateAccountPage />} />
    <Route element={user ? <AppShell /> : <Navigate to="/login" replace />}>
      <Route path="/" element={<DashboardPage />} />
      <Route path="/chat" element={<Navigate to="/" replace />} />
      <Route path="/income" element={<IncomePage />} />
      <Route path="/expenses" element={<SimpleExpensesPage />} />
      <Route path="/transfers" element={<RecordsPage kind="transfers" />} />
      <Route path="/payments" element={<RecordsPage kind="commitments" />} />
      <Route path="/commitments" element={<Navigate to="/payments" replace />} />
      <Route path="/debts" element={<Navigate to="/payments" replace />} />
      <Route path="/calendar" element={<Navigate to="/payments?view=calendar" replace />} />
      <Route path="/transactions" element={<RecordsPage kind="transactions" />} />
      <Route path="/planning" element={<Navigate to="/" replace />} />
      <Route path="/piggy-bank" element={<PiggyBankPage />} />
      <Route path="/accounts" element={<RecordsPage kind="accounts" />} />
      <Route path="/reports" element={<ReportsPage />} />
      <Route path="/interests" element={<InterestCutPage />} />
      <Route path="/settings" element={<SettingsPage />} />
    </Route>
    <Route path="*" element={<Navigate to="/" replace />} />
  </Routes></Suspense>;
}
