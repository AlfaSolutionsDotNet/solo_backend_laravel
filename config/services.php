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

    'stripe' => [
        'secret' => env('STRIPE_SECRET'),
        'featured_webhook_secret' => env('STRIPE_FEATURED_WEBHOOK_SECRET'),
        'version' => env('STRIPE_API_VERSION', '2024-06-20'),
    ],

    'solo_share' => [
        'app_store_url' => env('SOLO_APP_STORE_URL'),
    ],

    'apple_sign_in' => [
        'client_id' => env('APPLE_SIGN_IN_CLIENT_ID', 'com.service.solo'),
    ],

    'firebase_auth' => [
        'project_id' => env('FIREBASE_AUTH_PROJECT_ID', 'solo-e8462'),
    ],

    'google_sign_in' => [
        'client_ids' => array_values(array_filter(array_map('trim', explode(
            ',',
            env('GOOGLE_SIGN_IN_CLIENT_IDS') ?: '650819962320-vl1oqofed5ratv7bjb3ieorhpih12996.apps.googleusercontent.com'
        )))),
    ],

    'csc' => [
        'base_url' => 'https://api.countrystatecity.in/v1',
        'key' => env('CSC_API_KEY'),
    ],


    'mailgun' => [
        'domain' => env('MAILGUN_DOMAIN'),
        'secret' => env('MAILGUN_SECRET'),
        'endpoint' => env('MAILGUN_ENDPOINT', 'api.mailgun.net'),
    ],

    'postmark' => [
        'token' => env('POSTMARK_TOKEN'),
    ],

    'ses' => [
        'key' => env('AWS_ACCESS_KEY_ID'),
        'secret' => env('AWS_SECRET_ACCESS_KEY'),
        'region' => env('AWS_DEFAULT_REGION', 'us-east-1'),
    ],

];
