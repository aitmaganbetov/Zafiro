@extends('settings.layout')

@section('settings-section', 'guests')

@section('settings-content')


<h4 class="text-xl font-semibold text-gray-900 dark:text-white">{{ __('Гости') }}</h4>
<x-settings.card class="flex flex-col items-start gap-3">
    <div class="inline-flex items-center gap-3 rounded-xl border border-gray-200 p-4 dark:border-gray-700">
        <label for="guest_mode_enabled" class="text-sm font-medium text-gray-700 dark:text-gray-300">
            {{ __('Включить гостевой режим') }}
        </label>
        <input type="hidden" name="guest_mode_enabled" value="0">
        <input
            id="guest_mode_enabled"
            type="checkbox"
            role="switch"
            name="guest_mode_enabled"
            value="1"
            class="settings-switch"
            @checked($settings['guests']['guest_mode_enabled'] ?? true)
        >
    </div>
    <p class="-mt-1 max-w-xl text-xs text-gray-500">{{ __('На карте клуба у выбранных ПК появится кнопка «Подключить тариф»: время для гостя без аккаунта, оплата на кассе. После перезагрузки ПК гостевое время сбрасывается.') }}</p>

    <div class="inline-flex items-center gap-3 rounded-xl border border-gray-200 p-4 dark:border-gray-700">
        <label for="show_qr_code_on_login" class="text-sm font-medium text-gray-700 dark:text-gray-300">
            {{ __('Отображать QR-код на странице авторизации') }}
        </label>
        <input type="hidden" name="show_qr_code_on_login" value="0">
        <input
            id="show_qr_code_on_login"
            type="checkbox"
            role="switch"
            name="show_qr_code_on_login"
            value="1"
            class="settings-switch"
            @checked($settings['guests']['show_qr_code_on_login'] ?? false)
        >
    </div>
    <p class="-mt-1 max-w-xl text-xs text-gray-500">{{ __('На экране входа в агенте появится QR-код: гость сканирует его телефоном и входит на ПК через свой аккаунт, не вводя пароль на ПК.') }}</p>

    <div class="inline-flex items-center gap-3 rounded-xl border border-gray-200 p-4 dark:border-gray-700">
        <label for="allow_guest_self_transfer" class="text-sm font-medium text-gray-700 dark:text-gray-300">
            {{ __('Разрешить самостоятельную пересадку гостя') }}
        </label>
        <input type="hidden" name="allow_guest_self_transfer" value="0">
        <input
            id="allow_guest_self_transfer"
            type="checkbox"
            role="switch"
            name="allow_guest_self_transfer"
            value="1"
            class="settings-switch"
            @checked($settings['guests']['allow_guest_self_transfer'] ?? false)
        >
    </div>
    <p class="-mt-1 max-w-xl text-xs text-gray-500">{{ __('Гость сам переносит оставшееся время на другой свободный ПК прямо из агента, без администратора. Предлагаются только ПК в зонах, где действует его тариф.') }}</p>

    <div class="inline-flex items-center gap-3 rounded-xl border border-gray-200 p-4 dark:border-gray-700">
        <label for="allow_adding_friends" class="text-sm font-medium text-gray-700 dark:text-gray-300">
            {{ __('Возможность добавления в друзья') }}
        </label>
        <input type="hidden" name="allow_adding_friends" value="0">
        <input
            id="allow_adding_friends"
            type="checkbox"
            role="switch"
            name="allow_adding_friends"
            value="1"
            class="settings-switch"
            @checked($settings['guests']['allow_adding_friends'] ?? false)
        >
    </div>
    <p class="-mt-1 max-w-xl text-xs text-gray-500">{{ __('Гости добавляют друг друга в друзья в агенте по номеру телефона.') }}</p>

    <div class="inline-flex items-center gap-3 rounded-xl border border-gray-200 p-4 dark:border-gray-700">
        <label for="allow_balance_transfer_to_friends" class="text-sm font-medium text-gray-700 dark:text-gray-300">
            {{ __('Разрешить перевод баланса друзьям') }}
        </label>
        <input type="hidden" name="allow_balance_transfer_to_friends" value="0">
        <input
            id="allow_balance_transfer_to_friends"
            type="checkbox"
            role="switch"
            name="allow_balance_transfer_to_friends"
            value="1"
            class="settings-switch"
            @checked($settings['guests']['allow_balance_transfer_to_friends'] ?? false)
        >
    </div>
    <p class="-mt-1 max-w-xl text-xs text-gray-500">{{ __('Гость переводит другу деньги со своего основного баланса. Бонусы не переводятся. Перевести можно только тому, кто уже в друзьях.') }}</p>
</x-settings.card>
@endsection
