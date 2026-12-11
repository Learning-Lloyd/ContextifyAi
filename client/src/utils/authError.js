const responseText = (error) => {
  const data = error?.response?.data;
  const fieldMessages = Object.values(data?.errors || {}).flat();
  return [data?.message, ...fieldMessages].filter((message) => typeof message === 'string').join(' ');
};

export function getAuthErrorMessage(error, action = 'login') {
  const status = error?.response?.status;
  const details = responseText(error).toLowerCase();

  if (!status) {
    return 'Unable to connect to the server. Check that Contextify is running and try again.';
  }

  if (status === 429) {
    return 'Too many attempts. Please wait a moment and try again.';
  }

  if (action === 'login' && [401, 403, 422].includes(status) && details.includes('verification')) {
    return 'Please verify your email address before signing in. Check your inbox for the verification code.';
  }

  if (action === 'login' && [401, 422].includes(status)) {
    return 'The email or password is incorrect. Please try again.';
  }

  if (action === 'register' && status === 403) {
    return 'New registrations are currently unavailable. Please try again later.';
  }

  if (status >= 500) {
    return 'The server encountered an error. Please try again.';
  }

  if (status === 422) {
    return 'Please check the highlighted fields and try again.';
  }

  return action === 'register'
    ? 'Registration could not be completed. Please try again.'
    : 'Sign-in could not be completed. Please try again.';
}
