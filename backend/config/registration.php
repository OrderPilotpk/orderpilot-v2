<?php

return [
    /*
    |--------------------------------------------------------------------------
    | Approve a new restaurant automatically once its owner verifies the e-mail address
    |--------------------------------------------------------------------------
    | Off by default: every new restaurant waits for a SuperAdmin to approve it. When ON (REGISTRATION_AUTO_APPROVE=true) the
    | approval a SuperAdmin would give happens by itself the moment the owner's e-mail address is verified: same service, same
    | free trial and pay-as-you-go onboarding, same rules (a business that cannot be approved stays pending). A temporary switch
    | for the launch days, to be turned off again (set it to false and redeploy) when the manual approval is wanted back.
    */
    'auto_approve' => (bool) env('REGISTRATION_AUTO_APPROVE', false),

    /*
    |--------------------------------------------------------------------------
    | Offer pay-as-you-go (PAYG) to new sign-ups on the public plans API and the sign-up page
    |--------------------------------------------------------------------------
    | On by default: PAYG is what a newly approved restaurant gets today. Set REGISTRATION_PAYG_PUBLIC_ENABLED=false to stop listing it
    | publicly and to refuse a PAYG choice at sign-up. Its terms always come from the PAYG pricing terms in force, never from here.
    */
    'payg_public_enabled' => (bool) env('REGISTRATION_PAYG_PUBLIC_ENABLED', true),
];
