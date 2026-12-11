<?php

namespace Tests\Feature;

use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Http;
use Laravel\Sanctum\Sanctum;
use Tests\TestCase;

class TaskWeatherAssessmentApiTest extends TestCase
{
    use RefreshDatabase;

    public function test_dashboard_task_list_and_task_detail_share_the_same_scheduled_weather_assessment(): void
    {
        $activityDate = now()->addDays(2)->toDateString();
        Http::fake([
            'https://api.open-meteo.com/*' => Http::response([
                'current' => ['temperature_2m' => 20, 'weather_code' => 0, 'precipitation' => 0],
                'daily' => [
                    'time' => [$activityDate],
                    'weather_code' => [95],
                    'temperature_2m_max' => [24],
                    'temperature_2m_min' => [18],
                    'precipitation_probability_max' => [95],
                ],
                'hourly' => [
                    'time' => ["{$activityDate}T09:00", "{$activityDate}T10:00"],
                    'weather_code' => [0, 95],
                    'precipitation_probability' => [0, 95],
                ],
            ]),
        ]);

        $user = User::factory()->create([
            'city' => 'Profile City',
            'city_latitude' => 9.03,
            'city_longitude' => 38.74,
        ]);
        Sanctum::actingAs($user);
        $task = $user->tasks()->create([
            'title' => 'Attend outdoor project meeting',
            'importance' => 9,
            'urgency' => 8,
            'time_availability' => 6,
            'current_workload' => 4,
            'urgency_manual' => true,
            'due_date' => now()->addDays(5)->toDateString(),
            'scheduled_start_date' => $activityDate,
            'scheduled_start_time' => '10:00',
            'weather_sensitivity' => 'outdoor',
            'weather_sensitivity_source' => 'user',
        ]);
        $savedScore = $task->priority_score;

        $taskList = $this->getJson('/api/tasks')->assertOk();
        $dashboard = $this->getJson('/api/dashboard')->assertOk();
        $detail = $this->getJson('/api/tasks/'.$task->id)->assertOk();

        $listTask = collect($taskList->json('tasks'))->firstWhere('id', $task->id);
        $dashboardTask = collect($dashboard->json('tasks'))->firstWhere('id', $task->id);
        $detailTask = $detail->json('task');
        $expected = 'potentially_impractical';

        $this->assertSame($expected, $listTask['weather_feasibility']['status']);
        $this->assertSame($expected, $dashboardTask['weather_feasibility']['status']);
        $this->assertSame($expected, $dashboard->json('highest_priority_task.weather_feasibility.status'));
        $this->assertSame($expected, $detailTask['weather_feasibility']['status']);
        $this->assertSame('10:00', $listTask['weather_feasibility']['forecast']['time']);
        $this->assertSame($listTask['weather_feasibility'], $dashboardTask['weather_feasibility']);
        $this->assertSame($listTask['weather_feasibility'], $detailTask['weather_feasibility']);
        $this->assertEquals($savedScore, $task->fresh()->priority_score);
        $this->assertSame($task->id, $dashboard->json('highest_priority_task.id'));
    }
}
