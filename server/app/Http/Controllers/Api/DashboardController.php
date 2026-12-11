<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Models\DecisionComparison;
use App\Models\Task;
use App\Services\DeadlineUrgencyService;
use App\Services\TaskAnalysisStatusService;
use App\Services\TaskWeatherAssessmentService;
use App\Services\WeatherService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

class DashboardController extends Controller
{
    public function __construct(
        private readonly WeatherService $weatherService,
        private readonly TaskWeatherAssessmentService $taskWeatherAssessmentService
    )
    {
    }

    public function index(Request $request): JsonResponse
    {
        $user = $request->user();
        $tasks = $user->tasks()->active()
            ->orderByDesc('priority_score')
            ->orderByRaw('CASE WHEN due_date IS NULL THEN 1 ELSE 0 END')
            ->orderBy('due_date')
            ->orderByRaw("COALESCE(due_time, '23:59:59')")
            ->orderBy('id')
            ->get();
        $weatherAssessmentById = $this->taskWeatherAssessmentService->assessMany(
            $tasks->map(fn (Task $task) => $task->toArray())->all(),
            $user
        );
        $formatForDashboard = fn (Task $task) => array_merge(
            $this->formatTask($task),
            $weatherAssessmentById[$task->id] ?? []
        );
        $pendingRankById = $tasks->where('status', 'pending')->values()
            ->mapWithKeys(fn (Task $task, int $index) => [$task->id => $index + 1])
            ->all();
        $analysisService = app(TaskAnalysisStatusService::class);
        $analysisStatus = $analysisService->forTasks($user, $tasks);
        $timezone = $this->clientTimezone($request);
        $analysisDetails = $analysisService->analysisDetailsForTasks($user, $tasks, $timezone);

        $totalTasks = $tasks->count();
        $completedTasks = $tasks->where('status', 'completed')->count();
        $pendingTasks = $tasks->where('status', 'pending')->count();

        $highestPriorityTask = $tasks
            ->where('status', 'pending')
            ->first();

        $grouped = [
            'overdue' => [],
            'today' => [],
            'tomorrow' => [],
            'upcoming' => [],
        ];

        foreach ($tasks as $task) {
            $group = DeadlineUrgencyService::deadlineGroup($task->due_date?->format('Y-m-d'), $timezone, $task->due_time);
            $formatted = $formatForDashboard($task);
            $formatted['rank'] = $pendingRankById[$task->id] ?? null;
            $formatted['analyzed'] = $analysisStatus[$task->id] ?? false;
            $formatted['analysis_explanation'] = $analysisDetails[$task->id]['explanation'] ?? null;
            $formatted['analysis_explanation_source'] = $analysisDetails[$task->id]['source'] ?? null;
            if (isset($grouped[$group])) {
                $grouped[$group][] = $formatted;
            }
        }

        $tasksDueToday = count($grouped['today']);
        $overdueCount = count($grouped['overdue']);
        $currentWorkload = round($tasks->where('status', 'pending')->avg('current_workload') ?? 0, 1);

        $upcomingDeadlines = $tasks
            ->where('status', 'pending')
            ->filter(fn (Task $task) => $task->due_date)
            ->sortBy('due_date')
            ->take(5)
            ->map(function (Task $task) use ($analysisStatus, $analysisDetails, $pendingRankById, $formatForDashboard) {
                $formatted = $formatForDashboard($task);
                $formatted['rank'] = $pendingRankById[$task->id] ?? null;
                $formatted['analyzed'] = $analysisStatus[$task->id] ?? false;
                $formatted['analysis_explanation'] = $analysisDetails[$task->id]['explanation'] ?? null;
                $formatted['analysis_explanation_source'] = $analysisDetails[$task->id]['source'] ?? null;
                return $formatted;
            })
            ->values();

        $highestPriorityTasks = $tasks
            ->where('status', 'pending')
            ->take(5)
            ->map(function (Task $task) use ($analysisStatus, $analysisDetails, $pendingRankById, $formatForDashboard) {
                $formatted = $formatForDashboard($task);
                $formatted['rank'] = $pendingRankById[$task->id] ?? null;
                $formatted['analyzed'] = $analysisStatus[$task->id] ?? false;
                $formatted['analysis_explanation'] = $analysisDetails[$task->id]['explanation'] ?? null;
                $formatted['analysis_explanation_source'] = $analysisDetails[$task->id]['source'] ?? null;
                return $formatted;
            })
            ->values();

        $decisionSummary = [
            'total_saved' => $user->decisionComparisons()->count(),
            'recent' => $user->decisionComparisons()
                ->latest()
                ->take(3)
                ->get()
                ->map(fn (DecisionComparison $decision) => [
                    'id' => $decision->id,
                    'recommended_task' => $decision->recommended_task,
                    'confidence' => $decision->confidence,
                    'created_at' => $decision->created_at,
                ]),
        ];

        $weather = $this->resolveDashboardWeather($request, $tasks);

        $recentActivity = $user->auditLogs()
            ->whereIn('action', ['task_create', 'task_update', 'task_delete', 'task_toggle_complete', 'task_archive', 'task_restore'])
            ->latest()
            ->take(6)
            ->get(['id', 'action', 'metadata', 'created_at'])
            ->map(function ($event) {
                $taskTitle = $event->metadata['title'] ?? 'a task';
                $label = match ($event->action) {
                    'task_create' => "Created {$taskTitle}",
                    'task_update' => "Updated {$taskTitle}",
                    'task_delete' => "Deleted {$taskTitle}",
                    'task_toggle_complete' => ($event->metadata['status'] ?? '') === 'completed'
                        ? "Completed {$taskTitle}"
                        : "Reopened {$taskTitle}",
                    'task_archive' => "Archived {$taskTitle}",
                    'task_restore' => "Restored {$taskTitle}",
                    default => 'Updated a task',
                };

                return ['id' => $event->id, 'label' => $label, 'created_at' => $event->created_at];
            });

        $allTasks = $tasks->map(function (Task $task) use ($analysisStatus, $analysisDetails, $pendingRankById, $formatForDashboard) {
            $formatted = $formatForDashboard($task);
            $formatted['rank'] = $pendingRankById[$task->id] ?? null;
            $formatted['analyzed'] = $analysisStatus[$task->id] ?? false;
            $formatted['analysis_explanation'] = $analysisDetails[$task->id]['explanation'] ?? null;
            $formatted['analysis_explanation_source'] = $analysisDetails[$task->id]['source'] ?? null;

            return $formatted;
        });
        return response()->json([
            'user' => $user->only(['id', 'name', 'email', 'city', 'city_latitude', 'city_longitude']),
            'stats' => [
                'total_tasks' => $totalTasks,
                'completed_tasks' => $completedTasks,
                'pending_tasks' => $pendingTasks,
                'tasks_due_today' => $tasksDueToday,
                'overdue_tasks' => $overdueCount,
                'current_workload' => $currentWorkload,
                'completion_percent' => $totalTasks > 0 ? (int) round(($completedTasks / $totalTasks) * 100) : 0,
                'unread_notifications' => $user->inAppNotifications()->whereNull('read_at')->count(),
            ],
            'widgets' => [
                'upcoming_deadlines' => $upcomingDeadlines,
                'tasks_due_today' => $grouped['today'],
                'overdue_tasks' => $grouped['overdue'],
                'highest_priority_tasks' => $highestPriorityTasks,
                'current_workload' => $currentWorkload,
                'decision_history_summary' => $decisionSummary,
                'recent_activity' => $recentActivity,
                'weather' => $weather,
            ],
            'grouped_tasks' => $grouped,
            'highest_priority_task' => $highestPriorityTask ? array_merge(
                $formatForDashboard($highestPriorityTask),
                ['rank' => $pendingRankById[$highestPriorityTask->id] ?? null]
            ) : null,
            'tasks' => $allTasks,
        ]);
    }

