<?php

namespace App\Domain\CommercialBilling\Subscriptions\Notifications;

use App\Domain\CommercialBilling\Subscriptions\Events\SubscriptionLifecycleEvent as E;

/**
 * English and Urdu notice copy for the monthly lifecycle. EVERY entry is a DRAFT placeholder with `approved = false`: plain wording,
 * no tax wording, no promise of coverage beyond the verified period. Copy is approved by the owner per kind through
 * `commercial_billing.notices.approved_copy` (the registry flag itself stays false); until then the delivery path refuses every entry (see SubscriptionNoticeDeliveryGate). Placeholders: {amount} {currency}
 * {due_date}.
 */
final class NoticeCopyRegistry
{
    public const LOCALES = ['en', 'ur'];

    /** @var array<string, array<string, array{subject: string, body: string, approved: bool}>>|null test override */
    private static ?array $override = null;

    /** @return list<string> */
    public static function kinds(): array
    {
        return array_keys(self::draft());
    }

    /** @return array{subject: string, body: string, approved: bool}|null */
    public static function entry(string $kind, string $locale): ?array
    {
        $all = self::$override ?? self::draft();
        $entry = $all[$kind][$locale] ?? null;
        if ($entry !== null && self::$override === null && self::approvedByConfig($kind)) {
            $entry['approved'] = true;
        }

        return $entry;
    }

    /** Copy is approved per kind by the owner through configuration (`commercial_billing.notices.approved_copy`: kinds or `*`), never by code. */
    private static function approvedByConfig(string $kind): bool
    {
        $approved = (array) config('commercial_billing.notices.approved_copy', []);

        return in_array('*', $approved, true) || in_array($kind, $approved, true);
    }

    public static function isApproved(string $kind, string $locale): bool
    {
        return (self::entry($kind, $locale)['approved'] ?? false) === true;
    }

    /** Replaces the registry (tests only); null restores the drafts. */
    public static function fake(?array $entries): void
    {
        self::$override = $entries;
    }

    /** @return array<string, array<string, array{subject: string, body: string, approved: bool}>> */
    public static function drafts(): array
    {
        return self::draft();
    }

