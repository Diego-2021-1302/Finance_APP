import { describe, expect, it } from 'vitest';
import { financialAmountClass } from '../utils/money';

describe('financial amount colors', () => {
  it('colors available and received positive money green', () => {
    expect(financialAmountClass('RD$ 1,250.00', 'available')).toBe('financial-positive');
    expect(financialAmountClass(250, 'income')).toBe('financial-positive');
  });

  it('colors debts, expenses, and obligations red regardless of positive amount', () => {
    expect(financialAmountClass('RD$ 1,250.00', 'debt')).toBe('financial-negative');
    expect(financialAmountClass('RD$ 20.00', 'expense')).toBe('financial-negative');
    expect(financialAmountClass(30, 'obligation')).toBe('financial-negative');
  });

  it('colors signed values by sign and leaves forecasts neutral when requested', () => {
    expect(financialAmountClass('−RD$ 45.25', 'signed')).toBe('financial-negative');
    expect(financialAmountClass('RD$ 45,25', 'signed')).toBe('financial-positive');
    expect(financialAmountClass('RD$ 45.25', 'neutral')).toBe('');
    expect(financialAmountClass(0, 'available')).toBe('');
  });
});