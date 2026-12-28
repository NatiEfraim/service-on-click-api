<?php

return [

    'name' => env('APP_NAME', 'Laravel'),

    'env' => env('APP_ENV', 'production'),

    'debug' => (bool) env('APP_DEBUG', false),

    'url' => env('APP_URL', 'http://localhost'),

    'timezone' => 'UTC',

    'locale' => env('APP_LOCALE', 'en'),

    'fallback_locale' => env('APP_FALLBACK_LOCALE', 'en'),

    'faker_locale' => env('APP_FAKER_LOCALE', 'en_US'),

    'cipher' => 'AES-256-CBC',

    'key' => env('APP_KEY'),

    'previous_keys' => [
        ...array_filter(
            explode(',', (string) env('APP_PREVIOUS_KEYS', ''))
        ),
    ],

    'maintenance' => [
        'driver' => env('APP_MAINTENANCE_DRIVER', 'file'),
        'store' => env('APP_MAINTENANCE_STORE', 'database'),
    ],

    // Requests per minute for the "api" rate limiter.
    'rate_limitation' => env('RATE_LIMITATION', 100),

    'prod_stage' => env('PROD_STAGE', true),

    // b2r files the mobile side drops in the bucket.
    'import_json' => [
        // false stops the import commands and GET /api/test-import.
        'enabled' => filter_var(env('IMPORT_JSON_ENABLED', true), FILTER_VALIDATE_BOOL),

        'booking_chunk_size' => (int) env('IMPORT_BOOKING_JSON_CHUNK_SIZE', 100),
        'application_log_chunk_size' => (int) env('IMPORT_APPLICATION_LOG_JSON_CHUNK_SIZE', 500),
    ],

    // r2b files this system writes for the mobile side.
    'export_json' => [
        'enabled' => filter_var(env('EXPORT_JSON_ENABLED', true), FILTER_VALIDATE_BOOL),

        'booking_status_prefix' => (string) env('EXPORT_BOOKING_STATUS_PREFIX', 'SrvOnClick_r2b_booking_status_'),

        'timezone' => env('EXPORT_JSON_TIMEZONE') ?: null,

        // created_at / updated_at of the users and booking_status files: "Y-m-d H:i:s" Israel time instead of unix
        // seconds. The r2b schema takes both since 2026-12-14; off writes the files exactly as before.
        'date_time' => filter_var(env('EXPORT_JSON_DATE_TIME', false), FILTER_VALIDATE_BOOL),

        // A person the Vatican sync marked inactive goes out in the users file as unit_id 9999 + role_id 9999 (the
        // "remove this person" sign). On since 2026-12-28. Off: they wait (is_exported_role false) - for a server whose
        // mobile side does not know the sign yet: it would skip the row, and the person would keep every role there.
        'users_deleted_sign' => filter_var(env('EXPORT_USERS_DELETED_SIGN', true), FILTER_VALIDATE_BOOL),

        'config_channel_enabled' => filter_var(env('SYNC_CONFIG_CHANNEL_ENABLED', true), FILTER_VALIDATE_BOOL),

        // Failed writes retry with growing waits.
        'max_attempts' => (int) env('EXPORT_JSON_MAX_ATTEMPTS', 8),

        'cron' => env('EXPORT_JSON_CRON', '*/2 * * * *'),
    ],

    // filesystems.folder_name.export_report.
    'export_report' => [
        // (the database holds UTC).
        'timezone' => env('EXPORT_REPORT_TIMEZONE') ?: 'Asia/Jerusalem',
    ],

    // Retry/timeout settings and schedule per job in app/Jobs.
    'jobs' => [
        'import_booking_json' => [
            'cron' => env('IMPORT_BOOKING_JSON_CRON', '*/5 * * * *'),
            'tries' => (int) env('IMPORT_BOOKING_JSON_JOB_TRIES', 3),
            'backoff' => (int) env('IMPORT_BOOKING_JSON_JOB_BACKOFF', 10),
            'timeout' => (int) env('IMPORT_BOOKING_JSON_JOB_TIMEOUT', 900),
        ],

        'import_application_log_json' => [
            'cron' => env('IMPORT_APPLICATION_LOG_JSON_CRON', '1-59/5 * * * *'),
            'tries' => (int) env('IMPORT_APPLICATION_LOG_JSON_JOB_TRIES', 5),
            'backoff' => (int) env('IMPORT_APPLICATION_LOG_JSON_JOB_BACKOFF', 60),
            'timeout' => (int) env('IMPORT_APPLICATION_LOG_JSON_JOB_TIMEOUT', 900),
        ],

        'digital_hatch_send_users' => [
            'cron' => env('DIGITAL_HATCH_SEND_USERS_CRON', '1-59/2 * * * *'),
            'tries' => (int) env('DIGITAL_HATCH_SEND_USERS_JOB_TRIES', 3),
            'backoff' => (int) env('DIGITAL_HATCH_SEND_USERS_JOB_BACKOFF', 60),
            'timeout' => (int) env('DIGITAL_HATCH_SEND_USERS_JOB_TIMEOUT', 300),
        ],

        'digital_hatch_send_booking_status' => [
            'cron' => env('DIGITAL_HATCH_SEND_BOOKING_STATUS_CRON', '1-59/2 * * * *'),
            'tries' => (int) env('DIGITAL_HATCH_SEND_BOOKING_STATUS_JOB_TRIES', 3),
            'backoff' => (int) env('DIGITAL_HATCH_SEND_BOOKING_STATUS_JOB_BACKOFF', 60),
            'timeout' => (int) env('DIGITAL_HATCH_SEND_BOOKING_STATUS_JOB_TIMEOUT', 300),
        ],

        'digital_hatch_send_system_references' => [
            'cron' => env('DIGITAL_HATCH_SEND_SYSTEM_REFERENCES_CRON', '1-59/2 * * * *'),
            'tries' => (int) env('DIGITAL_HATCH_SEND_SYSTEM_REFERENCES_JOB_TRIES', 3),
            'backoff' => (int) env('DIGITAL_HATCH_SEND_SYSTEM_REFERENCES_JOB_BACKOFF', 60),
            'timeout' => (int) env('DIGITAL_HATCH_SEND_SYSTEM_REFERENCES_JOB_TIMEOUT', 300),
        ],

        // The organization tree (units + departments). When it goes out is in routes/console.php: every 15 minutes.
        'digital_hatch_send_org' => [
            'cron' => env('DIGITAL_HATCH_SEND_ORG_CRON', '5 * * * *'),
            'tries' => (int) env('DIGITAL_HATCH_SEND_ORG_JOB_TRIES', 3),
            'backoff' => (int) env('DIGITAL_HATCH_SEND_ORG_JOB_BACKOFF', 60),
            'timeout' => (int) env('DIGITAL_HATCH_SEND_ORG_JOB_TIMEOUT', 300),
        ],

        'import_file' => [
            'cron' => env('IMPORT_FILE_CRON', '4-59/5 * * * *'),
        ],

        'import_job' => [
            'tries' => (int) env('IMPORT_JOB_TRIES', 3),
            'backoff' => (int) env('IMPORT_JOB_BACKOFF', 60),
            'timeout' => (int) env('IMPORT_JOB_TIMEOUT', 900),
        ],

        'digital_hatch_import_booking' => [
            'cron' => env('DIGITAL_HATCH_IMPORT_BOOKING_CRON', '2-59/5 * * * *'),
        ],

        'digital_hatch_import_application_log' => [
            'cron' => env('DIGITAL_HATCH_IMPORT_APPLICATION_LOG_CRON', '3-59/5 * * * *'),
        ],

        'digital_hatch_import_file' => [
            'cron' => env('DIGITAL_HATCH_IMPORT_FILE_CRON', '4-59/5 * * * *'),
        ],
    ],

    // Defaults used when no system reference overrides them.
    'booking_type' => [
        'barber_booking' => [
            'haircut_time' => env('HAIRCUT_TIME', 30),
            'clean_time' => env('CLEAN_TIME', 15),
            'advance_month' => env('ADVANCE_MONTH', 2),
            'service_start_time' => env('SERVICE_START_TIME', '07:00'),
            'service_end_time' => env('SERVICE_END_TIME', '18:00'),
            'break_start_time' => env('BREAK_START_TIME', '11:15'),
            'break_end_time' => env('BREAK_END_TIME', '14:45'),
        ],
        'uploads' => [
            'image' => [
                'mimes' => explode(',', env('BOOKING_UPLOAD_IMAGE_MIMES', 'image/png,image/jpeg,image/jpg')),
                'max_kb' => (int) env('BOOKING_UPLOAD_IMAGE_MAX_KB', 5120),
            ],
            'file' => [
                'mimes' => explode(',', env(
                    'BOOKING_UPLOAD_FILE_MIMES',
                    'application/pdf,'
                    . 'application/vnd.openxmlformats-officedocument.wordprocessingml.document,'
                    . 'application/vnd.openxmlformats-officedocument.spreadsheetml.sheet,'
                    . 'application/vnd.openxmlformats-officedocument.presentationml.presentation',
                )),
                'max_kb' => (int) env('BOOKING_UPLOAD_FILE_MAX_KB', 10240),
            ],
        ],
    ],

];
