<?php
// Copy to config/mail.php on the server and fill in the API key.
// config/mail.php is git-ignored — never commit the real key.
// Alternatively set the MANDRILL_API_KEY environment variable (it takes precedence).
return [
    'mandrill_api_key' => 'md-REPLACE_ME',
    'from_email'       => 'info@waltsrally.team',
    'from_name'        => 'Droidcon Uganda',
];