    private function resolveDashboardWeather(Request $request, $tasks): ?array
    {
        $user = $request->user();

        if ($user->city_latitude && $user->city_longitude) {
            $current = $this->weatherService->getWeather((float) $user->city_latitude, (float) $user->city_longitude);
            if ($current) {
                return [
                    'location' => $user->city,
                    'latitude' => (float) $user->city_latitude,
                    'longitude' => (float) $user->city_longitude,
                    'temperature' => $current['temperature'],
                    'weather_condition' => $current['weather_condition'],
                    'rain_probability' => $current['rain_probability'],
                    'forecast' => $this->weatherService->getForecast((float) $user->city_latitude, (float) $user->city_longitude),
                    'source' => 'user_city',
                ];
            }
        }

        $lat = $request->query('latitude');
        $lon = $request->query('longitude');
        $location = $request->query('location');

        if (! $lat || ! $lon) {
            $taskWithLocation = $tasks->first(fn (Task $task) => $task->latitude && $task->longitude);
            if ($taskWithLocation) {
                $lat = $taskWithLocation->latitude;
                $lon = $taskWithLocation->longitude;
                $location = $taskWithLocation->location;
            }
        }

        if (! $lat || ! $lon) {
            return null;
        }

        $current = $this->weatherService->getWeather((float) $lat, (float) $lon);
        if (! $current) {
            return null;
        }

        return [
            'location' => $location,
            'latitude' => (float) $lat,
            'longitude' => (float) $lon,
            'temperature' => $current['temperature'],
            'weather_condition' => $current['weather_condition'],
            'rain_probability' => $current['rain_probability'],
            'forecast' => $this->weatherService->getForecast((float) $lat, (float) $lon),
        ];
    }

    private function clientTimezone(Request $request): ?string
    {
        $timezone = $request->header('X-Client-Timezone');

        return is_string($timezone) && in_array($timezone, \DateTimeZone::listIdentifiers(), true)
            ? $timezone
            : null;
    }

    private function formatTask(Task $task): array
    {
        $data = [
            'id' => $task->id,
            'title' => $task->title,
            'description' => $task->description,
            'category' => $task->category,
            'notes' => $task->notes,
            'estimated_time_minutes' => $task->estimated_time_minutes,
            'location' => $task->location,
            'weather_condition' => $task->weather_condition,
            'temperature' => $task->temperature,
            'rain_probability' => $task->rain_probability,
            'due_date' => $task->due_date?->format('Y-m-d'),
            'due_time' => $task->due_time,
            'deadline_group' => $task->deadline_group,
            'countdown' => $task->countdown,
            'priority_level' => $task->priority_level,
            'priority_score' => $task->priority_score,
            'importance' => $task->importance,
            'urgency' => $task->urgency,
            'urgency_manual' => $task->urgency_manual,
            'time_availability' => $task->time_availability,
            'current_workload' => $task->current_workload,
            'status' => $task->status,
            'is_archived' => $task->is_archived,
            'created_at' => $task->created_at,
            'updated_at' => $task->updated_at,
        ];
        $data['priority_explanation'] = app(\App\Services\ExplanationService::class)
            ->forOfficialScore($data);

        return $data;
    }
}
