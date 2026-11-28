<?php

use App\Models\ActivityLog;
use App\Models\Club;
use App\Models\ClubComputer;
use App\Models\ClubZone;
use App\Models\MemberBalance;
use App\Models\User;
use App\Services\ClubComputerSessions;
use App\Services\CurrentClub;
use Illuminate\Foundation\Testing\RefreshDatabase;

uses(RefreshDatabase::class);

beforeEach(function () {
    $this->freezeSecond();
    $this->pc = ClubComputer::query()->create(['club_zone_id' => ClubZone::query()->create(['name' => 'Hall', 'price_per_hour' => 600])->id, 'number' => 7]);
    $this->device = app(ClubComputerSessions::class)->issueAgentToken($this->pc);
    $this->customer = User::factory()->create(['name' => 'Арман']);
    $this->token = $this->customer->createToken('PC', ['club:'.app(CurrentClub::class)->id()])->plainTextToken;
    $this->beat = function (bool $signedIn = true) {
        app('auth')->forgetGuards();
        app(CurrentClub::class)->clear();

        return test()->postJson(route('api.agent.heartbeat'), ['state' => 'idle'], ['X-Agent-Token' => $this->device, ...($signedIn ? ['Authorization' => 'Bearer '.$this->token] : [])])->assertOk();
    };
    $this->clubSettings = function (array $club = [], array $finances = []): void {
        $model = Club::query()->findOrFail(app(CurrentClub::class)->id());
        $model->forceFill(['settings' => ['club' => $club, 'finances' => $finances]])->save();
        app(CurrentClub::class)->clear();
    };
    $this->logoutAt = fn ($response) => $response->json('customer.logout_at');
    $this->at = fn (int $minutes) => now()->addMinutes($minutes)->utc()->format('Y-m-d\TH:i:s.vP');
});

test('the server counts the sign-out without a tariff from the sign-in, and a restart does not reset it', function () {
    ($this->clubSettings)(['agent_idle_logout_minutes' => 10]);

    expect(($this->logoutAt)(($this->beat)()))->toBe(($this->at)(10));

    // The agent restarted (or the page reloaded): the same deadline, not a new count.
    $this->travel(4)->minutes();
    expect(($this->logoutAt)(($this->beat)()))->toBe(($this->at)(6))
        ->and($this->pc->fresh())->signed_in_user_id->toBe($this->customer->id)->unpaid_after_session->toBeFalse();
});

test('a paid session has no deadline; after it ends the time after a session counts', function () {
    ($this->clubSettings)(['agent_idle_logout_minutes' => 10, 'agent_expired_logout_minutes' => 2]);
    $this->pc->forceFill(['current_session_id' => 'S-1', 'current_session_user_id' => $this->customer->id, 'session_ends_at' => now()->addMinutes(30)])->save();

    ($this->beat)()->assertJsonPath('customer.logout_at', null);

    $this->travel(31)->minutes();
    expect(($this->logoutAt)(($this->beat)()))->toBe(($this->at)(2))
        ->and($this->pc->fresh()->unpaid_after_session)->toBeTrue();
});

test('without the time after a session set, it is the time after sign-in; 0 never signs out', function () {
    ($this->clubSettings)(['agent_idle_logout_minutes' => 4]);
    $this->pc->forceFill(['current_session_id' => 'S-1', 'current_session_user_id' => $this->customer->id, 'session_ends_at' => now()->addMinute()])->save();
    ($this->beat)();
    $this->travel(2)->minutes();
    expect(($this->logoutAt)(($this->beat)()))->toBe(($this->at)(4));

    ($this->clubSettings)(['agent_idle_logout_minutes' => 4, 'agent_expired_logout_minutes' => 0]);
    ($this->beat)()->assertJsonPath('customer.logout_at', null);
});

test('with per-minute billing after sign-in the pause comes first when the balance pays for a minute', function () {
    ($this->clubSettings)(['agent_idle_logout_minutes' => 5], ['auto_billing' => true, 'auto_billing_pause_minutes' => 3]);

    // No money: billing cannot start, the customer is signed out after the usual time.
    expect(($this->logoutAt)(($this->beat)()))->toBe(($this->at)(5));

    MemberBalance::query()->where('user_id', $this->customer->id)->update(['balance' => 100]);
    expect(($this->logoutAt)(($this->beat)()))->toBe(($this->at)(8));
});

test('a sign-out by the timer goes to the activity log, an earlier sign-out does not', function () {
    ($this->clubSettings)(['agent_idle_logout_minutes' => 5]);

    ($this->beat)();
    $this->travel(1)->minutes();
    ($this->beat)(false);
    expect(ActivityLog::query()->where('event', 'session.idle_logout')->exists())->toBeFalse()
        ->and($this->pc->fresh()->signed_in_user_id)->toBeNull();

    ($this->beat)();
    $this->travel(5)->minutes();
    ($this->beat)(false);
    $log = ActivityLog::query()->where('event', 'session.idle_logout')->sole();
    expect($log->user_id)->toBe($this->customer->id)
        ->and($log->description)->toContain('Арман')->toContain('5 мин')
        ->and($this->pc->fresh())->signed_in_user_id->toBeNull()->unpaid_since->toBeNull();
});

test('the club map shows the customer without a tariff and when they are signed out', function () {
    ($this->clubSettings)(['agent_idle_logout_minutes' => 5]);
    $this->customer->forceFill(['phone' => '77001234567'])->save();
    ($this->beat)();
    $this->travel(2)->minutes();
    ($this->beat)();

    $state = $this->actingAs(User::factory()->create())->getJson(route('club-map.state'))->assertOk()->json('computers.'.$this->pc->id);

    expect($state['classes'])->toContain('pc-unpaid')
        ->and($state['unpaid_user'])->toBe('Арман · 77001234567')
        ->and($state['unpaid_after_session'])->toBeFalse()
        ->and($state['logout_at'])->toBe(now()->addMinutes(3)->toIso8601String());
    $this->get(route('club-map.index'))->assertOk()->assertSee('Клиент без тарифа');
});

test('the club sets both times in the settings', function () {
    $owner = User::factory()->create();
    $this->actingAs($owner)->get(route('settings.club'))->assertOk()
        ->assertSee('После входа, если тариф не куплен (в минутах)')
        ->assertSee('После окончания сессии (в минутах)');

    $this->post(route('settings.save'), ['section' => 'club', 'pc_restart_after_session_end' => 0.5, 'booking_interval' => 30, 'agent_idle_logout_minutes' => 7, 'agent_expired_logout_minutes' => 2])
        ->assertRedirect()->assertSessionHasNoErrors();

    expect(Club::query()->findOrFail(app(CurrentClub::class)->id())->settings['club'])
        ->agent_idle_logout_minutes->toBe(7)
        ->agent_expired_logout_minutes->toBe(2);
});
