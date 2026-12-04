<?php

return [
    /*
    |--------------------------------------------------------------------------
    | OCR Engine
    |--------------------------------------------------------------------------
    |
    | Which engine App\Services\Ocr\OcrDocumentProcessor and
    | OcrTableExtractionService use to read documents:
    |
    | - "python": the PaddleOCR-based engine in python/ocr/ocr_engine.py,
    |   invoked per document via App\Services\Ocr\PythonOcrService.
    | - "tesseract": the original in-app Tesseract/laravel-ocr pipeline.
    |   Kept fully intact for rollback — set OCR_ENGINE=tesseract and
    |   restart queue workers to revert without a code change.
    |
    */
    'engine' => env('OCR_ENGINE', 'python'),

    /*
    |--------------------------------------------------------------------------
    | Python OCR Engine
    |--------------------------------------------------------------------------
    |
    | "binary" should point at the python3 interpreter inside the
    | dedicated virtualenv created for python/ocr/requirements.txt, not
    | the system python3 (see python/ocr/requirements.txt for why).
    |
    | "home" is the HOME the engine runs with. PaddleOCR keeps its models
    | in ~/.paddleocr (downloaded on first use), and the web server user's
    | real home (e.g. /usr/share/httpd for Apache) is not writable by it,
    | so the engine gets a home inside storage/ instead.
    |
    */
    'python' => [
        'binary' => env('PYTHON_OCR_BINARY', '/usr/bin/python3'),
        'script' => env('PYTHON_OCR_SCRIPT', base_path('python/ocr/ocr_engine.py')),
        'timeout' => (int) env('PYTHON_OCR_TIMEOUT', 1800),
        'home' => env('PYTHON_OCR_HOME', storage_path('app/private/python-ocr-home')),
    ],

    /*
    |--------------------------------------------------------------------------
    | Default OCR Driver
    |--------------------------------------------------------------------------
    |
    | This option controls the default OCR driver that will be used by the
    | package. You may set this to any of the drivers defined below.
    |
    | Supported: "tesseract", "google_vision", "aws_textract", "azure"
    |
    */
    'default' => env('LARAVEL_OCR_DRIVER', 'tesseract'),

    /*
    |--------------------------------------------------------------------------
    | OCR Drivers
    |--------------------------------------------------------------------------
    |
    | Here you may configure the OCR drivers for your application. Each driver
    | has its own configuration options. Make sure to add your API credentials
    | for cloud-based services.
    |
    */
    'drivers' => [
        'tesseract' => [
            'binary' => env('TESSERACT_BINARY', '/usr/bin/tesseract'),
            'language' => env('TESSERACT_LANGUAGE', 'eng'),
            'timeout' => env('TESSERACT_TIMEOUT', 60),
        ],

        'google_vision' => [
            'key_file' => env('GOOGLE_VISION_KEY_FILE'),
            'json_key' => env('GOOGLE_VISION_JSON_KEY'),
            'project_id' => env('GOOGLE_VISION_PROJECT_ID'),
        ],

        'aws_textract' => [
            'key' => env('AWS_ACCESS_KEY_ID'),
            'secret' => env('AWS_SECRET_ACCESS_KEY'),
            'region' => env('AWS_DEFAULT_REGION', 'us-east-1'),
        ],

        'azure' => [
            'endpoint' => env('AZURE_OCR_ENDPOINT'),
            'key' => env('AZURE_OCR_KEY'),
            'version' => env('AZURE_OCR_VERSION', '3.2'),
        ],
    ],

    /*
    |--------------------------------------------------------------------------
    | AI Cleanup Configuration
    |--------------------------------------------------------------------------
    |
    | Configure the AI cleanup service that processes and structures the
    | extracted text data. You can use different providers for this service.
    |
    */
    'ai_cleanup' => [
        'enabled' => env('LARAVEL_OCR_AI_CLEANUP', false),
        'default_provider' => env('LARAVEL_OCR_AI_PROVIDER', 'openai'),
        'timeout' => env('LARAVEL_OCR_AI_TIMEOUT', 60),
    ],
    'providers' => [
        'anthropic' => [
            'driver' => 'anthropic',
            'key' => env('ANTHROPIC_API_KEY'),
        ],

        'azure' => [
            'driver' => 'azure',
            'key' => env('AZURE_OPENAI_API_KEY'),
            'url' => env('AZURE_OPENAI_URL'),
            'api_version' => env('AZURE_OPENAI_API_VERSION', '2024-10-21'),
            'deployment' => env('AZURE_OPENAI_DEPLOYMENT', 'gpt-4o'),
            'embedding_deployment' => env('AZURE_OPENAI_EMBEDDING_DEPLOYMENT', 'text-embedding-3-small'),
        ],

        'cohere' => [
            'driver' => 'cohere',
            'key' => env('COHERE_API_KEY'),
        ],

        'deepseek' => [
            'driver' => 'deepseek',
            'key' => env('DEEPSEEK_API_KEY'),
        ],

        'eleven' => [
            'driver' => 'eleven',
            'key' => env('ELEVENLABS_API_KEY'),
        ],

        'gemini' => [
            'driver' => 'gemini',
            'key' => env('GEMINI_API_KEY'),
        ],

        'groq' => [
            'driver' => 'groq',
            'key' => env('GROQ_API_KEY'),
        ],

        'jina' => [
            'driver' => 'jina',
            'key' => env('JINA_API_KEY'),
        ],

        'mistral' => [
            'driver' => 'mistral',
            'key' => env('MISTRAL_API_KEY'),
        ],

        'ollama' => [
            'driver' => 'ollama',
            'key' => env('OLLAMA_API_KEY', ''),
            'url' => env('OLLAMA_BASE_URL', 'http://localhost:11434'),
        ],

        'openai' => [
            'driver' => 'openai',
            'key' => env('OPENAI_API_KEY'),
        ],

        'openrouter' => [
            'driver' => 'openrouter',
            'key' => env('OPENROUTER_API_KEY'),
        ],

        'voyageai' => [
            'driver' => 'voyageai',
            'key' => env('VOYAGEAI_API_KEY'),
        ],

        'xai' => [
            'driver' => 'xai',
            'key' => env('XAI_API_KEY'),
        ],
    ],

    /*
    |--------------------------------------------------------------------------
    | Template Storage
    |--------------------------------------------------------------------------
    |
    | Configure where document templates should be stored and how they should
    | be managed. Templates can be stored in database or files.
    |
    */
    'templates' => [
        'storage' => 'database', // 'database' or 'file'
        'path' => storage_path('app/ocr-templates'),
        'cache_enabled' => true,
        'cache_ttl' => 3600, // seconds
    ],

    /*
    |--------------------------------------------------------------------------
    | Processing Options
    |--------------------------------------------------------------------------
    |
    | Configure default processing options for OCR operations.
    |
    */
    'processing' => [
        'image_preprocessing' => true,
        'auto_rotate' => true,
        'enhance_quality' => true,
        'remove_noise' => true,
        'max_file_size' => 10 * 1024 * 1024, // 10MB
        'allowed_formats' => ['jpg', 'jpeg', 'png', 'pdf', 'tiff', 'bmp'],
        'pdf_dpi' => 300,
    ],

    /*
    |--------------------------------------------------------------------------
    | Queue Configuration
    |--------------------------------------------------------------------------
    |
    | Configure queue settings for processing documents asynchronously.
    |
    */
    'queue' => [
        'enabled' => env('LARAVEL_OCR_QUEUE_ENABLED', false),
        'connection' => env('LARAVEL_OCR_QUEUE_CONNECTION', 'default'),
        'queue' => env('LARAVEL_OCR_QUEUE_NAME', 'ocr-processing'),
    ],

    /*
    |--------------------------------------------------------------------------
    | Storage Configuration
    |--------------------------------------------------------------------------
    |
    | Configure where processed documents and temporary files should be stored.
    |
    */
    'storage' => [
        'disk' => env('LARAVEL_OCR_STORAGE_DISK', 'local'),
        'temp_path' => storage_path('app/temp/ocr'),
        'processed_path' => storage_path('app/processed/ocr'),
        'cleanup_after' => 24, // hours
    ],

    /*
    |--------------------------------------------------------------------------
    | Security Configuration
    |--------------------------------------------------------------------------
    |
    | Configure security settings for the OCR package.
    |
    */
    'security' => [
        'encrypt_stored_data' => env('LARAVEL_OCR_ENCRYPT_DATA', false),
        'allowed_mime_types' => [
            'image/jpeg',
            'image/png',
            'image/tiff',
            'image/bmp',
            'application/pdf',
        ],
        'scan_for_malware' => env('LARAVEL_OCR_SCAN_MALWARE', false),
    ],

    /*
    |--------------------------------------------------------------------------
    | Workflows
    |--------------------------------------------------------------------------
    |
    | Define custom workflows for different document types.
    |
    */
    'workflows' => [
        'invoice' => [
            'options' => [
                'use_ai_cleanup' => true,
                'auto_detect_template' => true,
                'extract_tables' => true,
            ],
            'post_processors' => [
                ['class' => 'App\OCR\Processors\InvoiceProcessor'],
            ],
            'validators' => [
                ['type' => 'required_fields', 'fields' => ['invoice_number', 'total']],
            ],
        ],

        'receipt' => [
            'options' => [
                'use_ai_cleanup' => true,
                'extract_line_items' => true,
            ],
            'post_processors' => [
                ['class' => 'App\OCR\Processors\ReceiptProcessor'],
            ],
        ],
    ],

    /*
    |--------------------------------------------------------------------------
    | API Rate Limiting
    |--------------------------------------------------------------------------
    |
    | Configure rate limiting for API endpoints if exposed.
    |
    */
    'rate_limiting' => [
        'enabled' => true,
        'max_requests' => 60,
        'per_minutes' => 1,
    ],
];