    /** @return array<string, array<string, array{subject: string, body: string, approved: bool}>> */
    private static function draft(): array
    {
        $en = [
            E::INVOICE_ISSUED => ['Your subscription invoice is ready', 'An invoice for {amount} {currency} has been issued. It is due on {due_date}.'],
            E::INVOICE_DUE_REMINDER => ['Your subscription invoice is due soon', 'The invoice for {amount} {currency} is due on {due_date}.'],
            E::PAYMENT_SUBMITTED => ['A subscription payment is waiting for review', 'A payment of {amount} {currency} was submitted and needs verification.'],
            E::PAYMENT_VERIFIED => ['Your payment was verified', 'Your payment of {amount} {currency} was verified for the period shown on your receipt.'],
            E::PAYMENT_REJECTED => ['Your payment could not be verified', 'The payment of {amount} {currency} was not accepted. You can submit it again.'],
            E::PAYMENT_REVERSED => ['A payment was reversed', 'The payment of {amount} {currency} was reversed. Please check your billing page.'],
            E::GRACE_STARTED => ['Your subscription period has ended', 'Your verified period has ended. Please pay the open invoice to continue.'],
            E::EXPIRED => ['Your subscription has expired', 'Your subscription has expired. Please pay the open invoice to reactivate it.'],
            E::REACTIVATED => ['Your subscription is active again', 'Your subscription was reactivated for the verified period.'],
            E::CANCELLED => ['Your subscription was cancelled', 'Your subscription cancellation was recorded.'],
            E::PLAN_CHANGE_SCHEDULED => ['A plan change is scheduled', 'A plan change was scheduled for your next period.'],
            E::PLAN_CHANGE_CANCELLED => ['A plan change was cancelled', 'The scheduled plan change was cancelled. Your plan stays as it is.'],
            E::MODEL_TRANSITION_BLOCKED => ['A billing model change needs attention', 'A scheduled billing model change could not run. Open the restaurant billing page to retry, reschedule or cancel it.'],
            E::MODEL_SWITCHED_TO_PAYG => ['You moved to Pay-as-you-go', 'Your restaurant is now on Pay-as-you-go billing. Your monthly subscription has ended, so no new subscription invoices will be issued. Orders are paid from your prepaid wallet.'],
            E::MODEL_SWITCHED_TO_MONTHLY => ['You moved to Monthly', 'Your restaurant is now on a monthly plan. Your billing page shows your plan and when your first subscription invoice is due.'],
        ];
        $ur = [
            E::INVOICE_ISSUED => ['آپ کی سبسکرپشن انوائس تیار ہے', '{amount} {currency} کی انوائس جاری کی گئی ہے۔ ادائیگی کی آخری تاریخ {due_date} ہے۔'],
            E::INVOICE_DUE_REMINDER => ['آپ کی سبسکرپشن انوائس جلد واجب الادا ہے', '{amount} {currency} کی انوائس {due_date} کو واجب الادا ہے۔'],
            E::PAYMENT_SUBMITTED => ['سبسکرپشن ادائیگی جائزے کی منتظر ہے', '{amount} {currency} کی ادائیگی جمع کرائی گئی ہے اور تصدیق درکار ہے۔'],
            E::PAYMENT_VERIFIED => ['آپ کی ادائیگی کی تصدیق ہو گئی', '{amount} {currency} کی ادائیگی رسید میں درج مدت کے لیے تصدیق شدہ ہے۔'],
            E::PAYMENT_REJECTED => ['آپ کی ادائیگی کی تصدیق نہیں ہو سکی', '{amount} {currency} کی ادائیگی قبول نہیں کی گئی۔ آپ دوبارہ جمع کرا سکتے ہیں۔'],
            E::PAYMENT_REVERSED => ['ایک ادائیگی منسوخ کر دی گئی', '{amount} {currency} کی ادائیگی منسوخ کر دی گئی۔ براہ کرم بلنگ صفحہ دیکھیں۔'],
            E::GRACE_STARTED => ['آپ کی سبسکرپشن کی مدت ختم ہو گئی', 'آپ کی تصدیق شدہ مدت ختم ہو گئی ہے۔ جاری رکھنے کے لیے کھلی انوائس ادا کریں۔'],
            E::EXPIRED => ['آپ کی سبسکرپشن ختم ہو گئی', 'آپ کی سبسکرپشن ختم ہو گئی ہے۔ دوبارہ فعال کرنے کے لیے کھلی انوائس ادا کریں۔'],
            E::REACTIVATED => ['آپ کی سبسکرپشن دوبارہ فعال ہے', 'آپ کی سبسکرپشن تصدیق شدہ مدت کے لیے دوبارہ فعال کر دی گئی۔'],
            E::CANCELLED => ['آپ کی سبسکرپشن منسوخ کر دی گئی', 'آپ کی سبسکرپشن کی منسوخی درج کر لی گئی ہے۔'],
            E::PLAN_CHANGE_SCHEDULED => ['پلان کی تبدیلی طے کی گئی ہے', 'آپ کی اگلی مدت کے لیے پلان کی تبدیلی طے کی گئی ہے۔'],
            E::PLAN_CHANGE_CANCELLED => ['پلان کی تبدیلی منسوخ کر دی گئی', 'طے شدہ پلان کی تبدیلی منسوخ کر دی گئی۔ آپ کا پلان وہی رہے گا۔'],
            E::MODEL_TRANSITION_BLOCKED => ['بلنگ ماڈل کی تبدیلی پر توجہ درکار ہے', 'طے شدہ بلنگ ماڈل کی تبدیلی نہیں چل سکی۔ دوبارہ کوشش، نئی تاریخ یا منسوخی کے لیے ریسٹورنٹ کا بلنگ صفحہ کھولیں۔'],
            E::MODEL_SWITCHED_TO_PAYG => ['آپ پے ایز یو گو پر منتقل ہو گئے', 'آپ کا ریسٹورنٹ اب پے ایز یو گو بلنگ پر ہے۔ آپ کی ماہانہ سبسکرپشن ختم ہو گئی ہے، اس لیے کوئی نئی سبسکرپشن انوائس جاری نہیں ہوگی۔ آرڈرز کی ادائیگی آپ کے پری پیڈ والیٹ سے ہوتی ہے۔'],
            E::MODEL_SWITCHED_TO_MONTHLY => ['آپ ماہانہ پلان پر منتقل ہو گئے', 'آپ کا ریسٹورنٹ اب ماہانہ پلان پر ہے۔ آپ کا بلنگ صفحہ آپ کا پلان اور پہلی سبسکرپشن انوائس کی آخری تاریخ دکھاتا ہے۔'],
        ];
        $out = [];
        foreach (['en' => $en, 'ur' => $ur] as $locale => $set) {
            foreach ($set as $kind => [$subject, $body]) {
                $out[$kind][$locale] = ['subject' => $subject, 'body' => $body, 'approved' => false];
            }
        }

        return $out;
    }
}
