import { describe, expect, it } from 'vitest';
import { getPayCutHistory } from '../utils/payCuts';

describe('expense pay cuts', () => {
  it('creates monthly current and previous cuts', () => {
    const cuts = getPayCutHistory('monthly', 'Monday', '2026-12-01', 2);
    expect(cuts.map(({ from, to }) => [from, to])).toEqual([
      ['2026-12-01', '2026-12-01'],
      ['2026-11-01', '2026-11-30'],
    ]);
  });

  it('creates calendar-based semimonthly cuts', () => {
    const cuts = getPayCutHistory('biweekly', 'Monday', '2026-12-20', 3);
    expect(cuts.map(({ from, to }) => [from, to])).toEqual([
      ['2026-12-16', '2026-12-20'],
      ['2026-12-01', '2026-12-15'],
      ['2026-11-16', '2026-11-30'],
    ]);
  });

  it('respects the configured first weekday for weekly cuts', () => {
    const mondayCuts = getPayCutHistory('weekly', 'Monday', '2026-12-01', 2);
    const sundayCuts = getPayCutHistory('weekly', 'Sunday', '2026-12-01', 2);
    expect([mondayCuts[0].from, mondayCuts[0].to]).toEqual(['2026-11-30', '2026-12-01']);
    expect([sundayCuts[0].from, sundayCuts[0].to]).toEqual(['2026-11-29', '2026-12-01']);
  });
});