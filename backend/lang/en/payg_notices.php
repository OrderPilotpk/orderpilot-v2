<?php

/*
| Trial notices (QA T35). Approved wording (decision D2): simple, factual English, exact trial expiry date and time in the
| restaurant's time zone, no relative dates, and no rates, charges or grace periods. Funds affect NEW PAID WHATSAPP AI ORDERS
| only. Every sentence is a separate key with named placeholders so the sentences are ready for translation: NoticeCopy never builds
| a sentence from translated fragments. Translations are NOT active: the application has no restaurant/recipient locale selector
| yet, so NoticeCopy always renders English. Urdu activation needs a future locale-selection change plus approved Urdu text.
*/
return [
    'subject_ending' => 'Your OrderPilot free trial ends on :ends',
    'subject_ended' => 'Your OrderPilot free trial ended on :ends',
    'subject_fallback' => 'OrderPilot billing notice',

    'intro_ending' => 'The free trial of :business ends on :ends.',
    'intro_ended' => 'The free trial of :business ended on :ends.',

    'wallet_funded' => 'When this notice was prepared, your wallet passed the minimum funds check for new paid WhatsApp AI orders after the trial. Each new paid WhatsApp AI order is checked separately for sufficient funds, so passing this check does not guarantee that every order can be afforded.',
    'wallet_unfunded' => 'When this notice was prepared, your wallet did not pass the minimum funds check for new paid WhatsApp AI orders after the trial. Add funds from Billing to allow them. Funds affect new paid WhatsApp AI orders only.',

    'scope' => 'This notice is about paid WhatsApp AI orders only. It does not describe QR or web ordering.',
];
