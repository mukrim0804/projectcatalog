<?php

namespace Tests\Feature;

use Illuminate\Foundation\Testing\RefreshDatabase;
use Symfony\Component\HttpFoundation\Cookie;
use Tests\TestCase;

class LocaleSyncTest extends TestCase
{
    use RefreshDatabase;

    public function test_default_locale_renders_indonesian_ui(): void
    {
        $response = $this->get('/');

        $response->assertOk();
        $response->assertSee('<html lang="id">', false);
        $response->assertSee('Kasir UMKM');
        $response->assertSee('OMZET HARI INI');
        $response->assertSee('PROSES BAYAR');
        $response->assertSee('Uji Rollback');
        $response->assertSee('window.__I18N__', false);
    }

    public function test_query_param_lang_en_renders_english_and_sets_plain_shared_cookie(): void
    {
        $response = $this->get('/?lang=en');

        $response->assertOk();
        $response->assertSee('<html lang="en">', false);
        $response->assertSee('SME Mini POS');
        $response->assertSee("TODAY'S REVENUE");
        $response->assertSee('PAY NOW');
        $response->assertSee('Test Rollback');
        $response->assertPlainCookie('mukrim_lang', 'en');
        $response->assertSessionHas('app_locale', 'en');

        $cookie = $this->findResponseCookie($response->headers->getCookies(), 'mukrim_lang');
        $this->assertNotNull($cookie);
        $this->assertSame('en', $cookie->getValue());
        $this->assertSame('/', $cookie->getPath());
        $this->assertNull($cookie->getDomain());
        $this->assertFalse($cookie->isHttpOnly());
        $this->assertSame('lax', strtolower((string) $cookie->getSameSite()));
    }

    public function test_shared_cookie_uses_dot_mukrim_domain_on_subdomain(): void
    {
        $response = $this->get('https://kasir.mukrim.my.id/?lang=en');

        $response->assertOk();
        $response->assertPlainCookie('mukrim_lang', 'en');

        $cookie = $this->findResponseCookie($response->headers->getCookies(), 'mukrim_lang');
        $this->assertNotNull($cookie);
        $this->assertSame('.mukrim.my.id', $cookie->getDomain());
        $this->assertTrue($cookie->isSecure());
        $this->assertFalse($cookie->isHttpOnly());
        $this->assertSame('lax', strtolower((string) $cookie->getSameSite()));
    }

    public function test_unencrypted_shared_cookie_renders_english_automatically(): void
    {
        $response = $this->withUnencryptedCookie('mukrim_lang', 'en')->get('/');

        $response->assertOk();
        $response->assertSee('<html lang="en">', false);
        $response->assertSee('SME Mini POS');
        $response->assertSee('PAY NOW');
        $response->assertSessionHas('app_locale', 'en');
    }

    public function test_lang_switch_route_switches_to_id_sets_plain_cookie_and_strips_lang_query(): void
    {
        $response = $this->from('http://localhost/?lang=en&filter=bakery')
            ->withUnencryptedCookie('mukrim_lang', 'en')
            ->get('/lang/id');

        $response->assertRedirect('http://localhost/?filter=bakery');
        $response->assertPlainCookie('mukrim_lang', 'id');
        $response->assertSessionHas('app_locale', 'id');

        $afterSwitch = $this->withUnencryptedCookie('mukrim_lang', 'id')->get('/');
        $afterSwitch->assertOk();
        $afterSwitch->assertSee('<html lang="id">', false);
        $afterSwitch->assertSee('Kasir UMKM');
        $afterSwitch->assertSee('PROSES BAYAR');
    }

    public function test_lang_switch_route_rejects_unsupported_locale(): void
    {
        $this->get('/lang/fr')->assertNotFound();
    }

    /**
     * @param  array<int, Cookie>  $cookies
     */
    private function findResponseCookie(array $cookies, string $name): ?Cookie
    {
        foreach ($cookies as $cookie) {
            if ($cookie->getName() === $name) {
                return $cookie;
            }
        }

        return null;
    }
}
