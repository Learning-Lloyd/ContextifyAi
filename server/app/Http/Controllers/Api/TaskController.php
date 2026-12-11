<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Models\Task;
use App\Models\User;
use App\Services\AuditLogService;
use App\Services\DeadlineUrgencyService;
use App\Services\ExplanationService;
use App\Services\TaskScoringService;
use App\Services\TaskAnalysisStatusService;
use App\Services\TaskContextInputResolver;
use App\Services\TaskWeatherAssessmentService;
use App\Services\WeatherService;
use App\Services\WeatherSensitivityClassifier;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\ValidationException;

class TaskController extends Controller
{
    public function __construct(
        private readonly WeatherService $weatherService,
        private readonly ExplanationService $explanationService,
        private readonly AuditLogService $auditLogService,
        private readonly TaskScoringService $taskScoringService,
        private readonly TaskContextInputResolver $taskContextInputResolver,
        private readonly WeatherSensitivityClassifier $weatherSensitivityClassifier,
        private readonly TaskWeatherAssessmentService $taskWeatherAssessmentService
    ) {
    }

    public function index(Request $request): JsonResponse
    {
        $validated = $request->validate([
            'search' => 'nullable|string|max:255',
            'sort' => 'nullable|in:priority_score,due_date,created_at,title,importance,urgency',
            'direction' => 'nullable|in:asc,desc',
            'status' => 'nullable|in:pending,completed',
            'category' => 'nullable|string|max:100',
            'priority_level' => 'nullable|in:high,medium,low',
            'archived' => 'nullable|boolean',
        ]);

        $query = $request->user()->tasks();

        $archived = filter_var($validated['archived'] ?? false, FILTER_VALIDATE_BOOLEAN);
        if ($archived) {
            $query->archived();
        } else {
            $query->active();
        }

        if (! empty($validated['search'])) {
            $search = $validated['search'];
            $query->where(function ($q) use ($search) {
                $q->where('title', 'like', "%{$search}%")
                    ->orWhere('description', 'like', "%{$search}%")
                    ->orWhere('notes', 'like', "%{$search}%")
                    ->orWhere('category', 'like', "%{$search}%");
            });
        }

        if (! empty($validated['status'])) {
            $query->where('status', $validated['status']);
        }

        if (! empty($validated['category'])) {
            $query->where('category', $validated['category']);
        }

        if (! empty($validated['priority_level'])) {
            match ($validated['priority_level']) {
                'high' => $query->where('priority_score', '>=', 8),
                'medium' => $query->whereBetween('priority_score', [5, 7.99]),
                'low' => $query->where('priority_score', '<', 5),
                default => null,
            };
        }

        $sort = $validated['sort'] ?? 'priority_score';
        $direction = $validated['direction'] ?? 'desc';
        if (empty($validated['status'])) {
            $query->orderByRaw("CASE WHEN status = 'completed' THEN 1 ELSE 0 END");
        }
        if ($sort === 'due_date') {
            $query->orderByRaw('CASE WHEN due_date IS NULL THEN 1 ELSE 0 END')
                ->orderBy('due_date', $direction)
                ->orderByRaw("COALESCE(due_time, '23:59:59') {$direction}");
        } else {
            $query->orderBy($sort, $direction)
                ->orderByRaw('CASE WHEN due_date IS NULL THEN 1 ELSE 0 END')
                ->orderBy('due_date')
                ->orderByRaw("COALESCE(due_time, '23:59:59')");
        }
        $query->orderBy('id');

        $taskModels = $query->get();
        $weatherAssessmentById = $this->taskWeatherAssessmentService->assessMany(
            $taskModels->map(fn (Task $task) => $task->toArray())->all(),
            $request->user()
        );
        $pendingRankById = $this->pendingRankMap($request->user());
        $analysisService = app(TaskAnalysisStatusService::class);
        $analysisStatus = $analysisService->forTasks($request->user(), $taskModels);
        $analysisDetails = $analysisService->analysisDetailsForTasks($request->user(), $taskModels, $this->clientTimezone($request));
        $timezone = $this->clientTimezone($request);
        $tasks = $taskModels->map(function (Task $task) use ($analysisStatus, $timezone, $pendingRankById, $weatherAssessmentById) {
            return array_merge($this->formatTask($task, false, $timezone), $weatherAssessmentById[$task->id] ?? [], [
                'analyzed' => $analysisStatus[$task->id] ?? false,
                'rank' => $pendingRankById[$task->id] ?? null,
            ]);
        });
        $tasks = $tasks->map(function (array $task) use ($analysisDetails) {
            $task['analysis_explanation'] = $analysisDetails[$task['id']]['explanation'] ?? null;
            $task['analysis_explanation_source'] = $analysisDetails[$task['id']]['source'] ?? null;
            return $task;
        });

        $categories = $request->user()->tasks()
            ->active()
            ->whereNotNull('category')
            ->where('category', '!=', '')
            ->distinct()
            ->orderBy('category')
            ->pluck('category');

        return response()->json([
            'tasks' => $tasks,
            'categories' => $categories,
        ]);
    }

