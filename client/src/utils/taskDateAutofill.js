const MONTHS = {
  january: 1, jan: 1, february: 2, feb: 2, march: 3, mar: 3, april: 4, apr: 4,
  may: 5, june: 6, jun: 6, july: 7, jul: 7, august: 8, aug: 8,
  september: 9, sep: 9, sept: 9, october: 10, oct: 10, november: 11, nov: 11,
  december: 12, dec: 12,
};
const WEEKDAYS = ['sunday', 'monday', 'tuesday', 'wednesday', 'thursday', 'friday', 'saturday'];
const DAY_COUNTS = {
  a: 1, one: 1, two: 2, couple: 2, three: 3, four: 4, five: 5, six: 6, seven: 7, eight: 8, nine: 9,
  ten: 10, eleven: 11, twelve: 12, thirteen: 13, fourteen: 14, fifteen: 15, sixteen: 16, seventeen: 17,
  eighteen: 18, nineteen: 19, twenty: 20, thirty: 30,
};

function pad(value) {
  return String(value).padStart(2, '0');
}

function localDateKey(date) {
  return `${date.getFullYear()}-${pad(date.getMonth() + 1)}-${pad(date.getDate())}`;
}

export function getBrowserTimezone(userTimezone) {
  const configured = typeof userTimezone === 'string' ? userTimezone.trim() : '';
  if (configured) {
    try {
      new Intl.DateTimeFormat('en', { timeZone: configured });
      return configured;
    } catch {
      // An invalid saved timezone falls back to the browser timezone.
    }
  }

  return Intl.DateTimeFormat().resolvedOptions().timeZone || undefined;
}

export function getLocalDateKey(now = new Date(), timezone = getBrowserTimezone()) {
  if (typeof now === 'string' && /^\d{4}-\d{2}-\d{2}$/.test(now)) return now;
  if (!(now instanceof Date) || Number.isNaN(now.getTime())) return '';

  if (timezone) {
    try {
      const parts = new Intl.DateTimeFormat('en-CA', {
        timeZone: timezone,
        year: 'numeric',
        month: '2-digit',
        day: '2-digit',
      }).formatToParts(now);
      const values = Object.fromEntries(parts.map(({ type, value }) => [type, value]));
      return `${values.year}-${values.month}-${values.day}`;
    } catch {
      // Invalid timezones use the browser's own local calendar date.
    }
  }

  return localDateKey(now);
}

function validDateKey(year, month, day) {
  if (!Number.isInteger(year) || year < 1 || year > 9999 || month < 1 || month > 12 || day < 1 || day > 31) return '';
  const date = new Date(Date.UTC(year, month - 1, day));
  if (date.getUTCFullYear() !== year || date.getUTCMonth() !== month - 1 || date.getUTCDate() !== day) return '';
  return `${String(year).padStart(4, '0')}-${pad(month)}-${pad(day)}`;
}

function addDays(dateKey, amount) {
  const [year, month, day] = dateKey.split('-').map(Number);
  const date = new Date(Date.UTC(year, month - 1, day + amount));
  return `${date.getUTCFullYear()}-${pad(date.getUTCMonth() + 1)}-${pad(date.getUTCDate())}`;
}

function resolveYearless(month, day, baseDate, preferFuture) {
  const baseYear = Number(baseDate.slice(0, 4));
  let date = validDateKey(baseYear, month, day);
  if (!date) return '';
  if (preferFuture && date < baseDate) date = validDateKey(baseYear + 1, month, day);
  return date;
}

function deadlineIntentBefore(text, start) {
  const before = text.slice(Math.max(0, start - 100), start);
  return /\b(?:due|deadline|submit|submission|finish|complete|required|turn\s+in|by|before)\b[^.!?]{0,80}$/i.test(before);
}

function deadlineIntentAfter(text, end) {
  const after = text.slice(end, end + 50);
  return /^\s*(?:is\s+)?(?:the\s+)?(?:deadline|due\s+date)\b/i.test(after);
}

function dateCandidate(text, match, date, options = []) {
  return {
    expression: match[0],
    start: match.index,
    end: match.index + match[0].length,
    date,
    options,
    intent: deadlineIntentBefore(text, match.index) || deadlineIntentAfter(text, match.index + match[0].length),
  };
}

function collectMatches(text, expression, createCandidate, output) {
  for (const match of text.matchAll(expression)) {
    const candidate = createCandidate(match);
    if (candidate) output.push(candidate);
  }
}

