<?php

namespace Tests\Feature;

use App\Models\Task;
use App\Models\User;
use App\Services\PriorityCalculator;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Http;
use Laravel\Sanctum\Sanctum;
use Tests\TestCase;

class TaskContextAndBulkCreationTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        Http::fake();
        Cache::flush();
    }

    public function test_task_creation_uses_only_the_authenticated_users_profile_location(): void
    {
        $user = User::factory()->create([
            'city' => 'Cebu City, Philippines',
            'city_latitude' => 10.3157,
            'city_longitude' => 123.8854,
        ]);
        $otherUser = User::factory()->create([
            'city' => 'Davao City, Philippines',
            'city_latitude' => 7.1907,
            'city_longitude' => 125.4553,
        ]);
        Sanctum::actingAs($user);

        $response = $this->postJson('/api/tasks', [
            'title' => 'Study for exam',
            'due_date' => now()->addDays(3)->format('Y-m-d'),
            'importance' => 5,
            'weather_sensitivity_mode' => 'automatic',
        ])->assertCreated();

        $response->assertJsonPath('task.location', 'Cebu City, Philippines')
            ->assertJsonPath('task.latitude', 10.3157)
            ->assertJsonPath('task.longitude', 123.8854)
            ->assertJsonPath('task.weather_sensitivity', 'indoor')
            ->assertJsonPath('task.weather_sensitivity_source', 'deterministic');

        $task = Task::findOrFail($response->json('task.id'));
        $this->assertSame($user->id, $task->user_id);
        $this->assertNotSame($otherUser->city, $task->location);
    }

    public function test_task_creation_accepts_profile_location_automatic_weather_detection_schedule_and_duration(): void
    {
        $user = User::factory()->create([
            'city' => 'Cebu City, Philippines',
            'city_latitude' => 10.3157,
            'city_longitude' => 123.8854,
        ]);
        Sanctum::actingAs($user);
        $dueDate = now()->addDays(3)->format('Y-m-d');
        $activityDate = now()->addDays(1)->format('Y-m-d');

        $response = $this->postJson('/api/tasks', [
            'title' => 'Travel to university',
            'description' => 'Travel from home to the university for the scheduled seminar.',
            'category' => 'Academic',
            'estimated_time_minutes' => 90,
            'due_date' => $dueDate,
            'due_time' => '16:00',
            'scheduled_start_date' => $activityDate,
            'scheduled_start_time' => '09:30',
            'location_mode' => 'profile',
            'weather_sensitivity_mode' => 'automatic',
            'importance' => 6,
        ])->assertCreated()
            ->assertJsonPath('task.location', 'Cebu City, Philippines')
            ->assertJsonPath('task.latitude', 10.3157)
            ->assertJsonPath('task.longitude', 123.8854)
            ->assertJsonPath('task.weather_sensitivity', 'travel_dependent')
            ->assertJsonPath('task.weather_sensitivity_source', 'deterministic')
            ->assertJsonPath('task.estimated_time_minutes', 90)
            ->assertJsonPath('task.scheduled_start_date', $activityDate);

        $task = Task::findOrFail($response->json('task.id'));
        $this->assertSame($user->id, $task->user_id);
        $this->assertSame(90, $task->estimated_time_minutes);
        $this->assertSame($activityDate, $task->scheduled_start_date->format('Y-m-d'));
        $this->assertSame('09:30', substr((string) $task->scheduled_start_time, 0, 5));
        $this->assertSame('09:30', substr((string) $response->json('task.scheduled_start_time'), 0, 5));
        Http::assertNotSent(fn ($request) => str_contains($request->url(), 'generativelanguage.googleapis.com'));
    }

    public function test_task_creation_persists_detected_iso_deadline_and_start_date_without_inventing_a_start_time(): void
    {
        $user = User::factory()->create();
        Sanctum::actingAs($user);
        $dueDate = now()->addDays(5)->format('Y-m-d');
        $scheduledStartDate = now()->format('Y-m-d');

        $response = $this->postJson('/api/tasks', [
            'title' => 'Submit the reviewed assignment',
            'due_date' => $dueDate,
            'scheduled_start_date' => $scheduledStartDate,
            'estimated_time_minutes' => 90,
            'importance' => 6,
            'weather_sensitivity_mode' => 'automatic',
        ])->assertCreated()
            ->assertJsonPath('task.due_date', $dueDate)
            ->assertJsonPath('task.scheduled_start_date', $scheduledStartDate)
            ->assertJsonPath('task.scheduled_start_time', null)
            ->assertJsonPath('task.estimated_time_minutes', 90);

        $task = Task::findOrFail($response->json('task.id'));
        $this->assertSame($dueDate, $task->due_date->format('Y-m-d'));
        $this->assertSame($scheduledStartDate, $task->scheduled_start_date->format('Y-m-d'));
        $this->assertNull($task->scheduled_start_time);
        $this->assertSame(90, $task->estimated_time_minutes);
        $this->assertEquals(PriorityCalculator::calculate(
            $task->importance,
            $task->urgency,
            $task->time_availability,
            $task->current_workload,
        ), $task->priority_score);
    }

    public function test_explicit_no_location_and_custom_location_override_profile_defaults(): void
    {
        $user = User::factory()->create([
            'city' => 'Cebu City', 'city_latitude' => 10.3157, 'city_longitude' => 123.8854,
        ]);
        Sanctum::actingAs($user);
        $dueDate = now()->addDays(3)->format('Y-m-d');

        $none = $this->postJson('/api/tasks', [
            'title' => 'Write a report', 'due_date' => $dueDate, 'importance' => 5,
            'location_mode' => 'none', 'weather_sensitivity_mode' => 'automatic',
        ])->assertCreated()->json('task');
        $custom = $this->postJson('/api/tasks', [
            'title' => 'Visit the city office', 'due_date' => $dueDate, 'importance' => 5,
            'location_mode' => 'custom', 'location' => 'Manila', 'latitude' => 14.5995, 'longitude' => 120.9842,
            'weather_sensitivity_mode' => 'automatic',
        ])->assertCreated()->json('task');

        $this->assertNull($none['location']);
        $this->assertNull($none['latitude']);
        $this->assertSame('Manila', $custom['location']);
        $this->assertSame(14.5995, $custom['latitude']);
        $this->assertSame(120.9842, $custom['longitude']);
        $this->assertSame('indoor', $custom['weather_sensitivity']);
        $this->assertTrue($custom['requires_travel']);
    }

    public function test_profile_changes_only_supply_location_to_new_tasks_and_manual_weather_correction_persists(): void
    {
        $user = User::factory()->create([
            'city' => 'Cebu City', 'city_latitude' => 10.3157, 'city_longitude' => 123.8854,
        ]);
        Sanctum::actingAs($user);
        $dueDate = now()->addDays(3)->format('Y-m-d');

        $first = $this->postJson('/api/tasks', [
            'title' => 'Attend meeting', 'due_date' => $dueDate, 'importance' => 5,
            'weather_sensitivity_mode' => 'manual', 'weather_sensitivity' => 'outdoor',
        ])->assertCreated()->json('task');

        $user->update(['city' => 'Quezon City', 'city_latitude' => 14.6760, 'city_longitude' => 121.0437]);
        $this->putJson('/api/tasks/'.$first['id'], [
            'title' => 'Attend the weekly meeting', 'due_date' => $dueDate,
        ])->assertOk()->assertJsonPath('task.location', 'Cebu City')->assertJsonPath('task.weather_sensitivity', 'outdoor')
            ->assertJsonPath('task.weather_sensitivity_source', 'user');

        $new = $this->postJson('/api/tasks', [
            'title' => 'Submit online assignment', 'due_date' => $dueDate, 'importance' => 5,
            'weather_sensitivity_mode' => 'automatic',
        ])->assertCreated()->json('task');
        $this->assertSame('Quezon City', $new['location']);
        $this->assertSame('weather_independent', $new['weather_sensitivity']);
    }

    public function test_missing_profile_location_stays_empty_and_manual_classification_requires_a_value(): void
    {
        $user = User::factory()->create(['city' => null, 'city_latitude' => null, 'city_longitude' => null]);
        Sanctum::actingAs($user);
        $dueDate = now()->addDays(3)->format('Y-m-d');

        $this->postJson('/api/tasks', [
            'title' => 'Attend meeting', 'due_date' => $dueDate, 'importance' => 5,
            'weather_sensitivity_mode' => 'automatic',
        ])->assertCreated()->assertJsonPath('task.location', null)->assertJsonPath('task.weather_sensitivity', 'unknown');

        $this->postJson('/api/tasks', [
            'title' => 'Attend another meeting', 'due_date' => $dueDate, 'importance' => 5,
            'weather_sensitivity_mode' => 'manual',
        ])->assertUnprocessable()->assertJsonValidationErrors('weather_sensitivity');

        $this->assertDatabaseCount('tasks', 1);
    }

    public function test_a_user_cannot_update_another_users_task(): void
    {
        $owner = User::factory()->create(['city' => 'Cebu City']);
        $task = $owner->tasks()->create([
            'title' => 'Owner task',
            'due_date' => now()->addDays(3)->format('Y-m-d'),
            'importance' => 5,
            'urgency' => 5,
            'time_availability' => 5,
            'current_workload' => 5,
        ]);

        Sanctum::actingAs(User::factory()->create(['city' => 'Davao City']));
        $this->putJson('/api/tasks/'.$task->id, [
            'title' => 'Changed by another user',
            'due_date' => now()->addDays(3)->format('Y-m-d'),
        ])->assertForbidden();

        $this->assertDatabaseHas('tasks', ['id' => $task->id, 'title' => 'Owner task', 'user_id' => $owner->id]);
    }

    public function test_bulk_preview_uses_the_official_score_without_saving_tasks(): void
    {
        $user = User::factory()->create();
        Sanctum::actingAs($user);
        $dueDate = now()->addDays(3)->format('Y-m-d');

        $response = $this->postJson('/api/tasks/bulk/preview', [
            'tasks' => [
                ['title' => 'Study for exam', 'due_date' => $dueDate],
                ['title' => 'Go jogging at the park', 'due_date' => $dueDate],
            ],
        ])->assertOk()->assertJsonCount(2, 'previews');

        foreach ($response->json('previews') as $preview) {
            $this->assertEquals(PriorityCalculator::calculate(
                $preview['importance'], $preview['urgency'], $preview['time_availability'], $preview['current_workload']
            ), $preview['priority_score']);
            $this->assertContains($preview['priority_level'], ['high', 'medium', 'low']);
        }

        $this->assertDatabaseCount('tasks', 0);
    }

    public function test_bulk_creation_saves_five_tasks_atomically_scores_without_ai_and_is_idempotent(): void
    {
        $user = User::factory()->create([
            'city' => 'Cebu City', 'city_latitude' => 10.3157, 'city_longitude' => 123.8854,
        ]);
        Sanctum::actingAs($user);
        $key = 'f0f4a13e-67d9-4a47-94dd-15c4dc3fd881';
        $dueDate = now()->addDays(3)->format('Y-m-d');
        $existingTask = $user->tasks()->create([
            'title' => 'Existing deadline task', 'due_date' => $dueDate,
            'importance' => 5, 'urgency' => 5, 'time_availability' => 5, 'current_workload' => 5,
        ]);
        $payload = [
            'idempotency_key' => $key,
            'tasks' => [
                ['title' => 'Study for database exam', 'due_date' => $dueDate, 'category' => 'Academic', 'location_mode' => 'profile', 'weather_sensitivity_mode' => 'automatic'],
                ['title' => 'Finish capstone presentation', 'due_date' => $dueDate, 'category' => 'Academic', 'location_mode' => 'profile', 'weather_sensitivity_mode' => 'automatic'],
                ['title' => 'Buy groceries', 'due_date' => $dueDate, 'category' => 'Personal', 'location_mode' => 'profile', 'weather_sensitivity_mode' => 'automatic'],
                ['title' => 'Submit online assignment', 'due_date' => $dueDate, 'category' => 'Academic', 'location_mode' => 'profile', 'weather_sensitivity_mode' => 'automatic'],
                ['title' => 'Travel to university', 'due_date' => $dueDate, 'category' => 'Academic', 'location_mode' => 'profile', 'weather_sensitivity_mode' => 'automatic'],
            ],
        ];

        $firstResponse = $this->postJson('/api/tasks/bulk', $payload)->assertCreated()
            ->assertJsonPath('count', 5);
        $tasks = $firstResponse->json('tasks');
        $this->assertCount(5, $tasks);
        $this->assertSame('indoor', $tasks[0]['weather_sensitivity']);
        $this->assertSame('weather_independent', $tasks[3]['weather_sensitivity']);
        $this->assertSame('travel_dependent', $tasks[4]['weather_sensitivity']);

        foreach ($tasks as $task) {
            $this->assertSame('Cebu City', $task['location']);
            $this->assertSame('deterministic', $task['weather_sensitivity_source']);
            $this->assertEquals(PriorityCalculator::calculate($task['importance'], $task['urgency'], $task['time_availability'], $task['current_workload']), $task['priority_score']);
            $this->assertSame($user->id, Task::findOrFail($task['id'])->user_id);
        }

        $this->postJson('/api/tasks/bulk', $payload)->assertOk()->assertJsonPath('count', 5);
        $this->assertDatabaseCount('tasks', 6);
        $this->assertNotSame(5, $existingTask->fresh()->current_workload);
        Http::assertNotSent(fn ($request) => str_contains($request->url(), 'generativelanguage.googleapis.com'));
    }

    public function test_task_creation_rejects_a_due_date_before_its_scheduled_start_date(): void
    {
        Sanctum::actingAs(User::factory()->create());
        $this->postJson('/api/tasks', ['title' => 'Submit assignment', 'due_date' => '2026-12-14', 'scheduled_start_date' => '2026-12-15', 'importance' => 5])
            ->assertUnprocessable()->assertJsonValidationErrors('due_date');
        $this->assertDatabaseCount('tasks', 0);
    }

    public function test_bulk_task_creation_rejects_due_dates_before_scheduled_dates(): void
    {
        Sanctum::actingAs(User::factory()->create());
        $this->postJson('/api/tasks/bulk', ['idempotency_key' => 'b92b8f80-0704-447e-a744-80f8d037e530', 'tasks' => [[
            'title' => 'Submit assignment', 'due_date' => '2026-12-14', 'scheduled_start_date' => '2026-12-15',
        ]]])->assertUnprocessable()->assertJsonValidationErrors('tasks.0.due_date');
        $this->assertDatabaseCount('tasks', 0);
    }    public function test_bulk_validation_is_atomic_and_endpoint_requires_authentication(): void
    {
        $this->postJson('/api/tasks/bulk', [])->assertUnauthorized();
        $user = User::factory()->create();
        Sanctum::actingAs($user);

        $this->postJson('/api/tasks/bulk', [
            'idempotency_key' => 'b92b8f80-0704-447e-a744-80f8d037e525',
            'tasks' => [
                ['title' => 'Valid title', 'due_date' => now()->addDay()->format('Y-m-d')],
                ['title' => '', 'due_date' => now()->addDay()->format('Y-m-d')],
            ],
        ])->assertUnprocessable()->assertJsonValidationErrors('tasks.1.title');

        $this->assertDatabaseCount('tasks', 0);
    }
}