    public function store(Request $request): JsonResponse
    {
        $validated = $this->validateTask($request);
        $validated = $this->taskContextInputResolver->forCreate($request->user(), $validated);
        $validated = $this->applyAutomaticScoringFactors($request, $validated);
        $validated = $this->weatherService->applyWeatherToTaskData($validated);

        $task = $request->user()->tasks()->create($validated);
        $pendingRankById = $this->pendingRankMap($request->user());
        $taskData = $this->formatTask($task, false, $this->clientTimezone($request), $request->user());
        unset($taskData['priority_score']);

        $this->auditLogService->log($request->user()->id, 'task_create', $request, [
            'task_id' => $task->id,
            'title' => $task->title,
        ]);

        return response()->json([
            'message' => 'Task created successfully',
            'task' => array_merge(
                $taskData,
                ['rank' => $pendingRankById[$task->id] ?? null]
            ),
        ], 201);
    }

    public function show(Request $request, Task $task): JsonResponse
    {
        $this->authorizeTask($request, $task);
        $this->refreshWeatherIfStale($task);

        $freshTask = $task->fresh();
        $taskData = $this->formatTask($freshTask, true, $this->clientTimezone($request));
        $weatherCandidates = $request->user()->tasks()->active()->get();
        if (! $weatherCandidates->contains('id', $freshTask->id)) {
            $weatherCandidates->push($freshTask);
        }
        $taskWeather = $this->taskWeatherAssessmentService->assessMany(
            $weatherCandidates->map(fn (Task $candidate) => $candidate->toArray())->all(),
            $request->user()
        );
        $taskData = array_merge($taskData, $taskWeather[$freshTask->id] ?? []);
        $taskData['analyzed'] = app(TaskAnalysisStatusService::class)
            ->forTasks($request->user(), collect([$freshTask]))[$freshTask->id] ?? false;
        $analysisDetails = app(TaskAnalysisStatusService::class)
            ->analysisDetailsForTasks($request->user(), collect([$freshTask]), $this->clientTimezone($request));
        $taskData['analysis_explanation'] = $analysisDetails[$freshTask->id]['explanation'] ?? null;
        $taskData['analysis_explanation_source'] = $analysisDetails[$freshTask->id]['source'] ?? null;

        return response()->json(['task' => $taskData]);
    }

    public function analysisSummary(Request $request, Task $task): JsonResponse
    {
        $this->authorizeTask($request, $task);

        return response()->json([
            'task' => $this->formatTask($task, true, $this->clientTimezone($request), $request->user()),
        ]);
    }

