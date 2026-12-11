<?php

namespace Tests\Unit;

use App\Models\Task;
use App\Models\User;
use App\Services\CalendarContextService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class CalendarContextServiceTest extends TestCase
{
    use RefreshDatabase;

    public function test_returns_default_when_no_calendar_events(): void
    {
        $user = User::factory()->create();
        $service = app(CalendarContextService::class);

        $result = $service->analyze($user);

        $this->assertSame(5, $result['time_availability']);
        $this->assertSame(5, $result['current_workload']);
        $this->assertSame('default', $result['source']);
    }

    public function test_time_availability_and_workload_use_different_logic(): void
    {
        $user = User::factory()->create();

        foreach (range(1, 4) as $dayOffset) {
            Task::query()->create([
                'user_id' => $user->id,
                'title' => "Commitment {$dayOffset}",
                'due_date' => now()->addDays($dayOffset)->format('Y-m-d'),
                'importance' => 8,
                'urgency' => 8,
                'time_availability' => 5,
                'current_workload' => 5,
                'estimated_time_minutes' => 240,
                'status' => 'pending',
            ]);
        }

        $service = app(CalendarContextService::class);
        $result = $service->analyze($user);

        $this->assertGreaterThanOrEqual(1, $result['time_availability']);
        $this->assertLessThanOrEqual(10, $result['time_availability']);
        $this->assertGreaterThanOrEqual(1, $result['current_workload']);
        $this->assertLessThanOrEqual(10, $result['current_workload']);
        $this->assertSame('pending_tasks', $result['source']);
        $this->assertNotEmpty($result['reason_time_availability']);
        $this->assertNotEmpty($result['reason_current_workload']);
    }

    public function test_time_availability_respects_each_users_configured_daily_capacity(): void
    {
        $limitedUser = User::factory()->create([
            'daily_available_minutes' => 240,
            'workday_start_time' => '09:00:00',
        ]);
        $roomyUser = User::factory()->create([
            'daily_available_minutes' => 480,
            'workday_start_time' => '09:00:00',
        ]);

        foreach (range(0, 6) as $dayOffset) {
            foreach ([$limitedUser, $roomyUser] as $user) {
                Task::query()->create([
                    'user_id' => $user->id,
                    'title' => "Commitment {$dayOffset}",
                    'due_date' => now()->startOfDay()->addDays($dayOffset)->format('Y-m-d'),
                    'importance' => 5,
                    'urgency' => 5,
                    'time_availability' => 5,
                    'current_workload' => 5,
                    'estimated_time_minutes' => 240,
                    'status' => 'pending',
                ]);
            }
        }

        $service = app(CalendarContextService::class);
        $limited = $service->analyze($limitedUser);
        $roomy = $service->analyze($roomyUser);

        $this->assertSame(1, $limited['time_availability']);
        $this->assertSame(6, $roomy['time_availability']);
        $this->assertStringContainsString('configured daily capacity (240 minutes per day)', $limited['reason_time_availability']);
        $this->assertStringContainsString('configured daily capacity (480 minutes per day)', $roomy['reason_time_availability']);
        $this->assertSame($limited['current_workload'], $roomy['current_workload']);
    }

    public function test_workload_uses_only_the_authenticated_users_own_pending_tasks(): void
    {
        $student = User::factory()->create();
        $professional = User::factory()->create();

        foreach (range(1, 3) as $index) {
            Task::query()->create([
                'user_id' => $student->id,
                'title' => "Student deadline {$index}",
                'due_date' => now()->toDateString(),
                'importance' => 8,
                'urgency' => 9,
                'time_availability' => 5,
                'current_workload' => 5,
                'estimated_time_minutes' => 240,
                'status' => 'pending',
            ]);
        }

        $service = app(CalendarContextService::class);
        $studentContext = $service->analyze($student);
        $professionalContext = $service->analyze($professional);

        $this->assertSame(3, $studentContext['commitments_count']);
        $this->assertSame(0, $professionalContext['commitments_count']);
        $this->assertGreaterThan($professionalContext['current_workload'], $studentContext['current_workload']);
        $this->assertSame(5, $professionalContext['current_workload']);
    }
}
