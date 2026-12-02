<?php

declare(strict_types=1);

namespace Tests\Feature\Onboarding;

use App\Domain\Onboarding\IvdLetterTemplate;
use App\Domain\Onboarding\LegalHtmlSanitizer;
use App\Domain\Onboarding\RegolamentoDocument;
use App\Models\IvdLetterVersion;
use App\Models\LegalDocument;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\TestCase;

/** Filtro HTML dei testi legali (Lettera di Incarico e Regolamento): con codice malevolo nel testo non deve restare nulla di eseguibile. */
final class LegalHtmlSanitizerTest extends TestCase
{
    use RefreshDatabase;

    /** @return array<string, array{0: string}> */
    public static function payloads(): array
    {
        return [
            'script' => ['<p>Ciao</p><script>alert(1)</script>'],
            'script con maiuscole e spazi' => ['<ScRiPt >alert(1)</sCrIpT >'],
            'gestore onerror su immagine' => ['<img src=x onerror=alert(1)>'],
            'gestore onclick su paragrafo' => ['<p onclick="alert(1)">Testo</p>'],
            'gestore senza spazio prima' => ['<p/onmouseover=alert(1)>Testo</p>'],
            'gestore con tabulazione' => ["<p\tonmouseover\t=\talert(1)>Testo</p>"],
            'javascript nel link' => ['<a href="javascript:alert(1)">clicca</a>'],
            'javascript con maiuscole' => ['<a href="JaVaScRiPt:alert(1)">clicca</a>'],
            'javascript con a capo' => ["<a href=\"java\nscript:alert(1)\">clicca</a>"],
            'javascript con entità' => ['<a href="&#106;avascript:alert(1)">clicca</a>'],
            'javascript senza virgolette' => ['<a href=javascript:alert(1)>clicca</a>'],
            'data uri nel link' => ['<a href="data:text/html;base64,PHNjcmlwdD5hbGVydCgxKTwvc2NyaXB0Pg==">x</a>'],
            'iframe' => ['<iframe src="https://evil.example"></iframe>'],
            'iframe srcdoc' => ['<iframe srcdoc="<script>alert(1)</script>"></iframe>'],
            'svg con onload' => ['<svg onload=alert(1)><circle/></svg>'],
            'math' => ['<math><mi xlink:href="javascript:alert(1)">x</mi></math>'],
            'object ed embed' => ['<object data="evil.swf"></object><embed src="evil.swf">'],
            'form' => ['<form action="https://evil.example"><input name="password"><button>Invia</button></form>'],
            'meta refresh' => ['<meta http-equiv="refresh" content="0;url=https://evil.example">'],
            'base che cambia i link' => ['<base href="https://evil.example/"><a href="/x">x</a>'],
            'stile con espressione' => ['<p style="background:url(javascript:alert(1))">x</p>'],
            'tag style' => ['<style>body{display:none}</style><p>x</p>'],
            'tag non chiuso' => ['<p>Testo<img src="x" onerror="alert(1)'],
            'commento condizionale' => ['<!--[if IE]><script>alert(1)</script><![endif]--><p>x</p>'],
            'annidamento che aggira i filtri a regex' => ['<scr<script>ipt>alert(1)</scr</script>ipt>'],
            'gestore dentro un attributo ammesso' => ['<a href="https://ok.example" title="x" onfocus="alert(1)" autofocus>x</a>'],
            'attributo srcset' => ['<p srcset="x onerror=alert(1)">x</p>'],
            'target blank senza protezione' => ['<a href="https://ok.example" target="_blank">x</a>'],
        ];
    }

    #[DataProvider('payloads')]
    public function test_il_codice_malevolo_non_sopravvive(string $html): void
    {
        $out = app(LegalHtmlSanitizer::class)->clean($html);

        $this->assertDoesNotMatchRegularExpression('/<\s*(script|iframe|svg|math|object|embed|form|style|meta|base|img|input|button|link)\b/i', $out, "Tag pericoloso rimasto: {$out}");
        $this->assertDoesNotMatchRegularExpression('/\son[a-z]+\s*=/i', $out, "Gestore di eventi rimasto: {$out}");
        $this->assertDoesNotMatchRegularExpression('/javascript\s*:/i', $out, "Link javascript rimasto: {$out}");
        $this->assertDoesNotMatchRegularExpression('/data\s*:\s*text/i', $out, "Data URI rimasto: {$out}");
        $this->assertStringNotContainsString('style=', $out);
        $this->assertStringNotContainsString('srcset', $out);
        $this->assertStringNotContainsString('target=', $out);
    }

