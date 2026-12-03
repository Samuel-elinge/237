<?php
/**
 * Copy to includes/social-config.php on the server (that file is git-ignored) and fill in.
 * Redirect URI to register with Meta and TikTok:  https://237biz.net/social-oauth.php
 */
define('SOCIAL_TOKEN_KEY', '');        // 32+ random characters — encrypts stored access tokens. Do not change once accounts are connected.
define('META_APP_ID', '');             // Meta for Developers app (Facebook Login) — Facebook Pages + Instagram
define('META_APP_SECRET', '');
define('TIKTOK_CLIENT_KEY', '');       // TikTok for Developers app (Login Kit + Display API)
define('TIKTOK_CLIENT_SECRET', '');
define('GOOGLE_CLIENT_ID', '');         // Google Cloud OAuth client (Web) — Google Analytics 4 + Search Console (Phase 5)
define('GOOGLE_CLIENT_SECRET', '');    // Redirect URI to register with Google:  https://237biz.net/web-oauth.php
