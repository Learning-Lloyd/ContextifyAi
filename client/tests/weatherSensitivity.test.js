import test from 'node:test';
import assert from 'node:assert/strict';
import { classifyWeatherSensitivity } from '../src/utils/weatherSensitivity.js';

test('classifies clear indoor, outdoor, travel-dependent, and weather-independent task examples', () => {
  assert.equal(classifyWeatherSensitivity({ title: 'Study for exam' }).sensitivity, 'indoor');
  assert.equal(classifyWeatherSensitivity({ title: 'Go jogging at the park' }).sensitivity, 'outdoor');
  assert.equal(classifyWeatherSensitivity({ title: 'Travel to university' }).sensitivity, 'travel_dependent');
  assert.equal(classifyWeatherSensitivity({ title: 'Submit online assignment' }).sensitivity, 'weather_independent');
});

test('does not guess for ambiguous or incomplete tasks', () => {
  assert.equal(classifyWeatherSensitivity({ title: 'Attend meeting' }).sensitivity, 'unknown');
  assert.equal(classifyWeatherSensitivity({ title: '', description: '' }).sensitivity, 'unknown');
  assert.equal(classifyWeatherSensitivity({ title: 'Prepare a report', category: 'Work' }).sensitivity, 'unknown');
});

test('uses an academic category only with relevant study context and provides an explanation', () => {
  const result = classifyWeatherSensitivity({ title: 'Review lecture notes', category: 'Academic' });
  assert.equal(result.sensitivity, 'indoor');
  assert.match(result.explanation, /academic/i);
});

test('represents an indoor campus activity with separate travel exposure', () => {
  const result = classifyWeatherSensitivity({ title: 'Attend meeting at campus' });
  assert.equal(result.sensitivity, 'indoor');
  assert.equal(result.requires_travel, true);
});
