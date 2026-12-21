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

    'postmark' => [
        'key' => env('POSTMARK_API_KEY'),
    ],

    'resend' => [
        'key' => env('RESEND_API_KEY'),
    ],

    'ses' => [
        'key' => env('AWS_ACCESS_KEY_ID'),
        'secret' => env('AWS_SECRET_ACCESS_KEY'),
        'region' => env('AWS_DEFAULT_REGION', 'us-east-1'),
    ],

    'slack' => [
        'notifications' => [
            'bot_user_oauth_token' => env('SLACK_BOT_USER_OAUTH_TOKEN'),
            'channel' => env('SLACK_BOT_USER_DEFAULT_CHANNEL'),
        ],
    ],

    // Cloudflare for SaaS: certificados para los dominios propios de las tiendas
    'cloudflare' => [
        'token' => env('CLOUDFLARE_API_TOKEN'),
        'zona' => env('CLOUDFLARE_ZONE_ID'),
    ],

    'decolecta' => [
        'token' => env('API_TOKEN_SUNAT'),
        'url' => env('DECOLECTA_URL', 'https://api.decolecta.com/v1'),
    ],

    // PSE que firma los XML de las empresas sin certificado propio. El token de la cuenta se guarda cifrado desde
    // el superadmin (Firma PSE); el del .env solo sirve de respaldo para desarrollo
    'qpse' => [
        'token' => env('QPSE_API_TOKEN'),
        'url_demo' => env('QPSE_URL_DEMO', 'https://demo-cpe.qpse.pe'),
        'url_produccion' => env('QPSE_URL_PRODUCCION', 'https://cpe.qpse.pe'),
    ],

    // otra API de DNI y RUC: sus cuentas solo se registran desde el superadmin
    'apisperu' => [
        'url' => env('APISPERU_URL', 'https://dniruc.apisperu.com/api/v1'),
    ],

];
