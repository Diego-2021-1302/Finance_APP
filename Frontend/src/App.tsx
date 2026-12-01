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
  10: '#123d31', 20: '#17513f', 30: '#1b634b', 40: '#1d7456', 50: '#208461', 60: '#2b936d',
  70: '#3da17b', 80: '#54af8a', 90: '#6cbd9b', 100: '#87c9ab', 110: '#9ed4b9',
  120: '#b5dfc8', 130: '#cbe9d7', 140: '#ddf0e3', 150: '#edf7ef', 160: '#f7fbf7',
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
  const theme = useMemo(() => isDark ? createDarkTheme(brandRamp) : createLightTheme(brandRamp), [isDark]);
  const setAppearance = (next: 'light' | 'dark' | 'system') => {
    setAppearanceState(next);
    localStorage.setItem('ghost-finance-appearance', next);
  };
  const themeValue = useMemo(() => ({ isDark, setAppearance }), [isDark]);

  useEffect(() => {
    document.documentElement.dataset.theme = isDark ? 'dark' : 'light';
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
