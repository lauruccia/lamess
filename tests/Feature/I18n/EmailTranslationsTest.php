<?php

declare(strict_types=1);

namespace Tests\Feature\I18n;

use App\Domain\I18n\Locales;
use App\Domain\I18n\StringScanner;
use App\Domain\Orders\OrderService;
use App\Models\Language;
use App\Notifications\OrderProcessing;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Notification;
use Tests\Support\ShopDb;
use Tests\TestCase;

/** Le email per clienti e incaricati sono tradotte in tutte le lingue del sito e partono nella lingua di chi le riceve. */
final class EmailTranslationsTest extends TestCase
{
    use RefreshDatabase;
    use ShopDb;

    /** Email per l'amministrazione: restano in italiano. */
    private const ADMIN_ONLY = ['NewOrderAdmin', 'OrderDisputeAdmin', 'ReturnRequestAdmin', 'SubscriptionsAdminDigest', 'WithdrawalRequestedAdmin', 'LamessPointRequestedAdmin', 'ContestAwardsToConfirm'];

    public function test_every_customer_and_consultant_email_text_is_translated_with_the_same_placeholders(): void
    {
        $scanner = new StringScanner;
        $texts = [];
        $files = array_merge(
            glob(app_path('Notifications/*.php')),
            glob(app_path('Notifications/Concerns/*.php')),
            glob(app_path('Mail/*.php')),
            glob(resource_path('views/mail/*.blade.php')),
            glob(resource_path('views/vendor/notifications/*.blade.php')),
            glob(resource_path('views/vendor/mail/*/message.blade.php')),
        );
        foreach ($files as $file) {
            if (in_array(basename($file, '.php'), self::ADMIN_ONLY, true)) {
                continue;
            }
            array_push($texts, ...$scanner->stringsIn((string) file_get_contents($file)));
        }
        $this->assertNotEmpty($texts);

        foreach (['en', 'de', 'es', 'fr', 'nl'] as $code) {
            $lang = json_decode((string) file_get_contents(lang_path($code.'.json')), true);
            foreach (array_unique($texts) as $text) {
                $this->assertArrayHasKey($text, $lang, "Manca in {$code}.json: {$text}");
                $this->assertSame($this->placeholders($text), $this->placeholders($lang[$text]), "Segnaposto diversi in {$code}.json: {$text}");
            }
        }
    }

    public function test_every_site_text_has_a_translation_in_every_language(): void
    {
        $texts = array_keys((new StringScanner)->scan());

        foreach (['en', 'de', 'es', 'fr', 'nl'] as $code) {
            $lang = json_decode((string) file_get_contents(lang_path($code.'.json')), true);
            $this->assertSame([], array_values(array_diff($texts, array_keys($lang))), "Testi senza traduzione in {$code}.json");
        }
    }

    public function test_the_customer_receives_the_order_email_in_their_language(): void
    {
        Language::where('code', 'en')->update(['status' => Language::ACTIVE]);
        Locales::forgetLanguages();
        Notification::fake();
        $this->plan();
        $orders = app(OrderService::class);
        $buyer = $this->buyer($this->activeSponsor());
        $buyer->forceFill(['locale' => 'en'])->save();
        $order = $orders->place($buyer, [$this->product('A', '100.00')->id => 1], 'IT', 'card', $this->billing());
        $orders->markPaid($order);

        $orders->startProcessing($order->fresh());

        Notification::assertSentTo($buyer, OrderProcessing::class, function (OrderProcessing $n, array $channels, object $notifiable, ?string $locale) use ($buyer, $order): bool {
            $this->assertSame('en', $locale);
            app()->setLocale($locale);
            $mail = $n->toMail($buyer);
            app()->setLocale('it');

            return $mail->subject === "Order {$order->number}: being prepared" && str_contains(implode("\n", $mail->introLines), 'being prepared in our warehouse');
        });
    }

    /** @return list<string> */
    private function placeholders(string $text): array
    {
        preg_match_all('/:[a-z]+/', $text, $m);
        $found = $m[0];
        sort($found);

        return $found;
    }
}
