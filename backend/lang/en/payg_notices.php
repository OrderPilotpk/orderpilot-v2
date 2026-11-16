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

    /*
    | WALLET notices (QA T34). PROVISIONAL, NOT APPROVED wording: reachable only while COMMERCIAL_PAYG_WALLET_NOTICES_ENABLED is on
    | (off by default) and the notification mode is on. Funds affect new paid WhatsApp AI orders only; QR/web ordering is never
    | described; no rates or grace periods.
    */
    'subject_wallet_spent' => 'About :percent% of your wallet balance after your latest top-up has been used',
    'subject_wallet_spent_combined' => 'At least :percent% of your wallet balance after your latest top-up has been used',
    'subject_wallet_insufficient' => 'Your wallet is below the minimum funds check for new paid WhatsApp AI orders',
    'wallet_spent' => 'Since your latest verified top-up on :date, about :percent% of the spendable wallet balance you had right after that top-up (including any funds you already had) has been used for commissions and add-ons. Funds affect new paid WhatsApp AI orders only. You can add funds from Billing.',
    'wallet_spent_combined' => 'Since your latest verified top-up on :date, at least :percent% of the spendable wallet balance you had right after that top-up (including any funds you already had) has been used for commissions and add-ons (the 50% mark was passed at the same time). Funds affect new paid WhatsApp AI orders only. You can add funds from Billing.',
    'wallet_insufficient' => 'When this notice was prepared, your available wallet funds were below the minimum funds check for new paid WhatsApp AI orders. This affects new paid WhatsApp AI orders only. Add funds from Billing to allow them.',

    'scope' => 'This notice is about paid WhatsApp AI orders only. It does not describe QR or web ordering.',
];
