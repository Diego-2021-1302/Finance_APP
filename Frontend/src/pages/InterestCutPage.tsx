import { useQuery } from '@tanstack/react-query';
import { Button, Card, Caption1, Field, Subtitle1 } from '@fluentui/react-components';
import { Cell, Pie, PieChart, ResponsiveContainer, Tooltip } from 'recharts';
import { useState } from 'react';
import { api } from '../api';
import { ErrorState, LoadingState } from '../components/DataState';
import { formatDate, formatDateRange } from '../utils/date';
import { financialAmountClass, formatMoney, minorToDecimal, sumDecimals } from '../utils/money';

const overdraftStatus = (status: string) => ({
  manual_recorded: 'Registrado manualmente',
  no_manual_charge: 'Sin cargo ingresado',
  not_applicable: 'No aplica',
}[status] ?? status);

const financingStatus = (status: string) => ({
  accruing: 'Interés activo sobre saldo financiado',
  grace_period: 'En periodo de gracia · sin interés financiado',
  paid: 'Saldo facturado cubierto',
  statement_unavailable: 'Falta saldo facturado o fecha de vencimiento',
  manual_only: 'Registro manual',
}[status] ?? status);

export function InterestCutPage() {
  const [selectedCutId, setSelectedCutId] = useState('');
  const query = useQuery({
    queryKey: ['interest-cut'],
    queryFn: api.getInterestCut,
    refetchOnMount: 'always',
    refetchInterval: 5 * 60 * 1000,
  });
  const history = useQuery({
    queryKey: ['interest-cuts'],
    queryFn: api.getInterestCutHistory,
    refetchOnMount: 'always',
  });

  if (query.isPending) return <LoadingState />;
  if (query.isError) return <ErrorState onRetry={() => void query.refetch()} />;

  const report = query.data;
  const cuts = history.data?.cuts ?? [];
  const selectedCut = cuts.find((cut) => cut.id === selectedCutId) ?? cuts[0];
  const selectedCutIndex = cuts.findIndex((cut) => cut.id === selectedCut?.id);
  const selectedCutLabel = selectedCut
    ? selectedCutIndex === 0
      ? `Actual · ${formatDate(selectedCut.calculated_through)}`
      : formatDateRange(selectedCut.starts_on, selectedCut.ends_on)
    : report.period.label;
  const cardInterestAndCharges = selectedCut
    ? sumDecimals([selectedCut.card_interest, selectedCut.card_charges ?? '0.00'])
    : null;
  const selectedTotalMinor = selectedCut
    ? sumDecimals([selectedCut.card_interest, selectedCut.card_charges ?? '0.00', selectedCut.account_interest, selectedCut.loan_interest])
    : null;
  const selectedTotal = selectedTotalMinor === null ? 0 : Number(minorToDecimal(selectedTotalMinor));
  const interestData = selectedCut ? [
    { name: 'Tarjetas', amount: cardInterestAndCharges === null ? 0 : Number(minorToDecimal(cardInterestAndCharges)), color: 'var(--chart-category-1)' },
    { name: 'Cuentas', amount: Number(selectedCut.account_interest), color: 'var(--chart-category-6)' },
    { name: 'Préstamos', amount: Number(selectedCut.loan_interest), color: 'var(--chart-category-4)' },
  ] : [];

  return <div className="interest-cut-page">
    <div className="page-intro">
      <Subtitle1>Intereses y cargos del corte</Subtitle1>
      <Caption1>{report.period.label} · {formatDateRange(report.period.starts_on, report.period.ends_on)}</Caption1>
      <Caption1>Acumulado calculado al {formatDate(report.period.calculated_through)} · {report.period.days_elapsed} día(s).</Caption1>
    </div>

    <Card className="content-card interest-cut-total-card">
      <div><Caption1>Total acumulado del corte</Caption1><strong className={financialAmountClass(report.summary.total, 'expense')}>{formatMoney(report.summary.total, 'DOP')}</strong></div>
      <Caption1>Tarjetas: cargos registrados desde el estado de cuenta. Préstamos: interés calculado.</Caption1>
    </Card>

    {report.items.length === 0 && <Card className="content-card"><Caption1>No hay tarjetas o préstamos con saldo pendiente en este corte.</Caption1></Card>}
    <Card className="content-card interest-cut-chart-card">
        <div className="interest-cut-chart-toolbar">
          <div className="interest-cut-section-heading"><Subtitle1>Intereses por tipo</Subtitle1><Caption1>{selectedCutLabel}</Caption1></div>
          {history.data && <Field label="Corte" className="interest-cut-select-field"><select value={selectedCut?.id ?? ''} onChange={(event) => setSelectedCutId(event.target.value)}>
            {cuts.map((cut, index) => <option key={cut.id} value={cut.id}>{index === 0 ? `Actual · ${formatDate(cut.calculated_through)}` : formatDateRange(cut.starts_on, cut.ends_on)}</option>)}
          </select></Field>}
        </div>
        <Caption1>Tarjetas incluye intereses y otros cargos registrados; Cuentas suma gastos de categoría “Intereses”.</Caption1>
        {history.isPending ? <div className="interest-cut-chart-empty"><Caption1>Cargando cortes de intereses…</Caption1></div>
          : history.isError ? <div className="interest-cut-chart-empty"><Caption1>No se pudo cargar el historial de cortes.</Caption1><Button appearance="subtle" onClick={() => void history.refetch()}>Reintentar</Button></div>
            : selectedTotal <= 0 ? <div className="interest-cut-chart-empty"><Caption1>No hay cargos identificados como intereses en este corte.</Caption1></div>
              : <div className="interest-cut-pie-layout">
                <div className="interest-cut-pie">
                  <ResponsiveContainer width="100%" height="100%">
                    <PieChart>
                      <Pie data={interestData} dataKey="amount" nameKey="name" innerRadius="58%" outerRadius="84%" paddingAngle={2} stroke="none" isAnimationActive={false}>
                        {interestData.map((entry) => <Cell key={entry.name} fill={entry.color} />)}
                      </Pie>
                      <Tooltip
                        formatter={(value, name) => [formatMoney(String(value ?? 0), 'DOP'), String(name ?? '')]}
                        contentStyle={{ background: 'var(--tooltip-background)', border: '1px solid var(--tooltip-border)', borderRadius: 8, color: 'var(--color-text-primary)' }}
                      />
                    </PieChart>
                  </ResponsiveContainer>
                  <div className="interest-cut-pie-center"><Caption1>Intereses y cargos</Caption1><strong className={financialAmountClass(selectedTotalMinor === null ? null : minorToDecimal(selectedTotalMinor), 'expense')}>{formatMoney(selectedTotalMinor === null ? null : minorToDecimal(selectedTotalMinor), 'DOP')}</strong></div>
                </div>
                <div className="interest-cut-pie-legend">
                  {interestData.map((entry) => <div className="interest-cut-pie-row" key={entry.name}>
                    <span className="interest-cut-pie-swatch" style={{ background: entry.color }} />
                    <strong>{entry.name}</strong>
                    <span>{selectedTotal > 0 ? Math.round((entry.amount / selectedTotal) * 100) : 0}%</span>
                    <strong className={financialAmountClass(entry.amount, 'expense')}>{formatMoney(String(entry.amount), 'DOP')}</strong>
                  </div>)}
                </div>
              </div>}
    </Card>

    {report.items.length > 0 && <section className="interest-cut-details">
        <div className="interest-cut-section-heading"><div><Subtitle1>Detalle por producto</Subtitle1></div><div><Caption1>El cálculo se actualiza al consultar y no modifica el saldo de la deuda.</Caption1></div></div>
        {report.items.map((item) => <Card className="content-card interest-cut-item" key={item.id}>
          <div className="interest-cut-item-heading">
            <div><Subtitle1>{item.name}</Subtitle1><Caption1>{item.kind_label} · saldo {formatMoney(item.balance, 'DOP')}</Caption1></div>
              <strong className={financialAmountClass(item.total, 'expense')}>{formatMoney(item.total, 'DOP')}</strong>
          </div>
          <div className="interest-cut-breakdown">
            <div>
              <Caption1>{item.financing_interest_label}</Caption1>
              <strong className={financialAmountClass(item.financing_interest, 'expense')}>{formatMoney(item.financing_interest, 'DOP')}</strong>
              {item.kind === 'credit_card' ? <>
                <Caption1>{item.financing_interest_detail}</Caption1>
                <Caption1>Otros cargos registrados: <span className={financialAmountClass(item.card_other_charges, 'expense')}>{formatMoney(item.card_other_charges, 'DOP')}</span></Caption1>
              </> : <>
                <Caption1>{item.rate_missing ? 'Tasa anual no registrada; no se estima este interés.' : `${item.annual_rate}% anual · ${item.rate_source}`}</Caption1>
                <Caption1>Saldo pendiente: <span className={financialAmountClass(item.financed_balance, 'debt')}>{formatMoney(item.financed_balance, 'DOP')}</span> · {financingStatus(item.financing_status)}</Caption1>
                <Caption1>{item.financing_interest_detail} Tasa diaria: {item.daily_interest_rate}%.</Caption1>
                {item.balance_source === 'current_balance' && <Caption1>Calculado con el saldo actual; no hubo movimientos en este corte.</Caption1>}
                {item.balance_source === 'current_balance_and_period_movements' && <Caption1>Saldo actual reconstruido con los movimientos y pagos de este corte.</Caption1>}
              </>}
            </div>
            {item.kind === 'credit_card' && <div>
              <Caption1>Cargo por sobregiro · {overdraftStatus(item.overdraft_charge_status)}</Caption1>
              <strong className={financialAmountClass(item.overdraft_cut_charge, 'expense')}>{formatMoney(item.overdraft_cut_charge, 'DOP')}</strong>
              <Caption1>{item.overdraft_charge_detail}</Caption1>
            </div>}
          </div>
        </Card>)}
    </section>}
  </div>;
}