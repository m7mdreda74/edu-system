<?php

declare(strict_types=1);

namespace Tests\Feature;

use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class SeoTest extends TestCase
{
    use RefreshDatabase;

    public function test_robots_txt_allows_public_pages_and_points_to_sitemap(): void
    {
        $response = $this->get('/robots.txt');

        $response->assertOk();
        $response->assertHeader('Content-Type', 'text/plain; charset=UTF-8');
        $response->assertSee('Sitemap: https://almagd-gate.vercel.app/sitemap.xml', false);
        $response->assertSee('Disallow: /admin/', false);
    }

    public function test_sitemap_lists_public_pages_on_canonical_domain(): void
    {
        $response = $this->get('/sitemap.xml');

        $response->assertOk();
        $response->assertSee('<loc>https://almagd-gate.vercel.app/</loc>', false);
        $response->assertSee('<loc>https://almagd-gate.vercel.app/teachers</loc>', false);
        $response->assertSee('<loc>https://almagd-gate.vercel.app/grades</loc>', false);
        $response->assertDontSee('/admin', false);
        $response->assertDontSee('/login', false);
    }

    public function test_homepage_renders_arabic_seo_meta_and_structured_data(): void
    {
        $response = $this->withoutVite()->get('/');

        $response->assertOk();
        $response->assertSee('بوابة المجد التعليمية', false);
        $response->assertSee('<link rel="canonical" href="https://almagd-gate.vercel.app/">', false);
        $response->assertSee('property="og:title"', false);
        $response->assertSee('application/ld+json', false);
        $response->assertSee('EducationalOrganization', false);
    }

    public function test_teachers_page_has_its_own_title_and_canonical(): void
    {
        $response = $this->withoutVite()->get('/teachers');

        $response->assertOk();
        $response->assertSee('المعلمون | بوابة المجد التعليمية', false);
        $response->assertSee('<link rel="canonical" href="https://almagd-gate.vercel.app/teachers">', false);
    }

    public function test_login_page_is_noindex(): void
    {
        $response = $this->withoutVite()->get('/login');

        $response->assertOk();
        $response->assertSee('noindex, nofollow', false);
    }
}
