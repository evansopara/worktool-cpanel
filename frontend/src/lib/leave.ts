import { format, parseISO } from 'date-fns';
import { fmtRange } from '@/lib/projects';

// Leave types and how a leave's days read, shared by the Leave page and
// the People hub.

export const LEAVE_TYPES = [
  { value: 'day_off', label: 'Day off' },
  { value: 'leave_of_absence', label: 'Leave of absence' },
  { value: 'compassionate_leave', label: 'Compassionate leave' },
  { value: 'exam_leave', label: 'Exam leave' },
];

export const leaveTypeLabel = (t: string) => LEAVE_TYPES.find((x) => x.value === t)?.label ?? t.replace(/_/g, ' ').replace(/^\w/, (c) => c.toUpperCase());

/** A "YYYY-MM-DD" day as a local date (new Date("YYYY-MM-DD") would be UTC). */
export const day = (d: string) => parseISO(d.slice(0, 10));

/** Saturday or Sunday */
export const isWeekend = (d: string) => [0, 6].includes(day(d).getDay());

/**
 * "Nov 23, 26 and 28, 2026" for chosen days, or the range
 * ("Nov 23 – Nov 28, 2026") when the leave has none.
 */
export function fmtLeaveDays(l: { start_date: string; end_date: string; dates?: string[] | null }): string {
  const dates = [...(l.dates ?? [])].sort();
  if (dates.length === 0) return fmtRange(l.start_date, l.end_date);
  if (dates.length === 1) return format(day(dates[0]), 'MMM d, yyyy');
  const first = day(dates[0]);
  const last = day(dates[dates.length - 1]);
  const sameMonth = format(first, 'yyyy-MM') === format(last, 'yyyy-MM');
  const sameYear = first.getFullYear() === last.getFullYear();
  const parts = dates.map((d, i) => {
    const x = day(d);
    if (sameMonth) return i === 0 ? format(x, 'MMM d') : format(x, 'd');
    return sameYear ? format(x, 'MMM d') : format(x, 'MMM d, yyyy');
  });
  const tail = parts.pop();
  return `${parts.join(', ')} and ${tail}${sameYear ? format(last, ', yyyy') : ''}`;
}
