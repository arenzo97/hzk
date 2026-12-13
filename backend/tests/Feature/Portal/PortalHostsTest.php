<?php

it('serves the portal login on the portal host', function () {
    $this->get('http://portal.hzk.test/login')->assertOk();
});

it('does not serve the admin panel on the portal host', function () {
    $this->get('http://portal.hzk.test/site-settings')->assertNotFound();
});

it('does not serve the portal on the admin host', function () {
    expect(route('filament.portal.auth.login'))->toStartWith('http://portal.hzk.test');
    $this->get('http://admin.hzk.test/login')->assertOk();
});

it('keeps api routes on any host', function () {
    $this->getJson('http://web/api/settings')->assertOk();
});

it('fixes the panel domains at boot from the pinned hosts', function () {
    expect(Filament\Facades\Filament::getPanel('portal')->getDomains())->toBe(['portal.hzk.test']);
    expect(Filament\Facades\Filament::getPanel('admin')->getDomains())->toBe(['admin.hzk.test']);
});

it('generates portal routes on the portal host only', function () {
    expect(route('filament.portal.auth.login'))->toBe('http://portal.hzk.test/login');
    expect(route('filament.admin.auth.login'))->toBe('http://admin.hzk.test/login');
});

it('serves the portal password login on the portal host', function () {
    expect(route('filament.portal.auth.login.password'))->toBe('http://portal.hzk.test/login/password');
    $this->get('http://portal.hzk.test/login/password')->assertOk();
});
