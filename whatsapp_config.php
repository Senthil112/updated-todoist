<?php
// WhatsApp Cloud API config - from Meta for Developers → your App → WhatsApp
// → API Setup. Do NOT commit this file to a public repo - the access token
// is a secret, same as google_oauth_config.php's client_secret.

return [
    // "Temporary access token" on the API Setup page works for testing (it
    // expires in ~24 hrs). For this to keep working long-term, generate a
    // permanent token from a System User in Meta Business Settings instead.
    'access_token'    => 'PASTE_YOUR_WHATSAPP_CLOUD_API_ACCESS_TOKEN',

    // "Phone number ID" on the same API Setup page - identifies the WhatsApp
    // Business number the messages are sent FROM. Not the phone number itself.
    'phone_number_id' => '918807089126',

    'api_version'     => 'v20.0',

    // Every task shared via the "Share via WhatsApp" menu item is sent
    // automatically to every number in this list - full international
    // format (country code + number, no +, spaces, or dashes).
    'recipients' => [
        '918807089126',
    ],
];