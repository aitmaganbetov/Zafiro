<?php

namespace App\Services;

use App\Models\ActivityLog;
use App\Models\ClubComputer;
use App\Models\ClubMembership;
use App\Models\ClubZone;
use App\Models\ComputerReservation;
use App\Models\MemberBalance;
use App\Models\SessionPurchase;
use App\Models\Tariff;
use App\Models\TimePackage;
use App\Models\User;
use App\Support\WeeklyPeriods;
use Illuminate\Support\Carbon;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;

class AgentTariffPurchaseService
{
    /**
     * The customer's choice of balance in the agent: all from the main one, or bonuses — the whole
     * price, or (mixed payment in the club) up to the club's percent and the rest from the main one.
     */
    public const BALANCES = ['main', 'bonus'];

    /** The bonuses the customer typed in the agent ("Spend bonuses"). */
    public const BONUS_AMOUNT_RULES = ['nullable', 'numeric', 'decimal:0,2', 'min:0', 'max:9999999999.99'];

    /** @param  mixed  $amount  a validated bonus_amount */
    public static function bonusAmountToCents(mixed $amount): ?int
    {
        return $amount === null || $amount === '' ? null : self::amountToCents((string) $amount);
    }

    public function __construct(private ActivityLogger $activity, private CurrentClub $currentClub, private ComputerReservations $reservations, private LoyaltyProgram $loyalty, private PaymentRules $rules) {}

    /**
     * @param  ?int  $zoneId  the zone of the customer's PC: only its tariffs (and tariffs of no zone); null — all
     * @return Collection<int, array<string, mixed>>
     */
    public function availableFor(User $user, ?int $zoneId = null): Collection
    {
        $membership = $user->currentMembership()->firstOrFail();

        $tariffs = Tariff::query()->where('is_active', true)
            ->with('zones')
            ->orderBy('duration_minutes')
            ->orderBy('name')
            ->get();
        $purchases = $this->purchaseCounts($tariffs->modelKeys());

        return $tariffs
            ->filter(fn (Tariff $tariff): bool => $zoneId === null || $tariff->zones->isEmpty() || $tariff->zones->contains('id', $zoneId))
            ->filter(fn (Tariff $tariff): bool => $this->isAvailable($tariff, $membership, $purchases[$tariff->getKey()] ?? 0))
            ->map(fn (Tariff $tariff): array => $this->representation($tariff, $membership))
            ->values();
    }

    /**
     * Tariffs a guest may book in the app for a start (club local time): on sale now, valid at the
     * start, within the purchase limit and the guest's role.
     *
     * @return Collection<int, Tariff>
     */
    public function bookableTariffs(User $user, Carbon $localStart): Collection
    {
        $membership = $user->currentMembership()->firstOrFail();
        $tariffs = Tariff::query()->where('is_active', true)->with('zones')->orderBy('duration_minutes')->orderBy('name')->get();
        $purchases = $this->purchaseCounts($tariffs->modelKeys());

        return $tariffs->filter(fn (Tariff $tariff): bool => $this->isAvailable($tariff, $membership, $purchases[$tariff->getKey()] ?? 0, $localStart))->values();
    }

    /** The minutes a tariff booked for a start (club local time) gives: its time, cut at the end of its validity period. */
    public function bookedMinutes(Tariff $tariff, Carbon $localStart): int
    {
        $minutes = $this->effectiveMinutes($tariff);
        $until = WeeklyPeriods::endOf($tariff->validity_periods, $localStart);

        return $until === null ? $minutes : min($minutes, (int) ceil(($until->getTimestamp() - $localStart->getTimestamp()) / 60));
    }

    /** Purchases of the tariff still allowed by its quantity limit; null — no limit. */
    public function purchasesLeft(Tariff $tariff): ?int
    {
        return $tariff->quantity_limit_enabled && $tariff->quantity_limit !== null
            ? $tariff->quantity_limit - $this->purchaseCount($tariff)
            : null;
    }

    /** The tariff's price for this customer (with their discount when the tariff takes it), in cents. */
    public function tariffPrice(User $user, Tariff $tariff): int
    {
        return $this->priceInCents($tariff, $user->currentMembership()->firstOrFail());
    }

