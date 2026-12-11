import { useEffect, useState } from 'react';
import { FiMapPin, FiSearch } from 'react-icons/fi';
import { weatherService } from '../services/weatherService';

export default function LocationSearch({ value, onChange, error, onQueryChange, onClear, sourceLabel }) {
  const [query, setQuery] = useState(value?.location || '');
  const [results, setResults] = useState([]);
  const [loading, setLoading] = useState(false);
  const [queryActive, setQueryActive] = useState(false);

  useEffect(() => {
    setQuery(value?.location || '');
  }, [value?.location]);

  useEffect(() => {
    if (!queryActive || query.length < 2) {
      setResults([]);
      return undefined;
    }

    const timer = setTimeout(async () => {
      setLoading(true);
      try {
        const data = await weatherService.searchCities(query);
        setResults(data.cities || []);
      } catch {
        setResults([]);
      } finally {
        setLoading(false);
      }
    }, 300);

    return () => clearTimeout(timer);
  }, [query, queryActive]);

  const handleSelect = (city) => {
    onChange({
      location: city.label,
      latitude: city.latitude,
      longitude: city.longitude,
    });
    setQuery(city.label);
    setQueryActive(false);
    setResults([]);
  };

  const handleClear = () => {
    setQuery('');
    setQueryActive(false);
    setResults([]);
    if (onClear) onClear();
    else onChange?.({ location: '', latitude: null, longitude: null });
  };

  return (
    <div className="relative">
      <label className="label">Location</label>
      <div className="leading-icon-field">
        <FiSearch className="input-leading-icon" size={16} aria-hidden="true" />
        <input
          type="text"
          value={query}
          onChange={(e) => {
            const nextQuery = e.target.value;
            setQuery(nextQuery);
            setQueryActive(true);
            onQueryChange?.(nextQuery);
          }}
          placeholder="Search city..."
          className="input input-with-leading-icon"
        />
      </div>
      {onClear && query && <button type="button" className="mt-1 text-xs text-[var(--app-text-secondary)] hover:text-[var(--app-text)]" onClick={handleClear}>No location</button>}
      {loading && <p className="text-xs text-[var(--app-text-muted)] mt-1">Searching cities...</p>}
      {results.length > 0 && (
        <div className="absolute z-20 w-full mt-1 card overflow-hidden shadow-lg">
          {results.map((city) => (
            <button
              key={`${city.latitude}-${city.longitude}`}
              type="button"
              onClick={() => handleSelect(city)}
              className="w-full text-left px-4 py-2.5 hover:bg-[var(--app-hover)] flex items-center gap-2 text-sm transition-colors"
            >
              <FiMapPin className="text-[#111111]" size={14} />
              <span>{city.label}</span>
            </button>
          ))}
        </div>
      )}
      {value?.location && (
        <p className="text-xs text-[#111111] mt-2 flex items-center gap-1">
          <FiMapPin size={12} /> Selected: {value.location}
        </p>
      )}
      {value?.location && sourceLabel && <p className="text-xs text-[var(--app-text-muted)] mt-1">Source: {sourceLabel}</p>}
      {error && <p className="form-error">{error}</p>}
    </div>
  );
}
