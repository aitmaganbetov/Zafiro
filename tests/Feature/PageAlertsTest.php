<?php

use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;

uses(RefreshDatabase::class);

test('page alerts are shown once, at the top centre over the page, in every layout', function () {
    $owner = User::factory()->create();

    $response = $this->actingAs($owner)->withSession(['status' => 'Товар создан.'])->get(route('warehouse'))->assertOk()
        ->assertSee('id="app-toasts" class="app-toasts" popover="manual"', false)
        ->assertSee('<div class="app-toast success" role="status"><p>Товар создан.</p>', false)
        ->assertSee('window.showToast', false);
    // Only in the alert: the page itself no longer repeats it.
    expect(substr_count($response->getContent(), 'Товар создан.'))->toBe(1);

    $this->withSession(['status' => 'Сохранено.'])->get(route('settings.club'))->assertOk()
        ->assertSee('<div class="app-toast success" role="status"><p>Сохранено.</p>', false);
});

test('form errors come as one error alert that stays until closed', function () {
    $owner = User::factory()->create();

    $response = $this->actingAs($owner)->from(route('warehouse'))->followingRedirects()
        ->post(route('warehouse.categories.store'), ['name' => ''])->assertOk();

    $response->assertSee('<div class="app-toast error" role="alert">', false);
    expect(substr_count($response->getContent(), 'app-toast error'))->toBe(1);
});

test('the sign-in page shows its alerts at the top too', function () {
    $this->withSession(['status' => 'Пароль изменён.'])->get(route('auth.show-login'))->assertOk()
        ->assertSee('<div class="app-toast success" role="status"><p>Пароль изменён.</p>', false)
        ->assertDontSee('auth-status', false);
});
