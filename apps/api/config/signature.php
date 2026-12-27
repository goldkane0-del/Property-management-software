<?php

return [
    // "test" runs the flow without sending anything. It is refused in production.
    'driver' => env('SIGNATURE_DRIVER', 'test'),
];
