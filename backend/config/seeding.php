<?php

return [
    'admin_username' => env('SEED_ADMIN_USERNAME'),
    'admin_email' => env('SEED_ADMIN_EMAIL'),
    'admin_password' => env('SEED_ADMIN_PASSWORD'),
    'admin_name' => env('SEED_ADMIN_NAME', 'System Admin'),
    'company_admin_username' => env('SEED_COMPANY_ADMIN_USERNAME', 'com.admin'),
    'company_admin_password' => env('SEED_COMPANY_ADMIN_PASSWORD', 'com.admin'),
    'company_name' => env('SEED_COMPANY_NAME', 'Demo UAE Company'),
    'company_legal_name' => env('SEED_COMPANY_LEGAL_NAME', 'Demo UAE Company LLC'),
];
