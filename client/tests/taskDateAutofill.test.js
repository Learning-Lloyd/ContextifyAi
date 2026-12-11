import test from 'node:test';
import assert from 'node:assert/strict';
import {
  applyAutomaticDueDate,
  confirmQuickAddDueDate,
  detectTaskDueDate,
  formatDateChoice,
  getBrowserTimezone,
  getLocalDateKey,
  initializeQuickAddDueDate,
  setQuickAddManualDueDate,
  updateQuickAddTitleDueDate,
} from '../src/utils/taskDateAutofill.js';

const now = new Date('2026-12-09T16:30:00.000Z');
const timezone = 'Asia/Manila';

test('scheduled start default uses the configured timezone calendar date without UTC day shifting', () => {
  assert.equal(getLocalDateKey(now, getBrowserTimezone(timezone)), '2026-12-10');
  assert.equal(getLocalDateKey('2026-12-10', timezone), '2026-12-10');
});

test('recognizes month-first, abbreviated, day-first, and ISO dates in titles and descriptions', () => {
  assert.deepEqual(detectTaskDueDate('Submit assignment on December 15, 2026', '', { now, timezone }), {
    status: 'found', date: '2026-12-15', source: 'title', expression: 'December 15, 2026',
  });
  assert.equal(detectTaskDueDate('Complete by Dec 15, 2026', '', { now, timezone }).date, '2026-12-15');
  assert.equal(detectTaskDueDate('', 'Deadline is 15 December 2026.', { now, timezone }).date, '2026-12-15');
  assert.equal(detectTaskDueDate('Finish research paper', 'Due: 2026-12-15', { now, timezone }).source, 'description');
});

test('accepts unambiguous day/month numeric dates and asks before interpreting ambiguous ones', () => {
  assert.equal(detectTaskDueDate('Submit by 15/12/2026', '', { now, timezone }).date, '2026-12-15');
  assert.deepEqual(detectTaskDueDate('Finish assignment on 03/04/2027', '', { now, timezone }).candidates.map(({ date }) => date), [
    '2027-04-03', '2027-03-04',
  ]);
  assert.equal(detectTaskDueDate('Submit on 12/15/2026', '', { now, timezone }).date, '2026-12-15');
});

test('recognizes today, tomorrow, and in-N-days in the selected local timezone', () => {
  assert.equal(detectTaskDueDate('Finish today', '', { now, timezone }).date, '2026-12-10');
  assert.equal(detectTaskDueDate('Submit tomorrow', '', { now, timezone }).date, '2026-12-11');
  assert.equal(detectTaskDueDate('Complete in three days', '', { now, timezone }).date, '2026-12-13');
});

test('resolves this and next weekday predictably and interprets a deadline next week as next ISO-week Sunday', () => {
  assert.equal(detectTaskDueDate('Due this Friday', '', { now, timezone }).date, '2026-12-11');
  assert.equal(detectTaskDueDate('Prepare presentation due next Monday', '', { now, timezone }).date, '2026-12-14');
  const nextWeek = detectTaskDueDate('Due next week', '', { now, timezone });
  assert.equal(nextWeek.date, '2026-12-20');
  assert.equal(nextWeek.expression, 'next week');
  assert.equal(detectTaskDueDate('Finish sometime next week', '', { now, timezone }).status, 'none');
});

test('prioritizes a date explicitly tied to submission over activity dates', () => {
  const result = detectTaskDueDate('', 'Start reviewing on December 12 and submit on December 18.', { now, timezone });
  assert.equal(result.status, 'found');
  assert.equal(result.date, '2026-12-18');
  assert.equal(result.source, 'description');
});

test('does not arbitrarily select between multiple unrelated dates or when no deadline exists', () => {
  const multiple = detectTaskDueDate('Study on December 10, exam on December 15', '', { now, timezone });
  assert.equal(multiple.status, 'ambiguous');
  assert.deepEqual(multiple.candidates.map(({ date }) => date), ['2026-12-10', '2026-12-15']);
  assert.deepEqual(detectTaskDueDate('Review database normalization', 'Study first through third normal form.', { now, timezone }), { status: 'none' });
  assert.equal(detectTaskDueDate('Study on December 15, 2026', '', { now, timezone }).status, 'suggested');
});

test('rejects impossible dates and rolls a yearless explicit deadline forward when needed', () => {
  assert.equal(detectTaskDueDate('Deadline February 30, 2027', '', { now, timezone }).status, 'invalid');
  assert.equal(detectTaskDueDate('Deadline Dec 8', '', { now, timezone }).date, '2027-12-08');
});

test('automatic date can update and clear while automatic, but manual dates and manual clearing remain protected', () => {
  const automatic = { mode: 'automatic', dueDate: '', autoApplied: false };
  const found = applyAutomaticDueDate(automatic, { status: 'found', date: '2026-12-15' });
  assert.equal(found.dueDate, '2026-12-15');
  const changed = applyAutomaticDueDate(found, { status: 'found', date: '2026-12-18' });
  assert.equal(changed.dueDate, '2026-12-18');
  const removed = applyAutomaticDueDate(changed, { status: 'none' });
  assert.equal(removed.dueDate, '');
  assert.deepEqual(applyAutomaticDueDate({ mode: 'manual', dueDate: '2026-12-20', autoApplied: false }, { status: 'found', date: '2026-12-18' }).dueDate, '2026-12-20');
  assert.equal(applyAutomaticDueDate({ mode: 'manual', dueDate: '', autoApplied: false }, { status: 'found', date: '2026-12-18' }).dueDate, '');
});

test('formats ambiguity choices without converting a date-only value to another day', () => {
  assert.match(formatDateChoice('2027-04-03', 'en-US'), /Apr 3, 2027/);
});

test('Quick Add detects row-specific deadlines, gives an explicit shared date precedence, and honors row edits', () => {
  const [detected, secondTask, missingDeadline] = [
    initializeQuickAddDueDate('Submit thesis revisions on December 15, 2026', '', { now, timezone }),
    initializeQuickAddDueDate('Finish networking activity by December 17', '', { now, timezone }),
    initializeQuickAddDueDate('Review programming notes', '', { now, timezone }),
  ];
  assert.equal(detected.due_date, '2026-12-15');
  assert.equal(detected.due_date_mode, 'automatic');
  assert.equal(secondTask.due_date, '2026-12-17');
  assert.equal(missingDeadline.due_date, '');
  assert.equal(missingDeadline.date_detection.status, 'none');

  const shared = initializeQuickAddDueDate('Submit thesis revisions on December 15, 2026', '2026-12-20', { now, timezone });
  assert.equal(shared.due_date, '2026-12-20');
  assert.equal(shared.due_date_mode, 'shared');

  const edited = updateQuickAddTitleDueDate(detected, 'Submit thesis revisions by December 18, 2026', { now, timezone });
  assert.equal(edited.due_date, '2026-12-18');
  assert.equal(updateQuickAddTitleDueDate(edited, 'Review the thesis references', { now, timezone }).due_date, '');

  const manual = setQuickAddManualDueDate(edited, '');
  assert.equal(updateQuickAddTitleDueDate(manual, 'Submit by December 22, 2026', { now, timezone }).due_date, '');
  assert.equal(manual.due_date_mode, 'manual');
  assert.equal(confirmQuickAddDueDate({ ...detected, date_detection: { status: 'ambiguous' } }, '2026-12-15').due_date_mode, 'manual');
});
