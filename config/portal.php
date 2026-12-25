<?php

/**
 * The Customer Portal (docs/customer-portal/CONTRACT.md). Customers sign in with their own accounts (crm_portal_accounts),
 * never with an employee account.
 */
return [
    // Where customers reach the portal, without a trailing slash (e.g. https://support.example.com). Used to build the
    // link in e-mails; without it no portal e-mail is sent and staff copy the link from the screen instead.
    'url' => rtrim((string) env('PORTAL_URL', ''), '/') ?: null,

    // Organisations (tenant ids, comma separated) that may have demo accounts with the password "customer". Empty on production.
    'demo_tenants' => array_values(array_filter(array_map('intval', explode(',', (string) env('PORTAL_DEMO_TENANTS', ''))))),

    // Added to a 10-digit mobile number so "98765 43210" and "+91 98765 43210" are one login.
    'default_country_code' => (string) env('PORTAL_DEFAULT_COUNTRY_CODE', '91'),

    'password' => [
        'min' => 8,
        'max' => 128,
    ],

    'session' => [
        'idle_hours' => 72,
        'absolute_hours' => 14 * 24,
    ],

    'links' => [
        'invite_hours' => 72,
        'reset_hours' => 1,
    ],

    'lockout' => [
        'attempts' => 10,
        'minutes' => 15,
    ],

    'uploads' => [
        'max_kb' => 10240,
        'max_files' => 5,
    ],
];
