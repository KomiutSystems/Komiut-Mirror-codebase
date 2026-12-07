<?php

return [

    /*
    |--------------------------------------------------------------------------
    | Third Party Services
    |--------------------------------------------------------------------------
    |
    | This file is for storing the credentials for third party services such
    | as Mailgun, Postmark, AWS and more. This file provides the de facto
    | location for this type of information, allowing packages to have
    | a conventional file to locate the various service credentials.
    |
    */

    // Firebase Cloud Messaging, per brand — each brand is its own Firebase
    // project. Values are a storage-relative path to the service-account JSON
    // and the project id. An unconfigured brand simply sends no push. Only
    // komiut's file exists today; 2Safiri push needs their own project + file.
    'fcm' => [
        // credentials_json: the service-account key Firebase hands out,
        // base64-encoded, from SSM /komiut/prod/<BRAND>_FCM_CREDENTIALS_JSON.
        // credentials: a path on the local disk, for a developer machine only.
        // Never commit a key -- see App\Services\Notifications\FirebaseCredentials.
        'komiut' => [
            'project_id' => env('KOMIUT_FCM_PROJECT_ID', 'komiut'),
            'credentials_json' => env('KOMIUT_FCM_CREDENTIALS_JSON'),
            'credentials' => env('KOMIUT_FCM_CREDENTIALS'),
        ],
        'safiri' => [
            'project_id' => env('SAFIRI_FCM_PROJECT_ID'),
            'credentials_json' => env('SAFIRI_FCM_CREDENTIALS_JSON'),
            'credentials' => env('SAFIRI_FCM_CREDENTIALS'),
        ],
        'default' => [
            'project_id' => env('KOMIUT_FCM_PROJECT_ID', 'komiut'),
            'credentials' => env('KOMIUT_FCM_CREDENTIALS', 'json/komiut-firebase-adminsdk-rq0kn-cce411b4e8.json'),
        ],
    ],

    'mailgun' => [
        'domain' => env('MAILGUN_DOMAIN'),
        'secret' => env('MAILGUN_SECRET'),
        'endpoint' => env('MAILGUN_ENDPOINT', 'api.mailgun.net'),
        'scheme' => 'https',
    ],

    'postmark' => [
        'token' => env('POSTMARK_TOKEN'),
    ],

    'ses' => [
        'key' => env('AWS_ACCESS_KEY_ID'),
        'secret' => env('AWS_SECRET_ACCESS_KEY'),
        'region' => env('AWS_DEFAULT_REGION', 'us-east-1'),
    ],

    // Passenger social sign-in (mobile). Google works with laravel/socialite
    // out of the box; Apple additionally needs the socialiteproviders/apple
    // driver registered (see SocialAuthController).
    'google' => [
        'client_id' => env('GOOGLE_CLIENT_ID'),
        'client_secret' => env('GOOGLE_CLIENT_SECRET'),
        'redirect' => env('GOOGLE_REDIRECT_URI'),
    ],

    'apple' => [
        'client_id' => env('APPLE_CLIENT_ID'),
        'client_secret' => env('APPLE_CLIENT_SECRET'),
        'redirect' => env('APPLE_REDIRECT_URI'),
    ],

    // Bank-issued credentials NCBA posts on the M-Pesa confirmation webhook.
    // Provisioned per the NCBA collection agreement — NEVER hard-code them (the
    // old password was committed to source). Unset => the endpoint rejects every
    // call (fail closed) until the real credentials are placed in SSM.
    'ncba' => [
        'username' => env('NCBA_USERNAME'),
        'password' => env('NCBA_PASSWORD'),
        'secret' => env('NCBA_SECRET'),
        // The username and password above have been written to mpesa_logs in
        // plain text, so where the POST comes from is checked too. Measured
        // 2026-11-25: every sampled delivery over 7 days (182) came from
        // 196.28.11.2. See the note on callback senders below.
        'source_ips' => array_values(array_filter(array_map('trim', explode(',', (string) env('NCBA_SOURCE_IPS',
            '196.28.11.2'))))),
    ],

    // NCBA Till STK Push (App\Services\Ncba\NcbaStkClient). A different
    // credential from `ncba` above: that one is what NCBA presents to US on the
    // confirmation webhook; this one is what we present to NCBA to push a
    // prompt -- the username and secret key named in the signed letter to the
    // bank. Unset means off: buses on 880100 refuse an in-app push, as before.
    'ncba_stk' => [
        'base_url' => env('NCBA_STK_BASE_URL', 'https://c2bapis.ncbagroup.com'),
        'username' => env('NCBA_STK_USERNAME'),
        'password' => env('NCBA_STK_PASSWORD'),
        'paybill' => env('NCBA_STK_PAYBILL', '880100'),
    ],

    // Co-operative Bank STK Push (App\Services\Coop\CoopStkClient): the prompt
    // for a bus that collects on a Co-op till. OFF unless COOP_STK_ENABLED is
    // true AND the key and secret are set -- the credentials alone switch
    // nothing on. Which account a payment lands in is the bus's own operator
    // code (vehicles.coop_operator_code), set up by the bank per account. The
    // bank's test system is https://openapi-sit.co-opbank.co.ke. Both hosts
    // refuse callers whose address the bank has not allowlisted.
    'coop_stk' => [
        'enabled' => (bool) env('COOP_STK_ENABLED', false),
        'base_url' => env('COOP_STK_BASE_URL', 'https://openapi.co-opbank.co.ke'),
        'consumer_key' => env('COOP_STK_CONSUMER_KEY'),
        'consumer_secret' => env('COOP_STK_CONSUMER_SECRET'),
        // The bank sends no callback ("utilize the status fetch"); the field is
        // part of its request all the same.
        'callback_url' => env('COOP_STK_CALLBACK_URL', 'https://bankpayments.komiut.com/api/coop/stk/callback'),
    ],

    /*
    | Who may post a payment to us. A payment notification is money written
    | into a bus's takings, and none of these senders signs its POSTs: where it
    | comes from is the check (CallbackSourceAllowlist). Each list is
    | comma-separated, CIDR allowed, and overridable by its env variable; an
    | EMPTY env value switches that check off.
    |
    | A refused POST is not lost: it is kept whole in refused_callbacks, raises
    | a critical console alert, and `payments:replay-refused` records it once a
    | person has confirmed the sender is genuine (then add its address here).
    */

    // Safaricom's published Daraja callback addresses. On 2026-11-25 every one
    // of the 282,000 C2B confirmations of the previous 7 days came from six of
    // them (196.201.214.200, .212.69, .212.138, .213.44, .212.129, .212.74).
    // The platform's own billing Paybill. Unset: the billing C2B receiver records nothing.
    'billing' => [
        'short_code' => env('BILLING_MPESA_SHORT_CODE'),
    ],

    'safaricom' => [
        'source_ips' => array_values(array_filter(array_map('trim', explode(',', (string) env('SAFARICOM_SOURCE_IPS',
            '196.201.214.200,196.201.214.206,196.201.213.114,196.201.214.207,196.201.214.208,196.201.213.44,'
            .'196.201.212.127,196.201.212.138,196.201.212.129,196.201.212.136,196.201.212.74,196.201.212.69'))))),
    ],

    // Co-operative Bank posts with no credential at all. Measured 2026-11-25:
    // every sampled delivery to /api/coop/payments over 7 days (135 of them)
    // and every one in the web server's log came from 196.11.190.75. Co-op has
    // been asked to confirm its callback addresses; add any it names.
    'coop' => [
        'source_ips' => array_values(array_filter(array_map('trim', explode(',', (string) env('COOP_SOURCE_IPS',
            '196.11.190.75'))))),
    ],

    // Base URL of the OLD Komiut system, read by the copy:mpesa / app:copy-cash
    // migration commands.
    //
    // Deliberately has NO default. It used to be hard-coded to
    // `https://test.komiut.co.ke`, which is not a test environment at all — it
    // and komiut.co.ke are DNS aliases for the same live host (a t2.micro in
    // ap-northeast-3 that receives real M-Pesa C2B confirmations). Those
    // commands are no longer scheduled (see app/Console/Kernel.php); leaving
    // this unset means a stray manual run aborts instead of quietly pulling
    // customer payment records across from production.
    //
    // Set LEGACY_BASE_URL only for the duration of a planned migration.
    'legacy' => [
        'base_url' => env('LEGACY_BASE_URL'),
    ],

    /*
     * Tenasms — the SMS gateway, and the only notification channel that
     * currently reaches anyone. The key and partner id were literals in
     * SendSMSController until 2026-08-27; they are still in this repository's
     * git history, so the old key must be ROTATED with the provider rather than
     * merely moved.
     *
     * THE OLD KEY IS STILL THE DEFAULT, and that is deliberate for exactly one
     * deploy. SMS carries password resets; defaulting to empty would have taken
     * those out the moment this shipped, for everyone, until someone noticed and
     * set an environment variable. The key is already public in this repo's
     * history, so leaving it here for a day changes nothing about its exposure —
     * while silently breaking sign-in recovery would change a great deal.
     *
     * TO CLOSE THIS OUT: rotate the key with Tenasms, set TENASMS_API_KEY and
     * TENASMS_PARTNER_ID in the production environment, then delete both
     * defaults below. Until that happens this is a moved credential, not a
     * secured one.
     */
    'tenasms' => [
        'url' => env('TENASMS_URL', 'https://sms.tenasms.com/api/services/sendsms'),
        'key' => env('TENASMS_API_KEY', '35cef1afb8e2cba10d4b981e6d673ee0'),
        'partner_id' => env('TENASMS_PARTNER_ID', '4052'),
        'shortcode' => env('TENASMS_SHORTCODE', 'KOMIUT'),
    ],

    /*
     * The legacy M-Pesa payments tier — the only rollback target a till has.
     *
     * TillRegistrationController can point a till back here with
     * destination=legacy, because Safaricom offers no undo: the previous URL
     * has to be registered again. The path is the same on both sides —
     * ImportLegacyMpesaSettings preserves the legacy setting id — so only the
     * host differs. Remove this, and the destination, when that tier is
     * decommissioned; after that there is nowhere to roll back to.
     */
    // Daraja Pull Transactions: how undelivered C2B payments are recovered
    // (payments:pull). The nominated number is the M-Pesa organisation's
    // admin line Safaricom asks for on registration; the callback is required
    // by the API but data comes back synchronously, so it only logs. The
    // hourly self-heal stays OFF until a manual run has been checked against a
    // real statement.
    // Fare QR stickers (QrTokenService). Their own key, so that rotating
    // APP_KEY never voids a sticker on a bus; unset => APP_KEY signs. Older
    // keys (comma-separated) keep verifying stickers already printed.
    'qr' => [
        'signing_key' => env('QR_SIGNING_KEY'),
        'previous_keys' => env('QR_PREVIOUS_KEYS'),
    ],

    // Boda OTP SMS only; everything else stays on SmsSender. No key/sender defaults.
    'blessedtexts' => [
        'url' => env('BLESSEDTEXTS_URL', 'https://api.blessedtexts.com/api/sms/v1/sendsms'),
        'key' => env('BLESSEDTEXTS_API_KEY'),
        'sender_id' => env('BLESSEDTEXTS_SENDER_ID'),
        'timeout' => 10,
    ],

    'mpesa_pull' => [
        'nominated_number' => env('MPESA_PULL_NOMINATED_NUMBER'),
        'callback_url' => env('MPESA_PULL_CALLBACK_URL', 'https://payments.komiut.com/api/pull/callback'),
        'scheduled' => (bool) env('MPESA_PULL_SCHEDULED', false),
    ],
];
