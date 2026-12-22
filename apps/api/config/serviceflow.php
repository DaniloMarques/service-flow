<?php

return [

    'rbac_phase' => env('RBAC_PHASE', 'F4'),

    'seed_password' => env('SEED_USER_PASSWORD', 'dev-only-password-123456'),

    // Session and cookies (ADR-0003). Idle time is session.lifetime (minutes).
    'session' => [
        // Absolute limit counted from the sign in (12 h), or from the remember token issue (30 days).
        'absolute_minutes' => (int) env('SESSION_ABSOLUTE_MINUTES', 720),
        'remember_days' => (int) env('SESSION_REMEMBER_DAYS', 30),
        'remember_max_devices' => (int) env('SESSION_REMEMBER_MAX_DEVICES', 10),
        // The cookie outlives the server side session so that "expired" can be told apart from "never signed in".
        'cookie_lifetime_minutes' => (int) env('SESSION_COOKIE_LIFETIME', 43200),
        // auto: HTTPS gets Secure and the __Host- prefix, plain HTTP (local) gets neither.
        // strict: always Secure and __Host- (production). plain: never the prefix, Secure only over HTTPS (fallback).
        'cookie_mode' => env('SESSION_COOKIE_MODE', 'auto'),
        'cookie_name' => env('SESSION_COOKIE_NAME', 'serviceflow_session'),
        'remember_cookie_name' => env('SESSION_REMEMBER_COOKIE_NAME', 'serviceflow_remember'),
        // Expired remember rows are kept for a while so that "expired" and "revoked" stay distinguishable.
        'remember_grace_days' => 7,
    ],

    // Rate limits (BR-SEC-02, auth-authz.md 12). Values are the initial proposals, overridable per environment.
    'rate_limits' => [
        'login_per_email_ip_per_minute' => (int) env('RATE_LOGIN_EMAIL_IP', 5),
        'login_per_ip_per_minute' => (int) env('RATE_LOGIN_IP', 20),
        'login_failures_before_delay' => (int) env('RATE_LOGIN_FAILURES', 10),
        'login_failure_window_minutes' => 15,
        'login_delay_minutes' => 15,
        'password_reset_per_email_per_hour' => (int) env('RATE_RESET_EMAIL', 3),
        'password_reset_per_ip_per_hour' => (int) env('RATE_RESET_IP', 10),
        'reset_password_per_ip_per_hour' => (int) env('RATE_RESET_SUBMIT_IP', 10),
        'register_company_per_ip_per_hour' => (int) env('RATE_REGISTER_IP', 5),
        'invitation_accept_per_ip_per_minute' => (int) env('RATE_INVITE_ACCEPT_IP', 10),
        'invitation_send_per_company_per_hour' => (int) env('RATE_INVITE_SEND_COMPANY', 50),
        'upload_url_per_user_per_minute' => (int) env('RATE_UPLOAD_URL_USER', 30),
        // Search by CPF/CNPJ: its own and low limit, on top of the general one, so the masked document cannot be guessed digit by digit
        'customer_search_per_user_per_minute' => (int) env('RATE_CUSTOMER_SEARCH_MINUTE', 10),
        'customer_search_per_user_per_hour' => (int) env('RATE_CUSTOMER_SEARCH_HOUR', 60),
        'api_authenticated_per_user_per_minute' => (int) env('RATE_API_USER', 120),
        'api_anonymous_per_ip_per_minute' => (int) env('RATE_API_ANON_IP', 60),
    ],

    // Route name (the operationId of the contract) => limiter names applied before the session and CSRF middleware (the 429 comes first).
    'rate_limit_routes' => [
        'getCsrfCookie' => ['api-anonymous'],
        'login' => ['login'],
        'registerCompany' => ['register-company'],
        'forgotPassword' => ['password-reset'],
        'resetPassword' => ['api-anonymous', 'reset-password'],
        // The two public routes of the invitation link share the 10 per minute per IP of BR-SEC-02
        'getInvitationByToken' => ['invitation-accept'],
        'acceptInvitation' => ['invitation-accept'],
    ],

    // Invitations (BR-USR-02): the link is valid for seven days.
    'invitations' => [
        'ttl_days' => 7,
    ],

    // Currencies the company may choose (ISO 4217): an application rule, the list of the contract is open (data-model.md).
    'currencies' => ['BRL', 'USD', 'EUR', 'GBP', 'ARS', 'BOB', 'CAD', 'CLP', 'COP', 'MXN', 'PEN', 'PYG', 'UYU'],

    // Password policy (BR-USR-07, ADR-0016).
    'passwords' => [
        'min_length' => 12,
        'max_length' => 128,
        'common_list' => resource_path('passwords/common.txt'),
        // k-anonymity lookup at a public service: OFF by default (sends a 5 character hash prefix to a third party).
        'pwned' => [
            'enabled' => (bool) env('PASSWORDS_CHECK_PWNED', false),
            'url' => env('PASSWORDS_PWNED_URL', 'https://api.pwnedpasswords.com/range/'),
            'timeout_seconds' => (int) env('PASSWORDS_PWNED_TIMEOUT', 2),
        ],
        // Password reset token lifetime comes from auth.passwords.users.expire (60 minutes, BR-SEC-12).
    ],

    // Queue profiles (async-cache-files.md 1.1). backoff is in seconds, jitter is a fraction of each delay.
    'queues' => [
        'order' => ['notifications', 'files', 'default', 'maintenance'],
        'profiles' => [
            'notifications' => ['tries' => 5, 'timeout' => 30, 'backoff' => [60, 300, 1800, 7200, 21600]],
            'files' => ['tries' => 3, 'timeout' => 60, 'backoff' => [30, 120, 600]],
            'default' => ['tries' => 3, 'timeout' => 60, 'backoff' => [60, 300, 900]],
            'maintenance' => ['tries' => 3, 'timeout' => 300, 'backoff' => [60, 300, 900]],
        ],
        'jitter' => 0.2,
    ],

    // Object storage (ADR-0006). The credentials and the internal endpoint are those of the "s3" disk.
    'storage' => [
        // The host the browser calls: the presigned PUT is signed for it. Not the host of the API and the worker.
        'public_endpoint' => env('STORAGE_PUBLIC_ENDPOINT', 'http://localhost:8334'),
        'cors_origins' => array_values(array_filter(array_map('trim', explode(',', (string) env('STORAGE_CORS_ORIGINS', 'http://localhost:8088,https://localhost:8443'))))),
        'test_bucket' => env('STORAGE_TEST_BUCKET'),
        // Presigned PUT lifetime (BR-SEC-03: 10 min). The internal GET handed to Nginx lives only long enough for the fetch.
        'put_ttl_seconds' => 600,
        'delivery_ttl_seconds' => 30,
        // Internal Nginx location of the X-Accel-Redirect (infra/nginx/snippets/app.conf)
        'internal_location' => '/_storage',
    ],

    'files' => [
        // Proof routes of the delivery. Off by default and ignored in production (FilesServiceProvider::pocAllowed).
        'poc_routes' => (bool) env('FILES_POC_ROUTES', false),
        // The cleanup of the attachments (BR-WO-42, `attachments:cleanup`): an attachment never confirmed is removed after 24 hours; one confirmed whose
        // verification never ended is queued again after `stuck_minutes`; an object that no row owns goes after `orphan_grace_minutes`. `batch` caps what one
        // run of one company does, so the storage engine is not hit with thousands of deletes at once (a deletion rewrites volume space).
        'cleanup' => [
            'pending_ttl_hours' => 24,
            'stuck_minutes' => 60,
            'orphan_grace_minutes' => 60,
            'batch' => 200,
        ],
    ],

    // Idempotency-Key (data-model.md 5.2): a key and its stored response live for 24 hours.
    'idempotency' => [
        'ttl_hours' => 24,
        'key_max_length' => 255,
    ],

    // CPF/CNPJ (ADR-0015): the blind hash is an HMAC under its own key, never the APP_KEY. `hash_key_version` is
    // stored beside each hash so that a rotation can find the rows of the old key. Accepts a "base64:" prefixed key.
    'documents' => [
        'hash_key' => env('DOCUMENT_HASH_KEY'),
        'hash_key_version' => 1,
    ],

    // Scheduler and worker heartbeat (async-cache-files.md 6.4): written every minute, valid for 3 minutes.
    'heartbeat' => [
        'ttl_seconds' => 180,
    ],

];
