<?php

namespace App\Services;

use App\Models\ClubComputer;
use App\Models\ClubZone;
use App\Models\MemberBalance;
use App\Models\User;
use Carbon\CarbonInterface;

/**
 * A customer signed in on a PC without a paid session is signed out after the club's time
 * (club settings → Agent on PC): one time after sign-in without a tariff, another after the
 * session ran out. The server counts it from the agent heartbeat, so restarting the agent does
 * not restart the count; the agent gets the deadline and signs the customer out.
 */
class IdleLogouts
{
    /** A sign-out this close to the deadline counts as one by the timer (clocks of PC and server differ). */
    private const DEADLINE_SLACK_SECONDS = 60;

    public function __construct(
        private GuestFeatures $features,
        private PaymentRules $rules,
        private AgentTariffPurchaseService $purchases,
        private ActivityLogger $activity,
    ) {}

    /**
     * Notes who is signed in on the PC (a heartbeat; $customer — the token it carried) and returns
     * when the customer is signed out: null — no deadline (paid session, staff, setting 0).
     */
    public function track(ClubComputer $computer, ?User $customer): ?CarbonInterface
    {
        if ($customer === null || $computer->hasStaffVisit()) {
            $this->signedOut($computer);

            return null;
        }

        $changes = [];
        if ($computer->hasPaidSession()) {
            if ($computer->signed_in_user_id !== $customer->getKey() || $computer->unpaid_since !== null) {
                $changes = ['signed_in_user_id' => $customer->getKey(), 'unpaid_since' => null, 'unpaid_after_session' => false];
            }
        } elseif ($computer->signed_in_user_id !== $customer->getKey()) {
            $changes = ['signed_in_user_id' => $customer->getKey(), 'unpaid_since' => now(), 'unpaid_after_session' => false];
        } elseif ($computer->unpaid_since === null) {
            // Signed in with a session before: it ran out (or was ended) and the customer stayed.
            $changes = ['unpaid_since' => now(), 'unpaid_after_session' => true];
        }
        if ($changes !== []) {
            $computer->forceFill($changes)->save();
        }

        return $this->deadline($computer, $customer);
    }

    /** When the customer signed in without a paid session is signed out; null — never. */
    public function deadline(ClubComputer $computer, ?User $customer = null): ?CarbonInterface
    {
        if (! $computer->signedInUnpaid()) {
            return null;
        }
        $minutes = $computer->unpaid_after_session ? $this->features->expiredLogoutMinutes() : $this->features->idleLogoutMinutes();
        if ($minutes <= 0) {
            return null;
        }

        // Per-minute billing starts by itself (after the pause on sign-in): the customer is signed
        // out only when it could not start, so the pause comes before the count.
        $customer ??= $computer->signedInUser;
        if ($customer !== null && ! $computer->unpaid_after_session && $this->autoBillingStarts($computer, $customer)) {
            $minutes += $this->rules->autoBillingPauseMinutes();
        }

        return $computer->unpaid_since->copy()->addMinutes($minutes);
    }

    /** The customer left the PC: a sign-out by the timer goes to the activity log. */
    private function signedOut(ClubComputer $computer): void
    {
        if ($computer->signed_in_user_id === null) {
            return;
        }

        $deadline = $this->deadline($computer);
        $user = $computer->signedInUser;
        if ($deadline !== null && $user !== null && $deadline->lte(now()->addSeconds(self::DEADLINE_SLACK_SECONDS))) {
            $minutes = max(1, (int) round($computer->unpaid_since->diffInMinutes(now())));
            $this->activity->record('session.idle_logout', $computer->unpaid_after_session
                ? __(':user выведен из аккаунта на ПК :computer: сессия закончилась, нового тарифа нет :count мин.', ['user' => $user->name, 'computer' => $computer->displayName(), 'count' => $minutes])
                : __(':user выведен из аккаунта на ПК :computer: не купил тариф за :count мин.', ['user' => $user->name, 'computer' => $computer->displayName(), 'count' => $minutes]),
                $user->getKey(), $computer, [
                    'computer' => $computer->displayName(),
                    'minutes' => $minutes,
                    'after_session' => $computer->unpaid_after_session,
                ]);
        }

        $computer->forceFill(['signed_in_user_id' => null, 'unpaid_since' => null, 'unpaid_after_session' => false])->save();
    }

    private function autoBillingStarts(ClubComputer $computer, User $customer): bool
    {
        if (! $this->rules->autoBillingEnabled()) {
            return false;
        }
        $zone = ClubZone::query()->find($computer->club_zone_id, ['id', 'price_per_hour']);
        if ($zone?->price_per_hour === null) {
            return false;
        }
        $balance = (float) (MemberBalance::query()->where('user_id', $customer->getKey())->value('balance') ?? 0);

        return round($balance * 100) >= AgentTariffPurchaseService::minutesPriceInCents($this->purchases->hourlyPrice($customer, $zone), 1);
    }
}
