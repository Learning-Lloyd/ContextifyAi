<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Models\Task;
use App\Services\AuditLogService;
use App\Services\CalendarContextService;
use App\Services\PriorityCalculator;
use App\Services\TaskContextInputResolver;
use App\Services\TaskScoringService;
use App\Services\WeatherService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

class BulkTaskController extends Controller
{
    public function __construct(
        private readonly TaskContextInputResolver $contextInputResolver,
        private readonly TaskScoringService $taskScoringService,
        private readonly CalendarContextService $calendarContextService,
        private readonly WeatherService $weatherService,
        private readonly AuditLogService $auditLogService,
    ) {
    }

    public function preview(Request $request): JsonResponse
    {
        $validated = $request->validate([
            'tasks' => 'required|array|min:1|max:20',
            'tasks.*.title' => 'required|string|max:255',
            'tasks.*.description' => 'nullable|string|max:5000',
            'tasks.*.due_date' => 'required|date',
            'tasks.*.due_time' => 'nullable|date_format:H:i',
        ]);

        $previews = collect($validated['tasks'])->map(function (array $task) use ($request) {
            $factors = $this->taskScoringService->preview(
                $request->user(),
                $task['title'],
                $task['description'] ?? null,
                $task['due_date'],
                $task['due_time'] ?? null,
            );
            $score = PriorityCalculator::calculate(
                $factors['importance'],
                $factors['urgency'],
                $factors['time_availability'],
                $factors['current_workload'],
            );

            return [
                'importance' => $factors['importance'],
                'urgency' => $factors['urgency'],
                'time_availability' => $factors['time_availability'],
                'current_workload' => $factors['current_workload'],
                'priority_score' => $score,
                'priority_level' => match (true) {
                    $score >= 8 => 'high',
                    $score >= 5 => 'medium',
                    default => 'low',
                },
            ];
        })->values();

        return response()->json(['previews' => $previews]);
    }