function collectDateCandidates(text, baseDate) {
  const candidates = [];
  const monthPattern = Object.keys(MONTHS).sort((a, b) => b.length - a.length).map((month) => month.replace('.', '')).join('|');

  collectMatches(text, new RegExp(`\\b(${monthPattern})\\.?\\s+(\\d{1,2})(?:,?\\s+(\\d{4}))?\\b`, 'gi'), (match) => {
    const month = MONTHS[match[1].toLowerCase().replace('.', '')];
    const year = match[3] ? Number(match[3]) : null;
    const futureIntent = deadlineIntentBefore(text, match.index) || deadlineIntentAfter(text, match.index + match[0].length);
    const date = year ? validDateKey(year, month, Number(match[2])) : resolveYearless(month, Number(match[2]), baseDate, futureIntent);
    return dateCandidate(text, match, date);
  }, candidates);

  collectMatches(text, new RegExp(`\\b(\\d{1,2})\\s+(${monthPattern})\\.? (\\d{4})?\\b`.replace('\\.? ', '\\.?\\s+'), 'gi'), (match) => {
    const month = MONTHS[match[2].toLowerCase().replace('.', '')];
    const year = match[3] ? Number(match[3]) : null;
    const futureIntent = deadlineIntentBefore(text, match.index) || deadlineIntentAfter(text, match.index + match[0].length);
    const date = year ? validDateKey(year, month, Number(match[1])) : resolveYearless(month, Number(match[1]), baseDate, futureIntent);
    return dateCandidate(text, match, date);
  }, candidates);

  collectMatches(text, /\b(\d{4})-(\d{2})-(\d{2})\b/g, (match) => dateCandidate(text, match, validDateKey(Number(match[1]), Number(match[2]), Number(match[3]))), candidates);

  collectMatches(text, /\b(\d{1,2})[/-](\d{1,2})[/-](\d{4})\b/g, (match) => {
    const first = Number(match[1]);
    const second = Number(match[2]);
    const year = Number(match[3]);
    if (first > 12 && second <= 12) return dateCandidate(text, match, validDateKey(year, second, first));
    if (second > 12 && first <= 12) return dateCandidate(text, match, validDateKey(year, first, second));
    if (first <= 12 && second <= 12) {
      const dmy = validDateKey(year, second, first);
      const mdy = validDateKey(year, first, second);
      const options = [...new Set([dmy, mdy].filter(Boolean))];
      return dateCandidate(text, match, options.length === 1 ? options[0] : '', options);
    }
    return dateCandidate(text, match, '');
  }, candidates);

  const dayCountWords = Object.keys(DAY_COUNTS).sort((a, b) => b.length - a.length).join('|');
  collectMatches(text, new RegExp(`\\b(today|tomorrow|in\\s+(\\d{1,3}|${dayCountWords})\\s+days?)\\b`, 'gi'), (match) => {
    const rawCount = match[2]?.toLowerCase();
    const days = match[1].toLowerCase() === 'today' ? 0 : match[1].toLowerCase() === 'tomorrow' ? 1 : Number.isNaN(Number(rawCount)) ? DAY_COUNTS[rawCount] : Number(rawCount);
    return dateCandidate(text, match, days <= 3660 ? addDays(baseDate, days) : '');
  }, candidates);

  const weekdayPattern = WEEKDAYS.join('|');
  collectMatches(text, new RegExp(`\\b(this|next)\\s+(${weekdayPattern})\\b`, 'gi'), (match) => {
    const target = WEEKDAYS.indexOf(match[2].toLowerCase());
    const [year, month, day] = baseDate.split('-').map(Number);
    const currentDay = new Date(Date.UTC(year, month - 1, day)).getUTCDay();
    let offset = (target - currentDay + 7) % 7;
    if (match[1].toLowerCase() === 'next' && offset === 0) offset = 7;
    return dateCandidate(text, match, addDays(baseDate, offset));
  }, candidates);

  collectMatches(text, new RegExp(`\\b(?:due(?:\\s+on)?|deadline(?:\\s+is)?|submit(?:\\s+[^.!?;:]{0,40})?\\s+(?:on|by)|by|before)\\s+(${weekdayPattern})\\b`, 'gi'), (match) => {
    const target = WEEKDAYS.indexOf(match[1].toLowerCase());
    const [year, month, day] = baseDate.split('-').map(Number);
    const currentDay = new Date(Date.UTC(year, month - 1, day)).getUTCDay();
    const candidate = dateCandidate(text, match, addDays(baseDate, (target - currentDay + 7) % 7));
    candidate.intent = true;
    return candidate;
  }, candidates);

  // A dated "next week" deadline is interpreted as the Sunday at the end of
  // the next ISO week. Vague phrases such as "sometime next week" stay unset.
  collectMatches(text, /\bnext\s+week\b/gi, (match) => {
    const vague = /\b(?:sometime|some\s+time|at\s+some\s+point)\s+next\s+week\b/i.test(text.slice(Math.max(0, match.index - 30), match.index + match[0].length));
    const hasIntent = deadlineIntentBefore(text, match.index) || deadlineIntentAfter(text, match.index + match[0].length);
    if (vague || !hasIntent) return null;
    const [year, month, day] = baseDate.split('-').map(Number);
    const date = new Date(Date.UTC(year, month - 1, day));
    const daysToNextMonday = ((8 - date.getUTCDay()) % 7) || 7;
    return dateCandidate(text, match, addDays(baseDate, daysToNextMonday + 6));
  }, candidates);

  return candidates;
}