    public function test_il_testo_normale_di_una_lettera_resta_uguale(): void
    {
        $html = '<h2>Art. 1</h2><p class="dich">Il <strong>Consorzio</strong> e l\'<em>incaricato</em> <u>concordano</u>.</p>'
            .'<ul><li>primo</li><li>secondo</li></ul><ol><li>uno</li></ol>'
            .'<table><tr><td colspan="2">cella</td></tr></table>'
            .'<p>Scrivi a <a href="mailto:info@lamess.it">info@lamess.it</a> o vedi <a href="https://www.lamess.it/regolamento">il regolamento</a>.</p>'
            .'<p>Segnaposto: [[CASELLE_REDDITO]] e [[IMPORTO_CANONE]] € 5.000,00 &amp; più</p>';

        $out = app(LegalHtmlSanitizer::class)->clean($html);

        foreach (['<h2>Art. 1</h2>', '<p class="dich">', '<strong>Consorzio</strong>', '<em>incaricato</em>', '<u>concordano</u>', '<li>primo</li>', '<ol><li>uno</li></ol>', 'colspan="2"', 'href="mailto:info&#64;lamess.it"', 'href="https://www.lamess.it/regolamento"', '[[CASELLE_REDDITO]]', '[[IMPORTO_CANONE]]', '€ 5.000,00 &amp; più'] as $atteso) {
            $this->assertStringContainsString($atteso, $out);
        }
    }

    public function test_i_link_esterni_ricevono_rel_noopener(): void
    {
        $out = app(LegalHtmlSanitizer::class)->clean('<a href="https://www.lamess.it">x</a>');

        $this->assertStringContainsString('rel="noopener noreferrer"', $out);
    }

    public function test_i_testi_di_base_passano_senza_perdere_parole(): void
    {
        $s = app(LegalHtmlSanitizer::class);
        $parole = static fn (string $h): array => preg_split('/\s+/u', trim(html_entity_decode(strip_tags((string) preg_replace('/<\/(p|li|h\d)>/i', ' ', $h)))), -1, PREG_SPLIT_NO_EMPTY);

        $lettera = (string) file_get_contents(resource_path('legal/ivd-letter-default.html'));
        $this->assertSame($parole($lettera), $parole($s->clean($lettera)));
        $this->assertSame(substr_count($lettera, '[['), substr_count($s->clean($lettera), '[['));

        $md = (string) preg_replace('/^# .*\R+/u', '', (string) file_get_contents(resource_path('legal/regolamento-v2.0.md')), 1);
        $reg = (string) Str::markdown($md);
        $this->assertSame($parole($reg), $parole($s->clean($reg)));
    }

    public function test_ripulire_un_testo_gia_in_vigore_non_conta_come_modifica(): void
    {
        $tpl = app(IvdLetterTemplate::class);
        $lettera = $tpl->defaultBody();
        $d = $tpl->diff($lettera, $tpl->sanitize($lettera));

        $this->assertSame(0, $d['added']);
        $this->assertSame(0, $d['removed']);
        $this->assertFalse($d['numbers_changed']);

        $reg = '<p>L\'incaricato scrive a info@lamess.it</p>';
        $this->assertSame(0, $tpl->diff($reg, app(LegalHtmlSanitizer::class)->clean($reg))['added']);
    }

    public function test_il_salvataggio_della_lettera_usa_il_nuovo_filtro(): void
    {
        $out = app(IvdLetterTemplate::class)->sanitize('<p onclick="x()">Ciao</p><script>alert(1)</script><a href="javascript:alert(1)">l</a>');

        $this->assertStringNotContainsString('onclick', $out);
        $this->assertStringNotContainsString('script', strtolower($out));
        $this->assertStringContainsString('Ciao', $out);
    }

    public function test_una_lettera_gia_salvata_con_codice_dentro_viene_ripulita_in_uscita(): void
    {
        Storage::fake();
        $v = IvdLetterVersion::create(['version' => 'T-1', 'body' => '<p>Testo [[CASELLE_REDDITO]]</p><img src=x onerror=alert(1)><script>alert(2)</script><a href="javascript:alert(3)">l</a>', 'is_current' => true, 'published_at' => now(), 'published_by' => 'test']);

        $out = app(IvdLetterTemplate::class)->render([], null, null, $v);

        $this->assertStringContainsString('Testo', $out);
        $this->assertStringNotContainsString('onerror', $out);
        $this->assertStringNotContainsString('<script', strtolower($out));
        $this->assertStringNotContainsString('javascript:', strtolower($out));
    }

    public function test_un_regolamento_gia_salvato_con_codice_dentro_viene_ripulito_in_uscita_ma_l_impronta_non_cambia(): void
    {
        LegalDocument::create(['slug' => 'regolamento', 'version' => 'T-1', 'body' => '<p>Regole</p><script>alert(1)</script><p onclick="x()">fine</p>', 'updated_by' => 'test']);
        $doc = app(RegolamentoDocument::class);
        $hashPrima = $doc->hash();

        $this->assertStringContainsString('Regole', $doc->safeHtml());
        $this->assertStringNotContainsString('<script', strtolower($doc->safeHtml()));
        $this->assertStringNotContainsString('onclick', $doc->safeHtml());
        $this->assertSame($hashPrima, hash('sha256', $doc->html()));
    }
}