    /**
     * @param  ?string  $balance  main | bonus; null — agents before 0.0.57: the main balance first, then bonuses
     * @param  ?int  $bonusCents  the bonuses the customer chose to spend (the rest from the main balance); wins over $balance
     * @return array<string, mixed>
     */
    public function purchase(User $user, Tariff $tariff, int $computerId, ?string $balance = null, ?int $bonusCents = null): array
    {
        return DB::transaction(function () use ($user, $tariff, $computerId, $balance, $bonusCents): array {
            $tariff = Tariff::query()->lockForUpdate()->findOrFail($tariff->getKey());
            $membership = $user->currentMembership()->lockForUpdate()->firstOrFail();
            $computer = ClubComputer::query()->lockForUpdate()->findOrFail($computerId);

            if (! $this->isAvailable($tariff, $membership, $this->purchaseCount($tariff))) {
                throw ValidationException::withMessages(['tariff' => __('Тариф недоступен.')]);
            }

            $this->ensureComputerFor($computer, $user);

            if ($tariff->zones()->exists() && ! $tariff->zones()->whereKey($computer->club_zone_id)->exists()) {
                throw ValidationException::withMessages(['tariff' => __('Тариф недоступен для этого компьютера.')]);
            }

            $price = $this->priceInCents($tariff, $membership);
            // A usage limit: the tariff burns that long after it is bought; unused time is kept till then.
            $part = [
                'kind' => SessionPurchase::KIND_TARIFF,
                'tariff_id' => $tariff->getKey(),
                'name' => $tariff->name,
                'expires_at' => $tariff->usage_limit_enabled && $tariff->usage_limit_minutes !== null ? now()->addMinutes($tariff->usage_limit_minutes) : null,
            ];

            $minutes = $this->effectiveMinutes($tariff);
            $result = $this->sell($user, $computer, $price, $tariff->payment_method, $balance, $bonusCents, $minutes, $part, function (array $sale) use ($user, $tariff, $price, $computer): void {
                $this->activity->record('tariff.purchased', __('Куплен тариф: :tariff', ['tariff' => $tariff->name]), $user->getKey(), $tariff, [
                    'amount' => self::formatCents($price),
                    'currency' => $tariff->currency,
                    'main_balance_amount' => self::formatCents($price - $sale['bonus_payment']),
                    'bonus_balance_amount' => self::formatCents($sale['bonus_payment']),
                    'duration_minutes' => $sale['minutes'],
                    'computer_id' => $computer->getKey(),
                    'session_id' => $sale['session_id'],
                    'session_ends_at' => $sale['session_ends_at']->toIso8601String(),
                ]);
            }, __('Тариф подключён.'), $tariff->validityEndsAt());

            // Cut short by the end of the validity period: a usage limit keeps the rest for later.
            if ($part['expires_at'] !== null && ($rest = $minutes - $result['minutes_added']) > 0) {
                TimePackage::query()->create(['user_id' => $user->getKey(), 'tariff_id' => $tariff->getKey(), 'name' => $tariff->name, 'minutes_left' => $rest, 'expires_at' => $part['expires_at']]);
            }

            return $result;
        });
    }

    /**
     * Time by the minute at the hourly price of the PC's zone (with the customer's discount when the
     * club applies it to hourly time): minutes × hour price / 60, rounded to the cent. Unused minutes
     * of a session ended early go back to the balances they were paid from.
     *
     * @return array<string, mixed>
     */
    public function purchaseMinutes(User $user, int $computerId, int $minutes, ?string $balance = null, ?int $bonusCents = null): array
    {
        return DB::transaction(function () use ($user, $computerId, $minutes, $balance, $bonusCents): array {
            $computer = ClubComputer::query()->lockForUpdate()->findOrFail($computerId);
            $zone = ClubZone::query()->find($computer->club_zone_id);
            if ($zone?->price_per_hour === null) {
                throw ValidationException::withMessages(['minutes' => __('В этой зоне время поминутно не продаётся.')]);
            }

            $this->ensureComputerFor($computer, $user);
            $price = self::minutesPriceInCents($this->hourlyPrice($user, $zone), $minutes);
            $currency = data_get($this->currentClub->settings(), 'finances.currency', 'KZT');
            $part = ['kind' => SessionPurchase::KIND_MINUTES, 'tariff_id' => null, 'name' => $zone->name, 'expires_at' => null];

            return $this->sell($user, $computer, $price, 'main_or_bonus', $balance, $bonusCents, $minutes, $part, function (array $sale) use ($user, $zone, $price, $currency, $computer): void {
                $this->activity->record('time.purchased', __('Куплено :count мин. в зоне :zone', ['count' => $sale['minutes'], 'zone' => $zone->name]), $user->getKey(), $zone, [
                    'amount' => self::formatCents($price),
                    'currency' => $currency,
                    'price_per_hour' => $this->hourlyPrice($user, $zone),
                    'main_balance_amount' => self::formatCents($price - $sale['bonus_payment']),
                    'bonus_balance_amount' => self::formatCents($sale['bonus_payment']),
                    'duration_minutes' => $sale['minutes'],
                    'computer_id' => $computer->getKey(),
                    'session_id' => $sale['session_id'],
                    'session_ends_at' => $sale['session_ends_at']->toIso8601String(),
                ]);
            }, __('Время добавлено.'));
        });
    }

