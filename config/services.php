<?php

return [

    /*
    |--------------------------------------------------------------------------
    | Third Party Services
    |--------------------------------------------------------------------------
    |
    | This file is for storing the credentials for third party services such
    | as Resend, Postmark, AWS, and more. This file provides the de facto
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

    'google' => [
        'client_id' => env('GOOGLE_CLIENT_ID'),
        'client_secret' => env('GOOGLE_CLIENT_SECRET'),
        'redirect' => env('GOOGLE_REDIRECT_URI', '/accesso/google/ritorno'),
        'workspace_domain' => env('GOOGLE_WORKSPACE_DOMAIN'),
    ],

    // Drive condiviso con service account (ADR 0001, #68): il JSON del service account in base64, solo nei segreti.
    'drive' => [
        'credenziali' => env('DRIVE_CREDENZIALI'),
        'cartella_backup' => env('DRIVE_CARTELLA_BACKUP'),
    ],

    // Suggerimenti AI di classificazione (#66): la chiave dell'API di Anthropic sta solo nei segreti dell'ambiente (ANTHROPIC_API_KEY), mai nel repo.
    // Senza chiave l'app funziona con regole, storico e revisione. Prezzi in centesimi per milione di token, per il tetto di spesa: sono i dollari
    // del listino di Sonnet 5.5 (2 / 2,50 / 0,20 / 10 $) letti come euro, quindi per eccesso; da aggiornare quando cambiano il modello o il listino.
    'anthropic' => [
        'key' => env('ANTHROPIC_API_KEY'),
        'modello' => env('ANTHROPIC_MODELLO', 'claude-sonnet-5-5'),
        'versione_api' => '2026-10-21',
        'prezzi' => ['input' => 200, 'cache_scritti' => 250, 'cache_letti' => 20, 'output' => 1000],
    ],

    'slack' => [
        'notifications' => [
            'bot_user_oauth_token' => env('SLACK_BOT_USER_OAUTH_TOKEN'),
            'channel' => env('SLACK_BOT_USER_DEFAULT_CHANNEL'),
        ],
    ],

];
