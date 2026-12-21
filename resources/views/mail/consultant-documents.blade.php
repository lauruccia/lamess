{{ __('Ciao :n,', ['n' => $name]) }}

{{ __('in allegato trovi i documenti che ti abbiamo preparato:') }}
@foreach($labels as $l)
- {{ __($l) }}
@endforeach
@if($note)

{{ $note }}
@endif

{{ __('Puoi ritrovare i tuoi documenti anche nella tua area riservata: :u', ['u' => url('/area')]) }}