    /** The zone's hourly price for this customer: with their discount when the club applies it to hourly time. */
    public function hourlyPrice(User $user, ClubZone $zone): string
    {
        $price = self::amountToCents((string) $zone->price_per_hour);
        $membership = $user->currentMembership()->first();
        if ($membership === null || ! $this->rules->discountOnHourly()) {
            return self::formatCents($price);
        }

        return self::formatCents(self::discounted($price, $this->loyalty->discountFor($membership)));
    }

    /** @return list<array{id: string, name: string, minutes: int, expires_at: string}> the customer's kept tariff time */
    public function packagesFor(User $user): array
    {
        return TimePackage::query()->where('user_id', $user->getKey())->where('expires_at', '>', now())
            ->orderBy('expires_at')->get()
            ->map(fn (TimePackage $package): array => [
                'id' => (string) $package->getKey(),
                'name' => $package->name,
                'minutes' => $package->minutes_left,
                'expires_at' => $package->expires_at->utc()->toIso8601String(),
            ])->all();
    }

    /**
     * Starts the customer's kept tariff time on this PC (no charge): as much as is left, but not
     * past its expiry; within the tariff's zones and periods while the tariff exists. Time past
     * the end of the validity period stays in the package.
     *
     * @return array<string, mixed>
     */
    public function startPackage(User $user, TimePackage $package, int $computerId): array
    {
        return DB::transaction(function () use ($user, $package, $computerId): array {
            $package = TimePackage::query()->where('user_id', $user->getKey())->lockForUpdate()->findOrFail($package->getKey());
            $computer = ClubComputer::query()->lockForUpdate()->findOrFail($computerId);
            $minutes = min($package->minutes_left, intdiv(max(0, $package->expires_at->getTimestamp() - now()->getTimestamp()), 60));
            if ($minutes <= 0) {
                $package->delete();
                throw ValidationException::withMessages(['package' => __('Срок абонемента истёк.')]);
            }

            $this->ensureComputerFor($computer, $user);
            $tariff = $package->tariff;
            if ($tariff !== null && $tariff->zones()->exists() && ! $tariff->zones()->whereKey($computer->club_zone_id)->exists()) {
                throw ValidationException::withMessages(['package' => __('Абонемент не действует на этом компьютере.')]);
            }
            if ($tariff !== null && ! $tariff->inValidityPeriod()) {
                throw ValidationException::withMessages(['package' => __('Абонемент сейчас не действует: проверьте дни и время тарифа.')]);
            }

            $part = ['kind' => SessionPurchase::KIND_TARIFF, 'tariff_id' => $package->tariff_id, 'name' => $package->name, 'expires_at' => $package->expires_at];
            $result = $this->sell($user, $computer, 0, 'main_balance_only', 'main', null, $minutes, $part, function (array $sale) use ($user, $package, $computer): void {
                $this->activity->record('time.package_started', __('Запущен абонемент :name: :count мин.', ['name' => $package->name, 'count' => $sale['minutes']]), $user->getKey(), $computer, [
                    'minutes' => $sale['minutes'],
                    'session_id' => $sale['session_id'],
                    'session_ends_at' => $sale['session_ends_at']->toIso8601String(),
                ]);
            }, __('Абонемент запущен.'), $tariff?->validityEndsAt());
            $rest = $package->minutes_left - $result['minutes_added'];
            $rest > 0 ? $package->update(['minutes_left' => $rest]) : $package->delete();

            return $result;
        });
    }

