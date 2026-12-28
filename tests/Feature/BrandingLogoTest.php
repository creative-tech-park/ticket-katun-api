<?php

use App\Models\Setting;
use App\Services\TicketPdfRenderer;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Storage;

it('keeps a separate logo for light, dark and PDF use', function () {
    Storage::fake('public');
    $admin = $this->admin();

    foreach (['light' => 'logo_path', 'dark' => 'logo_dark_path', 'pdf' => 'logo_pdf_path'] as $variant => $key) {
        $this->bearer($this->sessionToken($admin))->post("/api/v1/admin/branding/logo/{$variant}", ['file' => UploadedFile::fake()->image('logo.png', 400, 60)], ['Accept' => 'application/json'])->assertOk();
        Storage::disk('public')->assertExists(Setting::get($key));
    }

    expect(collect(['logo_path', 'logo_dark_path', 'logo_pdf_path'])->map(fn ($k) => Setting::get($k))->unique())->toHaveCount(3);
    $public = $this->getJson('/api/v1/public/settings')->assertOk();
    expect($public->getContent())->toContain("logo_dark");
});

it('prints the PDF logo, falling back to the light logo', function () {
    Storage::fake('public');
    $renderer = app(TicketPdfRenderer::class);
    $html = fn () => (new ReflectionMethod($renderer, 'platformLogo'))->invoke($renderer, 7.5);
    $store = function (string $key) {
        $path = UploadedFile::fake()->image("{$key}.png", 200, 40)->storeAs('brand', "{$key}.png", 'public');
        Setting::put($key, $path);

        return md5($path.'|'.filemtime(Storage::disk('public')->path($path)));
    };

    expect($html())->toContain('TicketKatun')->not->toContain('<img');
    $light = $store('logo_path');
    expect($html())->toContain($light);
    $pdf = $store('logo_pdf_path');
    expect($html())->toContain($pdf);
});
