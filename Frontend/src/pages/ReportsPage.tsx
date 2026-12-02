import { useQuery } from '@tanstack/react-query';
import {
  Area, AreaChart, CartesianGrid, ResponsiveContainer, Tooltip, XAxis, YAxis,
} from 'recharts';
import { Card, Caption1, Field, Input, Subtitle1 } from '@fluentui/react-components';
import { useState } from 'react';
import { api } from '../api';
import { ErrorState, LoadingState, EmptyState } from '../components/DataState';
import { FinanceTable } from '../components/FinanceTable';
import { financialAmountClass } from '../utils/money';

function formatMinorUnits(value: number): string {
  const absolute = Math.abs(value);
  const grouped = Math.floor(absolute / 100).toLocaleString('en-US');
  const cents = String(absolute % 100).padStart(2, '0');
  return `${value < 0 ? '−' : ''}RD$ ${grouped}.${cents}`;
}

export function ReportsPage() {
  const [year, setYear] = useState(new Date().getFullYear());
  const from = `${year}-01-01`;
  const to = `${year}-12-31`;
  const query = useQuery({ queryKey: ['cash-flow', from, to], queryFn: () => api.getCashFlowReport(from, to, 'month') });
  if (query.isPending) return <LoadingState />;
  if (query.isError) return <ErrorState onRetry={() => void query.refetch()} />;
  const data = query.data;
  return <>
    <div className="page-intro"><p>Consulta el flujo neto de caja anual y compara, mes a mes, las proyecciones con los resultados reales.</p><Field label="Año del informe"><Input type="number" min="2000" max="2100" value={String(year)} onChange={(event) => setYear(Number(event.target.value) || year)} /></Field></div>
    <section className="metric-grid report-metrics">
      {[['Proyección', data.totals.forecast], ['Real', data.totals.actual], ['Variación', data.totals.variance]].map(([label, amount]) => <Card className="metric-card" key={label}><Caption1>Flujo neto de caja · {label}</Caption1><div className={`metric-value ${financialAmountClass(amount, 'signed')}`}>{amount}</div><Caption1>{year} · DOP</Caption1></Card>)}
    </section>
    <Card className="content-card chart-card"><div className="section-title"><div><Subtitle1>Flujo neto de caja mensual</Subtitle1><Caption1>Ingresos menos compromisos y pagos de deudas</Caption1></div></div>
      {data.categories.every((category) => category.actual === 'RD$ 0.00' && category.forecast === 'RD$ 0.00') ?
        <EmptyState label={`No hay movimientos de flujo de caja en ${year}. Elige otro año o agrega registros.`} /> :
      <div className="chart-area"><ResponsiveContainer width="100%" height="100%"><AreaChart data={data.series} margin={{ top: 12, right: 12, left: 0, bottom: 0 }}>
        <defs><linearGradient id="actualFill" x1="0" y1="0" x2="0" y2="1"><stop offset="5%" stopColor="var(--chart-actual)" stopOpacity={0.22} /><stop offset="95%" stopColor="var(--chart-actual)" stopOpacity={0} /></linearGradient></defs>
        <CartesianGrid stroke="var(--border)" vertical={false} /><XAxis dataKey="month" axisLine={false} tickLine={false} tick={{ fill: 'var(--muted)' }} /><YAxis axisLine={false} tickLine={false} tick={{ fill: 'var(--muted)' }} tickFormatter={(value: number) => formatMinorUnits(value)} /><Tooltip formatter={(value) => formatMinorUnits(Number(value))} contentStyle={{ background: 'var(--tooltip-background)', border: '1px solid var(--tooltip-border)', borderRadius: 8, color: 'var(--color-text-primary)' }} />
        <Area type="monotone" dataKey="forecastMinor" name="Proyección" stroke="var(--chart-forecast)" fill="var(--chart-forecast)" fillOpacity={0.08} strokeWidth={2} isAnimationActive={false} />
        <Area type="monotone" dataKey="actualMinor" name="Real" stroke="var(--chart-actual)" fill="url(#actualFill)" strokeWidth={3} isAnimationActive={false} />
      </AreaChart></ResponsiveContainer></div>}
    </Card>
    <div className="section-title table-section-title"><div><Subtitle1>Flujo de caja por categoría</Subtitle1></div></div>
    <FinanceTable columns={['Categoría', 'Proyección', 'Real', 'Variación']} rows={data.categories.map((row) => ({ Categoría: row.category, Proyección: row.forecast, Real: row.actual, Variación: row.variance }))} />
  </>;
}
