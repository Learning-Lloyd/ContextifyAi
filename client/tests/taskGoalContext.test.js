import test from 'node:test';
import assert from 'node:assert/strict';
import { goalMatchBasis, matchingActiveGoals } from '../src/utils/taskGoalContext.js';

const studentGoal = {
  id: 1,
  title: 'Thesis milestone',
  category: 'Academic',
  starts_on: '2026-12-01',
  ends_on: '2026-12-15',
  status: 'in_progress',
  feedback_state: 'active',
};

test('matches only active same-user goal data supplied for the current workspace by category and due window', () => {
  const otherGoals = [
    studentGoal,
    { ...studentGoal, id: 2, category: 'Work' },
    { ...studentGoal, id: 3, feedback_state: 'expired', status: 'overdue' },
  ];

  assert.deepEqual(matchingActiveGoals({ category: 'Academic', due_date: '2026-12-10' }, otherGoals, '2026-12-06'), [studentGoal]);
  assert.deepEqual(matchingActiveGoals({ category: 'Academic', due_date: '2026-12-16' }, otherGoals, '2026-12-06'), []);
});

test('allows category-neutral active goals and explains the basis without claiming an explicit link', () => {
  const goal = { ...studentGoal, category: null };
  assert.deepEqual(matchingActiveGoals({ category: 'Personal', due_date: '2026-12-10' }, [goal], '2026-12-06'), [goal]);
  assert.equal(goalMatchBasis(goal), 'due-date window');
  assert.equal(goalMatchBasis(studentGoal), 'category and due-date window');
});

test('does not infer goal alignment without a task due date or for expired goals', () => {
  assert.deepEqual(matchingActiveGoals({ category: 'Academic' }, [studentGoal], '2026-12-06'), []);
  assert.deepEqual(matchingActiveGoals({ category: 'Academic', due_date: '2026-12-10' }, [studentGoal], '2026-12-16'), []);
});

test('uses a specified current local date consistently for date-only goal boundaries', () => {
  assert.deepEqual(matchingActiveGoals({ category: 'Academic', due_date: '2026-12-15' }, [studentGoal], '2026-12-15'), [studentGoal]);
  assert.deepEqual(matchingActiveGoals({ category: 'Academic', due_date: '2026-12-15' }, [studentGoal], '2026-12-16'), []);
});
