<?php

return [
    'enabled' => env('DASHBOARD_ADVERT_AI_ENABLED', false),
    'key' => env('OPENAI_API_KEY'),
    'model' => env('DASHBOARD_ADVERT_AI_MODEL', env('OPENAI_MODEL', 'gpt-4o-mini')),
];
