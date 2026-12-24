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

    /*
    | ACCESS lifecycle notices. PROVISIONAL, NOT APPROVED wording (decision D6 pending; the D7 grace-ending-soon reminder is
    | not implemented): reachable only while COMMERCIAL_PAYG_ACCESS_NOTICES_ENABLED is on (off by default) and the notification mode
    | is on. The grace end shown is the one recorded with the transition (never invented). An OBSERVE-mode transition never claims a
    | restriction; closed channels are named only for an ENFORCED policy.
    */
    'subject_access_grace' => 'Your wallet is below the minimum funds check',
    'subject_access_paused' => 'Your wallet is still below the minimum funds check',
    'subject_access_recovered' => 'Your wallet is back above the minimum funds check',
    'access_grace_enforce' => 'Your available wallet funds are below the minimum funds check. A grace period is active until :ends.',
    'access_grace_enforce_no_end' => 'Your available wallet funds are below the minimum funds check and a grace period is active.',
    'access_grace_observe' => 'Your available wallet funds are below the minimum funds check. OrderPilot is only monitoring this at the moment; no ordering restriction is applied.',
    'access_paused_enforce' => 'Your available wallet funds are still below the minimum funds check and the grace period has ended. Add funds from Billing to restore access.',
    'access_paused_observe' => 'Your available wallet funds are still below the minimum funds check and the grace period has ended. OrderPilot is only monitoring this at the moment; no ordering restriction is applied.',
    'access_recovered' => 'Your available wallet funds are back above the minimum funds check.',
    'access_recovered_enforce' => 'Public ordering is no longer restricted by your wallet funds.',
    'access_channels_closed' => 'Closed by the current policy: :channels.',
    'access_channels_none' => 'The current policy closes no public ordering channel.',
    'access_channel_table_qr' => 'QR table ordering',
    'access_channel_web' => 'web ordering',
    'access_scope' => 'This notice describes your public ordering access policy. New paid WhatsApp AI orders are checked separately against your wallet funds.',

    /*
    | WHATSAPP connection notice (email only). PROVISIONAL wording, reachable only while COMMERCIAL_PAYG_CONNECTION_NOTICES_ENABLED is on
    | (off by default) and the notification mode is on. The data cannot tell a deliberate disconnect from a lost connection, so the
    | last sentence says so. It describes WhatsApp only; web and QR ordering are never mentioned.
    */
    'subject_whatsapp_disconnected' => 'Your WhatsApp is disconnected from OrderPilot',
    'whatsapp_disconnected' => 'The WhatsApp connection of :business was disconnected on :at and has not been reconnected since.',
    'whatsapp_disconnected_no_time' => 'The WhatsApp connection of :business is disconnected.',
    'whatsapp_disconnected_effect' => 'While it is disconnected, OrderPilot cannot receive or answer customer messages on WhatsApp.',
    'whatsapp_disconnected_action' => 'To reconnect, open Settings and connect WhatsApp again. If you disconnected it on purpose, you can ignore this email.',

    /*
    | META service-message allowance notices (decision D9). PROVISIONAL wording, reachable only while COMMERCIAL_PAYG_META_NOTICES_ENABLED is
    | on (off by default) and the notification mode is on. It never states an exact Meta billing figure, a charge, an invoice, a service stop
    | or a rate; current-period usage is always incomplete and Meta's own billing records are authoritative.
    */
    'subject_meta_80' => 'Your free WhatsApp messages are running out: add a payment method on Meta',
    'subject_meta_100' => 'Your free WhatsApp messages are used up: add a payment method on Meta',
    'meta_80' => 'OrderPilot has recorded :count delivered service messages for your WhatsApp business number this month. That is about 80% of the :allowance free service messages Meta gives each number every month. After the free messages, Meta charges for each message and can stop delivering your replies and order updates if no payment method is on file.',
    'meta_100' => 'OrderPilot has recorded :count delivered service messages for your WhatsApp business number this month, which reaches the :allowance free service messages Meta gives each number every month. From here Meta charges for each message and can stop delivering your replies and order updates if no payment method is on file.',
    'meta_scope' => 'You add the payment method yourself, on the Meta website, in the billing settings of your WhatsApp account. OrderPilot cannot see whether you already did, and these charges are paid to Meta, never from your OrderPilot wallet. Counts for the current month can still change slightly as Meta sends later status updates.',

    /*
    | ONBOARDING e-mails (optional; a person can unsubscribe). PROVISIONAL, NOT APPROVED wording: reachable only while
    | COMMERCIAL_ONBOARDING_NOTICES_ENABLED is on (off by default) and the notification mode is on. One job each: the first order.
    */
    'subject_onboarding_welcome' => 'Welcome to OrderPilot: three steps to your first order',
    'subject_onboarding_next_menu' => 'Add your menu to get your first order',
    'subject_onboarding_next_whatsapp' => 'Connect WhatsApp to get your first order',
    'subject_onboarding_share_link' => 'Share your store link to get your first order',
    'subject_onboarding_checkin' => 'How is it going? We can help with your first order',
    'onboarding_welcome_1' => 'Your restaurant :business is approved on OrderPilot. The next goal is your first order.',
    'onboarding_welcome_2' => 'Three steps get you there: add your menu, connect WhatsApp, then send your store link to your customers. Each one takes a few minutes.',
    'onboarding_next_menu' => 'Customers cannot order from :business yet because there are no dishes on the menu. Add your first dishes and you are ready for the next step.',
    'onboarding_next_whatsapp' => 'Your menu for :business is ready. Connect your WhatsApp number so customers can order by message.',
    'onboarding_share_link' => 'Your first order usually comes after customers know where to order. Send your store link to a few regular customers, or put it in your WhatsApp status and on your social pages.',
    'onboarding_checkin_1' => 'It has been a week since :business joined OrderPilot and there is no order yet. That is common, and it is usually one small thing in the way.',
    'onboarding_checkin_2' => 'Reply to this email and tell us where you are stuck. A person from the OrderPilot team reads every reply.',
    'onboarding_unsubscribe' => 'These emails help you get your first order. You can stop them at any time:',
    'onboarding_step_done' => 'Done',
    'onboarding_step_todo' => 'To do',

    'scope' => 'This notice is about paid WhatsApp AI orders only. It does not describe QR or web ordering.',
];
