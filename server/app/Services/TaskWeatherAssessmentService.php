<?php

namespace App\Services;

use App\Models\User;

/** Resolves a task-specific forecast and advisory without changing task scores. */
class TaskWeatherAssessmentService
{
    public function __construct(
        private readonly WeatherService $weatherService,
        private readonly WeatherSensitivityClassifier $classifier,
        private readonly WeatherFeasibilityService $feasibilityService,
    ) {
    }

    public function prepare(array $task, User $user): array
    {
        $title = (string) ($task['title'] ?? '');
        $description = isset($task['description']) ? (string) $task['description'] : null;
        $category = isset($task['category']) ? (string) $task['category'] : null;
        $source = $task['weather_sensitivity_source'] ?? 'deterministic';
        $manual = $source === 'user';
        $classification = $this->classifier->classify($title, $description, $category);
        $sensitivity = $manual
            ? ($task['weather_sensitivity'] ?? 'unknown')
            : $classification['sensitivity'];

        // A manual "indoor" choice describes the activity, while clear task wording
        // may still establish that getting there requires travel.
        $requiresTravel = match (true) {
            $sensitivity === 'weather_independent' => false,
            $sensitivity === 'travel_dependent' => true,
            default => $this->classifier->requiresTravel($title.' '.($description ?? '')),
        };

        $task['weather_sensitivity'] = $sensitivity;
        $task['weather_sensitivity_source'] = $source;
        $task['weather_sensitivity_explanation'] = $manual
            ? 'You selected this weather sensitivity.'
            : $classification['explanation'];
        $task['requires_travel'] = $requiresTravel;

        // A deadline is not an activity schedule. Only scheduled_start_* is used.
        $activityDate = $this->dateOnly($task['scheduled_start_date'] ?? null);
        $activityTime = $this->timeOnly($task['scheduled_start_time'] ?? null);
        $task['weather_activity_date'] = $activityDate;
        $task['weather_activity_time'] = $activityTime;
        $task['scheduled_weather'] = null;
        $task['weather_assessment_unavailable_reason'] = null;

        $exposed = $sensitivity === 'outdoor' || $sensitivity === 'travel_dependent' || $requiresTravel;
        if (! $exposed || $sensitivity === 'unknown' || $sensitivity === 'weather_independent') {
            return $task;
        }
        if ($activityDate === null) {
            $task['weather_assessment_unavailable_reason'] = 'Add a scheduled activity date to receive a weather assessment. A submission deadline is not treated as an activity time.';
            return $task;
        }

        $hasTaskCoordinates = is_numeric($task['latitude'] ?? null) && is_numeric($task['longitude'] ?? null);
        $taskLocation = trim((string) ($task['location'] ?? ''));
        $profileCity = trim((string) ($user->city ?? ''));
        $differentNamedLocation = $taskLocation !== '' && $profileCity !== ''
            && mb_strtolower($taskLocation) !== mb_strtolower($profileCity);
        if (! $hasTaskCoordinates && $differentNamedLocation) {
            $task['weather_assessment_unavailable_reason'] = 'This task has a different named location but no coordinates; update its location to avoid using weather data for the wrong place.';
            return $task;
        }

        $latitude = $hasTaskCoordinates ? $task['latitude'] : $user->city_latitude;
        $longitude = $hasTaskCoordinates ? $task['longitude'] : $user->city_longitude;
        if (! is_numeric($latitude) || ! is_numeric($longitude)) {
            $task['weather_assessment_unavailable_reason'] = 'Add coordinates for this task location or a saved profile location to receive a weather assessment.';
            return $task;
        }

        $forecast = $this->weatherService->getForecast((float) $latitude, (float) $longitude);
        $day = collect($forecast)->first(fn (array $item) => ($item['date'] ?? null) === $activityDate);
        if (! $day) {
            $task['weather_assessment_unavailable_reason'] = 'A forecast is not available for the scheduled activity date yet.';
            return $task;
        }

        $selected = null;
        if ($activityTime !== null) {
            $selected = collect($day['hourly'] ?? [])
                ->filter(fn (array $hour) => isset($hour['time']) && $hour['time'] !== '')
                ->sortBy(fn (array $hour) => abs(strtotime($hour['time']) - strtotime($activityTime)))
                ->first();
            if (! $selected) {
                $task['weather_assessment_unavailable_reason'] = 'The forecast does not include the scheduled activity time; no time-specific assessment is available.';
                return $task;
            }
        }

        $task['scheduled_weather'] = [
            'date' => $activityDate,
            'time' => $selected['time'] ?? null,
            'location' => $task['location'] ?? $user->city,
            'weather_condition' => $selected['weather_condition'] ?? $day['weather_condition'] ?? null,
            'weather_code' => $selected['weather_code'] ?? $day['weather_code'] ?? null,
            'rain_probability' => $selected['rain_probability'] ?? $day['rain_probability'] ?? null,
            'forecast_updated_at' => $day['forecast_updated_at'] ?? null,
        ];

        return $task;
    }

