<?php

use App\Models\SiteSetting;
use App\Portal\PortalBranding;

it('uses the stored accent colour as the portal primary colour', function () {
    SiteSetting::current()->update(['accent_color' => '#123456']);

    expect(PortalBranding::primaryColor())->toBe('#123456');
});

it('falls back to the default accent colour when none is stored', function () {
    SiteSetting::current()->update(['accent_color' => null]);

    expect(PortalBranding::primaryColor())->toBe(SiteSetting::DEFAULT_ACCENT_COLOR);
});

it('brands the portal login with the site name and the portal stylesheet', function () {
    SiteSetting::current()->update(['site_name' => 'Brand Test Site']);

    $this->get('http://portal.hzk.test/login')
        ->assertOk()
        ->assertSee('Brand Test Site')
        ->assertSee('css/portal.css?v=', false)
        ->assertSee('fonts.bunny.net/css?family=playfair-display', false);
});

it('keeps the portal stylesheet and font out of the admin panel', function () {
    $this->get('http://admin.hzk.test/login')
        ->assertOk()
        ->assertDontSee('portal.css')
        ->assertDontSee('playfair-display');
});
