<?php

// Postavke modula Documents: prijem, karantin, OCR, ekstrakcija polja.
return [
    'disk' => env('DOCUMENTS_DISK', 'private_documents'),

    // Najveća dozvoljena veličina fajla u MB.
    'max_size_mb' => (int) env('DOCUMENTS_MAX_SIZE_MB', 25),

    // Dozvoljeni stvarni tipovi (po magic bytes). HEIC se prima samo ako je konverzija dostupna.
    'allowed_mimes' => ['application/pdf', 'image/jpeg', 'image/png', 'image/heic', 'image/heif'],

    // Stranica sa manje znakova od ovoga ide na OCR.
    'min_text_chars' => 20,

    // Ograničenje memorije za dekodiranje PDF tokova (bajti), izolacija parsera.
    'pdf_decode_memory_limit' => 64 * 1024 * 1024,

    'pdf_scan_bytes' => 1024 * 1024, // koliko bajtova PDF-a se pregleda za /JavaScript i /Launch

    'tesseract_path' => env('TESSERACT_PATH', 'tesseract'),
    'tesseract_languages' => ['srp_latn', 'srp', 'hrv', 'eng'],
    'pdftoppm_path' => env('PDFTOPPM_PATH', 'pdftoppm'),
    'ocr_dpi' => 300,
    'ocr_lease_minutes' => 10,
    'ocr_max_attempts' => 3,

    // Pragovi kvaliteta slike.
    'quality' => [
        'blur_variance_min' => 60.0,     // varijansa Laplasijana ispod ovoga = mutno
        'edge_bright_ratio' => 0.85,     // udio svijetlih piksela na ivici iznad ovoga = papir izlazi iz kadra
        'glare_pixel_ratio' => 0.06,     // udio preeksponiranih piksela iznad ovoga = odsjaj
        'glare_threshold' => 250,
        'sample_max_side' => 400,
    ],

    'ai_extractor' => [
        'enabled' => (bool) env('DOCUMENTS_AI_EXTRACTOR', false),
        'model' => env('DOCUMENTS_AI_MODEL', 'claude-sonnet-5-5'),
        'api_key' => env('ANTHROPIC_API_KEY'),
        'max_tokens' => 2048,
        'timeout' => 60,
    ],
];