    public function store(Request $request): JsonResponse
    {
        $validated = $request->validate([
            'idempotency_key' => 'required|uuid',
            'tasks' => 'required|array|min:1|max:20',
            'tasks.*.title' => 'required|string|max:255',
            'tasks.*.description' => 'nullable|string|max:5000',
            'tasks.*.category' => 'nullable|string|max:100',
            'tasks.*.estimated_time_minutes' => 'nullable|integer|min:1|max:10080',
            'tasks.*.location' => 'nullable|string|max:255',
            'tasks.*.location_mode' => 'sometimes|in:profile,custom,none',
            'tasks.*.latitude' => 'nullable|numeric|between:-90,90',
            'tasks.*.longitude' => 'nullable|numeric|between:-180,180',
            'tasks.*.weather_sensitivity' => 'nullable|in:indoor,outdoor,travel_dependent,weather_independent,unknown',
            'tasks.*.weather_sensitivity_mode' => 'sometimes|in:automatic,manual',
            'tasks.*.due_date' => 'required|date',
            'tasks.*.due_time' => 'nullable|date_format:H:i',
            'tasks.*.scheduled_start_date' => 'nullable|required_with:tasks.*.scheduled_start_time|date',
            'tasks.*.scheduled_start_time' => 'nullable|date_format:H:i',
        ]);

        foreach ($validated['tasks'] as $index => $task) {
            if (! empty($task['scheduled_start_date']) && strtotime($task['due_date']) < strtotime($task['scheduled_start_date'])) {
                throw ValidationException::withMessages([
                    "tasks.{$index}.due_date" => ['The due date must be on or after the scheduled start date.'],
                ]);
            }
            if (($task['scheduled_start_time'] ?? null) && empty($task['scheduled_start_date'])) {
                throw ValidationException::withMessages(["tasks.{$index}.scheduled_start_date" => ['Choose a start date before entering a start time.']]);
            }
            if (($task['weather_sensitivity_mode'] ?? null) === 'manual' && ! array_key_exists('weather_sensitivity', $task)) {
                throw ValidationException::withMessages(["tasks.{$index}.weather_sensitivity" => ['Choose a weather sensitivity or switch back to automatic detection.']]);
            }
        }

        $user = $request->user();
        $cacheKey = 'task-bulk:'.$user->id.':'.$validated['idempotency_key'];
        $existing = Cache::get($cacheKey);
        if (is_array($existing) && ($existing['state'] ?? null) === 'complete') {
            return response()->json($existing['payload'], 200);
        }
        if (! Cache::add($cacheKey, ['state' => 'processing'], now()->addMinutes(10))) {
            $existing = Cache::get($cacheKey);
            if (is_array($existing) && ($existing['state'] ?? null) === 'complete') {
                return response()->json($existing['payload'], 200);
            }

            return response()->json(['message' => 'This task batch is already being processed. Please wait before retrying.'], 409);
        }

        try {
            $created = DB::transaction(function () use ($validated, $user, $request) {
                $tasks = [];

                foreach ($validated['tasks'] as $row) {
                    $data = $this->contextInputResolver->forCreate($user, $row);
                    $data = $this->weatherService->applyWeatherToTaskData($data);
                    $factors = $this->taskScoringService->resolveFactors($user, $data, allowAi: false);
                    $data['importance'] = $factors['importance'];
                    $data['importance_source'] = $factors['importance_analysis']['source'] ?? 'heuristic';
                    $data['urgency'] = $factors['urgency'];
                    $data['urgency_manual'] = false;
                    $data['time_availability'] = $factors['time_availability'];
                    $data['current_workload'] = $factors['current_workload'];
                    $tasks[] = $user->tasks()->create($data);
                }

                // Re-evaluate each new item against the complete pending batch so its
                // workload/availability factors use the same final task set.
                foreach ($tasks as $task) {
                    $factors = $this->taskScoringService->resolveFactors($user, [
                        'title' => $task->title,
                        'description' => $task->description,
                        'due_date' => $task->due_date?->format('Y-m-d'),
                        'due_time' => $task->due_time,
                    ], $task, allowAi: false);
                    $task->update([
                        'importance' => $factors['importance'],
                        'importance_source' => $factors['importance_analysis']['source'] ?? 'heuristic',
                        'urgency' => $factors['urgency'],
                        'urgency_manual' => false,
                        'time_availability' => $factors['time_availability'],
                        'current_workload' => $factors['current_workload'],
                    ]);
                }

                // Existing active tasks are also affected by the additional commitments.
                // Refresh only the dynamic calendar factors; keep their saved importance
                // and urgency untouched. The model recalculates the official score.
                $createdIds = collect($tasks)->pluck('id')->all();
                $user->tasks()->active()->where('status', 'pending')
                    ->whereNotIn('id', $createdIds)->get()
                    ->each(function (Task $task) use ($user) {
                        $context = $this->calendarContextService->analyze(
                            $user,
                            $task->due_date?->format('Y-m-d'),
                            $task->id,
                        );
                        $task->update([
                            'time_availability' => $context['time_availability'],
                            'current_workload' => $context['current_workload'],
                        ]);
                    });

                $this->auditLogService->log($user->id, 'task_bulk_create', $request, [
                    'task_ids' => $createdIds,
                    'count' => count($createdIds),
                ]);

                $rankById = $user->tasks()->active()->where('status', 'pending')
                    ->orderByDesc('priority_score')
                    ->orderByRaw('CASE WHEN due_date IS NULL THEN 1 ELSE 0 END')
                    ->orderBy('due_date')
                    ->orderByRaw("COALESCE(due_time, '23:59:59')")
                    ->orderBy('id')->pluck('id')->values()
                    ->mapWithKeys(fn ($id, $index) => [(int) $id => $index + 1])->all();

                return collect($tasks)->map(fn (Task $task) => [
                    'id' => $task->id,
                    'title' => $task->title,
                    'due_date' => $task->due_date?->format('Y-m-d'),
                    'category' => $task->category,
                    'location' => $task->location,
                    'latitude' => $task->latitude,
                    'longitude' => $task->longitude,
                    'weather_sensitivity' => $task->weather_sensitivity,
                    'weather_sensitivity_source' => $task->weather_sensitivity_source,
                    'importance' => $task->importance,
                    'urgency' => $task->urgency,
                    'time_availability' => $task->time_availability,
                    'current_workload' => $task->current_workload,
                    'priority_score' => $task->priority_score,
                    'priority_level' => $task->priority_level,
                    'rank' => $rankById[$task->id] ?? null,
                ])->values()->all();
            });

            $payload = ['message' => 'Tasks created successfully', 'count' => count($created), 'tasks' => $created];
            Cache::put($cacheKey, ['state' => 'complete', 'payload' => $payload], now()->addDay());

            return response()->json($payload, 201);
        } catch (\Throwable $exception) {
            Cache::forget($cacheKey);
            throw $exception;
        }
    }
}
