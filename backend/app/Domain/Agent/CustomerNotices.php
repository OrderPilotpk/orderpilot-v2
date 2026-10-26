<?php

namespace App\Domain\Agent;

use App\Domain\AI\Services\CustomerLanguageResolver;

/**
 * Replies the system writes itself, without a model call (receipts, voice notes,
 * resets, errors). Each states the real outcome, once, in the customer's language:
 * English, Roman Urdu or Urdu. Sindhi conversations get the Urdu text, the closest
 * of these languages.
 */
class CustomerNotices
{
    private const TEXTS = [
        'voice_unsupported' => [
            'en' => "Sorry, I can't listen to voice notes yet. Please type your message and I'll help you.",
            'ru' => 'Maazrat, abhi voice notes sune nahi ja sakte. Barah-e-karam apna message type kar ke bhej dein.',
            'ur' => 'معذرت، ابھی وائس نوٹ سنے نہیں جا سکتے۔ براہِ کرم اپنا پیغام لکھ کر بھیج دیں۔',
        ],
        'reset' => [
            'en' => 'Done! Your current order has been cleared. You can start a new order anytime.',
            'ru' => 'Ho gaya! Aap ka current order clear kar diya gaya hai. Aap jab chahein naya order shuru kar sakte hain.',
            'ur' => 'ہو گیا! آپ کا موجودہ آرڈر ختم کر دیا گیا ہے۔ آپ جب چاہیں نیا آرڈر شروع کر سکتے ہیں۔',
        ],
        'error' => [
            'en' => 'Sorry, something went wrong on our side. Our team will get back to you shortly.',
            'ru' => 'Maazrat, hamari taraf se koi masla aa gaya. Hamari team jald aap se rabta karegi.',
            'ur' => 'معذرت، ہماری طرف سے کوئی مسئلہ پیش آ گیا۔ ہماری ٹیم جلد آپ سے رابطہ کرے گی۔',
        ],
        'unsupported_message' => [
            'en' => "Sorry, I can't open this type of message. Please type your message.",
            'ru' => 'Maazrat, is qisam ka message khola nahi ja sakta. Barah-e-karam apna message type kar dein.',
            'ur' => 'معذرت، اس قسم کا پیغام کھولا نہیں جا سکتا۔ براہِ کرم اپنا پیغام لکھ دیں۔',
        ],
        'receipt_attached' => [
            'en' => "Thank you! We've received the payment receipt for order {order}. Our team will verify it and update you here.",
            'ru' => 'Shukriya! Order {order} ki payment receipt mil gayi hai. Hamari team isay verify kar ke yahin update kar degi.',
            'ur' => 'شکریہ! آرڈر {order} کی ادائیگی کی رسید مل گئی ہے۔ ہماری ٹیم اس کی تصدیق کر کے یہیں آپ کو بتا دے گی۔',
        ],
        'receipt_choose_order' => [
            'en' => "Thank you, we've received your receipt. You have more than one order awaiting payment ({orders}). Which order number is this receipt for?",
            'ru' => 'Shukriya, receipt mil gayi. Aap ke {orders} orders ki payment baqi hai. Yeh receipt kis order number ki hai?',
            'ur' => 'شکریہ، رسید مل گئی۔ آپ کے آرڈرز {orders} کی ادائیگی باقی ہے۔ یہ رسید کس آرڈر نمبر کی ہے؟',
        ],
        'receipt_choose_order_draft' => [
            'en' => "Thank you, we've received your receipt. Your current order hasn't been placed yet, so the receipt can't be attached to it. If it's for an earlier order ({orders}), reply with its order number; otherwise please confirm your current order first and then send the receipt again.",
            'ru' => 'Shukriya, receipt mil gayi. Aap ka current order abhi place nahi hua, is liye receipt us ke saath attach nahi ho sakti. Agar yeh pichle order ({orders}) ki hai to us ka order number bata dein; warna pehle current order confirm kar dein, phir receipt dobara bhej dein.',
            'ur' => 'شکریہ، رسید مل گئی۔ آپ کا موجودہ آرڈر ابھی مکمل نہیں ہوا، اس لیے رسید اس کے ساتھ منسلک نہیں ہو سکتی۔ اگر یہ پچھلے آرڈر ({orders}) کی ہے تو اس کا آرڈر نمبر بتا دیں؛ ورنہ پہلے موجودہ آرڈر کنفرم کر دیں، پھر رسید دوبارہ بھیج دیں۔',
        ],
        'receipt_order_not_placed' => [
            'en' => "Thank you for the receipt. Your order hasn't been placed yet, so the receipt hasn't been attached to anything. Please confirm your order first, then send the receipt again.",
            'ru' => 'Receipt ka shukriya. Aap ka order abhi place nahi hua, is liye receipt kisi order ke saath attach nahi hui. Pehle order confirm kar dein, phir receipt dobara bhej dein.',
            'ur' => 'رسید کا شکریہ۔ آپ کا آرڈر ابھی مکمل نہیں ہوا، اس لیے رسید کسی آرڈر کے ساتھ منسلک نہیں ہوئی۔ پہلے آرڈر کنفرم کر دیں، پھر رسید دوبارہ بھیج دیں۔',
        ],
        'receipt_already_submitted' => [
            'en' => "We already have a receipt for order {order}, and our team is verifying it. We'll update you here soon.",
            'ru' => 'Order {order} ki receipt pehle se hamare paas hai aur team usay verify kar rahi hai. Hum jald yahin update kar denge.',
            'ur' => 'آرڈر {order} کی رسید پہلے سے ہمارے پاس ہے اور ٹیم اس کی تصدیق کر رہی ہے۔ ہم جلد یہیں آپ کو بتا دیں گے۔',
        ],
        'receipt_no_order' => [
            'en' => "Thank you for the file. We couldn't find an order of yours that is waiting for a payment receipt, so it hasn't been attached. Our team will take a look.",
            'ru' => 'File ka shukriya. Aap ka koi order payment receipt ka muntazir nahi mila, is liye yeh attach nahi hui. Hamari team isay dekh legi.',
            'ur' => 'فائل کا شکریہ۔ آپ کا کوئی آرڈر ادائیگی کی رسید کا منتظر نہیں ملا، اس لیے یہ منسلک نہیں ہوئی۔ ہماری ٹیم اسے دیکھ لے گی۔',
        ],
        'receipt_order_no_longer_waiting' => [
            'en' => "Order {order} is no longer waiting for a payment receipt, so this receipt hasn't been attached. Our team will take a look.",
            'ru' => 'Order {order} ab payment receipt ka muntazir nahi hai, is liye yeh receipt attach nahi hui. Hamari team isay dekh legi.',
            'ur' => 'آرڈر {order} اب ادائیگی کی رسید کا منتظر نہیں ہے، اس لیے یہ رسید منسلک نہیں ہوئی۔ ہماری ٹیم اسے دیکھ لے گی۔',
        ],
        'receipt_unreadable' => [
            'en' => "Sorry, we couldn't open that file. Please send the receipt again as a photo or PDF.",
            'ru' => 'Maazrat, yeh file khul nahi saki. Barah-e-karam receipt dobara photo ya PDF mein bhej dein.',
            'ur' => 'معذرت، یہ فائل نہیں کھل سکی۔ براہِ کرم رسید دوبارہ تصویر یا PDF میں بھیج دیں۔',
        ],
        'receipt_invalid_file' => [
            'en' => "This file can't be accepted as a receipt. Please send a JPG, PNG or WebP photo, or a PDF, under 10 MB.",
            'ru' => 'Yeh file receipt ke taur par qabool nahi ki ja sakti. Barah-e-karam 10 MB se kam JPG, PNG, WebP photo ya PDF bhejein.',
            'ur' => 'یہ فائل رسید کے طور پر قبول نہیں کی جا سکتی۔ براہِ کرم 10 MB سے کم JPG، PNG، WebP تصویر یا PDF بھیجیں۔',
        ],
        'receipt_storage_failed' => [
            'en' => "Sorry, we couldn't save your receipt just now. Please send it again in a moment.",
            'ru' => 'Maazrat, receipt abhi save nahi ho saki. Thori der baad dobara bhej dein.',
            'ur' => 'معذرت، رسید ابھی محفوظ نہیں ہو سکی۔ تھوڑی دیر بعد دوبارہ بھیج دیں۔',
        ],
    ];

    /** @param  array<string, string>  $values */
    public static function text(string $key, string $language, array $values = []): string
    {
        $variant = match ($language) {
            CustomerLanguageResolver::LANG_ROMAN_URDU => 'ru',
            CustomerLanguageResolver::LANG_URDU, CustomerLanguageResolver::LANG_SINDHI => 'ur',
            default => 'en',
        };
        $template = self::TEXTS[$key][$variant] ?? self::TEXTS[$key]['en'];

        return strtr($template, array_combine(array_map(fn ($k) => '{'.$k.'}', array_keys($values)), array_values($values)));
    }
}
