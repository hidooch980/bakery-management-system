<x-filament-panels::page.simple>
    <x-slot name="subheading">
        {{ $this->loginAction }}
    </x-slot>

    <p class="text-sm text-gray-600 dark:text-gray-400">
        @if ($codeRequested)
            کد شش‌رقمی پیامک‌شده و رمز تازه را وارد کنید. بعد از تغییر رمز، همهٔ دستگاه‌ها از حساب خارج می‌شوند.
        @else
            شمارهٔ همراهی را که در برنامه ثبت شده بنویسید تا کد بازیابی برایش پیامک شود.
        @endif
    </p>

    <x-filament-panels::form id="form" wire:submit="request">
        {{ $this->form }}

        <x-filament-panels::form.actions
            :actions="$this->getCachedFormActions()"
            :full-width="$this->hasFullWidthFormActions()"
        />
    </x-filament-panels::form>

    @if ($codeRequested)
        <div class="text-center">{{ $this->startOverAction }}</div>
    @endif
</x-filament-panels::page.simple>
