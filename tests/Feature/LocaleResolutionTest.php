<?php

namespace Tests\Feature;

use App\Models\Category;
use App\Models\Faq;
use App\Models\Product;
use App\Models\Setting;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Laravel\Sanctum\Sanctum;
use Tests\TestCase;

class LocaleResolutionTest extends TestCase
{
    use RefreshDatabase;

    public function test_faq_and_settings_fallback_to_id_when_target_locale_is_empty_string(): void
    {
        Setting::set('hero_title', [
            'id' => 'Konter HP Terpercaya di Taichung',
            'zh-TW' => '台中最值得信賴的手機專賣店',
            'en' => '',
            'vi' => '',
            'th' => '',
        ]);

        Faq::create([
            'question' => json_encode([
                'id' => 'Apakah bisa tukar tambah?',
                'zh-TW' => '可以舊換新嗎？',
                'en' => 'Can I trade in my phone?',
                'vi' => '',
                'th' => '',
            ], JSON_UNESCAPED_UNICODE),
            'answer' => json_encode([
                'id' => 'Bisa, silakan datang ke toko.',
                'zh-TW' => '可以，歡迎來店洽詢。',
                'en' => '',
                'vi' => '',
                'th' => '',
            ], JSON_UNESCAPED_UNICODE),
            'is_active' => true,
            'order' => 1,
        ]);

        // zh-TW uses its own translation even if Accept-Language header differs
        $this->withHeaders(['Accept-Language' => 'en-US'])
            ->getJson('/api/settings?lang=zh-TW')
            ->assertOk()
            ->assertJsonPath('data.hero_title', '台中最值得信賴的手機專賣店');

        // vi/th with empty strings fall back to Indonesian instead of returning ""
        foreach (['vi', 'th'] as $loc) {
            $this->getJson("/api/settings?lang={$loc}")
                ->assertOk()
                ->assertJsonPath('data.hero_title', 'Konter HP Terpercaya di Taichung');

            $this->getJson("/api/faqs?lang={$loc}")
                ->assertOk()
                ->assertJsonPath('data.0.question', 'Apakah bisa tukar tambah?')
                ->assertJsonPath('data.0.answer', 'Bisa, silakan datang ke toko.');
        }
    }

    public function test_product_wa_link_respects_all_five_locales(): void
    {
        Setting::set('whatsapp_number', '886987872888');
        Setting::set('whatsapp_default_message', 'Halo, saya tertarik dengan {product_name}');

        $cat = Category::create(['name' => 'Handphone', 'slug' => 'handphone', 'is_active' => true]);
        $product = Product::create([
            'category_id' => $cat->id,
            'name' => 'iPhone 16 Pro',
            'slug' => 'iphone-16-pro',
            'price' => 30000,
            'condition' => 'new',
            'branch' => 'room330',
            'stock' => 1,
            'stock_room330' => 1,
            'is_serialized' => false,
            'is_active' => true,
        ]);

        $enLink = $this->getJson("/api/products/{$product->slug}?lang=en")
            ->assertOk()
            ->json('data.wa_link');
        $this->assertStringContainsString('Hello+Yuni+Counter', $enLink);

        $zhLink = $this->getJson("/api/products/{$product->slug}?lang=zh-TW")
            ->assertOk()
            ->json('data.wa_link');
        $this->assertStringContainsString(urlencode('您好 Yuni Counter'), $zhLink);

        $viLink = $this->getJson("/api/products/{$product->slug}?lang=vi")
            ->assertOk()
            ->json('data.wa_link');
        $this->assertStringContainsString(urlencode('Xin chào Yuni Counter'), $viLink);

        $thLink = $this->getJson("/api/products/{$product->slug}?lang=th")
            ->assertOk()
            ->json('data.wa_link');
        $this->assertStringContainsString(urlencode('สวัสดี Yuni Counter'), $thLink);
    }

    public function test_admin_can_update_site_title_and_contact_settings_for_public_storefront(): void
    {
        Sanctum::actingAs(User::factory()->create());

        $this->putJson('/api/admin/settings', [
            'site_title' => 'Yuni Counter Official',
            'phone_number' => '0912-345-678',
            'whatsapp_number' => '886912345678',
            'tiktok_account_1' => 'https://www.tiktok.com/@yuni_room330',
            'tiktok_account_2' => 'https://www.tiktok.com/@yuni_room281',
            'address_room281' => 'First Square 3F Room 281',
            'address_room330' => 'First Square 3F Room 330',
        ])->assertOk();

        $this->getJson('/api/settings?lang=id')
            ->assertOk()
            ->assertJsonPath('data.site_title', 'Yuni Counter Official')
            ->assertJsonPath('data.phone_number', '0912-345-678')
            ->assertJsonPath('data.tiktok_account_1', 'https://www.tiktok.com/@yuni_room330')
            ->assertJsonPath('data.tiktok_account_2', 'https://www.tiktok.com/@yuni_room281')
            ->assertJsonPath('data.address_room281', 'First Square 3F Room 281')
            ->assertJsonPath('data.address_room330', 'First Square 3F Room 330');
    }
}