    /** Price of the given minutes at an hourly price, in cents (rounded half up). */
    public static function minutesPriceInCents(string $pricePerHour, int $minutes): int
    {
        return intdiv(self::amountToCents($pricePerHour) * $minutes + 30, 60);
    }

    /** The PC can take time for this customer: not reserved, no session of someone else. */
    private function ensureComputerFor(ClubComputer $computer, User $user): void
    {
        if ($computer->is_reserved) {
            throw ValidationException::withMessages(['computer_id' => __('Забронированный компьютер нельзя использовать для сессии.')]);
        }

        if ($computer->hasPaidSession() && $computer->current_session_user_id !== $user->getKey()) {
            throw ValidationException::withMessages(['computer_id' => __('На компьютере уже идёт сессия другого пользователя.')]);
        }
    }

    /**
     * Charges the balance and starts or extends the customer's session on the locked PC.
     *
     * The price is paid by the customer's choice: "main" — all from the main balance; "bonus" —
     * bonuses up to the club's percent of the price, the rest from the main balance when the club
     * allows mixed payment (otherwise bonuses pay the whole price); none (older agents) — the main
     * balance first, then bonuses the same way. A tariff "main balance only" takes no bonuses.
     * $bonusCents — the customer typed how many bonuses to spend: exactly that, the rest from the main balance.
     * The part is written to the session (SessionSettlement). A tariff's time stops at $until, the
     * end of its validity period (bought at 15:00 for 08:00–18:00 — till 18:00), at the same price.
     *
     * @param  array{kind: string, tariff_id: ?int, name: string, expires_at: ?Carbon}  $part
     * @param  callable(array{bonus_payment: int, minutes: int, session_id: string, session_ends_at: Carbon}): void  $log
     * @return array<string, mixed>
     */
    private function sell(User $user, ClubComputer $computer, int $price, string $paymentMethod, ?string $choice, ?int $bonusCents, int $minutes, array $part, callable $log, string $message, ?Carbon $until = null): array
    {
        $hasActiveSession = $computer->hasPaidSession();
        $startsAt = $hasActiveSession ? $computer->session_ends_at->copy() : now();
        $sessionEndsAt = $startsAt->copy()->addMinutes($minutes);
        if ($until !== null && $sessionEndsAt->greaterThan($until)) {
            if ($until->lessThanOrEqualTo($startsAt)) {
                throw ValidationException::withMessages(['tariff' => __('Тариф действует до :time, а время на ПК уже оплачено дальше.', ['time' => $until->copy()->setTimezone($this->currentClub->localTimezone())->format('H:i')])]);
            }
            $sessionEndsAt = $until->copy();
            $minutes = (int) ceil(($until->getTimestamp() - $startsAt->getTimestamp()) / 60);
        }

        $balance = MemberBalance::query()->where('user_id', $user->getKey())->lockForUpdate()->firstOrFail();
        $mainBalance = self::amountToCents((string) $balance->balance);
        $bonusBalance = self::amountToCents((string) $balance->bonus_balance);
        $bonusPayment = $this->bonusPayment($price, $paymentMethod, $choice, $mainBalance, $bonusBalance, __('Недостаточно средств для покупки тарифа.'), $bonusCents);
        $mainPayment = $price - $bonusPayment;
        $mainBalance -= $mainPayment;
        $bonusBalance -= $bonusPayment;

        $sessionId = $hasActiveSession ? $computer->current_session_id : (string) Str::uuid();

        // Time that runs into someone else's booking is not sold; the booked customer may play.
        $booking = $this->reservations->blocking($computer, $user->getKey(), $sessionEndsAt);
        if ($booking !== null) {
            throw ValidationException::withMessages(['computer_id' => __('ПК забронирован с :time. Выберите тариф короче или другой ПК.', ['time' => $booking->starts_at->copy()->setTimezone($this->currentClub->localTimezone())->format('H:i')])]);
        }
        $this->reservations->markArrivedBy($computer, $user->getKey(), $sessionEndsAt);

        $balance->update([
            'balance' => self::formatCents($mainBalance),
            'bonus_balance' => self::formatCents($bonusBalance),
        ]);
        $this->loyalty->addSpending($user->getKey(), $mainPayment);
        SessionPurchase::query()->create($part + [
            'session_id' => $sessionId,
            'user_id' => $user->getKey(),
            'minutes' => $minutes,
            'main_cents' => $mainPayment,
            'bonus_cents' => $bonusPayment,
        ]);
        $computer->update([
            'current_session_id' => $sessionId,
            'current_session_user_id' => $user->getKey(),
            'session_guest' => false,
            'session_ends_at' => $sessionEndsAt,
        ]);
        $log(['bonus_payment' => $bonusPayment, 'minutes' => $minutes, 'session_id' => $sessionId, 'session_ends_at' => $sessionEndsAt]);

        return [
            'success' => true,
            'message' => $message,
            'new_balance' => self::formatCents($mainBalance),
            'new_bonus' => self::formatCents($bonusBalance),
            'minutes_added' => $minutes,
            'session_id' => $sessionId,
            'session_ends_at' => $sessionEndsAt->toIso8601String(),
        ];
    }

