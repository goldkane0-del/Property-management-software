<?php

return [
    // "test" runs the flow without checking anyone. It is refused in production.
    'driver' => env('SCREENING_DRIVER', 'test'),
];
