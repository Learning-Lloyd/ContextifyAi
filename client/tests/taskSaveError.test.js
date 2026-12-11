import test from 'node:test';
import assert from 'node:assert/strict';
import { taskSaveErrorMessage } from '../src/utils/taskSaveError.js';

test('shows the first Laravel validation error', () => {
  assert.equal(taskSaveErrorMessage({
    response: { status: 422, data: { errors: { scheduled_start_date: ['Choose a valid date.'] } } },
  }), 'Choose a valid date.');
});

test('shows server status without exposing database exception details', () => {
  const message = taskSaveErrorMessage({
    response: { status: 500, data: { message: 'SQLSTATE: private database exception' } },
  });

  assert.match(message, /HTTP 500/);
  assert.doesNotMatch(message, /SQLSTATE|private database exception/);
});

test('distinguishes a network failure from an API response', () => {
  assert.match(taskSaveErrorMessage(new Error('network down')), /could not reach the server/i);
});
