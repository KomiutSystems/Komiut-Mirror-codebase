<?php

declare(strict_types=1);

// Boda ride-hailing. Tariff values are the fallback when a brand has no boda_tariffs row.
return [
    'tariff' => [
        'base_fare' => (float) env('BODA_BASE_FARE', 50),
        'per_km' => (float) env('BODA_PER_KM', 30),
        'per_minute' => (float) env('BODA_PER_MINUTE', 3),
        'minimum_fare' => (float) env('BODA_MINIMUM_FARE', 100),
        'commission_percent' => (float) env('BODA_COMMISSION_PERCENT', 15),
        // KES per rider per Nairobi day; applies only while commission_cap_enabled.
        'commission_daily_cap' => (float) env('BODA_COMMISSION_DAILY_CAP', 200),
        'search_radius_km' => (float) env('BODA_SEARCH_RADIUS_KM', 5),
        'offer_seconds' => (int) env('BODA_OFFER_SECONDS', 20),
    ],

    // A rider's fix older than this is not matched.
    'fresh_seconds' => (int) env('BODA_FRESH_SECONDS', 30),

    // Rider positions: redis (pings never touch Postgres) or database. Tests use database.
    'presence_driver' => env('BODA_PRESENCE_DRIVER', 'redis'),
    'presence_redis_connection' => 'boda',
    // On redis, a moving rider's fix reaches Postgres at most this often.
    'presence_persist_seconds' => (int) env('BODA_PRESENCE_PERSIST_SECONDS', 60),

    // How long a requested ride searches before it ends as no_rider.
    'search_minutes' => (int) env('BODA_SEARCH_MINUTES', 3),

    // Straight line x this ~= road distance (until OSRM).
    'road_factor' => max(1.0, (float) env('BODA_ROAD_FACTOR', 1.35)),

    // Nairobi boda average, km/h.
    'avg_kmh' => max(1.0, (float) env('BODA_AVG_KMH', 22)),

    // Passenger's rider.minutes_to_pickup: a queued router call, never on a ping or a poll.
    'eta' => [
        'every_seconds' => (int) env('BODA_ETA_EVERY_SECONDS', 20),   // at most one router call per accepted ride per window
        'ttl_seconds' => (int) env('BODA_ETA_TTL_SECONDS', 45),       // older than this reads null
        'redis_connection' => env('BODA_ETA_REDIS_CONNECTION', 'boda_fast'),  // the ping's gate only; the minutes live on presence_redis_connection
    ],

    // Trip sharing and SOS texts. The caps count boda_safety_texts rows (every attempt) of the same kind.
    'safety' => [
        'max_contacts' => 3,
        'texts_per_ride' => (int) env('BODA_SAFETY_TEXTS_PER_RIDE', 12),        // per ride, side and sharer, rolling 24 h
        'texts_per_user_day' => (int) env('BODA_SAFETY_TEXTS_PER_USER_DAY', 30), // rolling 24 h
        'texts_global_hour' => (int) env('BODA_SAFETY_TEXTS_GLOBAL_HOUR', 500),  // SMS-pumping breaker
        // SOS texts count only SOS texts, so shares never use up an emergency's budget.
        'sos_texts_per_ride' => (int) env('BODA_SAFETY_SOS_TEXTS_PER_RIDE', 12),
        'sos_texts_per_user_day' => (int) env('BODA_SAFETY_SOS_TEXTS_PER_USER_DAY', 30),
        'sos_texts_global_hour' => (int) env('BODA_SAFETY_SOS_TEXTS_GLOBAL_HOUR', 1000),
        'sms_timeout' => (float) env('BODA_SAFETY_SMS_TIMEOUT', 5),
        'sending_stale_seconds' => 120,
        // Share link base per brand: https://<host>/t/<token>, the apex nginx sends to php. Unknown brand: app.url.
        // Never the dashboard URL (app.* is the Next.js app, which has no /t/). A brand's host must resolve to that brand or none.
        'share_urls' => [
            'komiut' => rtrim((string) env('KOMIUT_BODA_SHARE_URL', 'https://komiut.com'), '/'),
            'safiri' => rtrim((string) env('SAFIRI_BODA_SHARE_URL', 'https://2safiri.co.ke'), '/'),
        ],
    ],

    'fare_distance' => env('BODA_FARE_DISTANCE', 'straight'),
    'fare_ratio_cap' => max(1.0, (float) env('BODA_FARE_RATIO_CAP', 2.0)),

    // boda:sweep marks a rider offline after this long without a ping.
    'offline_after_seconds' => (int) env('BODA_OFFLINE_AFTER_SECONDS', 120),

    // boda:sweep cancels an accepted/arrived ride untouched this long.
    'abandon_minutes' => (int) env('BODA_ABANDON_MINUTES', 60),

    // boda:sweep cancels an in_progress ride started this long ago (the rider never completed it).
    'stale_trip_hours' => (int) env('BODA_STALE_TRIP_HOURS', 12),

    // Riders considered per offer round.
    'max_candidates' => max(1, (int) env('BODA_MAX_CANDIDATES', 5)),

    // Who is offered a ride first. Riders within tie_minutes of the nearest count as
    // equally close; among them, riders with fewer than new_rider_rides completed rides
    // go first, then the longest waiting. missed_offers expiries in a row take a rider
    // offline. 0 turns each off; all 0 is plain nearest first.
    'dispatch' => [
        'tie_minutes' => max(0.0, (float) env('BODA_DISPATCH_TIE_MINUTES', 2)),
        'new_rider_rides' => max(0, (int) env('BODA_DISPATCH_NEW_RIDER_RIDES', 10)),
        'missed_offers' => max(0, (int) env('BODA_DISPATCH_MISSED_OFFERS', 3)),
        // Nearest riders ranked per offer, so a band at a busy stage is seen whole.
        'pool' => max(1, (int) env('BODA_DISPATCH_POOL', 20)),
    ],

    'currency' => 'KES',

    // Off: rides are charged percent x fare, uncapped, as before. On: rides
    // requested from then on freeze the brand's daily cap. Flip at cutover.
    'commission_cap_enabled' => (bool) env('BODA_COMMISSION_CAP_ENABLED', false),

    // Riders paying Komiut's fee by M-Pesa (STK prompt), to Komiut's own
    // shortcode per brand. Never the wallet float's credentials. A brand with no
    // shortcode refuses payments with mpesa_unavailable.
    'commission_payments' => [
        'live' => (bool) env('BODA_MPESA_LIVE', true),
        // The prompt's life on the phone: payment_pending only inside it.
        'prompt_seconds' => 120,
        // Pending past this is timed_out (still waiting, never a failure).
        'expire_seconds' => 150,
        'lookback_hours' => 48,
        // A send no callback claims closes after this; a timed-out prompt leaves me.payment then too.
        'unclaimed_minutes' => 15,
        // Fixed root for the callback URLs sent to Safaricom; never the request's own host.
        'callback_root' => env('BODA_CALLBACK_ROOT', env('APP_URL')),
        // Komiut only: 2safiri never collects the fee.
        'brands' => [
            'komiut' => [
                'short_code' => env('KOMIUT_BODA_MPESA_SHORT_CODE'),
                'consumer_key' => env('KOMIUT_BODA_MPESA_CONSUMER_KEY'),
                'consumer_secret' => env('KOMIUT_BODA_MPESA_CONSUMER_SECRET'),
                'pass_key' => env('KOMIUT_BODA_MPESA_PASS_KEY'),
                // Paybill riders pay to by hand (account BR<rider id>); defaults to short_code.
                'paybill_short_code' => env('KOMIUT_BODA_MPESA_PAYBILL'),
                // Comma-separated shortcodes this brand took Paybill payments on before; still credited.
                'previous_paybill_short_codes' => env('KOMIUT_BODA_MPESA_PAYBILL_PREVIOUS'),
                // Earlier prompt shortcodes as "code:passkey,..." (same Daraja app): prompts sent on them stay verifiable.
                'previous_short_codes' => env('KOMIUT_BODA_MPESA_PREVIOUS_SHORT_CODES'),
                // In the C2B confirmation URL registered with Safaricom. Unset: Paybill is off.
                'c2b_secret' => env('KOMIUT_BODA_C2B_SECRET'),
                // Comma-separated earlier C2B secrets: confirmations Safaricom still posts to the old URL route normally.
                'previous_c2b_secrets' => env('KOMIUT_BODA_C2B_SECRETS_PREVIOUS'),
            ],
        ],
    ],

    // Enable only after the intro backfill and upgraded app adoption.
    'require_intro' => (bool) env('BODA_REQUIRE_INTRO', false),

    // Rider onboarding: phone OTP, applicant tokens, KYC photos.
    'onboarding' => [
        // No historical consent is inferred. Owners supply approved, versioned
        // HTTPS terms URLs before capture and choose a separate enforcement cutover.
        // There is no cross-brand fallback. A changed version does not re-consent
        // existing applicants or overwrite their first recorded acceptance.
        'declarations' => [
            'brands' => [
                'komiut' => [
                    'required' => (bool) env('KOMIUT_BODA_REQUIRE_DECLARATIONS', false),
                    'version' => env('KOMIUT_BODA_TERMS_VERSION'),
                    'url' => env('KOMIUT_BODA_TERMS_URL'),
                ],
                'safiri' => [
                    'required' => (bool) env('SAFIRI_BODA_REQUIRE_DECLARATIONS', false),
                    'version' => env('SAFIRI_BODA_TERMS_VERSION'),
                    'url' => env('SAFIRI_BODA_TERMS_URL'),
                ],
            ],
        ],
        'otp_ttl_seconds' => (int) env('BODA_OTP_TTL_SECONDS', 300),
        'otp_max_attempts' => (int) env('BODA_OTP_MAX_ATTEMPTS', 5),
        'resend_cooldown_seconds' => (int) env('BODA_OTP_RESEND_COOLDOWN', 30),
        'sends_per_phone_15m' => (int) env('BODA_OTP_SENDS_PER_PHONE_15M', 3),
        'sends_per_phone_day' => (int) env('BODA_OTP_SENDS_PER_PHONE_DAY', 10),
        'sends_per_ip_hour' => (int) env('BODA_OTP_SENDS_PER_IP_HOUR', 20),
        'sends_per_device_hour' => (int) env('BODA_OTP_SENDS_PER_DEVICE_HOUR', 6),
        // SMS-pumping circuit breaker.
        'sends_global_hour' => (int) env('BODA_OTP_SENDS_GLOBAL_HOUR', 500),
        'verifies_per_phone_day' => (int) env('BODA_OTP_VERIFIES_PER_PHONE_DAY', 20),
        'applicant_token_days' => (int) env('BODA_APPLICANT_TOKEN_DAYS', 7),
        'max_tokens_per_application' => (int) env('BODA_MAX_TOKENS_PER_APPLICATION', 5),
        // Prod bodies cap at 8 MB.
        'photo_max_bytes' => (int) env('BODA_PHOTO_MAX_BYTES', 7340032),
        'photo_max_side' => (int) env('BODA_PHOTO_MAX_SIDE', 8000),
        'photo_max_pixels' => (int) env('BODA_PHOTO_MAX_PIXELS', 30000000),
        'photo_output_long_edge' => (int) env('BODA_PHOTO_OUTPUT_LONG_EDGE', 2000),
        'photo_jpeg_quality' => (int) env('BODA_PHOTO_JPEG_QUALITY', 82),
        'image_url_minutes' => (int) env('BODA_IMAGE_URL_MINUTES', 5),
        'draft_purge_days' => (int) env('BODA_DRAFT_PURGE_DAYS', 90),
        'uploads_per_application_hour' => (int) env('BODA_UPLOADS_PER_APPLICATION_HOUR', 40),
        // Photo decodes at once per host (each can take ~200 MB); a full pool is a 429.
        'decode_slots' => (int) env('BODA_PHOTO_DECODE_SLOTS', 2),
        'decode_slot_dir' => env('BODA_PHOTO_DECODE_SLOT_DIR', storage_path('framework/cache/boda-decode')),
    ],
];