    public function prepareMany(array $tasks, User $user): array
    {
        return array_map(fn (array $task) => $this->prepare($task, $user), $tasks);
    }

    /** @return array<int|string, array<string, mixed>> keyed by task ID where available */
    public function assessMany(array $tasks, User $user): array
    {
        $prepared = array_map(fn (array $task) => $this->prepare($task, $user), $tasks);
        foreach ($prepared as &$task) {
            $task['weather_feasibility'] = $this->feasibilityService->assess($task);
        }
        unset($task);

        $candidates = collect($prepared)
            ->filter(fn (array $task) => ($task['status'] ?? 'pending') !== 'completed' && ($task['is_archived'] ?? false) !== true)
            ->sort(function (array $left, array $right): int {
                $scoreOrder = ((float) ($right['priority_score'] ?? 0)) <=> ((float) ($left['priority_score'] ?? 0));
                if ($scoreOrder !== 0) return $scoreOrder;
                $leftDate = $left['due_date'] ?? null;
                $rightDate = $right['due_date'] ?? null;
                if ($leftDate !== $rightDate) {
                    if ($leftDate === null) return 1;
                    if ($rightDate === null) return -1;
                    return strcmp((string) $leftDate, (string) $rightDate);
                }
                return ((int) ($left['id'] ?? PHP_INT_MAX)) <=> ((int) ($right['id'] ?? PHP_INT_MAX));
            })->values();

        foreach ($prepared as &$task) {
            if (! in_array($task['weather_feasibility']['status'] ?? null, ['caution', 'potentially_impractical'], true)) continue;
            $alternative = $candidates->first(fn (array $candidate) =>
                ($candidate['id'] ?? null) !== ($task['id'] ?? null)
                && in_array($candidate['weather_feasibility']['status'] ?? null, ['clear', 'not_affected'], true)
            );
            if ($alternative) {
                $task['weather_feasibility']['alternative'] = [
                    'task_id' => $alternative['id'] ?? null,
                    'title' => $alternative['title'] ?? 'Another task',
                    'priority_level' => $alternative['priority_level'] ?? null,
                    'reason' => 'This is the highest-ranked available task in the supplied list with no matching weather concern.',
                ];
            } else {
                $task['weather_feasibility']['alternative'] = null;
                $task['weather_feasibility']['alternative_message'] = 'No other supplied unfinished task has a clear or weather-unaffected forecast.';
            }
        }
        unset($task);

        $result = [];
        foreach ($prepared as $index => $task) {
            $key = $task['id'] ?? $index;
            $result[$key] = array_intersect_key($task, array_flip([
                'weather_sensitivity',
                'weather_sensitivity_source',
                'weather_sensitivity_explanation',
                'requires_travel',
                'weather_activity_date',
                'weather_activity_time',
                'scheduled_weather',
                'weather_assessment_unavailable_reason',
                'weather_feasibility',
            ]));
        }

        return $result;
    }

    private function dateOnly(mixed $value): ?string
    {
        if (! is_string($value) || trim($value) === '') return null;
        return substr($value, 0, 10);
    }

    private function timeOnly(mixed $value): ?string
    {
        if (! is_string($value) || trim($value) === '') return null;
        return substr($value, 0, 5);
    }
}
