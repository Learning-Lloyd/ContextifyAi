<?php

namespace Tests\Unit;

use App\Services\WeatherSensitivityClassifier;
use Tests\TestCase;

class WeatherSensitivityClassifierTest extends TestCase
{
    public function test_it_classifies_clear_indoor_outdoor_travel_and_online_examples(): void
    {
        $classifier = app(WeatherSensitivityClassifier::class);

        $this->assertSame('indoor', $classifier->classify('Study for exam')['sensitivity']);
        $this->assertSame('outdoor', $classifier->classify('Go jogging at the park')['sensitivity']);
        $this->assertSame('travel_dependent', $classifier->classify('Travel to university')['sensitivity']);
        $this->assertSame('weather_independent', $classifier->classify('Submit online assignment')['sensitivity']);
        $this->assertSame('deterministic', $classifier->classify('Study for exam')['source']);
    }

    public function test_ambiguous_or_insufficient_task_information_stays_unknown(): void
    {
        $classifier = app(WeatherSensitivityClassifier::class);

        $this->assertSame('unknown', $classifier->classify('Attend meeting')['sensitivity']);
        $this->assertSame('unknown', $classifier->classify('', '', 'Work')['sensitivity']);
        $this->assertSame('unknown', $classifier->classify('Prepare a report', null, 'Work')['sensitivity']);
    }

    public function test_explicit_context_can_disambiguate_an_academic_task(): void
    {
        $result = app(WeatherSensitivityClassifier::class)->classify('Review lecture notes', null, 'Academic');

        $this->assertSame('indoor', $result['sensitivity']);
        $this->assertNotEmpty($result['explanation']);
    }

    public function test_an_indoor_campus_meeting_keeps_its_separate_travel_exposure(): void
    {
        $result = app(WeatherSensitivityClassifier::class)->classify('Attend meeting at campus');

        $this->assertSame('indoor', $result['sensitivity']);
        $this->assertTrue($result['requires_travel']);
        $this->assertStringContainsString('travel', $result['explanation']);
    }
}
