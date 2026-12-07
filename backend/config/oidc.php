<?php

// Xác thực token OIDC do Keycloak phát hành. Khi nối VNU-SSO, Keycloak làm broker
// nên phần cấu hình này giữ nguyên.
return [
    // Có thể khai báo nhiều issuer, phân tách bằng dấu phẩy (vd: IP LAN + domain chính thức)
    'issuers' => array_filter(array_map('trim', explode(',', (string) env('OIDC_ISSUER', '')))),
    'jwks_uri' => env('OIDC_JWKS_URI'),
    'audience' => env('OIDC_AUDIENCE', 'score-api'),
    'tenant_claim' => env('OIDC_TENANT_CLAIM', 'tenant'),
    'jwks_cache_ttl' => (int) env('OIDC_JWKS_CACHE_TTL', 3600),
    'leeway' => 30,

    // Admin API của Keycloak cho trang quản lý tài khoản (AccountController), gọi bằng service account
    // của client score-backend (realm-management: manage-users, view-users, view-realm)
    'keycloak_admin' => [
        'keycloak_url' => env('KEYCLOAK_INTERNAL_URL', 'http://keycloak:8080/auth'),
        'realm' => env('KEYCLOAK_REALM', 'score'),
        'client_id' => env('KEYCLOAK_API_CLIENT_ID', 'score-backend'),
        'client_secret' => env('KEYCLOAK_API_CLIENT_SECRET'),
    ],
];
