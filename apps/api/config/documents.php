<?php

return [
    'max_kilobytes' => 10240,
    // Checked against both the file's name and its content.
    'extensions' => ['pdf', 'jpg', 'jpeg', 'png', 'webp', 'docx', 'xlsx', 'csv', 'txt'],
    'categories' => ['lease', 'property', 'owner', 'tenant', 'invoice', 'receipt', 'inspection', 'maintenance', 'company', 'other'],
];
