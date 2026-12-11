<?php

namespace App\Services;

use App\Models\Task;
use App\Models\User;
use Illuminate\Validation\ValidationException;

class TaskContextInputResolver
{
    public function __construct(private readonly WeatherSensitivityClassifier $classifier)
    {
    }

    /** @param array<string, mixed> $data @return array<string, mixed> */
    public function forCreate(User $user, array $data): array
    {
        $data = $this->resolveLocation($user, $data, true);

        return $this->resolveSensitivity($data, null);
    }

    /** @param array<string, mixed> $data @return array<string, mixed> */
    public function forUpdate(User $user, array $data, Task $task): array
    {
        $data = $this->resolveLocation($user, $data, false);

        return $this->resolveSensitivity($data, $task);
    }

    /** @param array<string, mixed> $data @return array<string, mixed> */
    private function resolveLocation(User $user, array $data, bool $creating): array
    {
        $mode = $data['location_mode'] ?? null;
        unset($data['location_mode']);

        if ($mode === 'none') {
            $data['location'] = null;
            $data['latitude'] = null;
            $data['longitude'] = null;
        } elseif ($mode === 'profile') {
            $this->useProfileLocation($data, $user);
        } elseif ($mode === null && $creating) {
            $hasSpecificLocation = ! empty($data['location'])
                || ($data['latitude'] ?? null) !== null
                || ($data['longitude'] ?? null) !== null;

            if (! $hasSpecificLocation) {
                $this->useProfileLocation($data, $user);
            }
        }

        return $data;
    }

    /** @param array<string, mixed> $data */
    private function useProfileLocation(array &$data, User $user): void
    {
        $data['location'] = $user->city ?: null;
        $data['latitude'] = $user->city_latitude;
        $data['longitude'] = $user->city_longitude;
    }

    /** @param array<string, mixed> $data @return array<string, mixed> */
    private function resolveSensitivity(array $data, ?Task $existingTask): array
    {
        $mode = $data['weather_sensitivity_mode'] ?? null;
        unset($data['weather_sensitivity_mode']);

        $hasSensitivity = array_key_exists('weather_sensitivity', $data);
        if ($mode === 'manual' || ($mode === null && $hasSensitivity)) {
            $sensitivity = $data['weather_sensitivity'] ?? 'unknown';
            if (! in_array($sensitivity, ['indoor', 'outdoor', 'travel_dependent', 'weather_independent', 'unknown'], true)) {
                throw ValidationException::withMessages(['weather_sensitivity' => ['Choose a supported weather sensitivity.']]);
            }
            $data['weather_sensitivity'] = $sensitivity;
            $data['weather_sensitivity_source'] = 'user';

            return $data;
        }

        if ($mode === 'automatic' || $existingTask === null) {
            $classification = $this->classifier->classify(
                (string) ($data['title'] ?? $existingTask?->title ?? ''),
                $data['description'] ?? $existingTask?->description,
                $data['category'] ?? $existingTask?->category
            );
            $data['weather_sensitivity'] = $classification['sensitivity'];
            $data['weather_sensitivity_source'] = $classification['source'];

            return $data;
        }

        unset($data['weather_sensitivity']);
        return $data;
    }
}
