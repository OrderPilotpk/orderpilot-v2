<?php

/*
| Trial notices (QA T35). Approved wording (decision D2): simple, factual English, exact trial expiry date and time in the
| restaurant's time zone, no relative dates, and no rates, charges or grace periods. Funds affect NEW PAID WHATSAPP AI ORDERS
| only. Every sentence is a separate key with named placeholders so a Urdu file (lang/ur/payg_notices.php) can be added without
| code changes: NoticeCopy never builds a sentence by concatenating translated fragments with logic inside them.
*/
return [
    'subject_ending' => 'Your OrderPilot free trial ends on :ends',
    'subject_ended' => 'Your OrderPilot free trial ended on :ends',
    'subject_fallback' => 'OrderPilot billing notice',

    'intro_ending' => 'The free trial of :business ends on :ends.',
    'intro_ended' => 'The free trial of :business ended on :ends.',

    'wallet_funded' => 'When this notice was prepared, your wallet had enough available funds for new paid WhatsApp AI orders after the trial.',
    'wallet_unfunded' => 'When this notice was prepared, your wallet did not have enough available funds for new paid WhatsApp AI orders after the trial. Add funds from Billing to allow them. Funds affect new paid WhatsApp AI orders only.',

    'scope' => 'This notice is about paid WhatsApp AI orders only. It does not describe QR or web ordering.',
];
