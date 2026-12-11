import { Link } from 'react-router-dom';

const labels = {
  clear: 'No weather concern identified',
  caution: 'Weather caution',
  potentially_impractical: 'Potentially impractical',
  unknown: 'Weather status unknown',
};

export default function WeatherFeasibilityNotice({ assessment, compact = false }) {
  if (!assessment || assessment.status === 'not_affected') return null;

  const status = assessment.status || 'unknown';
  const emphasized = status === 'caution' || status === 'potentially_impractical';
  const forecast = assessment.forecast;
  const exposure = assessment.sensitivity === 'indoor' && assessment.requires_travel
    ? 'Indoor activity with required travel'
    : assessment.sensitivity === 'outdoor'
      ? 'Outdoor activity'
      : assessment.sensitivity === 'travel_dependent'
        ? 'Travel-dependent activity'
        : assessment.sensitivity === 'weather_independent'
          ? 'Weather-independent activity'
          : assessment.sensitivity === 'indoor'
            ? 'Indoor activity'
            : 'Exposure not established';

  return (
    <div
      className={`weather-feasibility-notice ${emphasized ? 'is-warning' : status === 'clear' ? 'is-clear' : 'is-unknown'} ${compact ? 'is-compact' : ''}`}
      role="status"
      data-weather-status={status}
    >
      <strong>{labels[status] || labels.unknown}</strong>
      <span>Exposure: {exposure}</span>
      <span>{assessment.message}</span>
      {forecast && (
        <span className="weather-feasibility-forecast">
          {forecast.weather_condition}{forecast.rain_probability != null ? ` · ${forecast.rain_probability}% rain chance` : ''}
          {forecast.location ? ` · ${forecast.location}` : ''}
          {forecast.date ? ` · ${forecast.date}` : ''}
          {forecast.time ? ` at ${forecast.time}` : ' · daily outlook'}
        </span>
      )}
      {assessment.alternative?.title && (
        <span className="weather-feasibility-alternative">
          Suggested practical alternative: {assessment.alternative.task_id ? (
            <Link to={`/tasks/${assessment.alternative.task_id}`}>{assessment.alternative.title}</Link>
          ) : assessment.alternative.title}
          {assessment.alternative.reason ? ` — ${assessment.alternative.reason}` : ''}
        </span>
      )}
      {!assessment.alternative && assessment.alternative_message && <span>{assessment.alternative_message}</span>}
      {emphasized && <span className="weather-feasibility-score-note">Priority score and rank are unchanged.</span>}
    </div>
  );
}