    /**
     * The bonus part of a price by the customer's choice (see sell()); the rest is paid from the
     * main balance. Throws when the balances do not cover it.
     *
     * @param  ?int  $bonusCents  the exact bonuses the customer chose to spend; wins over $choice
     */
    public function bonusPayment(int $price, string $paymentMethod, ?string $choice, int $mainBalance, int $bonusBalance, string $shortMessage, ?int $bonusCents = null): int
    {
        $bonusLimit = $paymentMethod === 'main_balance_only' ? 0 : $this->rules->bonusLimitCents($price);
        $mixed = $this->rules->mixedPaymentAllowed();

        if ($bonusCents !== null && $bonusCents > 0) {
            if ($bonusLimit === 0 && $price > 0) {
                throw ValidationException::withMessages(['bonus_amount' => $paymentMethod === 'main_balance_only'
                    ? __('Этот тариф оплачивается только с основного баланса.')
                    : __('В клубе бонусами нельзя оплачивать время.')]);
            }
            if ($bonusCents > min($price, $bonusLimit)) {
                throw ValidationException::withMessages(['bonus_amount' => __('Бонусами можно оплатить не больше :amount.', ['amount' => self::formatCents(min($price, $bonusLimit))])]);
            }
            if ($bonusCents > $bonusBalance) {
                throw ValidationException::withMessages(['bonus_amount' => __('Не хватает бонусов: на бонусном балансе :amount.', ['amount' => self::formatCents($bonusBalance)])]);
            }
            if (! $mixed && $bonusCents < $price) {
                throw ValidationException::withMessages(['bonus_amount' => __('Смешанная оплата в клубе выключена: бонусами можно оплатить только всю цену.')]);
            }
            $bonusPayment = $bonusCents;
        } elseif ($bonusCents === 0) {
            $bonusPayment = 0;
        } elseif ($choice === 'bonus') {
            if ($bonusLimit === 0 && $price > 0) {
                throw ValidationException::withMessages(['balance' => $paymentMethod === 'main_balance_only'
                    ? __('Этот тариф оплачивается только с основного баланса.')
                    : __('В клубе бонусами нельзя оплачивать время.')]);
            }
            $bonusPayment = min($bonusBalance, $bonusLimit);
            if (! $mixed && $bonusPayment < $price) {
                throw ValidationException::withMessages(['balance' => $bonusLimit < $price
                    ? __('Бонусами можно оплатить только :percent% цены, а смешанная оплата в клубе выключена. Оплатите с основного баланса.', ['percent' => $this->rules->bonusMaxPercent()])
                    : __('Бонусов не хватает на всю цену. Оплатите с основного баланса.')]);
            }
        } elseif ($choice === 'main') {
            $bonusPayment = 0;
        } elseif ($mixed) {
            $bonusPayment = min($bonusLimit, max(0, $price - $mainBalance));
        } else {
            // One balance: the main one, or bonuses for the whole price when the main one is short.
            $bonusPayment = $mainBalance < $price && $bonusLimit >= $price && $bonusBalance >= $price ? $price : 0;
        }
        if ($mainBalance < $price - $bonusPayment || $bonusBalance < $bonusPayment) {
            throw ValidationException::withMessages(['balance' => $shortMessage]);
        }

        return $bonusPayment;
    }

