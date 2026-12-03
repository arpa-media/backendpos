<?php

// Explicit opt-in for a local, read-only candidate API. It does not arm a
// writer, change legacy endpoints or authorize production GL/report cutover.
return [
    'pt_reader_enabled' => env('FINANCE_F15A_HF05_PT_READER_ENABLED', false),
];
