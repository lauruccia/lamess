<x-mail::message>
{{-- Greeting --}}
@if (! empty($greeting))
# {{ $greeting }}
@else
@if ($level === 'error')
# {{ __('Ops, qualcosa è andato storto') }}
@else
# {{ __('Ciao!') }}
@endif
@endif

{{-- Intro Lines --}}
@foreach ($introLines as $line)
{{ $line }}

@endforeach

{{-- Action Button --}}
@isset($actionText)
<?php
    $color = match ($level) {
        'success', 'error' => $level,
        default => 'primary',
    };
?>
<x-mail::button :url="$actionUrl" :color="$color">
{{ $actionText }}
</x-mail::button>
@endisset

{{-- Outro Lines --}}
@foreach ($outroLines as $line)
{{ $line }}

@endforeach

{{-- Salutation --}}
@if (! empty($salutation))
{{ $salutation }}
@else
{{ __('Cordiali saluti,') }}<br>
{{ __('Il team :a', ['a' => config('app.name')]) }}
@endif

{{-- Subcopy --}}
@isset($actionText)
<x-slot:subcopy>
{{ __('Se il pulsante «:b» non funziona, copia e incolla questo indirizzo nel tuo browser:', ['b' => $actionText]) }} <span class="break-all">[{{ \App\Support\Idn::pretty($displayableActionUrl) }}]({{ $actionUrl }})</span>
</x-slot:subcopy>
@endisset
</x-mail::message>
