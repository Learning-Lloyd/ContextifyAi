<?php

return [
    // Rain probabilities at or above this value trigger an advisory for
    // explicitly outdoor or travel-dependent tasks.
    'rain_caution_probability' => (int) env('WEATHER_RAIN_CAUTION_PERCENT', 60),
    'max_forecast_age_minutes' => (int) env('WEATHER_MAX_FORECAST_AGE_MINUTES', 360),
];