    public function update(Request $request, Task $task): JsonResponse
    {
        $this->authorizeTask($request, $task);

        $validated = $this->validateTask($request, false, $task);
        $validated = $this->taskContextInputResolver->forUpdate($request->user(), $validated, $task);
        $validated = $this->applyAutomaticScoringFactors($request, $validated, $task);
        $validated = $this->weatherService->applyWeatherToTaskData($validated);
        $task->update($validated);
        $pendingRankById = $this->pendingRankMap($request->user());

        $this->auditLogService->log($request->user()->id, 'task_update', $request, [
            'task_id' => $task->id,
            'title' => $task->title,
        ]);

        return response()->json([
            'message' => 'Task updated successfully',
            'task' => array_merge(
                $this->formatTask($task->fresh(), true, $this->clientTimezone($request), $request->user()),
                ['rank' => $pendingRankById[$task->id] ?? null]
            ),
        ]);
    }

    public function destroy(Request $request, Task $task): JsonResponse
    {
        $this->authorizeTask($request, $task);

        $this->auditLogService->log($request->user()->id, 'task_delete', $request, [
            'task_id' => $task->id,
            'title' => $task->title,
        ]);

        $task->delete();

        return response()->json([
            'message' => 'Task deleted successfully',
        ]);
    }

    public function toggleComplete(Request $request, Task $task): JsonResponse
    {
        $this->authorizeTask($request, $task);

        $task->update([
            'status' => $task->status === 'completed' ? 'pending' : 'completed',
        ]);

        $this->auditLogService->log($request->user()->id, 'task_toggle_complete', $request, [
            'task_id' => $task->id,
            'status' => $task->status,
        ]);

        return response()->json([
            'message' => 'Task status updated',
            'task' => $this->formatTask($task->fresh(), false, $this->clientTimezone($request), $request->user()),
        ]);
    }

    public function archive(Request $request, Task $task): JsonResponse
    {
        $this->authorizeTask($request, $task);

        $task->update(['archived_at' => now()]);

        $this->auditLogService->log($request->user()->id, 'task_archive', $request, [
            'task_id' => $task->id,
        ]);

        return response()->json([
            'message' => 'Task archived successfully',
            'task' => $this->formatTask($task->fresh(), false, $this->clientTimezone($request), $request->user()),
        ]);
    }

    public function restore(Request $request, Task $task): JsonResponse
    {
        $this->authorizeTask($request, $task);

        $task->update(['archived_at' => null]);

        $this->auditLogService->log($request->user()->id, 'task_restore', $request, [
            'task_id' => $task->id,
        ]);

        return response()->json([
            'message' => 'Task restored successfully',
            'task' => $this->formatTask($task->fresh(), false, $this->clientTimezone($request), $request->user()),
        ]);
    }

    public function duplicate(Request $request, Task $task): JsonResponse
    {
        $this->authorizeTask($request, $task);

        $copy = $task->replicate(['archived_at']);
        $copy->title = $task->title . ' (Copy)';
        $copy->status = 'pending';
        $copy->archived_at = null;
        $copy->save();

        $this->auditLogService->log($request->user()->id, 'task_duplicate', $request, [
            'source_task_id' => $task->id,
            'new_task_id' => $copy->id,
        ]);

        return response()->json([
            'message' => 'Task duplicated successfully',
            'task' => $this->formatTask($copy, false, $this->clientTimezone($request), $request->user()),
        ], 201);
    }

    private function validateTask(Request $request, bool $requireTitle = true, ?Task $existingTask = null): array
    {
        $rules = [
            'title' => ($requireTitle ? 'required' : 'sometimes') . '|string|max:255',
            'description' => 'nullable|string',
            'category' => 'nullable|string|max:100',
            'notes' => 'nullable|string',
            'estimated_time_minutes' => 'nullable|integer|min:1|max:10080',
            'location' => 'nullable|string|max:255',
            'weather_sensitivity' => 'required_if:weather_sensitivity_mode,manual|nullable|in:indoor,outdoor,travel_dependent,weather_independent,unknown',
            'weather_sensitivity_mode' => 'sometimes|in:automatic,manual',
            'location_mode' => 'sometimes|in:profile,custom,none',
            'latitude' => 'nullable|numeric|between:-90,90',
            'longitude' => 'nullable|numeric|between:-180,180',
            'due_date' => ($requireTitle ? 'required' : 'sometimes') . '|date',
            'due_time' => 'nullable|date_format:H:i',
            'scheduled_start_date' => 'nullable|required_with:scheduled_start_time|date',
            'scheduled_start_time' => 'nullable|date_format:H:i',
            'status' => 'sometimes|in:pending,completed',
            'importance' => 'sometimes|required|integer|min:1|max:10',
        ];

        $validated = $request->validate($rules);
        $dueDate = $validated['due_date'] ?? $existingTask?->due_date?->format('Y-m-d');
        $startDate = array_key_exists('scheduled_start_date', $validated)
            ? $validated['scheduled_start_date']
            : $existingTask?->scheduled_start_date?->format('Y-m-d');

        if ($dueDate && $startDate && strtotime($dueDate) < strtotime($startDate)) {
            throw ValidationException::withMessages([
                'due_date' => 'The due date must be on or after the scheduled start date.',
            ]);
        }

        return $validated;
    }

