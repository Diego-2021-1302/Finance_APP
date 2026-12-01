import type { PayFrequency } from '../types';
import { formatDate, formatDateRange } from './date';

export interface PayCutRange {
  id: string;
  startsOn: string;
  endsOn: string;
  from: string;
  to: string;
  label: string;
}

function parseDate(value: string): Date {
  const [year, month, day] = value.slice(0, 10).split('-').map(Number);
  return new Date(year, month - 1, day);
}

function dateKey(value: Date): string {
  return `${value.getFullYear()}-${String(value.getMonth() + 1).padStart(2, '0')}-${String(value.getDate()).padStart(2, '0')}`;
}

function addDays(value: Date, days: number): Date {
  const result = new Date(value);
  result.setDate(result.getDate() + days);
  return result;
}

function currentCut(reference: Date, frequency: PayFrequency, weekStarts: string): [Date, Date] {
  if (frequency === 'weekly') {
    const firstWeekday = weekStarts === 'Sunday' ? 0 : 1;
    const daysSinceStart = (reference.getDay() - firstWeekday + 7) % 7;
    const start = addDays(reference, -daysSinceStart);
    return [start, addDays(start, 6)];
  }

  if (frequency === 'biweekly') {
    if (reference.getDate() <= 15) {
      return [new Date(reference.getFullYear(), reference.getMonth(), 1), new Date(reference.getFullYear(), reference.getMonth(), 15)];
    }
    return [new Date(reference.getFullYear(), reference.getMonth(), 16), new Date(reference.getFullYear(), reference.getMonth() + 1, 0)];
  }

  return [new Date(reference.getFullYear(), reference.getMonth(), 1), new Date(reference.getFullYear(), reference.getMonth() + 1, 0)];
}

function previousCut(start: Date, frequency: PayFrequency): [Date, Date] {
  if (frequency === 'weekly') {
    const end = addDays(start, -1);
    return [addDays(end, -6), end];
  }

  if (frequency === 'biweekly') {
    if (start.getDate() === 16) {
      return [new Date(start.getFullYear(), start.getMonth(), 1), new Date(start.getFullYear(), start.getMonth(), 15)];
    }
    const previousEnd = new Date(start.getFullYear(), start.getMonth(), 0);
    return [new Date(previousEnd.getFullYear(), previousEnd.getMonth(), 16), previousEnd];
  }

  const previousStart = new Date(start.getFullYear(), start.getMonth() - 1, 1);
  return [previousStart, new Date(start.getFullYear(), start.getMonth(), 0)];
}

export function getPayCutHistory(
  frequency: PayFrequency = 'monthly',
  weekStarts = 'Monday',
  throughDate = dateKey(new Date()),
  count = 8,
): PayCutRange[] {
  const reference = parseDate(throughDate);
  let [start, end] = currentCut(reference, frequency, weekStarts);
  const cuts: PayCutRange[] = [];

  for (let index = 0; index < count; index += 1) {
    const startsOn = dateKey(start);
    const endsOn = dateKey(end);
    cuts.push({
      id: startsOn,
      startsOn,
      endsOn,
      from: startsOn,
      to: index === 0 ? throughDate : endsOn,
      label: index === 0 ? `Actual · ${formatDate(throughDate)}` : formatDateRange(startsOn, endsOn),
    });
    [start, end] = previousCut(start, frequency);
  }

  return cuts;
}