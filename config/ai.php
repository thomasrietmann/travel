<?php

return [
    'routing_key' => env('OPENROUTESERVICE_API_KEY'),
    'daily_limit' => (int) env('AI_DAILY_LIMIT', 60),
    'openai' => [
        'api_key' => env('OPENAI_API_KEY'),
        'planner_model' => env('OPENAI_PLANNER_MODEL', 'gpt-6.2-sol'),
        'model' => env('OPENAI_BOOKING_MODEL', 'gpt-5.4-mini'),
        'summary_model' => env('OPENAI_SUMMARY_MODEL', env('OPENAI_BOOKING_MODEL', 'gpt-5.4-mini')),
        'timeout' => (int) env('OPENAI_TIMEOUT', 90),
    ],
];
