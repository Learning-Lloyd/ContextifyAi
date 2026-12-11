/**
 * Return active goals whose existing tracker rules match the task's due window
 * and, when configured, its exact category. This is advisory context only.
 */
function localDateString(date = new Date()) {
  const year = date.getFullYear();
  const month = String(date.getMonth() + 1).padStart(2, '0');
  const day = String(date.getDate()).padStart(2, '0');
  return `${year}-${month}-${day}`;
}

export function matchingActiveGoals(task, goals = [], today = localDateString()) {
  if (!task?.due_date || !Array.isArray(goals)) return [];

  return goals.filter((goal) => {
    const active = goal.feedback_state === 'active' || goal.status === 'in_progress';
    const inGoalWindow = goal.starts_on <= task.due_date
      && task.due_date <= goal.ends_on
      && goal.ends_on >= today;
    const categoryMatches = !goal.category
      || goal.category === task.category;

    return active && inGoalWindow && categoryMatches;
  });
}

export function goalMatchBasis(goal) {
  return goal?.category ? 'category and due-date window' : 'due-date window';
}
