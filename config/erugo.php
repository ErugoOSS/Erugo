<?php

return [

    /*
    |--------------------------------------------------------------------------
    | Live shares
    |--------------------------------------------------------------------------
    |
    | Live shares are not finished yet, so they ship switched off. When this is
    | false every live-share route returns 404, the UI hides the feature and
    | the liveshares_enabled setting is treated as false.
    |
    */

    'liveshares' => filter_var(env('ERUGO_LIVESHARES', false), FILTER_VALIDATE_BOOLEAN),

    /*
    |--------------------------------------------------------------------------
    | App sign-in callback schemes
    |--------------------------------------------------------------------------
    |
    | When someone signs in to a native app with an SSO provider, Erugo sends
    | them back to the app at <scheme>://auth-callback. Only the schemes listed
    | here are accepted, so the sign-in code can't be sent to a web address.
    | The Erugo iOS app uses "erugo". Separate several with commas.
    |
    */

    'app_callback_schemes' => array_values(array_filter(array_map(
        fn ($scheme) => strtolower(trim($scheme)),
        explode(',', (string) env('ERUGO_APP_CALLBACK_SCHEMES', 'erugo'))
    ))),

    /*
    |--------------------------------------------------------------------------
    | Licence server
    |--------------------------------------------------------------------------
    |
    | Where the Pro app licence is fetched from when a licence key is saved in
    | the settings. Only worth changing to test against another copy of the
    | erugo.app website.
    |
    */

    'licence_url' => env('ERUGO_LICENCE_URL', 'https://erugo.app'),

];
