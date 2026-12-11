<?php

namespace App\Services;

class TaskBreakdownService
{
    public function __construct(private readonly AiClient $aiClient)
    {
    }

    public function generate(array $task): ?array
    {
        $privacy = new AiPrivacyFilter();
        $task = array_intersect_key($task, array_flip(['title', 'description', 'due_date']));
        $task = array_map(fn ($value) => is_string($value) ? $privacy->redact($value) : $value, $task);
        $result = $this->aiClient->chatJson(
            <<<'PROMPT'
You help users break one task into smaller actionable subtasks. Return only JSON in this shape:
{"subtasks":[{"title":"...","description":"..."}]}
Create 3 to 7 small steps, ordered logically. Preserve the user's intent. Do not invent personal details, dates, durations, priority scores, or dependencies. Keep descriptions concise. These are suggestions that the user will review before saving.
PROMPT,
            json_encode($task, JSON_PRETTY_PRINT)
        );

        if (! is_array($result) || ! is_array($result['subtasks'] ?? null)) {
            if ($result !== null) {
                $this->aiClient->rejectMalformedResponse();
            }
            return null;
        }

        $subtasks = collect($result['subtasks'])
            ->take(7)
            ->filter(fn ($item) => is_array($item) && is_string($item['title'] ?? null))
            ->map(fn (array $item) => [
                'title' => trim(strip_tags(mb_substr($item['title'], 0, 255))),
                'description' => is_string($item['description'] ?? null)
                    ? trim(strip_tags(mb_substr($item['description'], 0, 2000)))
                    : '',
            ])
            ->filter(fn (array $item) => $item['title'] !== '')
            ->values()
            ->all();

        if (count($subtasks) < 3) {
            $this->aiClient->rejectMalformedResponse();
            return null;
        }

        return $subtasks;
    }

    public function unavailableMessage(): string
    {
        return $this->aiClient->unavailableMessage('AI task breakdown');
    }
}
