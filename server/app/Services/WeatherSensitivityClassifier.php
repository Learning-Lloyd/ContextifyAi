<?php

namespace App\Services;

class WeatherSensitivityClassifier
{
    /** @return array{sensitivity: string, source: string, explanation: string, requires_travel: bool} */
    public function classify(string $title, ?string $description = null, ?string $category = null): array
    {
        $text = mb_strtolower(trim($title.' '.($description ?? '')));
        $category = mb_strtolower(trim((string) $category));
        $requiresTravel = $this->requiresTravel($text);
        $academicStudy = $category === 'academic' && preg_match('/\b(exam|quiz|lecture|notes|study|review)\b/u', $text);

        if (preg_match('/\b(online|virtual|remote|digital|webinar|video call|email|upload|submit online|website|e-learning)\b/u', $text)) {
            return $this->result('weather_independent', 'The task information describes work that can be completed online or digitally.', false);
        }

        if (preg_match('/\b(outdoors?|outside|jog|jogging|hike|hiking|garden|gardening|yard work|park|field|cycling|bike ride|play (?:soccer|football|basketball|tennis)|mow the lawn|wash the car)\b/u', $text)) {
            return $this->result('outdoor', 'The task information describes an outdoor activity.', $requiresTravel);
        }

        $indoor = preg_match('/\b(indoors?|inside|at home|bedroom|classroom|library|office|laboratory|\blab\b|study|studying|lecture notes|review notes|prepare for (?:an? )?(?:exam|quiz)|homework|cook|bake|do laundry|clean (?:my )?(?:room|bedroom))\b/u', $text)
            || (preg_match('/\b(meeting|attend|appointment|class|lecture)\b/u', $text) && preg_match('/\b(at|on) (?:the )?(?:campus|university|school|office|library)\b/u', $text))
            || ($category === 'academic' && preg_match('/\b(exam|quiz|lecture|notes|study|review)\b/u', $text));

        if ($indoor && $requiresTravel) {
            return $this->result('indoor', $academicStudy
                ? 'This academic activity appears indoors and also requires travel.'
                : 'This appears to be an indoor activity that also requires travel.', true);
        }

        if ($requiresTravel) {
            return $this->result('travel_dependent', 'The task information indicates travel or an in-person visit.', true);
        }

        if ($indoor) {
            return $this->result('indoor', $academicStudy
                ? 'The academic task involves study or class preparation.'
                : 'The task information describes study or an indoor activity.', false);
        }

        return $this->result('unknown', 'There is not enough activity or location detail to determine weather sensitivity.', false);
    }

    public function requiresTravel(string $text): bool
    {
        return (bool) preg_match('/\b(commute|travel to|drive to|ride to|walk to|bike to|go to (?:the )?(?:campus|university|school|office|work|airport|venue)|take (?:a )?(?:bus|train|taxi)|in person|visit|on campus|at campus|at the (?:campus|university|school|office|venue)|to campus|to university|to school|to the office)\b/u', mb_strtolower($text));
    }

    private function result(string $sensitivity, string $explanation, bool $requiresTravel): array
    {
        return ['sensitivity' => $sensitivity, 'source' => 'deterministic', 'explanation' => $explanation, 'requires_travel' => $requiresTravel];
    }

    public function explanation(string $sensitivity, string $source, string $title, ?string $description, ?string $category): string
    {
        if ($source === 'user') {
            return 'You selected this weather sensitivity.';
        }

        $classification = $this->classify($title, $description, $category);

        return $classification['sensitivity'] === $sensitivity
            ? $classification['explanation']
            : 'This saved classification is used for weather feasibility guidance.';
    }
}
