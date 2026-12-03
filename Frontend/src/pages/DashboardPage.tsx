import { useMutation, useQuery, useQueryClient } from '@tanstack/react-query';
import { Button, Card, Caption1, Field, Input, MessageBar, MessageBarBody, Subtitle1 } from '@fluentui/react-components';
import { Bar, CartesianGrid, Cell, ComposedChart, Line, Pie, PieChart, ReferenceLine, ResponsiveContainer, Tooltip, XAxis, YAxis } from 'recharts';
import { useState, type FormEvent } from 'react';
import { api } from '../api';
import { financialQueryKeys } from '../api/queryKeys';
import { createUuid } from '../api/uuid';
import { ErrorState, LoadingState } from '../components/DataState';
import type { DebtRecord, FinancialPlan } from '../types';
import { formatDate, formatDateRange } from '../utils/date';
import { financialAmountClass, formatMoney, minorToDecimal, sumDecimals } from '../utils/money';
import { getPayPeriod } from '../utils/payPeriod';
import { getPayCutHistory } from '../utils/payCuts';

function localDateInputValue(): string {
  const date = new Date();
  return `${date.getFullYear()}-${String(date.getMonth() + 1).padStart(2, '0')}-${String(date.getDate()).padStart(2, '0')}`;
}

type DashboardPaymentMode = 'total' | 'statement' | 'minimum' | 'custom' | 'scheduled' | 'custom_installment';

const obligationTypeLabels: Record<string, string> = {
  credit_card: 'Tarjeta de crédito',
  loan: 'Préstamo',
  utility: 'Servicio / factura',
  subscription: 'Suscripción',
  insurance: 'Seguro',
  rent: 'Alquiler',
  other: 'Otra deuda',
};

function amountInputValue(value?: string | null): string {
  return value?.replace(/[^\d.]/g, '') ?? '';
}

const expenseChartColors = [
  'var(--chart-category-1)', 'var(--chart-category-2)', 'var(--chart-category-3)', 'var(--chart-category-4)',
  'var(--chart-category-5)', 'var(--chart-category-6)', 'var(--chart-category-7)', 'var(--chart-category-8)',
];