function uniqueByDate(candidates) {
  const byDate = new Map();
  candidates.forEach((candidate) => {
    const values = candidate.options.length ? candidate.options : candidate.date ? [candidate.date] : [];
    values.forEach((date) => {
      if (!byDate.has(date)) byDate.set(date, { date, source: candidate.source, expression: candidate.expression, intent: candidate.intent });
      else if (candidate.intent) byDate.get(date).intent = true;
    });
  });
  return [...byDate.values()];
}

export function detectTaskDueDate(title, description, { now = new Date(), timezone } = {}) {
  const baseDate = getLocalDateKey(now, getBrowserTimezone(timezone));
  const texts = [
    { value: String(title || ''), source: 'title' },
    { value: String(description || ''), source: 'description' },
  ];
  const matches = texts.flatMap(({ value, source }) => collectDateCandidates(value, baseDate).map((candidate) => ({ ...candidate, source })));
  const candidates = uniqueByDate(matches);
  const intended = candidates.filter((candidate) => candidate.intent);
  const invalidIntent = matches.find((candidate) => !candidate.date && !candidate.options.length && candidate.intent);
  if (invalidIntent && !intended.length) return { status: 'invalid', source: invalidIntent.source, expression: invalidIntent.expression };
  const selected = intended.length ? intended : candidates;
  const dates = [...new Set(selected.map(({ date }) => date))];

  if (dates.length === 1 && !selected.some((candidate) => (candidate.options?.length || 0) > 1)) {
    const candidate = selected.find((item) => item.date === dates[0]);
    if (!candidate?.intent) {
      return {
        status: 'suggested',
        candidates: [{ date: dates[0], source: candidate?.source || 'title', expression: candidate?.expression || '' }],
      };
    }
    return { status: 'found', date: dates[0], source: candidate?.source || 'title', expression: candidate?.expression || '' };
  }

  if (dates.length > 1 || selected.some((candidate) => candidate.options.length > 1)) {
    const choices = selected.flatMap((candidate) => ((candidate.options?.length || 0) ? candidate.options : candidate.date ? [candidate.date] : []));
    const uniqueChoices = [...new Set(choices)];
    return {
      status: 'ambiguous',
      candidates: uniqueChoices.map((date) => ({
        date,
        source: selected.find((candidate) => candidate.date === date || candidate.options?.includes(date))?.source || 'title',
        expression: selected.find((candidate) => candidate.date === date || candidate.options?.includes(date))?.expression || '',
      })),
    };
  }

  const invalid = matches.find((candidate) => !candidate.date && !candidate.options.length);
  return invalid ? { status: 'invalid', source: invalid.source, expression: invalid.expression } : { status: 'none' };
}

export function applyAutomaticDueDate(previous, detection) {
  if (previous.mode !== 'automatic') return previous;
  if (detection.status === 'found') {
    return { ...previous, dueDate: detection.date, autoApplied: true, detection };
  }
  return {
    ...previous,
    dueDate: previous.autoApplied ? '' : previous.dueDate,
    autoApplied: false,
    detection,
  };
}

export function initializeQuickAddDueDate(title, sharedDueDate, options = {}) {
  if (sharedDueDate) {
    return {
      due_date: sharedDueDate,
      due_date_mode: 'shared',
      auto_due_date_applied: false,
      date_detection: { status: 'none' },
    };
  }

  const detection = detectTaskDueDate(title, '', options);
  const automaticDate = applyAutomaticDueDate({ mode: 'automatic', dueDate: '', autoApplied: false }, detection);
  return {
    due_date: automaticDate.dueDate,
    due_date_mode: 'automatic',
    auto_due_date_applied: automaticDate.autoApplied,
    date_detection: detection,
  };
}

export function updateQuickAddTitleDueDate(row, title, options = {}) {
  if (row.due_date_mode !== 'automatic') return { ...row, title };
  const detection = detectTaskDueDate(title, '', options);
  const automaticDate = applyAutomaticDueDate({
    mode: 'automatic',
    dueDate: row.due_date,
    autoApplied: row.auto_due_date_applied,
  }, detection);
  return {
    ...row,
    title,
    due_date: automaticDate.dueDate,
    auto_due_date_applied: automaticDate.autoApplied,
    date_detection: detection,
  };
}

export function setQuickAddManualDueDate(row, date) {
  return {
    ...row,
    due_date: date,
    due_date_mode: 'manual',
    auto_due_date_applied: false,
    date_detection: { status: 'manual' },
  };
}

export function confirmQuickAddDueDate(row, date) {
  return {
    ...row,
    due_date: date,
    due_date_mode: 'manual',
    auto_due_date_applied: false,
    date_detection: { status: 'confirmed', date },
  };
}

export function formatDateChoice(date, locale) {
  const [year, month, day] = date.split('-').map(Number);
  const value = new Date(Date.UTC(year, month - 1, day, 12));
  return new Intl.DateTimeFormat(locale, { timeZone: 'UTC', year: 'numeric', month: 'short', day: 'numeric' }).format(value);
}