    /** @param  ?Carbon  $validAt  club local time the tariff time is used at; null — now */
    private function isAvailable(Tariff $tariff, ClubMembership $membership, int $purchaseCount, ?Carbon $validAt = null): bool
    {
        if (! $tariff->onSale()) {
            return false;
        }

        if ($tariff->quantity_limit_enabled && $tariff->quantity_limit !== null && $purchaseCount >= $tariff->quantity_limit) {
            return false;
        }

        $roles = $tariff->user_roles;
        if (is_array($roles) && $roles !== [] && ! in_array($membership->role, $roles, true)) {
            return false;
        }

        return $validAt === null ? $tariff->inValidityPeriod() : WeeklyPeriods::contains($tariff->validity_periods, $validAt);
    }

    private function purchaseCount(Tariff $tariff): int
    {
        return $this->purchaseCounts([$tariff->getKey()])[$tariff->getKey()] ?? 0;
    }

    /**
     * Purchases of the tariffs for their quantity limit: bought in the agent and booked in the app
     * (a cancelled booking does not count).
     *
     * @param  list<int>  $tariffIds
     * @return array<int, int> tariff id => purchases
     */
    private function purchaseCounts(array $tariffIds): array
    {
        $counts = ActivityLog::query()
            ->where('event', 'tariff.purchased')
            ->where('subject_type', (new Tariff)->getMorphClass())
            ->whereIn('subject_id', $tariffIds)
            ->selectRaw('subject_id, COUNT(*) as purchases_count')
            ->groupBy('subject_id')
            ->pluck('purchases_count', 'subject_id')
            ->all();
        $booked = ComputerReservation::query()
            ->whereIn('tariff_id', $tariffIds)
            ->whereNull('cancelled_at')
            ->selectRaw('tariff_id, COUNT(*) as bookings_count')
            ->groupBy('tariff_id')
            ->pluck('bookings_count', 'tariff_id');
        foreach ($booked as $tariffId => $count) {
            $counts[$tariffId] = ($counts[$tariffId] ?? 0) + (int) $count;
        }

        return array_map('intval', $counts);
    }

    /** @return array<string, mixed> */
    private function representation(Tariff $tariff, ClubMembership $membership): array
    {
        return [
            'id' => (string) $tariff->getKey(),
            'name' => $tariff->name,
            'description' => $tariff->description,
            'minutes' => $this->effectiveMinutes($tariff),
            'price' => self::formatCents($this->priceInCents($tariff, $membership)),
            'original_price' => (string) $tariff->price,
            'currency' => $tariff->currency,
            'zone_ids' => $tariff->zones->modelKeys(),
            // The agent offers "pay with bonuses" only when bonuses may pay for it (see PaymentRules).
            'bonus_allowed' => $this->rules->bonusPercentOffered($tariff->payment_method === 'main_balance_only') > 0,
            'bonus_max_percent' => $this->rules->bonusPercentOffered($tariff->payment_method === 'main_balance_only'),
            'mixed_payment' => $this->rules->mixedPaymentAllowed(),
            // Unused time is kept until it burns this long after the purchase.
            'usage_limit_minutes' => $tariff->usage_limit_enabled ? $tariff->usage_limit_minutes : null,
        ];
    }

    private function priceInCents(Tariff $tariff, ClubMembership $membership): int
    {
        $price = self::amountToCents((string) $tariff->price);

        return $tariff->discount_enabled && $this->rules->discountOnTariffs()
            ? self::discounted($price, $this->loyalty->discountFor($membership))
            : $price;
    }

    /** A price in cents less a percent, rounded half up. */
    private static function discounted(int $price, float $percent): int
    {
        $basisPoints = min(10000, max(0, (int) round($percent * 100)));

        return max(0, $price - intdiv($price * $basisPoints + 5000, 10000));
    }

    public function effectiveMinutes(Tariff $tariff): int
    {
        return $tariff->usage_limit_enabled && $tariff->usage_limit_minutes !== null
            ? min($tariff->duration_minutes, $tariff->usage_limit_minutes)
            : $tariff->duration_minutes;
    }

    public static function amountToCents(string $amount): int
    {
        [$whole, $fraction] = array_pad(explode('.', $amount, 2), 2, '00');

        return ((int) $whole * 100) + (int) str_pad(substr($fraction, 0, 2), 2, '0');
    }

    public static function formatCents(int $cents): string
    {
        return sprintf('%d.%02d', intdiv($cents, 100), $cents % 100);
    }
}
