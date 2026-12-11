export function taskSaveErrorMessage(error) {
  const status = Number(error?.response?.status);
  const responseData = error?.response?.data || {};
  const validationMessage = Object.values(responseData.errors || {})
    .flat()
    .find((message) => typeof message === 'string' && message.trim());

  if (status === 422) {
    return validationMessage || responseData.message || 'Please check the highlighted task details.';
  }

  if (status >= 500) {
    return `The server could not save this task (HTTP ${status}). Please try again. If the problem continues, contact support.`;
  }

  if (!error?.response) {
    return 'Contextify could not reach the server. Check that the local application is running, then try again.';
  }

  if (typeof responseData.message === 'string' && responseData.message.trim()) {
    return responseData.message;
  }

  return `The task could not be saved (HTTP ${status || 'unknown'}). Please check the details and try again.`;
}
