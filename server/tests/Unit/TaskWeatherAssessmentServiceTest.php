<?php

namespace Tests\Unit;

use App\Models\User;
use App\Services\TaskWeatherAssessmentService;
use App\Services\WeatherFeasibilityService;
use App\Services\WeatherSensitivityClassifier;
use App\Services\WeatherService;
use Carbon\Carbon;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Http;
use Tests\TestCase;

class TaskWeatherAssessmentServiceTest extends TestCase
{
    protected function tearDown(): void
    {
        Carbon::setTestNow();
        parent::tearDown();
    }

    public function test_outdoor_thunderstorm_uses_scheduled_hour_and_marks_task_potentially_impractical(): void
    {
        Carbon::setTestNow('2026-12-03 09:00:00 UTC');
        $service = $this->service($this->day('2026-12-04', 95, 'Thunderstorm', 95, [
            ['time' => '10:00', 'weather_code' => 95, 'weather_condition' => 'Thunderstorm', 'rain_probability' => 95],
            ['time' => '14:00', 'weather_code' => 0, 'weather_condition' => 'Clear', 'rain_probability' => 0],
        ]));

        $result = $service->assessMany([$this->task(1, 'Play basketball outside', [
            'scheduled_start_date' => '2026-12-04', 'scheduled_start_time' => '10:05',
        ])], $this->user())[1];

        $this->assertSame('potentially_impractical', $result['weather_feasibility']['status']);
        $this->assertSame('10:00', $result['scheduled_weather']['time']);
        $this->assertSame('2026-12-04', $result['weather_feasibility']['forecast']['date']);
    }

    public function test_favorable_outdoor_forecast_is_clear_and_online_task_is_not_affected(): void
    {
        Carbon::setTestNow('2026-12-03 09:00:00 UTC');
        $service = $this->service($this->day('2026-12-04', 0, 'Clear', 0));
        $results = $service->assessMany([
            $this->task(1, 'Jog outside', ['scheduled_start_date' => '2026-12-04']),
            $this->task(2, 'Submit assignment online', ['scheduled_start_date' => '2026-12-04']),
        ], $this->user());

        $this->assertSame('clear', $results[1]['weather_feasibility']['status']);
        $this->assertSame('not_affected', $results[2]['weather_feasibility']['status']);
    }

    public function test_indoor_meeting_that_requires_travel_is_assessed_against_adverse_forecast(): void
    {
        Carbon::setTestNow('2026-12-03 09:00:00 UTC');
        $service = $this->service($this->day('2026-12-04', 65, 'Rain', 90));
        $result = $service->assessMany([$this->task(1, 'Attend meeting at campus', [
            'scheduled_start_date' => '2026-12-04',
        ])], $this->user())[1];

        $this->assertSame('indoor', $result['weather_sensitivity']);
        $this->assertTrue($result['requires_travel']);
        $this->assertSame('potentially_impractical', $result['weather_feasibility']['status']);
    }

    public function test_submission_deadline_is_not_used_as_activity_date(): void
    {
        $service = $this->service([$this->day('2026-12-04', 0, 'Clear', 0)]);
        $result = $service->assessMany([$this->task(1, 'Travel to university', [
            'due_date' => '2026-12-04',
        ])], $this->user())[1];

        $this->assertSame('unknown', $result['weather_feasibility']['status']);
        $this->assertStringContainsString('submission deadline', $result['weather_feasibility']['message']);
    }

    public function test_missing_location_forecast_range_and_forecast_failure_are_unknown(): void
    {
        $noLocation = $this->service([])->assessMany([$this->task(1, 'Travel to university', [
            'scheduled_start_date' => '2026-12-04', 'latitude' => null, 'longitude' => null,
        ])], new User())[1];
        $outsideRange = $this->service([])->assessMany([$this->task(2, 'Travel to university', [
            'scheduled_start_date' => '2027-01-10',
        ])], $this->user())[2];

        $this->assertSame('unknown', $noLocation['weather_feasibility']['status']);
        $this->assertSame('unknown', $outsideRange['weather_feasibility']['status']);

        $profile = $this->user();
        $wrongFallback = $this->service($this->day('2026-12-04', 0, 'Clear', 0))
            ->assessMany([$this->task(3, 'Travel to university', [
                'scheduled_start_date' => '2026-12-04', 'location' => 'Different City', 'latitude' => null, 'longitude' => null,
            ])], $profile)[3];
        $this->assertSame('unknown', $wrongFallback['weather_feasibility']['status']);
        $this->assertStringContainsString('wrong place', $wrongFallback['weather_feasibility']['message']);
    }

    public function test_missing_time_keeps_daily_precision_and_missing_hour_is_unknown(): void
    {
        Carbon::setTestNow('2026-12-03 09:00:00 UTC');
        $daily = $this->service($this->day('2026-12-04', 3, 'Partly Cloudy', 10))
            ->assessMany([$this->task(1, 'Travel to university', ['scheduled_start_date' => '2026-12-04'])], $this->user())[1];
        $timeSpecific = $this->service($this->day('2026-12-04', 0, 'Clear', 0))
            ->assessMany([$this->task(2, 'Travel to university', ['scheduled_start_date' => '2026-12-04', 'scheduled_start_time' => '16:00'])], $this->user())[2];

        $this->assertSame('daily', $daily['weather_feasibility']['forecast']['time_precision']);
        $this->assertSame('unknown', $timeSpecific['weather_feasibility']['status']);
    }