    /**
     * Scoring factors are always computed server-side and must not be trusted from the client.
     *
     * @param  array<string, mixed>  $validated
     * @return array<string, mixed>
     */
    private function applyAutomaticScoringFactors(Request $request, array $validated, ?Task $existingTask = null): array
    {
        $userProvidedImportance = array_key_exists('importance', $validated);
        $resolvedTitle = (string) ($validated['title'] ?? $existingTask?->title ?? '');
        $resolvedDescription = array_key_exists('description', $validated)
            ? (string) ($validated['description'] ?? '')
            : (string) ($existingTask?->description ?? '');
        $importanceTextUnchanged = $existingTask !== null
            && trim($resolvedTitle) === trim((string) $existingTask->title)
            && trim($resolvedDescription) === trim((string) ($existingTask->description ?? ''));
        $reusableImportanceSource = in_array($existingTask?->importance_source, ['ai', 'heuristic', 'default'], true);
        $reuseExistingSuggestion = ! $userProvidedImportance
            && $importanceTextUnchanged
            && $reusableImportanceSource
            && $existingTask?->importance >= 1
            && $existingTask?->importance <= 10;
        $scoringInput = array_merge([
            'title' => $existingTask?->title ?? '',
            'description' => $existingTask?->description,
            'due_date' => $existingTask?->due_date?->format('Y-m-d'),
            'due_time' => $existingTask?->due_time,
        ], $validated);
        $factors = $this->taskScoringService->resolveFactors(
            $request->user(),
            $scoringInput,
            $existingTask,
            allowAi: ! $userProvidedImportance && $existingTask?->importance_source !== 'user' && ! $reuseExistingSuggestion
        );

        if ($userProvidedImportance) {
            $validated['importance'] = (int) $validated['importance'];
            $validated['importance_source'] = 'user';
        } elseif ($existingTask?->importance_source === 'user') {
            if ($existingTask->importance === null || $existingTask->importance < 1 || $existingTask->importance > 10) {
                throw ValidationException::withMessages([
                    'importance' => 'This task has an invalid saved importance value. Choose a value from 1 to 10 before saving.',
                ]);
            }
            $validated['importance'] = $existingTask->importance;
            $validated['importance_source'] = 'user';
        } elseif ($reuseExistingSuggestion) {
            $validated['importance'] = $existingTask->importance;
            $validated['importance_source'] = $existingTask->importance_source;
        } else {
            $validated['importance'] = $factors['importance'];
            $validated['importance_source'] = $factors['importance_analysis']['source'] ?? 'heuristic';
        }
        $validated['urgency'] = $factors['urgency'];
        $validated['urgency_manual'] = false;
        $validated['time_availability'] = $factors['time_availability'];
        $validated['current_workload'] = $factors['current_workload'];

        return $validated;
    }

    private function authorizeTask(Request $request, Task $task): void
    {
        if ($task->user_id !== $request->user()->id) {
            abort(403, 'Unauthorized');
        }
    }

