<?php

namespace App\Services;

use App\Models\Product;
use App\Models\Setting;

class WhatsAppLinkService
{
    private const DEFAULT_TEMPLATES = [
        'id' => 'Halo Yuni Counter, saya tertarik dan ingin tanya tentang: {product_name}',
        'zh-TW' => '您好 Yuni Counter，我想詢問這款商品：{product_name}，請問還有現貨嗎？',
        'en' => 'Hello Yuni Counter, I am interested in {product_name}. Is it still available?',
        'vi' => 'Xin chào Yuni Counter, tôi muốn hỏi thông tin về sản phẩm: {product_name}. Sản phẩm còn hàng không?',
        'th' => 'สวัสดี Yuni Counter ฉันสนใจสอบถามสินค้า: {product_name} ยังมีสินค้าอยู่ไหมคะ/ครับ?',
    ];

    public function generate(Product $product, ?string $locale = null): string
    {
        $locale = $locale ?: app()->getLocale();
        $number = Setting::get('whatsapp_number', '');

        $rawSetting = Setting::get('whatsapp_default_message');
        $resolvedSetting = trim((string) Setting::resolveLocalizedValue($rawSetting, $locale));

        $legacyIndonesianDefaults = [
            'Halo, saya tertarik dengan {product_name}',
            'Halo Yuni Counter, saya tertarik dengan {product_name}',
        ];

        $template = $product->wa_message_template ?: null;
        if (! $template) {
            $isLegacyPlainId = $locale !== 'id'
                && (! $resolvedSetting || in_array($resolvedSetting, $legacyIndonesianDefaults, true));

            $template = $isLegacyPlainId
                ? (self::DEFAULT_TEMPLATES[$locale] ?? self::DEFAULT_TEMPLATES['id'])
                : ($resolvedSetting ?: (self::DEFAULT_TEMPLATES[$locale] ?? self::DEFAULT_TEMPLATES['id']));
        }

        $message = str_replace('{product_name}', $product->name, $template);

        return "https://wa.me/{$number}?text=" . urlencode($message);
    }
}