export function DashboardPage() {
  const queryClient = useQueryClient();
  const [payingObligationId, setPayingObligationId] = useState<string | null>(null);
  const [selectedDebtCut, setSelectedDebtCut] = useState('current');
  const [selectedExpenseCutId, setSelectedExpenseCutId] = useState('');
  const [selectedInterestCutId, setSelectedInterestCutId] = useState('');
  const [paymentModes, setPaymentModes] = useState<Record<string, DashboardPaymentMode>>({});
  const [paymentAmounts, setPaymentAmounts] = useState<Record<string, string>>({});
  const [paymentError, setPaymentError] = useState('');
  const settings = useQuery({ queryKey: ['settings'], queryFn: api.getSettings });
  const payPeriod = getPayPeriod(settings.data?.payFrequency);
  const currentDate = localDateInputValue();
  const expenseCuts = getPayCutHistory(settings.data?.payFrequency, settings.data?.weekStarts, currentDate);
  const selectedExpenseCut = expenseCuts.find((cut) => cut.id === selectedExpenseCutId) ?? expenseCuts[0];
  const expenseSummary = useQuery({
    queryKey: ['expense-category-summary', selectedExpenseCut?.from, selectedExpenseCut?.to],
    queryFn: () => api.getExpenseCategorySummary(selectedExpenseCut!.from, selectedExpenseCut!.to),
    enabled: settings.isSuccess && Boolean(selectedExpenseCut),
  });
  const interestCutHistory = useQuery({
    queryKey: ['interest-cuts'],
    queryFn: api.getInterestCutHistory,
  });
  const debtPayPeriodHistory = useQuery({
    queryKey: ['dashboard', 'debt-pay-period-history', settings.data?.payFrequency],
    queryFn: api.getDebtPayPeriodHistory,
    enabled: settings.isSuccess,
  });
  const horizonDays = payPeriod.days;
  const plan = useQuery({
    queryKey: financialQueryKeys.financialPlan(horizonDays),
    queryFn: () => api.getFinancialPlan(horizonDays),
    enabled: settings.isSuccess,
  });
  const accounts = useQuery({
    queryKey: ['accounts'],
    queryFn: api.listAccounts,
    enabled: payingObligationId !== null,
  });
  const debts = useQuery({
    queryKey: ['debts'],
    queryFn: api.listDebts,
    enabled: payingObligationId !== null,
  });
  const pay = useMutation({
    mutationFn: ({ obligation, input }: {
      obligation: FinancialPlan['obligations'][number];
      input: { amount: string; account_id: string; paid_at: string; idempotency_key: string; payment_type?: 'total' | 'statement' | 'minimum' | 'custom'; custom_installment?: boolean };
    }) => {
      if (obligation.commitment_id !== null && obligation.occurrence_id !== null) {
        return api.recordCommitmentPayment(String(obligation.commitment_id), String(obligation.occurrence_id), {
          amount: input.amount,
          account_id: input.account_id,
          paid_at: input.paid_at,
          idempotency_key: input.idempotency_key,
          custom_installment: input.custom_installment,
        }).then(() => undefined);
      }
      if (obligation.debt_id !== null) {
        return api.recordDebtPayment(String(obligation.debt_id), { ...input, payment_type: 'custom' }).then(() => undefined);
      }
      throw new Error('No se pudo identificar la deuda o el pago que deseas registrar.');
    },
    onSuccess: async () => {
      setPayingObligationId(null);
      setPaymentError('');
      setPaymentAmounts({});
      await queryClient.invalidateQueries();
    },
    onError: (cause) => setPaymentError(cause.message),
  });

  if (settings.isPending || plan.isPending) return <LoadingState />;
  if (plan.isError) return <ErrorState onRetry={() => void plan.refetch()} />;
  const data = plan.data;
  const nextPayments = [...data.obligations].sort((first, second) => first.due_date.localeCompare(second.due_date));
  const pendingTotalMinor = sumDecimals(nextPayments.map((obligation) => obligation.amount_pending ?? obligation.amount_due));
  const pendingTotal = pendingTotalMinor === null ? null : minorToDecimal(pendingTotalMinor);
  const debtPayPeriods = (debtPayPeriodHistory.data?.periods ?? []).map((period) => ({
    ...period,
    label: formatDate(period.date),
    total: Number(period.total_debt),
    changeAmount: Number(period.change),
  }));
  const lastDebtPayPeriod = debtPayPeriods[debtPayPeriods.length - 1];
  const historicalDebtCuts = debtPayPeriods.filter((period) => period.date !== debtPayPeriodHistory.data?.current_balance.date);
  const selectedDebtPeriod = selectedDebtCut === 'current'
    ? debtPayPeriodHistory.data?.current_balance
    : historicalDebtCuts.find((period) => period.date === selectedDebtCut) ?? debtPayPeriodHistory.data?.current_balance;
  const selectedDebtTotalMinor = selectedDebtPeriod
    ? sumDecimals([selectedDebtPeriod.card_debt, selectedDebtPeriod.loan_debt])
    : null;
  const selectedDebtTotal = selectedDebtTotalMinor === null ? null : minorToDecimal(selectedDebtTotalMinor);
  const incomplete = data.data_completeness?.status === 'incomplete';
  const expenseCategories = (expenseSummary.data?.categories ?? []).map((category, index) => ({
    ...category,
    amount: Number(category.total),
    color: expenseChartColors[index % expenseChartColors.length],
    percentage: Number(expenseSummary.data?.total) > 0
      ? Math.round((Number(category.total) / Number(expenseSummary.data?.total)) * 100)
      : 0,
  }));
  const interestCuts = interestCutHistory.data?.cuts ?? [];
  const selectedInterestCut = interestCuts.find((cut) => cut.id === selectedInterestCutId) ?? interestCuts[0];
  const selectedInterestCutIndex = interestCuts.findIndex((cut) => cut.id === selectedInterestCut?.id);
  const interestCutLabel = selectedInterestCut
    ? selectedInterestCutIndex === 0
      ? `Actual · ${formatDate(selectedInterestCut.calculated_through)}`
      : formatDateRange(selectedInterestCut.starts_on, selectedInterestCut.ends_on)
    : 'Corte actual';
  const cardInterestAndCharges = selectedInterestCut
    ? sumDecimals([selectedInterestCut.card_interest, selectedInterestCut.card_charges ?? '0.00'])
    : null;
  const selectedInterestTotalMinor = selectedInterestCut
    ? sumDecimals([selectedInterestCut.card_interest, selectedInterestCut.card_charges ?? '0.00', selectedInterestCut.account_interest, selectedInterestCut.loan_interest])
    : null;
  const selectedInterestTotal = selectedInterestTotalMinor === null ? 0 : Number(minorToDecimal(selectedInterestTotalMinor));
  const interestChartData = selectedInterestCut ? [
    { name: 'Tarjetas', amount: cardInterestAndCharges === null ? 0 : Number(minorToDecimal(cardInterestAndCharges)), color: 'var(--chart-category-1)' },
    { name: 'Cuentas', amount: Number(selectedInterestCut.account_interest), color: 'var(--chart-category-6)' },
    { name: 'Préstamos', amount: Number(selectedInterestCut.loan_interest), color: 'var(--chart-category-4)' },
  ] : [];
  const periodLabel = formatDate(new Date());

  return (
    <div className="dashboard-modern">
      <div className="dashboard-heading">
        <div><Subtitle1>Resumen financiero</Subtitle1><Caption1>{periodLabel}</Caption1></div>
        <span className="dashboard-horizon">{payPeriod.pendingLabel.replace('Pendiente ', '')}</span>
      </div>

      {incomplete && <Card className="warning-inline"><strong>Completa tus próximos pagos</strong><Caption1>{(data.data_completeness?.missing_information ?? []).join('. ')}</Caption1></Card>}

      <Card className="money-primary-card">
          <div className="money-primary-header"><Caption1>{incomplete ? 'Dinero libre estimado' : 'Dinero disponible'}</Caption1><span className="status-dot">Estimado</span></div>
          <div className={`money-primary-value ${financialAmountClass(data.free_after_plan, 'available')}`}>{formatMoney(data.free_after_plan, 'DOP')}</div>
          <div className="money-primary-caption">Puedes utilizarlo sin afectar los pagos proyectados.</div>
          <div className="money-primary-grid">
            <div className="money-primary-balance"><Caption1>Saldo real</Caption1><strong className={financialAmountClass(data.account_balance, 'available')}>{formatMoney(data.account_balance, 'DOP')}</strong></div>
            <div className="money-primary-expenses"><Caption1>Gastos pendientes</Caption1><strong className={financialAmountClass(pendingTotal, 'obligation')}>{formatMoney(pendingTotal, 'DOP')}</strong></div>
            <div className="money-primary-remaining"><Caption1>Restante previsto</Caption1><strong className={financialAmountClass(data.projection.ending_balance, 'signed')}>{formatMoney(data.projection.ending_balance, 'DOP')}</strong></div>
          </div>
      </Card>

      <Card className="content-card expense-overview-card">
        <div className="interest-cut-chart-toolbar expense-overview-heading">
          <div className="expense-overview-title"><Subtitle1>Gastos por tipo</Subtitle1><Caption1>{selectedExpenseCut?.label ?? 'Corte actual'}</Caption1></div>
          <Field label="Corte" className="interest-cut-select-field"><select value={selectedExpenseCut?.id ?? ''} onChange={(event) => setSelectedExpenseCutId(event.target.value)}>
            {expenseCuts.map((cut) => <option key={cut.id} value={cut.id}>{cut.label}</option>)}
          </select></Field>
        </div>
        {expenseSummary.isPending ? <div className="expense-overview-empty"><Caption1>Cargando gastos…</Caption1></div>
          : expenseSummary.isError ? <div className="expense-overview-empty"><Caption1>No se pudo cargar el resumen de gastos.</Caption1><Button appearance="subtle" onClick={() => void expenseSummary.refetch()}>Reintentar</Button></div>
            : expenseCategories.length === 0 ? <div className="expense-overview-empty"><Caption1>No hay gastos registrados este mes.</Caption1></div>
              : <div className="expense-category-layout">
                <div className="expense-category-chart">
                  <ResponsiveContainer width="100%" height="100%">
                    <PieChart>
                      <Pie data={expenseCategories} dataKey="amount" nameKey="category" innerRadius="58%" outerRadius="84%" paddingAngle={2} stroke="none" isAnimationActive={false}>
                        {expenseCategories.map((category) => <Cell key={category.category} fill={category.color} />)}
                      </Pie>
                      <Tooltip
                        formatter={(value, name) => [formatMoney(String(value ?? 0), 'DOP'), String(name ?? '')]}
                        contentStyle={{ background: 'var(--tooltip-background)', border: '1px solid var(--tooltip-border)', borderRadius: 8, color: 'var(--color-text-primary)' }}
                      />
                    </PieChart>
                  </ResponsiveContainer>
                  <div className="expense-category-center"><Caption1>Total</Caption1><strong className={financialAmountClass(expenseSummary.data?.total, 'expense')}>{formatMoney(expenseSummary.data?.total, 'DOP')}</strong></div>
                </div>
                <div className="expense-category-list">
                  {expenseCategories.map((category) => <div className="expense-category-row" key={category.category}>
                    <span className="expense-category-swatch" style={{ background: category.color }} />
                    <div className="expense-category-name"><strong>{category.category}</strong><Caption1>{category.count} {category.count === 1 ? 'gasto' : 'gastos'}</Caption1></div>
                    <span className="expense-category-percent">{category.percentage}%</span>
                    <strong className={`expense-category-amount ${financialAmountClass(category.total, 'expense')}`}>{formatMoney(category.total, 'DOP')}</strong>
                  </div>)}
                </div>
              </div>}
      </Card>

      <Card className="content-card interest-cut-chart-card">
        <div className="interest-cut-chart-toolbar">
          <div className="interest-cut-section-heading"><Subtitle1>Intereses por tipo</Subtitle1><Caption1>{interestCutLabel}</Caption1></div>
          {interestCutHistory.data && <Field label="Corte" className="interest-cut-select-field">
            <select value={selectedInterestCut?.id ?? ''} onChange={(event) => setSelectedInterestCutId(event.target.value)}>
              {interestCuts.map((cut, index) => <option key={cut.id} value={cut.id}>{index === 0 ? `Actual · ${formatDate(cut.calculated_through)}` : formatDateRange(cut.starts_on, cut.ends_on)}</option>)}
            </select>
          </Field>}
        </div>
        <Caption1>Tarjetas incluye intereses y otros cargos registrados; Cuentas suma gastos de categoría “Intereses”.</Caption1>
        {interestCutHistory.isPending ? <div className="interest-cut-chart-empty"><Caption1>Cargando cortes de intereses…</Caption1></div>
          : interestCutHistory.isError ? <div className="interest-cut-chart-empty"><Caption1>No se pudo cargar el resumen de intereses.</Caption1><Button appearance="subtle" onClick={() => void interestCutHistory.refetch()}>Reintentar</Button></div>
            : selectedInterestTotal <= 0 ? <div className="interest-cut-chart-empty"><Caption1>No hay cargos identificados como intereses en este corte.</Caption1></div>
              : <div className="interest-cut-pie-layout">
                <div className="interest-cut-pie">
                  <ResponsiveContainer width="100%" height="100%">
                    <PieChart>
                      <Pie data={interestChartData} dataKey="amount" nameKey="name" innerRadius="58%" outerRadius="84%" paddingAngle={2} stroke="none" isAnimationActive={false}>
                        {interestChartData.map((entry) => <Cell key={entry.name} fill={entry.color} />)}
                      </Pie>
                      <Tooltip
                        formatter={(value, name) => [formatMoney(String(value ?? 0), 'DOP'), String(name ?? '')]}
                        contentStyle={{ background: 'var(--tooltip-background)', border: '1px solid var(--tooltip-border)', borderRadius: 8, color: 'var(--color-text-primary)' }}
                      />
                    </PieChart>
                  </ResponsiveContainer>
                  <div className="interest-cut-pie-center"><Caption1>Intereses y cargos</Caption1><strong className={financialAmountClass(selectedInterestTotalMinor === null ? null : minorToDecimal(selectedInterestTotalMinor), 'expense')}>{formatMoney(selectedInterestTotalMinor === null ? null : minorToDecimal(selectedInterestTotalMinor), 'DOP')}</strong></div>
                </div>
                <div className="interest-cut-pie-legend">
                  {interestChartData.map((entry) => <div className="interest-cut-pie-row" key={entry.name}>
                    <span className="interest-cut-pie-swatch" style={{ background: entry.color }} />
                    <strong>{entry.name}</strong>
                    <span>{selectedInterestTotal > 0 ? Math.round((entry.amount / selectedInterestTotal) * 100) : 0}%</span>
                    <strong className={financialAmountClass(entry.amount, 'expense')}>{formatMoney(String(entry.amount), 'DOP')}</strong>
                  </div>)}
                </div>
              </div>}
      </Card>

      <Card className="content-card">
        <div className="section-title">
          <div>
            <Subtitle1>Resumen de deuda</Subtitle1>
            <Caption1>{debtPayPeriodHistory.data ? `${debtPayPeriodHistory.data.frequency_label} · ciclos de ${debtPayPeriodHistory.data.interval_days} días · últimos 8 ciclos` : 'Según la frecuencia de cobro configurada'}</Caption1>
          </div>
          {debtPayPeriodHistory.data && <Field label="Corte" className="debt-cut-field">
            <select
              value={historicalDebtCuts.some((period) => period.date === selectedDebtCut) ? selectedDebtCut : 'current'}
              onChange={(event) => setSelectedDebtCut(event.target.value)}
            >
              <option value="current">Actual · {formatDate(debtPayPeriodHistory.data.current_balance.date)}</option>
              {historicalDebtCuts.slice().reverse().map((period) => <option key={period.date} value={period.date}>{formatDate(period.date)}</option>)}
            </select>
          </Field>}
          {lastDebtPayPeriod && <div style={{ textAlign: 'right' }}>
            <Caption1>{lastDebtPayPeriod.changeAmount > 0 ? 'Subió en el último ciclo' : lastDebtPayPeriod.changeAmount < 0 ? 'Bajó en el último ciclo' : 'Sin cambio en el último ciclo'}</Caption1>
            <strong className={lastDebtPayPeriod.changeAmount > 0 ? 'financial-negative' : 'financial-positive'}>{formatMoney(String(Math.abs(lastDebtPayPeriod.changeAmount)), 'DOP')}</strong>
          </div>}
        </div>
        {selectedDebtPeriod && <div className="debt-cut-summary">
          <div><Caption1>Saldo utilizado en tarjetas</Caption1><strong className={financialAmountClass(selectedDebtPeriod.card_debt, 'debt')}>{formatMoney(selectedDebtPeriod.card_debt, 'DOP')}</strong></div>
          <div><Caption1>Saldo pendiente en préstamos</Caption1><strong className={financialAmountClass(selectedDebtPeriod.loan_debt, 'debt')}>{formatMoney(selectedDebtPeriod.loan_debt, 'DOP')}</strong></div>
          <div className="debt-cut-combined"><Caption1>Total tarjetas + préstamos</Caption1><strong className={financialAmountClass(selectedDebtTotal, 'debt')}>{formatMoney(selectedDebtTotal, 'DOP')}</strong></div>
        </div>}
        <Caption1>Las barras muestran el total registrado en Pagos; la línea indica cuánto varió por ciclo. Los periodos son móviles.</Caption1>
        {debtPayPeriodHistory.isPending ? <div style={{ height: 300, display: 'grid', placeItems: 'center' }}><Caption1>Cargando historial de deuda…</Caption1></div>
          : debtPayPeriodHistory.isError ? <div style={{ padding: '24px 0' }}><Caption1>No se pudo cargar el historial de deuda.</Caption1><Button appearance="subtle" onClick={() => void debtPayPeriodHistory.refetch()}>Reintentar</Button></div>
          : debtPayPeriods.length === 0 ? <div style={{ padding: '24px 0' }}><Caption1>{debtPayPeriodHistory.data?.has_debts ? 'Aún no hay un ciclo completo de movimientos para comparar.' : 'No hay deudas registradas para mostrar.'}</Caption1></div>
            : <div style={{ height: 300, marginTop: '12px' }}>
              <ResponsiveContainer width="100%" height="100%">
                <ComposedChart data={debtPayPeriods} margin={{ top: 12, right: 12, left: 8, bottom: 4 }}>
                  <CartesianGrid strokeDasharray="3 3" stroke="var(--border-subtle)" />
                  <XAxis dataKey="label" tick={{ fill: 'var(--text)', fontSize: 11 }} />
                  <YAxis yAxisId="balance" tickFormatter={(value) => `RD$ ${new Intl.NumberFormat('es-DO', { notation: 'compact', maximumFractionDigits: 1 }).format(Number(value))}`} tick={{ fill: 'var(--text)', fontSize: 10 }} />
                  <YAxis yAxisId="change" orientation="right" tickFormatter={(value) => `RD$ ${new Intl.NumberFormat('es-DO', { notation: 'compact', maximumFractionDigits: 1 }).format(Number(value))}`} tick={{ fill: 'var(--text)', fontSize: 10 }} />
                  <Tooltip
                    labelFormatter={(label) => String(label)}
                    formatter={(value, name) => [formatMoney(String(value ?? 0), 'DOP'), String(name ?? '')]}
                    contentStyle={{ background: 'var(--tooltip-background)', border: '1px solid var(--tooltip-border)', borderRadius: 8, color: 'var(--color-text-primary)' }}
                  />
                  <ReferenceLine yAxisId="change" y={0} stroke="var(--text-muted)" />
                  <Bar yAxisId="balance" dataKey="total" name="Deuda total al cierre" maxBarSize={28} radius={[4, 4, 0, 0]} isAnimationActive={false}>
                    {debtPayPeriods.map((period) => <Cell key={period.date} fill={period.changeAmount > 0 ? 'var(--chart-increase)' : period.changeAmount < 0 ? 'var(--chart-decrease)' : 'var(--chart-primary)'} />)}
                  </Bar>
                  <Line yAxisId="change" type="monotone" dataKey="changeAmount" name="Variación del ciclo" stroke="var(--color-warning)" strokeWidth={2} dot={{ r: 3 }} isAnimationActive={false} />
                </ComposedChart>
              </ResponsiveContainer>
            </div>}
      </Card>

      <section className="dashboard-bottom-grid">
        <Card className="payments-card">
          <div className="section-title">
            <div><Subtitle1>Próximos pagos</Subtitle1><Caption1>Todos los pendientes de tu periodo {payPeriod.label.toLowerCase()} · ordenados por vencimiento</Caption1></div>
            <div style={{ textAlign: 'right' }}><Caption1>Total pendiente</Caption1><strong className={`payment-amount ${financialAmountClass(pendingTotal, 'obligation')}`}>{formatMoney(pendingTotal, 'DOP')}</strong></div>
          </div>
          {paymentError && <MessageBar intent="error"><MessageBarBody>{paymentError}</MessageBarBody></MessageBar>}
          {nextPayments.length === 0 ? <div className="dashboard-empty-action"><Caption1>No hay pagos pendientes en tu periodo de cobro.</Caption1><Button appearance="secondary" as="a" href="/payments">Administrar pagos</Button></div> : <div className="dashboard-payment-list">
            {nextPayments.map((payment) => {
              const obligationId = payment.id ?? `${payment.commitment_id ?? payment.debt_id}-${payment.due_date}`;
              const amount = payment.amount_pending ?? payment.amount_due;
              const isPaying = payingObligationId === obligationId;
              const canPay = (payment.commitment_id !== null && payment.occurrence_id !== null) || payment.debt_id !== null;
              const isStandaloneDebt = payment.debt_id !== null;
              const isStandaloneCard = isStandaloneDebt && payment.type === 'credit_card';
              const debtRecord = debts.data?.find((debt: DebtRecord) => payment.debt_id !== null
                ? debt.id === String(payment.debt_id)
                : payment.commitment_id !== null && debt.commitmentId === String(payment.commitment_id));
              const outstandingAmount = amountInputValue(debtRecord?.outstanding);
              const statementAmount = amountInputValue(debtRecord?.statementBalance);
              const minimumAmount = debtRecord?.minimumConfirmed ? amountInputValue(debtRecord.minimum) : '';
              const hasValidMinimum = Number(minimumAmount) > 0 && Number(minimumAmount) <= Number(outstandingAmount);
              const defaultPaymentMode: DashboardPaymentMode = isStandaloneCard ? (hasValidMinimum ? 'minimum' : 'custom') : 'scheduled';
              const paymentMode = paymentModes[obligationId] ?? defaultPaymentMode;
              const selectedCardAmount = paymentMode === 'total'
                ? outstandingAmount
                : paymentMode === 'statement'
                  ? statementAmount
                  : paymentMode === 'minimum'
                    ? minimumAmount
                    : '';
              const fixedAmount = isStandaloneCard && paymentMode !== 'custom'
                ? selectedCardAmount
                : !isStandaloneCard && paymentMode === 'scheduled' ? amount : null;
              const visibleAmount = fixedAmount ?? paymentAmounts[obligationId] ?? amount;
              const canUseCreditCard = !isStandaloneDebt && !['loan', 'credit_card'].includes(payment.type);
              const paymentAccounts = (accounts.data ?? []).filter((account) => canUseCreditCard || account.type !== 'credit_card');
              const customAmountMax = payment.commitment_id !== null && payment.type === 'loan'
                ? undefined
                : isStandaloneDebt ? outstandingAmount || undefined : amount;
              const dueDateLabel = formatDate(payment.due_date);
              const scheduledOptionLabel = payment.type === 'loan'
                ? 'Cuota programada'
                : payment.type === 'credit_card' ? 'Pago del vencimiento' : 'Pago completo';
              const customOptionLabel = payment.type === 'loan'
                ? 'Otro monto / abono extraordinario'
                : payment.type === 'credit_card' ? 'Abono parcial al vencimiento' : 'Otro monto / abono parcial';
              return <div className="dashboard-payment-item" key={obligationId}>
                <div className="dashboard-payment-row">
                  <div className={`payment-date ${payment.overdue ? 'dashboard-payment-date-overdue' : ''}`}><strong>{formatDate(payment.due_date)}</strong></div>
                  <div className="dashboard-payment-copy">
                    <div className="dashboard-payment-title"><span className="dashboard-payment-type">{obligationTypeLabels[payment.type] ?? 'Compromiso'}</span><strong>{payment.name}</strong></div>
                    <Caption1>{payment.overdue ? 'Vencido' : 'Vence'} {dueDateLabel} · {payment.coverage_status === 'covered' ? 'Cubierto' : payment.coverage_status === 'partially_covered' ? 'Cobertura parcial' : 'Sin cobertura'}</Caption1>
                    {debtRecord && <Caption1>{payment.type === 'credit_card'
                      ? `Saldo actual ${debtRecord.outstanding}${statementAmount ? ` · Balance al corte ${debtRecord.statementBalance}` : ''}`
                      : payment.type === 'loan' ? `Cuota ${amount} · Saldo pendiente ${debtRecord.outstanding}` : `Saldo pendiente ${debtRecord.outstanding}`}</Caption1>}
                  </div>
                  <strong className={`payment-amount ${financialAmountClass(amount, 'obligation')}`}>{formatMoney(amount, 'DOP')}</strong>
                  {canPay && <Button appearance={isPaying ? 'subtle' : 'secondary'} size="small" onClick={() => {
                    setPaymentError('');
                    setPayingObligationId(isPaying ? null : obligationId);
                  }}>{isPaying ? 'Cancelar' : 'Pagar'}</Button>}
                </div>
                {isPaying && <form className="dashboard-inline-payment" onSubmit={(event: FormEvent<HTMLFormElement>) => {
                  event.preventDefault();
                  const formData = new FormData(event.currentTarget);
                  pay.mutate({
                    obligation: payment,
                    input: {
                      amount: fixedAmount ?? String(formData.get('amount') || amount),
                      account_id: String(formData.get('account_id') || ''),
                      paid_at: String(formData.get('paid_at') || localDateInputValue()),
                      idempotency_key: createUuid(),
                      payment_type: isStandaloneCard && paymentMode !== 'custom' && paymentMode !== 'scheduled' && paymentMode !== 'custom_installment' ? paymentMode : 'custom',
                      custom_installment: paymentMode === 'custom_installment',
                    },
                  });
                }}>
                  <Field label="Opción de pago" required><select value={paymentMode} onChange={(event) => setPaymentModes((current) => ({ ...current, [obligationId]: event.target.value as DashboardPaymentMode }))}>
                    {isStandaloneCard ? <>
                      <option value="total" disabled={!outstandingAmount || Number(outstandingAmount) <= 0}>Saldo total</option>
                      <option value="statement" disabled={!statementAmount || Number(statementAmount) <= 0 || Number(statementAmount) > Number(outstandingAmount)}>Balance al corte</option>
                      <option value="minimum" disabled={!hasValidMinimum}>Pago mínimo</option>
                      <option value="custom">Otro monto</option>
                    </> : <>
                      <option value="scheduled">{scheduledOptionLabel}</option>
                      {payment.type === 'loan' && !isStandaloneDebt && <option value="custom_installment">Cuota personalizada</option>}
                      <option value="custom">{customOptionLabel}</option>
                    </>}
                  </select></Field>
                  <Field label={fixedAmount !== null ? 'Monto seleccionado (DOP)' : paymentMode === 'custom_installment' ? 'Monto de la cuota (DOP)' : isStandaloneCard ? 'Otro monto (DOP)' : 'Monto a pagar (DOP)'} required>
                    <Input name="amount" type="number" min="0.01" step="0.01" max={fixedAmount ?? customAmountMax} value={visibleAmount} readOnly={fixedAmount !== null} onChange={(event) => {
                      const value = event.currentTarget.value;
                      setPaymentAmounts((current) => ({ ...current, [obligationId]: value }));
                    }} required />
                  </Field>
                  <Field label="Pagar desde la cuenta" required><select name="account_id" required defaultValue="" disabled={accounts.isPending || paymentAccounts.length === 0}><option value="" disabled>{accounts.isPending ? 'Cargando cuentas…' : 'Seleccionar cuenta'}</option>{paymentAccounts.map((account) => <option key={account.id} value={account.id}>{account.name} ({account.balance})</option>)}</select></Field>
                  <Field label="Fecha de pago" required><Input name="paid_at" type="date" max={localDateInputValue()} defaultValue={localDateInputValue()} required /></Field>
                  {accounts.isError && <Caption1>No se pudieron cargar las cuentas de pago.</Caption1>}
                  {debts.isError && <Caption1>No se pudieron cargar los detalles de la deuda. Usa un abono personalizado.</Caption1>}
                  {accounts.data && paymentAccounts.length === 0 && <Caption1>No hay cuentas activas disponibles para realizar pagos.</Caption1>}
                  <Button type="submit" appearance="primary" disabled={pay.isPending || accounts.isPending || debts.isPending || paymentAccounts.length === 0}>{pay.isPending ? 'Procesando pago…' : 'Confirmar pago'}</Button>
                </form>}
              </div>;
            })}
          </div>}
        </Card>

      </section>
    </div>
  );
}
