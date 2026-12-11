import { useEffect, useRef, useState } from 'react';
import { FiArrowLeft, FiCheck, FiPlus, FiTrash2, FiX } from 'react-icons/fi';
import LocationSearch from './LocationSearch';
import { classifyWeatherSensitivity, weatherSensitivityLabels } from '../utils/weatherSensitivity';
import { taskService } from '../services/taskService';
import { applyAutomaticDueDate, confirmQuickAddDueDate, detectTaskDueDate, formatDateChoice, getBrowserTimezone, initializeQuickAddDueDate, setQuickAddManualDueDate, updateQuickAddTitleDueDate } from '../utils/taskDateAutofill';

const createUuid = () => {
  if (globalThis.crypto?.randomUUID) return globalThis.crypto.randomUUID();
  return 'xxxxxxxx-xxxx-4xxx-yxxx-xxxxxxxxxxxx'.replace(/[xy]/g, (char) => {
    const value = Math.floor(Math.random() * 16);
    return (char === 'x' ? value : (value & 0x3) | 0x8).toString(16);
  });
};

export default function QuickAddTasksModal({ isOpen, onClose, onSubmit, user, categories = [], loading = false }) {
  const [step, setStep] = useState('compose');
  const [titles, setTitles] = useState('');
  const [commonDueDate, setCommonDueDate] = useState('');
  const [commonCategory, setCommonCategory] = useState('');
  const [commonStartDate, setCommonStartDate] = useState('');
  const [commonLocation, setCommonLocation] = useState({ location: '', latitude: null, longitude: null });
  const [commonLocationMode, setCommonLocationMode] = useState('none');
  const [rows, setRows] = useState([]);
  const [error, setError] = useState('');
  const [previewLoading, setPreviewLoading] = useState(false);
  const previewRequestIdRef = useRef(0);
  const submitKeyRef = useRef(null);
  const userRef = useRef(user);
  userRef.current = user;
  const profileCity = user?.city || '';
  const timezone = getBrowserTimezone(user?.timezone || user?.time_zone);

  useEffect(() => {
    if (!isOpen) return;
    const currentUser = userRef.current;
    setStep('compose');
    setTitles('');
    setCommonDueDate('');
    setCommonCategory('');
    setCommonStartDate('');
    setCommonLocation({ location: currentUser?.city || '', latitude: currentUser?.city_latitude ?? null, longitude: currentUser?.city_longitude ?? null });
    setCommonLocationMode(currentUser?.city ? 'profile' : 'none');
    setRows([]);
    setError('');
    setPreviewLoading(false);
    previewRequestIdRef.current += 1;
    submitKeyRef.current = null;
  }, [isOpen]);

  const previewSignature = JSON.stringify(rows.map(({ title, due_date }) => ({ title, due_date })));
  useEffect(() => {
    const requestId = ++previewRequestIdRef.current;
    const previewTasks = JSON.parse(previewSignature);
    if (!isOpen || step !== 'review' || previewTasks.length === 0 || previewTasks.some((row) => !row.title.trim() || !row.due_date)) {
      setPreviewLoading(false);
      return undefined;
    }

    const timer = setTimeout(async () => {
      setPreviewLoading(true);
      try {
        const result = await taskService.previewMany({
          tasks: previewTasks.map(({ title, due_date }) => ({ title: title.trim(), due_date })),
        });
        if (requestId !== previewRequestIdRef.current) return;
        setRows((current) => current.map((row, index) => ({ ...row, preview: result.previews?.[index] || null })));
      } catch {
        if (requestId === previewRequestIdRef.current) {
          setRows((current) => current.map((row) => ({ ...row, preview: null })));
        }
      } finally {
        if (requestId === previewRequestIdRef.current) setPreviewLoading(false);
      }
    }, 250);

    return () => clearTimeout(timer);
  }, [isOpen, step, previewSignature]);

  if (!isOpen) return null;

  const reviewTasks = () => {
    setError('');
    const taskTitles = titles.split(/\r?\n/).map((title) => title.trim()).filter(Boolean);
    if (!taskTitles.length) {
      setError('Enter at least one task title.');
      return;
    }
    if (taskTitles.length > 20) {
      setError('Add up to 20 tasks at a time.');
      return;
    }
    const normalized = taskTitles.map((title) => title.toLocaleLowerCase());
    if (new Set(normalized).size !== normalized.length) {
      setError('There are duplicate titles. Remove or edit duplicate lines before reviewing.');
      return;
    }
    setRows(taskTitles.map((title, index) => {
      return {
        clientId: `${Date.now()}-${index}`,
        ...initializeQuickAddDueDate(title, commonDueDate, { timezone }),
        title,
        category: commonCategory,
        scheduled_start_date: commonStartDate,
        location: commonLocation.location,
        latitude: commonLocation.latitude,
        longitude: commonLocation.longitude,
        location_mode: commonLocationMode,
        weather_sensitivity_mode: 'automatic',
        weather_sensitivity: 'unknown',
      };
    }));
    submitKeyRef.current = null;
    setStep('review');
  };

  const updateRow = (clientId, changes) => {
    setRows((current) => current.map((row) => {
      if (row.clientId !== clientId) return row;
      let next = { ...row, ...changes };
      if ('title' in changes && !('due_date' in changes) && row.due_date_mode === 'automatic') {
        next = updateQuickAddTitleDueDate(row, changes.title, { timezone });
      }
      if ('due_date' in changes && !('due_date_mode' in changes)) {
        next = setQuickAddManualDueDate(next, changes.due_date);
      }
      if ('title' in changes || 'due_date' in changes) next.preview = null;
      return next;
    }));
    submitKeyRef.current = null;
    setError('');
  };

  const detectRowDeadlineAgain = (row) => {
    const detection = detectTaskDueDate(row.title, '', { timezone });
    const automaticDate = applyAutomaticDueDate({ mode: 'automatic', dueDate: row.due_date, autoApplied: row.auto_due_date_applied }, detection);
    updateRow(row.clientId, {
      due_date: automaticDate.dueDate,
      due_date_mode: 'automatic',
      auto_due_date_applied: automaticDate.autoApplied,
      date_detection: detection,
    });
  };

  const addBlankRow = () => {
    if (rows.length >= 20) return;
    const dueDateMode = commonDueDate ? 'shared' : 'automatic';
    setRows((current) => [...current, {
      clientId: `${Date.now()}-${Math.random()}`,
      title: '', due_date: commonDueDate, due_date_mode: dueDateMode,
      auto_due_date_applied: false, date_detection: { status: 'none' }, category: commonCategory,
      scheduled_start_date: commonStartDate, location: commonLocation.location,
      latitude: commonLocation.latitude, longitude: commonLocation.longitude,
      location_mode: commonLocationMode, weather_sensitivity_mode: 'automatic', weather_sensitivity: 'unknown',
    }]);
  };

  const saveTasks = async () => {
    if (loading) return;
    const invalidIndex = rows.findIndex((row) => !row.title.trim() || !row.due_date || (row.scheduled_start_date && row.due_date < row.scheduled_start_date));
    if (invalidIndex !== -1) {
      const row = rows[invalidIndex];
      setError(row.scheduled_start_date && row.due_date && row.due_date < row.scheduled_start_date
        ? `Task ${invalidIndex + 1} due date must be on or after its scheduled date.`
        : `Task ${invalidIndex + 1} needs a title and due date.`);
      return;
    }
    setError('');
    submitKeyRef.current ||= createUuid();
    try {
      await onSubmit({
        idempotency_key: submitKeyRef.current,
        tasks: rows.map((row) => ({
          title: row.title.trim(),
          due_date: row.due_date,
          category: row.category || null,
          scheduled_start_date: row.scheduled_start_date || null,
          location: row.location || null,
          latitude: row.latitude,
          longitude: row.longitude,
          location_mode: row.location_mode,
          weather_sensitivity_mode: row.weather_sensitivity_mode,
          ...(row.weather_sensitivity_mode === 'manual' ? { weather_sensitivity: row.weather_sensitivity } : {}),
        })),
      });
      submitKeyRef.current = null;
      onClose();
    } catch (submitError) {
      setError(submitError.response?.data?.message || 'The tasks could not be saved. Your review is still here; try again.');
    }
  };

  return (
    <div className="task-modal-backdrop fixed inset-0 z-50 flex items-center justify-center p-3 sm:p-6">
      <button type="button" className="absolute inset-0 modal-overlay" onClick={loading ? undefined : onClose} aria-label="Close quick add" />
      <section className="task-modal-shell relative w-full max-w-4xl animate-fade-in" role="dialog" aria-modal="true" aria-labelledby="quick-add-title">
        <header className="task-modal-header">
          <div className="task-modal-heading-group">
            <span className="task-modal-icon"><FiPlus size={20} /></span>
            <div><p className="task-modal-eyebrow">QUICK TASK ENTRY</p><h2 id="quick-add-title">Quick Add Multiple Tasks</h2><p>Enter titles once, review shared details, then save the whole batch.</p></div>
          </div>
          <button type="button" onClick={onClose} className="task-modal-close" aria-label="Close quick add" disabled={loading}><FiX size={18} /></button>
        </header>

        <div className="task-modal-form task-modal-scroll p-4 sm:p-6">
          {error && <p role="alert" className="mb-4 rounded-lg border border-red-300 bg-red-50 p-3 text-sm text-red-700 dark:border-red-800 dark:bg-red-950/30 dark:text-red-200">{error}</p>}
          {step === 'compose' ? (
            <div className="space-y-4">
              <label className="label block" htmlFor="quick-task-titles">Task titles <span>(one per line, up to 20)</span>
                <textarea id="quick-task-titles" className="input mt-1 min-h-40 w-full" value={titles} onChange={(event) => setTitles(event.target.value)} placeholder={'Study for database exam\nFinish capstone presentation\nBuy groceries'} />
              </label>
              <div className="grid gap-4 sm:grid-cols-2">
                <label className="label" htmlFor="quick-common-due">Common due date <span>(optional; applies to every row)</span><input id="quick-common-due" className="input mt-1" type="date" value={commonDueDate} onChange={(event) => setCommonDueDate(event.target.value)} /></label>
                <label className="label" htmlFor="quick-common-category">Common category <span>(optional)</span><select id="quick-common-category" className="input mt-1" value={commonCategory} onChange={(event) => setCommonCategory(event.target.value)}><option value="">No common category</option>{[...new Set(['Academic', 'Personal', 'Work', ...categories])].map((category) => <option key={category} value={category}>{category}</option>)}</select></label>
                <label className="label" htmlFor="quick-common-start">Common scheduled date <span>(optional)</span><input id="quick-common-start" className="input mt-1" type="date" value={commonStartDate} onChange={(event) => setCommonStartDate(event.target.value)} /></label>
                <div className="rounded-xl border border-[var(--app-border)] bg-[var(--app-muted)]/30 p-3 text-xs text-[var(--app-text-secondary)]">Priority factors are calculated by Contextify when the batch is saved. No importance score or duration is invented here.</div>
              </div>
              <p className="text-xs text-[var(--app-text-secondary)]">If you leave the common due date empty, Contextify detects a clear date in each title. Review or enter a date for any row that remains blank.</p>
              <div className="rounded-xl border border-[var(--app-border)] p-3">
                <LocationSearch value={commonLocation} onChange={(location) => { setCommonLocation(location); setCommonLocationMode('custom'); }} onQueryChange={(location) => { setCommonLocation({ location, latitude: null, longitude: null }); setCommonLocationMode(location.trim() ? 'custom' : 'none'); }} onClear={() => { setCommonLocation({ location: '', latitude: null, longitude: null }); setCommonLocationMode('none'); }} sourceLabel={commonLocationMode === 'profile' ? 'Your saved Profile location' : ''} />
                {profileCity && commonLocationMode !== 'profile' && <button type="button" className="mt-2 text-xs font-semibold text-blue-600 hover:underline" onClick={() => { setCommonLocation({ location: profileCity, latitude: user.city_latitude ?? null, longitude: user.city_longitude ?? null }); setCommonLocationMode('profile'); }}>Use saved Profile location for all tasks</button>}
              </div>
              <div className="flex justify-end"><button type="button" className="btn btn-primary" onClick={reviewTasks}>Review tasks <FiCheck /></button></div>
            </div>
          ) : (
            <div className="space-y-3">
              <div className="flex flex-wrap items-center justify-between gap-2"><p className="text-sm text-[var(--app-text-secondary)]">Review each row. Dates and categories can be adjusted before saving.</p><button type="button" className="btn btn-secondary btn-sm" onClick={addBlankRow} disabled={rows.length >= 20}><FiPlus /> Add row</button></div>
              {rows.map((row, index) => {
                const detected = classifyWeatherSensitivity(row);
                return <article key={row.clientId} className="rounded-xl border border-[var(--app-border)] bg-[var(--app-bg)] p-3 sm:p-4">
                  <div className="mb-3 flex items-center justify-between"><strong className="text-xs uppercase tracking-wide text-[var(--app-text-muted)]">Task {index + 1}</strong><button type="button" className="btn btn-ghost btn-icon" aria-label={`Remove task ${index + 1}`} onClick={() => { setRows((current) => current.filter((item) => item.clientId !== row.clientId)); submitKeyRef.current = null; }}><FiTrash2 /></button></div>
                  <div className="grid gap-3 sm:grid-cols-2">
                    <label className="label sm:col-span-2">Title<input className="input mt-1" value={row.title} maxLength={255} onChange={(event) => updateRow(row.clientId, { title: event.target.value })} /></label>
                    <div className="label">Due date <span className="task-required">Required</span><input className="input mt-1" type="date" value={row.due_date} onChange={(event) => updateRow(row.clientId, { due_date: event.target.value })} />
                      {row.due_date_mode === 'shared' && <p className="mt-1 text-xs text-[var(--app-text-muted)]">Using the shared date. Changing this row overrides it.</p>}
                      {row.date_detection?.status === 'found' && <p className="mt-1 text-xs text-[var(--app-text-secondary)]" role="status">{row.date_detection.expression?.toLowerCase() === 'next week' ? `“Next week” is interpreted as Sunday, ${formatDateChoice(row.due_date)}.` : 'Due date detected from title.'}</p>}
                      {row.date_detection?.status === 'suggested' && <div className="mt-1 flex flex-wrap items-center gap-2 text-xs" role="status"><span>Confirm this possible deadline:</span>{row.date_detection.candidates.map((candidate) => <button key={candidate.date} type="button" className="font-semibold text-blue-600 hover:underline" onClick={() => updateRow(row.clientId, confirmQuickAddDueDate(row, candidate.date))}>{formatDateChoice(candidate.date)}</button>)}</div>}
                      {row.date_detection?.status === 'ambiguous' && <div className="mt-1 flex flex-wrap items-center gap-2 text-xs" role="status"><span>Confirm the date:</span>{row.date_detection.candidates.map((candidate) => <button key={candidate.date} type="button" className="font-semibold text-blue-600 hover:underline" onClick={() => updateRow(row.clientId, confirmQuickAddDueDate(row, candidate.date))}>{formatDateChoice(candidate.date)}</button>)}</div>}
                      {row.date_detection?.status === 'invalid' && <p className="mt-1 text-xs text-red-600">The date in this title is invalid. Choose a due date.</p>}
                      {['manual', 'confirmed'].includes(row.date_detection?.status) && <button type="button" className="mt-1 text-xs font-semibold text-blue-600 hover:underline" onClick={() => detectRowDeadlineAgain(row)}>Detect from title again</button>}
                    </div>
                    <label className="label">Category<select className="input mt-1" value={row.category} onChange={(event) => updateRow(row.clientId, { category: event.target.value })}><option value="">No category</option>{[...new Set(['Academic', 'Personal', 'Work', ...categories])].map((category) => <option key={category} value={category}>{category}</option>)}</select></label>
                    <label className="label">Scheduled date <span>(optional)</span><input className="input mt-1" type="date" value={row.scheduled_start_date} onChange={(event) => updateRow(row.clientId, { scheduled_start_date: event.target.value })} /></label>
                    <div><LocationSearch value={{ location: row.location, latitude: row.latitude, longitude: row.longitude }} onChange={(location) => updateRow(row.clientId, { ...location, location_mode: 'custom' })} onQueryChange={(location) => updateRow(row.clientId, { location, latitude: null, longitude: null, location_mode: location.trim() ? 'custom' : 'none' })} onClear={() => updateRow(row.clientId, { location: '', latitude: null, longitude: null, location_mode: 'none' })} sourceLabel={row.location_mode === 'profile' ? 'Your saved Profile location' : ''} /></div>
                    <div className="sm:col-span-2 rounded-lg bg-[var(--app-muted)]/40 p-3">
                      {row.weather_sensitivity_mode === 'automatic' ? <><p className="text-sm font-semibold text-[var(--app-text)]">Automatically detected: {weatherSensitivityLabels[detected.sensitivity]}</p><p className="mt-1 text-xs text-[var(--app-text-secondary)]">{detected.explanation}</p><button type="button" className="mt-2 text-xs font-semibold text-blue-600 hover:underline" onClick={() => updateRow(row.clientId, { weather_sensitivity_mode: 'manual', weather_sensitivity: detected.sensitivity })}>Change</button></> : <><p className="label">Weather sensitivity</p><select className="input mt-1" value={row.weather_sensitivity} onChange={(event) => updateRow(row.clientId, { weather_sensitivity: event.target.value })}>{Object.entries(weatherSensitivityLabels).map(([value, label]) => <option key={value} value={value}>{label}</option>)}</select><button type="button" className="mt-2 text-xs font-semibold text-blue-600 hover:underline" onClick={() => updateRow(row.clientId, { weather_sensitivity_mode: 'automatic' })}>Use automatic detection</button></>}
                      {row.preview ? <p className="mt-1 text-xs text-[var(--app-text-secondary)]">Estimated score: <strong>{Number(row.preview.priority_score).toFixed(2)} · {row.preview.priority_level}</strong> · urgency {row.preview.urgency}/10 · workload {row.preview.current_workload}/10. The final score is recalculated for the complete batch when saved.</p> : <p className="mt-1 text-xs text-[var(--app-text-muted)]">{previewLoading ? 'Estimating factors…' : 'Contextify will calculate this task’s factors and priority when saved.'}</p>}
                    </div>
                  </div>
                </article>;
              })}
              <div className="flex flex-wrap justify-between gap-2 pt-2"><button type="button" className="btn btn-secondary" onClick={() => setStep('compose')} disabled={loading}><FiArrowLeft /> Back</button><button type="button" className="btn btn-primary" onClick={saveTasks} disabled={loading || rows.length === 0}>{loading ? 'Saving tasks…' : `Save ${rows.length} tasks`}</button></div>
            </div>
          )}
        </div>
      </section>
    </div>
  );
}
