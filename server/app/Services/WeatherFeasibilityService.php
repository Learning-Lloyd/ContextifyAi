<?php

namespace App\Services;

use Carbon\CarbonImmutable;
use Throwable;

class WeatherFeasibilityService
{
    /**
     * Assess weather-exposed activities using the forecast for the scheduled activity.
     * This advisory is separate from, and never changes, the official score.
     */
    public function assess(array $task): array
    {
        $sensitivity = $task['weather_sensitivity'] ?? 'unknown';
        $sensitivity = in_array($sensitivity, ['indoor', 'outdoor', 'travel_dependent', 'weather_independent'], true)
            ? $sensitivity
            : 'unknown';

        $requiresTravel = (bool) ($task['requires_travel'] ?? $sensitivity === 'travel_dependent');
        if ($sensitivity === 'weather_independent' || ($sensitivity === 'indoor' && ! $requiresTravel)) {
            return [
                'status' => 'not_affected',
                'sensitivity' => $sensitivity,
                'requires_travel' => false,
                'message' => 'No weather-related constraint was identified for this task.',
                'forecast' => null,
            ];
        }

        if ($sensitivity === 'unknown') {
            return [
                'status' => 'unknown',
                'sensitivity' => 'unknown',
                'requires_travel' => false,
                'message' => 'Set this task’s weather sensitivity to receive a weather feasibility advisory.',
                'forecast' => null,
            ];
        }

        // A submission deadline is never substituted for a scheduled activity date.
        $activityDate = $task['weather_activity_date'] ?? $task['scheduled_start_date'] ?? null;
        $forecast = $task['scheduled_weather'] ?? null;
        if (! is_array($forecast) || empty($activityDate) || ($forecast['date'] ?? null) !== (string) $activityDate) {
            return $this->unavailable($sensitivity, $requiresTravel, $task['weather_assessment_unavailable_reason'] ?? (empty($activityDate)
                ? 'Add a scheduled activity date to receive a weather assessment. A submission deadline is not treated as an activity time.'
                : 'No forecast is available for this task’s scheduled activity date.'));
        }

        if (! is_string($forecast['forecast_updated_at'] ?? null) || trim($forecast['forecast_updated_at']) === '') {
            return $this->unavailable($sensitivity, $requiresTravel, 'The forecast timestamp is missing or invalid.');
        }

        try {
            $updatedAt = CarbonImmutable::parse($forecast['forecast_updated_at']);
        } catch (Throwable) {
            return $this->unavailable($sensitivity, $requiresTravel, 'The forecast timestamp is missing or invalid.');
        }

        $maxAge = max(1, (int) config('weather_feasibility.max_forecast_age_minutes', 360));
        if ($updatedAt->lt(now()->subMinutes($maxAge)) || $updatedAt->gt(now()->addMinutes(5))) {
            return $this->unavailable($sensitivity, $requiresTravel, 'The forecast is stale; refresh it before relying on an advisory.');
        }

        $condition = trim((string) ($forecast['weather_condition'] ?? ''));
        $rain = $forecast['rain_probability'] ?? null;
        $rain = is_numeric($rain) ? (int) $rain : null;
        if ($rain !== null && ($rain < 0 || $rain > 100)) {
            $rain = null;
        }

        $code = is_numeric($forecast['weather_code'] ?? null) ? (int) $forecast['weather_code'] : null;
        if (($condition === '' && $code === null) || ($rain === null && ! $this->hasHazardCondition($condition) && $code === null)) {
            return $this->unavailable($sensitivity, $requiresTravel, 'The forecast does not contain enough information to assess feasibility.');
        }

        $threshold = max(1, min(100, (int) config('weather_feasibility.rain_caution_probability', 60)));
        $severe = in_array($code, [65, 67, 75, 82, 86], true) || ($code !== null && $code >= 95 && $code <= 99)
            || preg_match('/thunderstorm|heavy rain|heavy snow/i', $condition);
        $hazard = $severe
            || ($rain !== null && $rain >= $threshold)
            || preg_match('/drizzle|snow/i', $condition)
            || (($requiresTravel || $sensitivity === 'travel_dependent') && preg_match('/fog/i', $condition));

        $summary = [
            'date' => $forecast['date'],
            'time' => $forecast['time'] ?? null,
            'location' => $forecast['location'] ?? ($task['location'] ?? null),
            'weather_condition' => $condition,
            'weather_code' => $code,
            'rain_probability' => $rain,
            'time_precision' => empty($forecast['time']) ? 'daily' : 'hourly',
            'forecast_updated_at' => $updatedAt->toIso8601String(),
        ];

        $status = ! $hazard ? 'clear' : ($severe ? 'potentially_impractical' : 'caution');

        return [
            'status' => $status,
            'sensitivity' => $sensitivity,
            'requires_travel' => $requiresTravel,
            'message' => match ($status) {
                'potentially_impractical' => 'The forecast indicates severe conditions that could make this activity or required travel impractical. Consider another plan; this is advisory, not an official warning.',
                'caution' => 'The forecast indicates a possible weather constraint for this activity or required travel.',
                default => 'The available forecast shows no configured weather concern for this activity.',
            },
            'forecast' => $summary,
        ];
    }

    private function hasHazardCondition(string $condition): bool
    {
        return (bool) preg_match('/drizzle|rain|storm|thunder|snow|fog/i', $condition);
    }

    private function unavailable(string $sensitivity, bool $requiresTravel, string $message): array
    {
        return [
            'status' => 'unknown',
            'sensitivity' => $sensitivity,
            'requires_travel' => $requiresTravel,
            'message' => $message,
            'forecast' => null,
        ];
    }
}
