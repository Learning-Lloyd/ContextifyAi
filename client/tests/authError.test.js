import assert from 'node:assert/strict';
import { describe, it } from 'node:test';
import { getAuthErrorMessage } from '../src/utils/authError.js';

describe('authentication error messages', () => {
  it('explains a network failure without exposing internal details', () => {
    assert.match(getAuthErrorMessage({ code: 'ERR_NETWORK' }, 'register'), /Unable to connect/);
  });

  it('explains login credential failures', () => {
    assert.match(getAuthErrorMessage({ response: { status: 422 } }, 'login'), /email or password is incorrect/i);
  });

  it('explains email verification requirements', () => {
    assert.match(getAuthErrorMessage({ response: { status: 422, data: { message: 'Email verification is required.' } } }, 'login'), /verify your email/i);
  });

  it('explains rate limiting', () => {
    assert.match(getAuthErrorMessage({ response: { status: 429 } }, 'login'), /Too many attempts/);
  });

  it('does not display internal server exception text', () => {
    const message = getAuthErrorMessage({ response: { status: 500, data: { message: 'SQLSTATE database password leaked' } } }, 'register');
    assert.match(message, /server encountered an error/i);
    assert.doesNotMatch(message, /SQLSTATE|password leaked/i);
  });

  it('does not mistake registration mail failure for a login verification prompt', () => {
    const message = getAuthErrorMessage({ response: { status: 503, data: { message: 'Verification email could not be delivered.' } } }, 'register');
    assert.match(message, /server encountered an error/i);
    assert.doesNotMatch(message, /verify your email/i);
  });
});
