<?php

namespace Tests\Unit;

use App\Services\DecisionService;
use App\Services\WeatherFeasibilityService;
use Carbon\Carbon;
use Tests\TestCase;

class WeatherFeasibilityServiceTest extends TestCase
{
    protected function tearDown(): void
    {
        Carbon::setTestNow();
        parent::tearDown();
    }

    public function test_only_user_confirmed_sensitive_tasks_receive_a_weather_assessment(): void
    {
        Carbon::setTestNow(Carbon::parse('2026-12-03 09:00:00', 'UTC'));
        $service = app(WeatherFeasibilityService::class);
        $forecast = [
            'date' => '2026-12-04',
            'weather_condition' => 'Thunderstorm',
            'rain_probability' => 90,
            'forecast_updated_at' => now()->toIso8601String(),
        ];

        $unknown = $service->assess([
            'title' => 'Run outside',
            'weather_sensitivity' => 'unknown',
            'due_date' => '2026-12-04',
            'weather_activity_date' => '2026-12-04',
            'scheduled_weather' => $forecast,
        ]);
        $indoor = $service->assess([
            'weather_sensitivity' => 'indoor',
            'due_date' => '2026-12-04',
            'scheduled_weather' => $forecast,
        ]);
        $outdoor = $service->assess([
            'weather_sensitivity' => 'outdoor',
            'due_date' => '2026-12-04',
            'weather_activity_date' => '2026-12-04',
            'scheduled_weather' => $forecast,
        ]);

        $this->assertSame('unknown', $unknown['status']);
        $this->assertSame('not_affected', $indoor['status']);
        $this->assertSame('potentially_impractical', $outdoor['status']);
        $this->assertSame(90, $outdoor['forecast']['rain_probability']);
    }

    public function test_missing_stale_or_wrong_date_forecasts_are_never_reported_as_clear(): void
    {
        Carbon::setTestNow(Carbon::parse('2026-12-03 09:00:00', 'UTC'));
        $service = app(WeatherFeasibilityService::class);
        $base = ['weather_sensitivity' => 'travel_dependent', 'due_date' => '2026-12-04', 'weather_activity_date' => '2026-12-04'];

        $missing = $service->assess($base);
        $wrongDate = $service->assess($base + ['scheduled_weather' => [
            'date' => '2026-12-05', 'weather_condition' => 'Clear', 'rain_probability' => 0,
            'forecast_updated_at' => now()->toIso8601String(),
        ]]);
        $stale = $service->assess($base + ['scheduled_weather' => [
            'date' => '2026-12-04', 'weather_condition' => 'Clear', 'rain_probability' => 0,
            'forecast_updated_at' => now()->subHours(8)->toIso8601String(),
        ]]);

        $this->assertSame('unknown', $missing['status']);
        $this->assertSame('unknown', $wrongDate['status']);
        $this->assertSame('unknown', $stale['status']);
    }

    public function test_weather_caution_and_alternative_do_not_change_official_score_or_rank(): void
    {
        Carbon::setTestNow(Carbon::parse('2026-12-03 09:00:00', 'UTC'));
        $result = app(DecisionService::class)->prioritizeMultiple([
            [
                'id' => 10, 'title' => 'Outdoor task', 'status' => 'pending',
                'importance' => 8, 'urgency' => 7, 'time_availability' => 6, 'current_workload' => 5,
                'due_date' => '2026-12-04', 'weather_sensitivity' => 'outdoor',
                'weather_activity_date' => '2026-12-04',
                'scheduled_weather' => [
                    'date' => '2026-12-04', 'weather_condition' => 'Rain', 'rain_probability' => 85,
                    'forecast_updated_at' => now()->toIso8601String(),
                ],
            ],
            [
                'id' => 11, 'title' => 'Indoor task', 'status' => 'pending',
                'importance' => 5, 'urgency' => 5, 'time_availability' => 5, 'current_workload' => 5,
                'due_date' => '2026-12-05', 'weather_sensitivity' => 'indoor',
            ],
        ]);

        $top = $result['ranked_tasks'][0];
        $this->assertSame(10, $top['id']);
        $this->assertSame(7.0, $top['priority_score']);
        $this->assertSame('caution', $top['weather_feasibility']['status']);
        $this->assertSame(11, $top['weather_feasibility']['alternative']['task_id']);
    }
}
