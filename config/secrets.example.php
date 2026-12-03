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
];
