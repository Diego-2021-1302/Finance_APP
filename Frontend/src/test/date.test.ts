import { describe, expect, it } from 'vitest';
import { formatDate, formatDateRange, toIsoDate } from '../utils/date';

describe('date formatting', () => {
  it('formats ISO dates as day/month/year', () => {
    expect(formatDate('2026-11-28')).toBe('28/11/2026');
    expect(formatDate('2026-11-28T15:30:00Z')).toBe('28/11/2026');
  });

  it('formats Date values in local calendar order', () => {
    expect(formatDate(new Date(2026, 10, 28))).toBe('28/11/2026');
  });

  it('parses displayed dates back to ISO for form fields', () => {
    expect(toIsoDate('28/11/2026')).toBe('2026-11-28');
    expect(toIsoDate('28 nov 2026')).toBe('2026-11-28');
    expect(toIsoDate('31/02/2026')).toBeNull();
  });

  it('formats date ranges consistently', () => {
    expect(formatDateRange('2026-11-16', '2026-11-30')).toBe('16/11/2026 – 30/11/2026');
  });
});