    public function test_stale_forecast_is_unknown_and_manual_override_is_preserved(): void
    {
        Carbon::setTestNow('2026-12-03 09:00:00 UTC');
        $staleDay = $this->day('2026-12-04', 0, 'Clear', 0);
        $staleDay['forecast_updated_at'] = now()->subHours(8)->toIso8601String();
        $service = $this->service([$staleDay]);
        $results = $service->assessMany([
            $this->task(1, 'Jog outside', ['scheduled_start_date' => '2026-12-04']),
            $this->task(2, 'Jog outside', ['weather_sensitivity' => 'weather_independent', 'weather_sensitivity_source' => 'user', 'scheduled_start_date' => '2026-12-04']),
        ], $this->user());

        $this->assertSame('unknown', $results[1]['weather_feasibility']['status']);
        $this->assertSame('weather_independent', $results[2]['weather_sensitivity']);
        $this->assertSame('not_affected', $results[2]['weather_feasibility']['status']);
    }

    public function test_highest_ranked_weather_concern_gets_a_real_practical_alternative_without_score_changes(): void
    {
        Carbon::setTestNow('2026-12-03 09:00:00 UTC');
        $service = $this->service($this->day('2026-12-04', 95, 'Thunderstorm', 90));
        $highTask = $this->task(10, 'Outdoor project meeting', ['scheduled_start_date' => '2026-12-04', 'priority_score' => 9.2, 'priority_level' => 'high']);
        $results = $service->assessMany([
            $highTask,
            $this->task(11, 'Prepare thesis slides online', ['scheduled_start_date' => '2026-12-04', 'priority_score' => 6.1, 'priority_level' => 'medium']),
        ], $this->user());

        $this->assertSame(9.2, $highTask['priority_score']);
        $this->assertSame('high', $highTask['priority_level']);
        $this->assertSame('potentially_impractical', $results[10]['weather_feasibility']['status']);
        $this->assertSame(11, $results[10]['weather_feasibility']['alternative']['task_id']);
    }

    public function test_no_alternative_is_reported_instead_of_fabricated(): void
    {
        Carbon::setTestNow('2026-12-03 09:00:00 UTC');
        $service = $this->service($this->day('2026-12-04', 95, 'Thunderstorm', 90));
        $result = $service->assessMany([$this->task(10, 'Hike outdoors', [
            'scheduled_start_date' => '2026-12-04', 'priority_score' => 9,
        ])], $this->user())[10];

        $this->assertNull($result['weather_feasibility']['alternative']);
        $this->assertStringContainsString('No other supplied unfinished task', $result['weather_feasibility']['alternative_message']);
    }

    public function test_a_lower_ranked_sensitive_task_is_still_assessed(): void
    {
        Carbon::setTestNow('2026-12-03 09:00:00 UTC');
        $service = $this->service($this->day('2026-12-04', 95, 'Thunderstorm', 90));
        $results = $service->assessMany([
            $this->task(1, 'Submit report online', ['scheduled_start_date' => '2026-12-04', 'priority_score' => 9]),
            $this->task(2, 'Jog outdoors', ['scheduled_start_date' => '2026-12-04', 'priority_score' => 4]),
        ], $this->user());

        $this->assertSame('not_affected', $results[1]['weather_feasibility']['status']);
        $this->assertSame('potentially_impractical', $results[2]['weather_feasibility']['status']);
    }

    public function test_open_meteo_failure_returns_unknown_without_live_network_access(): void
    {
        Carbon::setTestNow('2026-12-03 09:00:00 UTC');
        Cache::flush();
        Http::fake(['https://api.open-meteo.com/*' => Http::response([], 503)]);
        $service = new TaskWeatherAssessmentService(new WeatherService(), new WeatherSensitivityClassifier(), new WeatherFeasibilityService());
        $result = $service->assessMany([$this->task(1, 'Travel to university', [
            'scheduled_start_date' => '2026-12-04',
        ])], $this->user())[1];

        $this->assertSame('unknown', $result['weather_feasibility']['status']);
        $this->assertStringContainsString('forecast', $result['weather_feasibility']['message']);
        Http::assertSent(fn ($request) => str_starts_with($request->url(), 'https://api.open-meteo.com/'));
    }

    private function service(array $forecast): TaskWeatherAssessmentService
    {
        $weather = new FakeTaskWeatherService($forecast);
        return new TaskWeatherAssessmentService($weather, new WeatherSensitivityClassifier(), new WeatherFeasibilityService());
    }

    private function user(): User
    {
        $user = new User();
        $user->setAttribute('city', 'Test City');
        $user->setAttribute('city_latitude', 9.03);
        $user->setAttribute('city_longitude', 38.74);
        return $user;
    }

    private function task(int $id, string $title, array $overrides = []): array
    {
        return array_merge([
            'id' => $id,
            'title' => $title,
            'description' => null,
            'category' => 'Work',
            'weather_sensitivity' => 'unknown',
            'weather_sensitivity_source' => 'deterministic',
            'latitude' => 9.03,
            'longitude' => 38.74,
            'location' => 'Task Location',
            'status' => 'pending',
            'is_archived' => false,
            'priority_score' => 5.0,
            'due_date' => '2026-12-08',
        ], $overrides);
    }

    private function day(string $date, int $code, string $condition, int $rain, array $hourly = []): array
    {
        return [[
            'date' => $date,
            'weather_code' => $code,
            'weather_condition' => $condition,
            'rain_probability' => $rain,
            'forecast_updated_at' => now()->toIso8601String(),
            'hourly' => $hourly,
        ]];
    }
}

class FakeTaskWeatherService extends WeatherService
{
    public function __construct(private readonly array $forecast)
    {
    }

    public function getForecast(float $latitude, float $longitude): array
    {
        return $this->forecast;
    }
}
