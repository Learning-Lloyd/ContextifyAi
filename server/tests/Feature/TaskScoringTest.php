<?php

namespace Tests\Feature;

use App\Models\User;
use App\Models\Task;
use App\Services\DeadlineUrgencyService;
use Carbon\Carbon;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Http;
use Laravel\Sanctum\Sanctum;
use Tests\TestCase;

class TaskScoringTest extends TestCase
{
    use RefreshDatabase;

    public function test_task_store_accepts_valid_user_importance_but_ignores_other_client_scoring_factors(): void
    {
        $user = User::factory()->create();
        Sanctum::actingAs($user);

        $response = $this->postJson('/api/tasks', [
            'title' => 'Study for Final Exam',
            'description' => 'I need to prepare for my final exam next week. I still have several chapters to review.',
            'due_date' => now()->addDays(7)->format('Y-m-d'),
            'importance' => 1,
            'urgency' => 1,
            'time_availability' => 1,
            'current_workload' => 1,
            'weather_sensitivity' => 'outdoor',
        ]);

        $response->assertCreated();
        $task = $response->json('task');

        $this->assertSame(1, $task['importance']);
        $this->assertSame('user', $task['importance_source']);
        $this->assertNotSame(1, $task['urgency']);
        $this->assertNotSame(1, $task['time_availability']);
        $this->assertNotSame(1, $task['current_workload']);
        $this->assertFalse($task['urgency_manual']);
        $this->assertSame('outdoor', $task['weather_sensitivity']);
        $this->assertSame('outdoor', Task::where('user_id', $user->id)->firstOrFail()->weather_sensitivity);
        $this->assertArrayNotHasKey('priority_score', $task);
        $this->assertGreaterThan(0, Task::where('user_id', $user->id)->firstOrFail()->priority_score);
    }

    public function test_scoring_preview_endpoint_returns_automatic_factors(): void
    {
        Http::fake();
        $user = User::factory()->create();
        Sanctum::actingAs($user);

        $response = $this->postJson('/api/tasks/scoring-preview', [
            'title' => 'Clean my room',
            'description' => 'Organize my room when I have free time.',
            'due_date' => now()->addDays(14)->format('Y-m-d'),
        ]);

        $response->assertOk();
        $preview = $response->json('preview');

        $this->assertArrayHasKey('importance', $preview);
        $this->assertArrayHasKey('urgency', $preview);
        $this->assertArrayHasKey('time_availability', $preview);
        $this->assertArrayHasKey('current_workload', $preview);
        $this->assertArrayNotHasKey('priority_score', $preview);
        $this->assertArrayHasKey('importance_analysis', $preview);
        $this->assertArrayHasKey('calendar_context', $preview);
        $this->assertGreaterThanOrEqual(1, $preview['importance']);
        $this->assertLessThanOrEqual(10, $preview['importance']);
        $this->assertSame('heuristic', $preview['importance_analysis']['source']);
        Http::assertNothingSent();
    }

    public function test_user_provided_importance_is_preserved_and_remains_user_owned_on_later_edits(): void
    {
        Http::fake();
        $user = User::factory()->create();
        Sanctum::actingAs($user);

        $created = $this->postJson('/api/tasks', [
            'title' => 'Prepare final capstone defense',
            'due_date' => now()->addDays(3)->format('Y-m-d'),
            'importance' => 2,
        ])->assertCreated();

        $taskId = $created->json('task.id');
        $created->assertJsonPath('task.importance', 2)
            ->assertJsonPath('task.importance_source', 'user');

        $this->putJson('/api/tasks/'.$taskId, [
            'title' => 'Prepare final capstone defense slides',
            'due_date' => now()->addDays(3)->format('Y-m-d'),
        ])->assertOk()
            ->assertJsonPath('task.importance', 2)
            ->assertJsonPath('task.importance_source', 'user');

        $this->assertSame(2, Task::findOrFail($taskId)->importance);
        Http::assertNothingSent();
    }

    public function test_unchanged_task_text_reuses_ai_importance_but_changed_text_can_request_a_new_suggestion(): void
    {
        config([
            'ai.enabled' => true,
            'ai.provider' => 'gemini',
            'ai.api_key' => 'test-only-key',
            'ai.base_url' => 'https://gemini.test/v1beta',
            'ai.model' => 'test-model',
            'ai.retry_attempts' => 1,
        ]);
        Http::fake([
            'https://gemini.test/*' => Http::sequence()
                ->push(['candidates' => [['content' => ['parts' => [['text' => '{"importance":8,"reason":"The capstone milestone has a significant academic impact."}']]]]]])
                ->push(['candidates' => [['content' => ['parts' => [['text' => '{"importance":6,"reason":"The revised task has a moderate impact."}']]]]]]),
        ]);

        $user = User::factory()->create();
        Sanctum::actingAs($user);
        $created = $this->postJson('/api/tasks', [
            'title' => 'Complete capstone milestone',
            'description' => 'Prepare the final milestone draft.',
            'due_date' => now()->addDays(5)->toDateString(),
        ])->assertCreated()
            ->assertJsonPath('task.importance', 8)
            ->assertJsonPath('task.importance_source', 'ai');

        $taskId = $created->json('task.id');
        $this->putJson('/api/tasks/'.$taskId, [
            'due_date' => now()->addDays(4)->toDateString(),
            'due_time' => '10:00',
            'estimated_time_minutes' => 120,
        ])->assertOk()
            ->assertJsonPath('task.importance', 8)
            ->assertJsonPath('task.importance_source', 'ai');

        Http::assertSentCount(1);

        $this->putJson('/api/tasks/'.$taskId, [
            'title' => 'Review optional reading',
            'description' => 'Read the background chapter.',
            'due_date' => now()->addDays(4)->toDateString(),
        ])->assertOk()
            ->assertJsonPath('task.importance', 6)
            ->assertJsonPath('task.importance_source', 'ai');

        Http::assertSentCount(2);
    }

    public function test_invalid_user_importance_is_rejected_by_the_backend(): void
    {
        $user = User::factory()->create();
        Sanctum::actingAs($user);

        foreach ([0, 11, null, 5.5] as $importance) {
            $response = $this->postJson('/api/tasks', [
                'title' => 'Study for exam',
                'due_date' => now()->addDay()->format('Y-m-d'),
                'importance' => $importance,
            ]);
            $response->assertUnprocessable()->assertJsonValidationErrors('importance');
        }

        $this->assertDatabaseCount('tasks', 0);
    }

    public function test_task_deadline_edits_recalculate_automatic_urgency_and_formula_score(): void
    {
        Carbon::setTestNow(Carbon::parse('2026-11-20 10:00:00', 'UTC'));
        try {
            $this->assertSame(10, DeadlineUrgencyService::fromDueDate('2026-11-20'));
            $this->assertSame(8, DeadlineUrgencyService::fromDueDate('2026-11-21'));

            $user = User::factory()->create();
            $task = $user->tasks()->create([
                'title' => 'Exam preparation',
                'importance' => 7,
                'urgency' => 6,
                'urgency_manual' => false,
                'time_availability' => 10,
                'current_workload' => 5,
                'due_date' => '2026-11-23',
            ]);

            $this->assertSame(6, $task->urgency);
            $this->assertSame(7.1, $task->priority_score);

            $task->update(['due_date' => '2026-11-21']);

            $this->assertSame(8, $task->fresh()->urgency);
            $this->assertSame(7.7, $task->fresh()->priority_score);
        } finally {
            Carbon::setTestNow();
        }
    }
}
