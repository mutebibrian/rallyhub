<?php
// Copy to config/secrets.php on the server (git-ignored) and change every value.
// Until config/secrets.php exists, the system uses the old built-in values,
// which are public on GitHub — change them before applying for certification.
return [
    // Token the mobile apps and trackers send (header X-App-Token, or ?token=)
    // for driver alerts, incoming messages and tracker SOS/OK/flag acknowledgements.
    'app_token'       => 'CHANGE-ME-long-random-string',

    // Token the marshal app sends to tc_api.php and api/start_time.php (X-Marshal-Token).
    'marshal_token'   => 'CHANGE-ME-another-long-random-string',

    // Password for Results Admin and Marshal Management when not signed in as admin/COC.
    'admin_password'  => 'CHANGE-ME',

    // Secret used to sign "remember me" cookies on the Race Control login.
    'remember_secret' => 'CHANGE-ME-random',

    // While true, app endpoints still accept calls WITHOUT the app token (so the
    // current mobile app keeps working). Set to false once the app sends the
    // token — required for FIA compliance (2.3.4 / 2.3.5).
    'allow_legacy_app_calls' => true,

    // WhatsApp stage times (Meta WhatsApp Cloud API) — see rh_whatsapp.php. Leave out to switch off.
    // 'wa_token'           => 'EAAG...permanent System User access token',
    // 'wa_phone_number_id' => '123456789012345',   // "Phone number ID" in WhatsApp Manager / API Setup
    // 'wa_template'        => 'stage_time',        // approved template with 4 body variables
    // 'wa_template_lang'   => 'en',
    // 'wa_verify_token'    => '',   // any word; paste the same in Meta > WhatsApp > Configuration > Webhook
    // 'wa_app_secret'      => '',   // Meta > App settings > Basic > App secret (checks webhook signatures)
    // SMS backup (Africa's Talking): username ('sandbox' to test), API key, optional sender ID
    // 'at_username' => '',
    // 'at_api_key'  => '',
    // 'at_sender'   => '',
    // Website chat assistant (site_chat.php, Claude API). Set with: bash tools/set_chat_key.sh
    // 'anthropic_api_key' => 'sk-ant-...',
    // 'chat_daily_limit'  => 1000,    // replies per day for the whole website (cost cap)
    // Contact shown on privacy.php (public page)
    // 'privacy_email' => '',
    // 'privacy_phone' => '',
];