    /** @return array<int, int> Current rank among this user's active unfinished tasks. */
    private function pendingRankMap($user): array
    {
        return $user->tasks()->active()->where('status', 'pending')
            ->orderByDesc('priority_score')
            ->orderByRaw('CASE WHEN due_date IS NULL THEN 1 ELSE 0 END')
            ->orderBy('due_date')
            ->orderByRaw("COALESCE(due_time, '23:59:59')")
            ->orderBy('id')
            ->pluck('id')
            ->values()
            ->mapWithKeys(fn ($id, $index) => [(int) $id => $index + 1])
            ->all();
    }

    private function clientTimezone(Request $request): ?string
    {
        $timezone = $request->header('X-Client-Timezone');

        return is_string($timezone) && in_array($timezone, \DateTimeZone::listIdentifiers(), true)
            ? $timezone
            : null;
    }

    private function refreshWeatherIfStale(Task $task): void
    {
        if (! $task->latitude || ! $task->longitude) {
            return;
        }

        $stale = ! $task->weather_last_updated || $task->weather_last_updated->lt(now()->subMinutes(30));
        if (! $stale) {
            return;
        }

        $weather = $this->weatherService->getWeather($task->latitude, $task->longitude);
        if (! $weather) {
            return;
        }

        $task->update([
            'weather_condition' => $weather['weather_condition'],
            'temperature' => $weather['temperature'],
            'rain_probability' => $weather['rain_probability'],
            'weather_last_updated' => now(),
        ]);
    }

    private function formatTask(Task $task, bool $withBreakdown = false, ?string $timezone = null, ?User $user = null): array
    {
        $data = [
            'id' => $task->id,
            'title' => $task->title,
            'description' => $task->description,
            'category' => $task->category,
            'notes' => $task->notes,
            'estimated_time_minutes' => $task->estimated_time_minutes,
            'location' => $task->location,
            'weather_sensitivity' => $task->weather_sensitivity ?? 'unknown',
            'weather_sensitivity_source' => $task->weather_sensitivity_source ?? 'deterministic',
            'weather_sensitivity_explanation' => $this->weatherSensitivityClassifier->explanation(
                $task->weather_sensitivity ?? 'unknown',
                $task->weather_sensitivity_source ?? 'deterministic',
                $task->title,
                $task->description,
                $task->category
            ),
            'latitude' => $task->latitude,
            'longitude' => $task->longitude,
            'weather_condition' => $task->weather_condition,
            'temperature' => $task->temperature,
            'rain_probability' => $task->rain_probability,
            'weather_last_updated' => $task->weather_last_updated,
            'due_date' => $task->due_date?->format('Y-m-d'),
            'due_time' => $task->due_time,
            'scheduled_start_date' => $task->scheduled_start_date?->format('Y-m-d'),
            'scheduled_start_time' => $task->scheduled_start_time,
            'deadline_group' => DeadlineUrgencyService::deadlineGroup(
                $task->due_date?->format('Y-m-d'), $timezone, $task->due_time
            ),
            'countdown' => DeadlineUrgencyService::countdownLabel(
                $task->due_date?->format('Y-m-d'), $task->due_time, $timezone
            ),
            'priority_level' => $task->priority_level,
            'priority_score' => $task->priority_score,
            'importance' => $task->importance,
            'importance_source' => $task->importance_source ?? 'legacy',
            'urgency' => $task->urgency,
            'urgency_manual' => $task->urgency_manual,
            'time_availability' => $task->time_availability,
            'current_workload' => $task->current_workload,
            'status' => $task->status,
            'is_archived' => $task->is_archived,
            'archived_at' => $task->archived_at,
            'created_at' => $task->created_at,
            'updated_at' => $task->updated_at,
        ];

        if ($withBreakdown) {
            $data['breakdown'] = $task->breakdown;
            $data['explanation'] = $this->explanationService->forTask($data);
        }

        if ($user) {
            $weatherData = $this->taskWeatherAssessmentService->assessMany([$task->toArray()], $user)[$task->id] ?? [];
            $data = array_merge($data, $weatherData);
        }

        return $data;
    }
}
